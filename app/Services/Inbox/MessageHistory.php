<?php

namespace App\Services\Inbox;

use App\Models\InboxConversation;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MessageHistory
{
    private const PAGE_SIZE = 50;

    private const MISSING_SENT_AT = "COALESCE(created_at, '1970-01-01 00:00:00')";

    private const TIMELINE_AT = "COALESCE(sent_at, created_at, '1970-01-01 00:00:00')";

    public function page(InboxConversation $conversation, ?string $before, ?int $after): array
    {
        $query = $conversation->messages()->select('inbox_messages.*')->selectRaw(self::TIMELINE_AT.' AS timeline_at');
        if ($after !== null) {
            // Курсор вставки підхоплює і репліки зі старішим часом відправлення.
            $batch = $query->where('id', '>', $after)->orderBy('id')->limit(self::PAGE_SIZE + 1)->get();
            $items = $batch->take(self::PAGE_SIZE);

            return [
                $items->sortBy([['timeline_at', 'asc'], ['id', 'asc']])->values(),
                ['before' => null, 'has_more' => false, 'after' => $items->last()?->id ?? $after,
                    'has_newer' => $batch->count() > self::PAGE_SIZE],
            ];
        }

        // Фіксуємо межу інкрементальних запитів до вибірки, щоб нове вставлення не загубилося між запитами.
        $latestId = $before === null ? (int) $conversation->messages()->max('id') : null;
        $dated = (clone $query)->whereNotNull('sent_at');
        $legacy = (clone $query)->whereNull('sent_at');
        if ($before !== null) {
            $id = filter_var(base64_decode($before, true), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $anchor = $id === false ? null : (clone $query)->find($id);
            if ($anchor === null) {
                throw ValidationException::withMessages(['before' => 'Курсор історії недійсний. Відкрийте діалог знову.']);
            }

            $this->before($dated, 'sent_at', $anchor->timeline_at, $anchor->id);
            $this->before($legacy, self::MISSING_SENT_AT, $anchor->timeline_at, $anchor->id);
        }

        // Основна історія використовує індекс за sent_at. Окремо додаємо старі записи без нього.
        $batch = $dated->orderByDesc('sent_at')->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get()
            ->concat($legacy->orderByRaw(self::MISSING_SENT_AT.' DESC')->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get())
            ->sortBy([['timeline_at', 'desc'], ['id', 'desc']]);
        $items = $batch->take(self::PAGE_SIZE);
        $hasMore = $batch->count() > self::PAGE_SIZE;

        return [
            $items->reverse()->values(),
            ['before' => $hasMore ? rtrim(base64_encode((string) $items->last()->id), '=') : null,
                'has_more' => $hasMore, 'after' => $latestId ?? (int) $items->max('id'), 'has_newer' => false],
        ];
    }

    private function before(HasMany $query, string $timeColumn, string $time, int $id): void
    {
        $query->where(fn ($older) => $older->whereRaw("{$timeColumn} < ?", [$time])
            ->orWhere(fn ($sameTime) => $sameTime->whereRaw("{$timeColumn} = ?", [$time])->where('id', '<', $id)));
    }

    public function markRead(InboxConversation $conversation, int $messageId): int
    {
        return DB::transaction(function () use ($conversation, $messageId): int {
            $conversation = InboxConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $visible = $conversation->messages()->select('id')->selectRaw(self::TIMELINE_AT.' AS timeline_at')->find($messageId);
            if ($visible === null) {
                throw ValidationException::withMessages(['message_id' => 'Повідомлення відсутнє в цьому діалозі.']);
            }

            $incoming = $conversation->messages()->where('direction', 'in');
            $unread = (clone $incoming)->where('operator_unread', true);
            $legacyCount = $conversation->unread_count - (clone $unread)->count();
            if ($legacyCount > 0) {
                // Для старого лічильника відновлюємо належність до останніх вхідних за порядком отримання.
                $ids = (clone $incoming)->whereNull('operator_unread')->latest('id')->limit($legacyCount)->pluck('id');
                (clone $incoming)->whereIntegerInRaw('id', $ids->all())->toBase()->update(['operator_unread' => true]);
            }

            // Запізніла репліка з новим ID лишається непрочитаною, навіть якщо її час старіший.
            (clone $unread)->where('id', '<=', $visible->id)->whereRaw(self::TIMELINE_AT.' <= ?', [$visible->timeline_at])
                ->toBase()->update(['operator_unread' => false]);

            $remaining = $unread->count();
            if ($remaining !== $conversation->unread_count) {
                $conversation->update(['unread_count' => $remaining]);
            }

            return $remaining;
        });
    }
}
