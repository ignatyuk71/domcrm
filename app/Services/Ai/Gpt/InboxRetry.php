<?php

namespace App\Services\Ai\Gpt;

use App\Models\InboxConversation;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Спільний бюджет серії від останньої обробленої репліки, незалежно від нових повідомлень. */
class InboxRetry
{
    private const BACKOFF_SECONDS = [1 => 60, 2 => 180];
    private const MAX_DELAY_SECONDS = 12 * 60 * 60;

    public function blockedStatus(InboxConversation $conversation, int $boundary, int $messageId): ?string
    {
        $state = $this->state($conversation, $boundary, $messageId)->first();
        if ($state === null) {
            return null;
        }

        if ($state->failures > count(self::BACKOFF_SECONDS) || now()->gte($state->expires_at)) {
            return 'skipped_retry_exhausted';
        }
        if ($state->permanent_message_id !== null && (int) $state->permanent_message_id === $messageId) {
            return 'skipped_permanent_failure';
        }
        return $state->retry_at !== null && now()->lt($state->retry_at) ? 'skipped_retry_backoff' : null;
    }

    /** Викликається під замком діалогу. Постійна помилка блокує лише цю репліку. */
    public function failed(InboxConversation $conversation, int $boundary, int $messageId, bool $retryable, ?int $retryAfterSeconds): void
    {
        $state = $this->state($conversation, $boundary, $messageId)->first();
        $failures = (int) ($state->failures ?? 0) + 1;
        $delay = $retryable ? (self::BACKOFF_SECONDS[$failures] ?? null) : null;
        $retryAt = $delay === null ? null
            : now()->addSeconds(min(self::MAX_DELAY_SECONDS, max($delay, $retryAfterSeconds ?? 0)));

        DB::table('gpt_inbox_retries')->updateOrInsert(
            ['inbox_conversation_id' => $conversation->id],
            ['boundary_message_id' => $boundary, 'provider_version' => $conversation->ai_provider_version,
                'failures' => $failures, 'retry_at' => $retryAt, 'permanent_message_id' => $retryable ? null : $messageId,
                'expires_at' => $state->expires_at ?? now()->addSeconds(self::MAX_DELAY_SECONDS)],
        );
    }

    public function clear(InboxConversation $conversation, int $boundary): void
    {
        $this->state($conversation, $boundary)->delete();
    }

    public function excludeWaitingSeries(EloquentBuilder $messages): void
    {
        $messages->whereNotExists(function (Builder $retry): void {
            $this->activeSeries($retry)->where(fn (Builder $query) => $query
                ->where('retry.failures', '>', count(self::BACKOFF_SECONDS))
                ->orWhereColumn('retry.permanent_message_id', 'inbox_messages.id')
                ->orWhere('retry.expires_at', '<=', now())
                ->orWhere('retry.retry_at', '>', now()));
        });
    }

    public function dueSeries(Builder $retry): Builder
    {
        return $this->activeSeries($retry)->where('retry.expires_at', '>', now())->where('retry.retry_at', '<=', now());
    }

    private function activeSeries(Builder $retry): Builder
    {
        // Межа та сама, що в історії GPT. Стан до нової відповіді або втручання вже не чинний.
        return $retry->selectRaw('1')->from('gpt_inbox_retries as retry')
            ->whereColumn('retry.inbox_conversation_id', 'inbox_messages.inbox_conversation_id')
            ->whereColumn('inbox_messages.created_at', '<', 'retry.expires_at')
            ->whereExists(fn (Builder $conversation) => $conversation->selectRaw('1')->from('inbox_conversations')
                ->whereColumn('inbox_conversations.id', 'retry.inbox_conversation_id')
                ->whereColumn('inbox_conversations.ai_provider_version', 'retry.provider_version')
                ->whereRaw('COALESCE(inbox_conversations.ai_context_after_id, 0) <= retry.boundary_message_id'))
            ->whereNotExists(fn (Builder $run) => $run->selectRaw('1')->from('ai_runs')
                ->whereColumn('ai_runs.inbox_conversation_id', 'retry.inbox_conversation_id')
                ->whereColumn('ai_runs.inbox_message_id', '>', 'retry.boundary_message_id')
                ->whereIn('ai_runs.status', ['replied', 'replied_voice']))
            ->whereNotExists(fn (Builder $sent) => $sent->selectRaw('1')->from('gpt_inbox_replies')
                ->whereColumn('gpt_inbox_replies.inbox_conversation_id', 'retry.inbox_conversation_id')
                ->whereColumn('gpt_inbox_replies.inbox_message_id', '>', 'retry.boundary_message_id')
                ->where('gpt_inbox_replies.status', 'sent'))
            ->whereNotExists(fn (Builder $manual) => $manual->selectRaw('1')->from('inbox_messages as manual')
                ->whereColumn('manual.inbox_conversation_id', 'retry.inbox_conversation_id')
                ->whereColumn('manual.id', '>', 'retry.boundary_message_id')
                ->where('manual.direction', 'out')->where('manual.sender', 'agent'));
    }

    private function state(InboxConversation $conversation, int $boundary, ?int $messageId = null): Builder
    {
        return DB::table('gpt_inbox_retries')
            ->where('inbox_conversation_id', $conversation->id)
            ->where('provider_version', $conversation->ai_provider_version)
            ->where('boundary_message_id', $boundary)
            ->when($messageId !== null, fn (Builder $query) => $query->whereExists(
                fn (Builder $message) => $message->selectRaw('1')->from('inbox_messages')
                    ->where('id', $messageId)->whereColumn('created_at', '<', 'gpt_inbox_retries.expires_at'),
            ));
    }
}
