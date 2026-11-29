<?php

namespace App\Services\Meta;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use stdClass;
use Throwable;

class MetaWebhookDelivery
{
    private const RETRY_DELAYS = [60, 300, 900, 3600, 7200, 14400, 28800];

    private const LEASE_MINUTES = 5;

    public function __construct(private MetaWebhookProcessor $processor) {}

    public function accept(string $body): int
    {
        $payload = $this->decode($body);
        $checksum = hash('sha256', $body);
        $encrypted = Crypt::encryptString($body);

        return DB::transaction(function () use ($payload, $checksum, $encrypted): int {
            DB::table('meta_webhook_batches')->upsert([[
                'checksum' => $checksum,
                'payload' => $encrypted,
                'received_at' => now(),
            ]], ['checksum'], ['checksum']);

            $batch = DB::table('meta_webhook_batches')->where('checksum', $checksum)->select('id')
                ->selectRaw('payload IS NOT NULL AS has_payload')->lockForUpdate()->first();
            $batchId = (int) $batch->id;
            if (! $batch->has_payload) {
                return $batchId;
            }

            foreach (array_chunk($this->eventRows($batchId, $payload), 100) as $events) {
                // Повторна доставка не змінює статус уже збереженої події.
                DB::table('meta_webhook_events')->upsert($events, ['event_key'], ['event_key']);
            }
            $this->forgetCompletedPayload($batchId);

            return $batchId;
        }, 3);
    }

    public function processDue(?int $batchId = null, int $limit = 100): int
    {
        $events = $this->due()->when($batchId !== null, fn (Builder $query) => $query->where('batch_id', $batchId))
            ->orderBy('available_at')->orderBy('id')->limit($limit)->get();

        $batches = [];
        $processed = 0;
        foreach ($events as $event) {
            try {
                $processed += (int) $this->processEvent($event, $batches);
            } catch (Throwable $e) {
                // Після збою запису стану подія знову стане доступною після завершення блокування.
                Log::error('Meta webhook: не вдалося зберегти стан події', [
                    'event_id' => $event->id, 'exception' => $e::class,
                ]);
            }
        }

        return $processed;
    }

    public function retryFailed(int $id): bool
    {
        return DB::table('meta_webhook_events')->where('id', $id)->whereNotNull('failed_at')->update([
            'attempts' => 0, 'available_at' => now(), 'failed_at' => null, 'last_error' => null,
        ]) === 1;
    }

    private function processEvent(stdClass $event, array &$batches): bool
    {
        $eligible = $this->due()->where('id', $event->id)->where('attempts', $event->attempts);
        $attempt = (int) $event->attempts + 1;
        if ($attempt > count(self::RETRY_DELAYS) + 1) {
            if ($eligible->update(['failed_at' => now(), 'lease_token' => null, 'last_error' => 'lease_expired'])) {
                Log::error('Meta webhook: остання спроба обробки перервалася', ['event_id' => $event->id]);
            }

            return false;
        }

        $token = (string) Str::uuid();
        if (! $eligible->update([
            'attempts' => $attempt, 'lease_token' => $token, 'available_at' => now()->addMinutes(self::LEASE_MINUTES),
        ])) {
            return false;
        }

        $claim = DB::table('meta_webhook_events')->where('id', $event->id)->where('lease_token', $token);
        try {
            $payload = $batches[$event->batch_id] ??= $this->loadBatch((int) $event->batch_id);
            $entry = array_values($payload['entry'])[$event->entry_index];
            $data = array_values($entry[$event->kind])[$event->event_index];
            $this->processor->processEvent($this->channel($payload), $event->kind, $entry, $data, $event->event_key);
        } catch (Throwable $e) {
            $delay = self::RETRY_DELAYS[$attempt - 1] ?? null;
            $claim->update([
                'available_at' => $delay === null ? now() : now()->addSeconds($delay),
                'failed_at' => $delay === null ? now() : null,
                'lease_token' => null,
                'last_error' => Str::limit($e::class, 255, ''),
            ]);
            Log::warning($delay === null ? 'Meta webhook: вичерпано спроби обробки' : 'Meta webhook: подію відкладено', [
                'event_id' => $event->id, 'attempt' => $attempt, 'exception' => $e::class,
            ]);

            return true;
        }

        if ($claim->update(['processed_at' => now(), 'lease_token' => null, 'last_error' => null])) {
            $this->forgetCompletedPayload((int) $event->batch_id);
        }

        return true;
    }

    private function due(): Builder
    {
        return DB::table('meta_webhook_events')->whereNull('processed_at')->whereNull('failed_at')
            ->where('available_at', '<=', now());
    }

    private function forgetCompletedPayload(int $batchId): void
    {
        // Після завершення лишаються ключі дедуплікації, а копія клієнтських даних видаляється.
        DB::table('meta_webhook_batches')->where('id', $batchId)->whereNotNull('payload')
            ->whereNotExists(fn (Builder $events) => $events->selectRaw('1')->from('meta_webhook_events')
                ->whereColumn('meta_webhook_events.batch_id', 'meta_webhook_batches.id')->whereNull('processed_at'))
            ->update(['payload' => null]);
    }

    private function loadBatch(int $id): array
    {
        $payload = DB::table('meta_webhook_batches')->where('id', $id)->value('payload');

        return $this->decode(Crypt::decryptString($payload));
    }

    private function decode(string $body): array
    {
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (! is_array($payload) || ! is_array($payload['entry'] ?? null)) {
            throw new JsonException('Відсутній список подій Meta.');
        }

        return $payload;
    }

    private function eventRows(int $batchId, array $payload): array
    {
        $channel = $this->channel($payload);
        $rows = [];
        $availableAt = now();
        foreach (array_values($payload['entry']) as $entryIndex => $entry) {
            foreach (['messaging', 'changes'] as $kind) {
                if (! is_array($entry[$kind] ?? null)) {
                    continue;
                }

                foreach (array_values($entry[$kind]) as $eventIndex => $event) {
                    if (is_array($event)) {
                        $rows[] = [
                            'batch_id' => $batchId, 'kind' => $kind, 'entry_index' => $entryIndex, 'event_index' => $eventIndex,
                            'event_key' => $this->eventKey($channel, $entry['id'] ?? null, $kind, $event), 'available_at' => $availableAt,
                        ];
                    }
                }
            }
        }

        return $rows;
    }

    private function channel(array $payload): string
    {
        return ($payload['object'] ?? null) === 'instagram' ? 'instagram' : 'facebook';
    }

    private function eventKey(string $channel, mixed $entryId, string $kind, array $event): string
    {
        $mid = $kind === 'messaging' ? ($event['message']['mid'] ?? null) : null;
        $identity = is_string($mid) && $mid !== '' ? ['mid' => $mid] : $this->sortObjectKeys($event);

        return hash('sha256', json_encode([$channel, $entryId, $kind, $identity], JSON_THROW_ON_ERROR));
    }

    private function sortObjectKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortObjectKeys($item);
            }
        }

        return $value;
    }
}
