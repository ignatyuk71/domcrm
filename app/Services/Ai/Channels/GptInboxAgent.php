<?php

namespace App\Services\Ai\Channels;

use App\Models\{AiChannelSetting, AiPhoto, AiSetting, ChatStatus, GptInboxReply, InboxConversation};
use App\Services\Ai\Gpt\{CatalogAssistant, DeliveryImage, GptFailure, OrderTexts, PhotoResendRequest};
use App\Services\Ai\Gpt\ConversationOpening;
use App\Services\Ai\{AiAgentService, OutgoingMessageWriter};
use App\Services\Meta\MetaSendService;
use Illuminate\Http\Client\ConnectionException;

/** Робочий GPT має власний стан оформлення та не викликає реалізацію Claude. */
class GptInboxAgent
{
    public function __construct(private CatalogAssistant $assistant, private GptHistory $history,
        private OutgoingMessageWriter $writer, private MetaSendService $send, private DeliveryImage $images,
        private PhotoResendRequest $photoResend) {}

    public function respond(InboxConversation $conversation, int $messageId): array
    {
        $conversation->loadMissing(['connection', 'contact']);
        if (! $conversation->ai_enabled) return ['status' => 'skipped_conversation_off'];
        if (! $conversation->connection || ! $conversation->contact) return ['status' => 'skipped_no_connection'];
        $settings = AiChannelSetting::current();
        if (! $settings->gpt_api_key || ! $settings->gpt_model) return ['status' => 'skipped_no_key'];
        $store = AiSetting::where('meta_connection_id', $conversation->meta_connection_id)->first();
        if (! $store?->enabled) return ['status' => 'skipped_store_off'];
        if (! AiAgentService::scheduleAllows($store->schedule)) return ['status' => 'skipped_schedule'];
        if ($conversation->ai_paused_until?->isFuture()) return ['status' => 'skipped_operator_pause'];
        $this->recoverInterruptedDraft($conversation, $messageId);
        $checkoutData = $conversation->ai_checkout_data;
        if (($checkoutData['status'] ?? '') === 'needs_human') {
            // Після ручного відновлення старий стан передачі не повертає зняту паузу.
            $checkoutData['status'] = 'draft';
            $checkoutData['items'] ??= [];
            unset($checkoutData['paused_until']);
        }
        $last = $conversation->messages()->where('sender', '!=', 'ai')->latest('id')->first();
        if (! $last || $last->id !== $messageId || $last->direction !== 'in') return ['status' => 'skipped_stale'];
        $reply = GptInboxReply::where('inbox_message_id', $messageId)->first();
        if ($reply && $reply->provider_version !== $conversation->ai_provider_version) return ['status' => 'skipped_stale'];
        if (! $reply) {
            $hasBatch = $this->history->hasPendingBatch($conversation);
            $resendPhotos = $this->photoResend->photos($conversation, $last);
            $hasCommentContext = $this->history->hasCommentContext($conversation);
            $attachments = collect($last->attachments ?? []);
            $voice = ! $hasCommentContext && ! $hasBatch && trim((string) $last->text) === ''
                && $attachments->isNotEmpty() && $attachments->every(fn ($a) => ($a['type'] ?? '') === 'audio');
            if ($resendPhotos !== [] && ! $hasBatch && empty($checkoutData['completion_pending'])) {
                $result = ['text' => '', 'photos' => $resendPhotos, 'checkout_messages' => [], 'checkout' => null, 'photo_resend_only' => true];
            } elseif ($voice) {
                $result = ['text' => OrderTexts::all()['voice_reject'], 'photos' => [], 'checkout_messages' => [], 'checkout' => $checkoutData];
            } elseif (! $hasCommentContext && ! $hasBatch && ($opening = ConversationOpening::reply($conversation, $last)) !== null) {
                $result = ['text' => $opening, 'photos' => [], 'checkout_messages' => [], 'checkout' => $checkoutData];
            } else {
                $paymentRequest = $checkoutData['payment_request'] ?? [];
                $receiptAfterId = in_array($checkoutData['payment'] ?? null, ['full', 'deposit'], true) && ($paymentRequest['sent'] ?? true) === true
                    ? filter_var($paymentRequest['turn_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
                $input = $this->history->build($conversation, $receiptAfterId ?: null);
                if (! $input) return ['status' => 'skipped_empty_history'];
                $recentIds = $conversation->messages()->where('direction', 'out')->latest('id')->limit(10)->pluck('attachments')
                    ->filter()->flatten(1)->pluck('ai_photo_id')->filter()->map(fn ($id) => (int) $id)->all();
                $catalogContext = config('services.openai.catalog_search', false) ? $this->history->catalogContext() : [];
                if ($resendPhotos !== []) $catalogContext['resend_photos'] = $resendPhotos;
                $result = $this->assistant->reply($settings->gpt_api_key, $settings->gpt_model, $input,
                    $checkoutData, $conversation->meta_connection_id, $recentIds,
                    [
                        'turn_id' => $messageId,
                        'handoff_requested' => $this->history->hasPendingHandoffRequest($conversation),
                        'foot_length_cm' => ConversationOpening::footLength($conversation, $last),
                        'consultation_request' => ConversationOpening::isAdvice($last),
                        'has_image' => $this->history->hasCurrentImage(),
                        'receipt_message_id' => $this->history->receiptMessageId(),
                    ], ...($catalogContext === [] ? [] : [$catalogContext]));
            }
            app(DispatchContext::class)->assertCurrent();
            unset($result['output']);
            // Нові відповіді: спочатку фото, потім текст; старі черги зберігають порядок і курсор.
            $result['text_first'] = false;
            $reply = GptInboxReply::create(['inbox_conversation_id' => $conversation->id, 'inbox_message_id' => $messageId,
                'provider_version' => $conversation->ai_provider_version, 'payload' => $result,
                'tokens_in' => $result['tokens_in'] ?? 0, 'tokens_out' => $result['tokens_out'] ?? 0]);
        }
        if ($reply->status === 'sent') return ['status' => 'replied'];
        $result = $reply->payload;
        if (($result['checkout']['status'] ?? '') === 'ready_for_manager') {
            $pricing = app(\App\Services\Ai\Gpt\CheckoutPricing::class);
            $quote = $pricing->quote($pricing->inputItems($result['checkout']['items']));
            if ($quote['items'] !== $result['checkout']['items'] || $quote['total'] !== $result['checkout']['total']) {
                throw new \RuntimeException('Ціна або товар змінилися перед відправленням. Потрібна перевірка менеджера.');
            }
        }
        $messages = $this->deliveryMessages($result);
        $this->saveDraft($conversation, $reply, $messages);
        // Повтор після збою Meta продовжує з курсора, без повторного платного запиту GPT.
        foreach ($messages as $index => $message) {
            if ($index < $reply->next_index) continue;
            if ($this->hasNewerMessage($conversation, $messageId)) {
                $reply->update(['status' => 'superseded']);
                return ['status' => 'skipped_stale_late'];
            }
            app(DispatchContext::class)->assertCurrent();
            try {
                if (isset($message['photo'])) {
                    $photo = AiPhoto::findOrFail($message['photo']);
                    $url = $this->images->url($photo);
                    $sent = $this->send->sendAttachment($conversation->connection, $conversation->contact->external_id, 'image', $url);
                    $this->requireDelivery($sent, 'Meta не надіслала фото.');
                    $this->writer->persistOutgoing(['inbox_conversation_id' => $conversation->id, 'direction' => 'out', 'sender' => 'ai',
                        'external_message_id' => $sent['message_id'] ?? null, 'attachments' => [['type' => 'image', 'url' => $url, 'ai_photo_id' => $photo->id]], 'sent_at' => now()]);
                } else {
                    $sent = $this->writer->sendBotMessageResult($conversation, $message['text']);
                    $this->requireDelivery($sent, 'Meta не надіслала текст.');
                }
            } catch (ConnectionException) {
                throw new GptFailure('Не вдалося з’єднатися з Meta для надсилання відповіді.', retryable: true);
            }
            $reply->update(['next_index' => $index + 1]);
            $this->saveDraft($conversation, $reply, $messages);
        }
        if ($this->hasNewerMessage($conversation, $messageId)) {
            if (($result['checkout']['status'] ?? '') === 'needs_human') {
                // Доповнення до запиту людини залишаємо людині разом із контекстом.
                $this->saveCheckout($conversation, $result['checkout']);
                $reply->update(['status' => 'sent']);
                return ['status' => 'superseded_handoff'];
            }
            $reply->update(['status' => 'superseded']);
            return ['status' => 'skipped_stale_late'];
        }
        app(DispatchContext::class)->assertCurrent();
        if (empty($result['photo_resend_only'])) $this->saveCheckout($conversation, $result['checkout']);
        $reply->update(['status' => 'sent']);
        return ['status' => 'replied', 'tokens_in' => $reply->tokens_in, 'tokens_out' => $reply->tokens_out];
    }

    private function requireDelivery(array $result, string $message): void
    {
        if (! ($result['ok'] ?? false)) {
            throw new GptFailure($message, retryable: (bool) ($result['retryable'] ?? false),
                retryAfterSeconds: $result['retry_after_seconds'] ?? null);
        }
    }

    private function hasNewerMessage(InboxConversation $conversation, int $messageId): bool
    {
        return $conversation->messages()->where('id', '>', $messageId)->where('sender', '!=', 'ai')->exists();
    }

    private function deliveryMessages(array $result): array
    {
        $messages = [];
        if (($result['text_first'] ?? false) && $result['text'] !== '') $messages[] = ['text' => $result['text']];
        foreach ($result['photos'] as $photo) $messages[] = ['photo' => $photo['id']];
        foreach ($result['checkout_messages'] as $index => $text) {
            $request = $result['checkout_delivery']['checkpoints'][$index]['payment_request'] ?? null;
            if ($request && ($request['signature'] ?? null) !== ($result['checkout']['payment_request']['signature'] ?? null)) continue;
            $messages[] = ['text' => $text, 'checkout_index' => $index];
        }
        if (! ($result['text_first'] ?? false) && $result['text'] !== '') $messages[] = ['text' => $result['text']];

        return $messages;
    }

    /** Відновлюємо курсор доставки також після аварії між курсором і збереженням чернетки. */
    private function recoverInterruptedDraft(InboxConversation $conversation, int $messageId): void
    {
        $previous = GptInboxReply::where('inbox_conversation_id', $conversation->id)
            ->where('provider_version', $conversation->ai_provider_version)->latest('inbox_message_id')->first();
        if (! $previous || $previous->inbox_message_id >= $messageId || $previous->status !== 'prepared' || $previous->next_index < 1) return;
        $this->saveDraft($conversation, $previous, $this->deliveryMessages($previous->payload));
        $previous->update(['status' => 'superseded']);
    }

    /** Доставлені кроки підтверджуємо окремо; підготовка реквізитів не означає надсилання. */
    private function saveDraft(InboxConversation $conversation, GptInboxReply $reply, array $messages): void
    {
        $result = $reply->payload;
        $draft = $result['checkout'];
        if (! $draft) return;
        $delivery = $result['checkout_delivery'] ?? null;
        if ($delivery) {
            foreach (['delivery_requested', 'payment_request'] as $field) {
                unset($draft[$field]);
                if ($field === 'payment_request' && ($delivery['invalidated_payment_request'] ?? false)) continue;
                if (($delivery['before'][$field] ?? null) !== null) $draft[$field] = $delivery['before'][$field];
            }
            $preparedRequest = $result['checkout']['payment_request'] ?? null;
            foreach ($delivery['checkpoints'] as $checkpoint) {
                $request = $checkpoint['payment_request'] ?? null;
                if ($request && ($request['signature'] ?? null) === ($preparedRequest['signature'] ?? null)) {
                    // Нова послідовність існує, але ще жодна її частина не підтверджена.
                    if (($draft['payment_request']['signature'] ?? null) !== $request['signature']) {
                        $draft['payment_request'] = $request + ['message_count' => 4];
                        $draft['payment_request']['messages_sent'] = 0;
                        $draft['payment_request']['sent'] = false;
                    }
                    break;
                }
            }
            foreach ($messages as $index => $message) {
                if ($index >= $reply->next_index || ! isset($message['checkout_index'])) continue;
                $checkpoint = $delivery['checkpoints'][$message['checkout_index']] ?? [];
                if (isset($checkpoint['payment_request'])
                    && ($checkpoint['payment_request']['signature'] ?? null) !== ($preparedRequest['signature'] ?? null)) unset($checkpoint['payment_request']);
                $draft = array_replace($draft, $checkpoint);
            }
        } elseif ($reply->next_index < count($messages)) {
            // Старі підготовлені відповіді не мають контрольних точок доставки.
            unset($draft['payment_request']);
            $formSent = collect($messages)->take($reply->next_index)->contains(function ($message): bool {
                $template = OrderTexts::all()['delivery_template'];
                $short = str_replace(', повністю на картку/ФОП або 100 грн передоплати, решта при отриманні',
                    ' або повністю на картку/ФОП', $template);
                return in_array($message['text'] ?? null, [$template, $short], true);
            });
            $draft['delivery_requested'] = $formSent || ! empty($conversation->ai_checkout_data['delivery_requested']);
        }
        if (($draft['status'] ?? '') === 'ready_for_manager') $draft['completion_pending'] = true;
        $draft['status'] = 'draft';
        unset($draft['finished_at']);
        $conversation->update(['ai_checkout_data' => $draft,
            'ai_checkout_active' => ! empty($draft['items']) || ! empty($draft['delivery_requested'])]);
    }

    private function saveCheckout(InboxConversation $conversation, ?array $checkout): void
    {
        $data = ['ai_checkout_data' => $checkout, 'ai_checkout_active' => (! empty($checkout['items']) || ! empty($checkout['delivery_requested'])) && ($checkout['status'] ?? '') === 'draft'];
        if (($checkout['status'] ?? '') === 'ready_for_manager') {
            $status = ChatStatus::firstOrCreate(['code' => 'ai_order'], ['name' => 'Замовлення від ШІ', 'icon' => '🤖', 'color' => '#7c3aed', 'sort_order' => 90]);
            $data += ['chat_status_id' => $status->id, 'ai_enabled' => false, 'ai_order_items' => $checkout['items'],
                'ai_order_summary' => mb_substr(collect($checkout['items'])->map(fn ($i) => $i['title'].' '.$i['size'].' ×'.$i['qty'])->implode('; '), 0, 250),
                'ai_order_customer_name' => $checkout['customer_name'], 'ai_order_phone' => $checkout['phone'], 'ai_order_address' => $checkout['address'],
                'ai_order_payment' => match ($checkout['payment']) { 'deposit' => 'Передоплата 100 грн; при отриманні '.$checkout['pay_on_delivery'].' грн', 'full' => 'Повна оплата', default => 'При отриманні' },
                'ai_order_handled_at' => null, 'ai_order_needs_iban' => false];
        } elseif (($checkout['status'] ?? '') === 'needs_human') {
            // Передача людині діє до ручного відновлення без довільного таймера.
            $data['ai_enabled'] = false;
            $data['ai_paused_until'] = null;
            $status = ChatStatus::firstOrCreate(['code' => 'needs_human'], ['name' => 'Потрібна увага', 'icon' => '🔴', 'color' => '#dc2626', 'sort_order' => 0]);
            $data['chat_status_id'] = $status->id;
        } elseif ($checkout || $conversation->messages()->where('sender', 'ai')->whereNotNull('attachments')->exists()) {
            if ($status = ChatStatus::where('code', 'in_progress')->first()) $data['chat_status_id'] = $status->id;
        }
        $conversation->update($data);
    }
}
