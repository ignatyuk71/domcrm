<?php

namespace App\Console\Commands;

use App\Models\AiSetting;
use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Services\Ai\AiAgentService;
use App\Services\Ai\Channels\ProviderPolicy;
use App\Services\Ai\Gpt\InboxRetry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Страховка ШІ для шаред-хостингу: фонову «думалку» (dispatchAfterResponse)
 * сервер може мовчки вбити — тоді вхідне повідомлення лишається без реакції
 * назавжди. Ця команда раз на тік крона підбирає такі повідомлення і
 * проганяє їх через агента. Всі скіп-перевірки (оператор уже відповів,
 * клієнт дописав, ШІ вимкнено) робить сам respond().
 */
class SweepUnansweredAiMessages extends Command
{
    protected $signature = 'ai:sweep {--max=10 : Скільки повідомлень обробити за один прохід}';

    protected $description = 'Добрати вхідні повідомлення, які лишилися без реакції ШІ (вбитий фоновий процес)';

    public function handle(AiAgentService $ai): int
    {
        $policy = app(ProviderPolicy::class);
        $gpt = $policy->selected() === 'gpt';
        if ($gpt && $policy->gptAuthenticationBlocked()) {
            return self::SUCCESS;
        }

        $pendingStatuses = ['skipped_schedule', 'skipped_api_off', 'skipped_in_progress', 'error'];
        if ($gpt) {
            $pendingStatuses = array_merge($pendingStatuses, ['skipped_auth_paused', 'superseded',
                'skipped_retry_backoff', 'skipped_retry_exhausted', 'skipped_permanent_failure']);
        }

        $query = InboxMessage::query()
            ->where('direction', 'in')
            ->whereNotExists(function ($q) use ($pendingStatuses) {
                // Підбираємо лише повідомлення без завершеного результату.
                $q->select(DB::raw(1))
                    ->from('ai_runs')
                    ->whereColumn('ai_runs.inbox_message_id', 'inbox_messages.id')
                    ->whereNotIn('ai_runs.status', $pendingStatuses);
            })->whereHas('conversation', fn ($q) => $q->where('ai_enabled', true));

        if ($gpt) {
            $retry = app(InboxRetry::class);
            // Вибираємо фактичний хвіст кожної серії. Запланований повтор має власний час.
            $query->where('created_at', '>=', now()->subHours(12))
                ->where(fn ($q) => $q->where('created_at', '<=', now()->subSeconds(90))
                    ->orWhereExists($retry->dueSeries(...)))
                ->where('inbox_messages.id', DB::table('inbox_messages as latest')
                    ->selectRaw('MAX(latest.id)')
                    ->whereColumn('latest.inbox_conversation_id', 'inbox_messages.inbox_conversation_id')
                    ->where('latest.sender', '!=', 'ai'))
                ->whereNotExists(fn ($sent) => $sent->selectRaw('1')->from('gpt_inbox_replies')
                    ->whereColumn('gpt_inbox_replies.inbox_message_id', 'inbox_messages.id')
                    ->where('gpt_inbox_replies.status', 'sent'));
            $retry->excludeWaitingSeries($query);
        } else {
            // Для Claude зберігаємо чинний добір за повідомленням.
            $query->whereBetween('created_at', [now()->subHours(12), now()->subSeconds(90)])
                ->whereRaw('(select count(*) from ai_runs r where r.inbox_message_id = inbox_messages.id and r.status = ?) < ?', ['error', 3]);
        }

        $messages = $query->orderBy('id')->limit((int) $this->option('max'))->get();

        foreach ($messages as $msg) {
            $conversation = $msg->conversation;
            if (!$conversation) {
                continue;
            }

            Log::info('AI sweep: підбираю пропущене повідомлення', ['conv' => $conversation->id, 'msg' => $msg->id]);
            $run = app(\App\Services\Ai\Channels\Dispatcher::class)->respond($conversation, $msg->id);
            $this->line("msg #{$msg->id} (conv #{$conversation->id}): {$run->status}");
            if ($run->status === 'skipped_auth_paused' && $policy->gptAuthenticationBlocked()) {
                return self::SUCCESS;
            }
        }

        // Коментарі, чию автовідповідь вбив хостинг: джоба сама перевіряє
        // налаштування/тригери і не відповість двічі (замок + статус).
        $comments = \App\Models\InboxComment::query()
            ->where('status', 'new')
            ->whereBetween('created_at', [now()->subHours(12), now()->subSeconds(90)])
            ->orderBy('id')
            ->limit((int) $this->option('max'))
            ->get();

        foreach ($comments as $comment) {
            if ($gpt && $policy->gptAuthenticationBlocked()) {
                return self::SUCCESS;
            }
            (new \App\Jobs\AiReplyToComment($comment->id))->handle(app(\App\Services\Meta\MetaSendService::class));
            $this->line("comment #{$comment->id}: " . $comment->fresh()->status);
        }

        // Фоллоу-ап мовчазним лідам: ми відповіли, клієнт мовчить — ОДИН теплий пінг.
        $followed = 0;
        $fuHours = (int) (AiSetting::global()->follow_up_hours ?? 0);
        if ($fuHours > 0) {
            $leads = InboxConversation::query()
                ->whereNull('follow_up_sent_at')
                ->where('ai_enabled', true)
                ->where('last_message_direction', 'out')              // ми написали останні
                ->where(fn ($q) => $q->whereNull('ai_paused_until')->orWhere('ai_paused_until', '<=', now()))
                ->whereBetween('last_message_at', [now()->subHours(20), now()->subHours($fuHours)])
                ->whereHas('messages', fn ($q) => $q->where('direction', 'in')) // клієнт писав у DM → вікно 24г відкрите
                ->orderBy('last_message_at')
                ->limit((int) $this->option('max'))
                ->get();

            foreach ($leads as $conv) {
                // Поза робочим вікном магазину / магазин вимкнено — без нічних пінгів.
                $store = AiSetting::where('meta_connection_id', $conv->meta_connection_id)->first();
                if (!$store || !$store->enabled || !AiAgentService::scheduleAllows($store->schedule)) {
                    continue;
                }

                // Клієнт уже чемно ВІДМОВИВСЯ («ні, дякую», «нет спасибо», «поки що ні»)
                // → «чи вдалося визначитися?» після цього — спам (кейси Оксани К. і соні
                // 05.07). Пінг одноразовий — просто списуємо його без відправки.
                $lastIn = $conv->messages()->where('direction', 'in')->latest('id')->first();
                if ($lastIn && self::looksLikeRefusal((string) $lastIn->text)) {
                    $conv->update(['follow_up_sent_at' => now()]);
                    $this->line("follow-up conv #{$conv->id}: пропущено (клієнт відмовився)");
                    continue;
                }

                $provider = $policy->selected();
                if (! $policy->enabled($provider) || ($provider === 'gpt' && $policy->gptAuthenticationBlocked())) continue;
                app(\App\Services\Ai\Channels\DispatchContext::class)->run($provider, $conv,
                    fn () => $ai->sendFollowUp($conv));
                $followed++;
                $this->line("follow-up conv #{$conv->id}");
            }
        }

        $this->info('Оброблено: ' . $messages->count() . ' повідомлень, ' . $comments->count() . ' коментарів, ' . $followed . ' фоллоу-апів');

        return self::SUCCESS;
    }

    /**
     * Останнє повідомлення клієнта схоже на відмову. Свідомо обережний список:
     * краще пропустити зайвий пінг, ніж дістати людину, яка сказала «ні».
     */
    public static function looksLikeRefusal(string $text): bool
    {
        return (bool) preg_match(
            '/(?<!\p{L})(ні|нет|не\s+(?:треба|потрібно|потрібні|буду|хочу|надо|нужно|цікавить|интересует)|передумал\p{L}*|відмовл\p{L}*)(?!\p{L})/iu',
            mb_strtolower($text)
        );
    }
}
