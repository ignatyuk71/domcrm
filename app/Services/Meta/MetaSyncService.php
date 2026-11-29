<?php

namespace App\Services\Meta;

use App\Models\InboxContact;
use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\MetaConnection;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Імпорт існуючих розмов через Graph API Conversations.
 * Вебхук приносить лише нові повідомлення; цей сервіс підтягує історію.
 */
class MetaSyncService
{
    private function graph(): string
    {
        return 'https://graph.facebook.com/' . (config('services.meta.graph_version', 'v21.0'));
    }

    /** Імпортувати нещодавні розмови підключення (Messenger + Instagram). Повертає к-ть нових повідомлень. */
    public function syncConnection(MetaConnection $conn, int $convLimit = 25, int $msgLimit = 30): int
    {
        $count = $this->syncChannel($conn, 'messenger', $convLimit, $msgLimit);
        if ($conn->ig_account_id) {
            $count += $this->syncChannel($conn, 'instagram', $convLimit, $msgLimit);
        }

        return $count;
    }

    /** Доповнити історію контакту; повернути кількість нових повідомлень або false при збої Meta. */
    public function syncContactConversation(MetaConnection $conn, InboxContact $contact, int $msgLimit = 100): int|false
    {
        $platform = $contact->channel === 'instagram' ? 'instagram' : 'messenger';

        try {
            $r = Http::get($this->graph()."/{$conn->page_id}/conversations", [
                'platform' => $platform,
                'user_id' => $contact->external_id,
                'fields' => "participants,updated_time,messages.limit({$msgLimit}){id,message,from,created_time,attachments}",
                'access_token' => $conn->page_access_token,
            ]);
        } catch (ConnectionException) {
            Log::warning('Meta contact sync connection failed', ['contact' => $contact->id]);
            return false;
        }

        $data = $r->json('data');
        if (!$r->successful() || !is_array($data)) {
            Log::warning('Meta contact sync failed', ['contact' => $contact->id, 'status' => $r->status()]);
            return false;
        }

        $imported = 0;
        foreach ($data as $conv) {
            $imported += $this->importConversation($conn, $contact->channel, $conv, $contact->external_id);
        }

        return $imported;
    }

    private function syncChannel(MetaConnection $conn, string $platform, int $convLimit, int $msgLimit): int
    {
        $channel = $platform === 'instagram' ? 'instagram' : 'facebook';

        $r = Http::get($this->graph()."/{$conn->page_id}/conversations", [
            'platform' => $platform,
            'fields' => "participants,updated_time,messages.limit({$msgLimit}){id,message,from,created_time,attachments}",
            'limit' => $convLimit,
            'access_token' => $conn->page_access_token,
        ]);

        if (!$r->successful()) {
            Log::warning('Meta sync failed', ['page' => $conn->page_id, 'platform' => $platform, 'body' => $r->body()]);
            return 0;
        }

        $imported = 0;
        foreach ($r->json('data') ?? [] as $conv) {
            $imported += $this->importConversation($conn, $channel, $conv);
        }

        return $imported;
    }

    private function importConversation(MetaConnection $conn, string $channel, array $conv, ?string $externalId = null): int
    {
        $selfIds = array_map('strval', array_filter([$conn->page_id, $conn->ig_account_id]));

        // Контакт = учасник, що не є нашою сторінкою/IG.
        $participant = null;
        foreach ($conv['participants']['data'] ?? [] as $p) {
            $id = (string) ($p['id'] ?? '');
            if ($id !== '' && ($externalId === null || $id === $externalId) && !in_array($id, $selfIds, true)) {
                $participant = $p;
                break;
            }
        }
        if (!$participant) {
            return 0;
        }

        $name = $participant['name'] ?? $participant['username'] ?? null;

        $contact = InboxContact::firstOrCreate(
            ['meta_connection_id' => $conn->id, 'channel' => $channel, 'external_id' => (string) $participant['id']],
            ['name' => $name]
        );
        if (!$contact->name && $name) {
            $contact->update(['name' => $name]);
        }

        $conversation = InboxConversation::firstOrCreate(
            ['inbox_contact_id' => $contact->id],
            ['meta_connection_id' => $conn->id, 'channel' => $channel]
        );

        $msgs = $conv['messages']['data'] ?? [];           // найновіші перші
        $ordered = array_reverse($msgs);                   // зберігаємо від старих до нових
        $imported = 0;

        foreach ($ordered as $m) {
            $mid = $m['id'] ?? null;
            if (!$mid) {
                continue;
            }

            $fromId = (string) ($m['from']['id'] ?? '');
            $direction = in_array($fromId, $selfIds, true) ? 'out' : 'in';

            $attachments = [];
            foreach ($m['attachments']['data'] ?? [] as $att) {
                $url = $att['image_data']['url'] ?? $att['file_url'] ?? $att['video_data']['url'] ?? null;
                if ($url) {
                    $attachments[] = ['type' => $att['mime_type'] ?? 'file', 'url' => $url];
                }
            }

            // Наявний запис може містити локальні вкладення, цитати та точного відправника.
            $message = InboxMessage::firstOrCreate(['external_message_id' => $mid], [
                'inbox_conversation_id' => $conversation->id,
                'direction' => $direction,
                'sender' => $direction === 'out' ? 'agent' : 'contact',
                'text' => $m['message'] ?? null,
                'attachments' => $attachments ?: null,
                'operator_unread' => false,
                'sent_at' => isset($m['created_time']) ? Carbon::parse($m['created_time'])->setTimezone(config('app.timezone')) : now(),
            ]);
            $imported += (int) $message->wasRecentlyCreated;
        }

        if ($imported === 0) {
            return 0;
        }

        $latest = $conversation->messages()->whereNotNull('sent_at')->latest('sent_at')->latest('id')->first();
        if ($latest) {
            // Поки тривав імпорт, вебхук міг уже зберегти новіше прев’ю.
            InboxConversation::whereKey($conversation->id)
                ->where(fn ($query) => $query->whereNull('last_message_at')->orWhere('last_message_at', '<', $latest->sent_at))
                ->update([
                    'last_message_at' => $latest->sent_at,
                    'last_message_text' => $latest->text ? mb_substr($latest->text, 0, 480) : '[вкладення]',
                    'last_message_direction' => $latest->direction,
                ]);
        }

        return $imported;
    }
}
