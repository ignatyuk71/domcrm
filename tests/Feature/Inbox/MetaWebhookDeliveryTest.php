<?php

namespace Tests\Feature\Inbox;

use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\MetaConnection;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MetaWebhookDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const BATCH_TABLE = 'meta_webhook_batches';

    private const EVENT_TABLE = 'meta_webhook_events';

    private const RETRY_COMMAND = 'meta:process-webhooks';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['services.meta.app_secret' => 'delivery-test-secret']);

        MetaConnection::create([
            'page_id' => 'delivery-page',
            'page_name' => 'Тестовий магазин',
            'page_access_token' => 'test-token',
            'status' => 'active',
        ]);
    }

    public function test_whole_packet_is_durable_before_the_acknowledgement_and_before_processing(): void
    {
        $payload = $this->payload('first', 'second');
        $payload['entry'][] = $this->payload('third')['entry'][0];
        $request = $this->signedRequest($payload);
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);

        try {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertDatabaseCount(self::BATCH_TABLE, 1);
            $this->assertDatabaseCount(self::EVENT_TABLE, 3);
            $this->assertDatabaseCount('inbox_messages', 0);
            $this->assertSame($request->getContent(), Crypt::decryptString(DB::table(self::BATCH_TABLE)->sole()->payload));
        } finally {
            $kernel->terminate($request, $response);
        }

        $this->assertDatabaseHas('inbox_messages', ['external_message_id' => 'first']);
        $this->assertDatabaseHas('inbox_messages', ['external_message_id' => 'second']);
        $this->assertDatabaseHas('inbox_messages', ['external_message_id' => 'third']);
        $this->assertNull(DB::table(self::BATCH_TABLE)->sole()->payload);
    }

    public function test_failed_persistence_returns_a_retryable_response_and_rolls_back_the_packet(): void
    {
        $failWrite = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$failWrite): void {
            $query = strtolower(ltrim($query));
            if ($failWrite && str_starts_with($query, 'insert') && str_contains($query, self::EVENT_TABLE)) {
                throw new RuntimeException('Тестовий збій запису подій');
            }
        });

        $payload = $this->payload('retried-one', 'retried-two');
        $this->postMetaWebhook($payload)->assertServiceUnavailable();
        $this->assertDatabaseCount(self::BATCH_TABLE, 0);
        $this->assertDatabaseCount(self::EVENT_TABLE, 0);
        $this->assertDatabaseCount('inbox_messages', 0);

        $failWrite = false;
        $this->postMetaWebhook($payload)->assertOk();
        $this->assertDatabaseCount(self::BATCH_TABLE, 1);
        $this->assertDatabaseCount(self::EVENT_TABLE, 2);
        $this->assertDatabaseCount('inbox_messages', 2);
    }

    public function test_repeated_deliveries_do_not_duplicate_messages_or_unread_counters(): void
    {
        $payload = $this->payload('first', 'second');
        $this->postMetaWebhook($payload)->assertOk();
        $this->postMetaWebhook($payload)->assertOk();

        $this->assertDatabaseCount(self::BATCH_TABLE, 1);
        $this->assertDatabaseCount(self::EVENT_TABLE, 2);

        $this->postMetaWebhook($this->payload('second', 'third'))->assertOk();

        $this->assertDatabaseCount(self::EVENT_TABLE, 3);
        $this->assertSame(['first', 'second', 'third'], InboxMessage::query()->orderBy('external_message_id')->pluck('external_message_id')->all());
        $this->assertSame(3, InboxConversation::query()->sole()->unread_count);
    }

    public function test_invalid_signature_leaves_no_packet_in_recovery_storage(): void
    {
        $this->postJson('/api/meta/webhook', $this->payload('invalid-signature'), [
            'X-Hub-Signature-256' => 'sha256=invalid',
        ])->assertOk();

        $this->assertDatabaseCount(self::BATCH_TABLE, 0);
        $this->assertDatabaseCount(self::EVENT_TABLE, 0);
    }

    public function test_repacked_message_without_mid_is_also_deduplicated(): void
    {
        $payload = $this->payload('without-mid');
        unset($payload['entry'][0]['messaging'][0]['message']['mid']);
        $this->postMetaWebhook($payload)->assertOk();

        $repacked = $this->payload('new-message');
        $repacked['entry'][0]['messaging'][] = array_reverse($payload['entry'][0]['messaging'][0], true);
        $this->postMetaWebhook($repacked)->assertOk();

        $this->assertDatabaseCount(self::EVENT_TABLE, 2);
        $this->assertDatabaseCount('inbox_messages', 2);
        $this->assertSame(1, InboxMessage::where('external_message_id', 'like', 'meta-event-%')->count());
        $this->assertSame(2, InboxConversation::query()->sole()->unread_count);
    }

    public function test_failed_event_is_retried_without_blocking_the_next_event(): void
    {
        $this->freezeTime();

        $attempts = 0;
        Event::listen('eloquent.created: '.InboxMessage::class, function (InboxMessage $message) use (&$attempts): void {
            if ($message->external_message_id === 'first-fails' && ++$attempts === 1) {
                throw new RuntimeException('Тимчасовий збій після вставлення першого повідомлення');
            }
        });

        $payload = $this->payload('first-fails', 'next-succeeds');
        $this->postMetaWebhook($payload)->assertOk();
        $this->assertDatabaseCount(self::EVENT_TABLE, 2);
        $this->assertDatabaseMissing('inbox_messages', ['external_message_id' => 'first-fails']);
        $this->assertDatabaseHas('inbox_messages', ['external_message_id' => 'next-succeeds']);
        $pending = DB::table(self::EVENT_TABLE)->whereNull('processed_at')->sole();
        $this->assertSame(1, (int) $pending->attempts);
        $this->assertNull($pending->failed_at);

        // Повторна доставка пакета не скасовує затримку перед новою спробою.
        $this->postMetaWebhook($payload)->assertOk();
        $this->travel(59)->seconds();
        $this->artisan(self::RETRY_COMMAND)->assertSuccessful();
        $this->assertSame(1, $attempts);
        $this->assertDatabaseCount('inbox_messages', 1);

        $this->travel(1)->seconds();
        $this->artisan(self::RETRY_COMMAND)->assertSuccessful();
        $this->assertSame(2, $attempts);
        $this->assertDatabaseHas('inbox_messages', ['external_message_id' => 'first-fails']);
        $this->assertDatabaseCount('inbox_messages', 2);
        $this->assertSame(2, InboxConversation::query()->sole()->unread_count);
        $this->assertNotNull(DB::table(self::EVENT_TABLE)->find($pending->id)->processed_at);
    }

    public function test_persistently_failed_event_is_retained_after_exhausting_retries(): void
    {
        $this->freezeTime();
        $canProcess = false;
        Event::listen('eloquent.creating: '.InboxMessage::class, function () use (&$canProcess): void {
            if (! $canProcess) {
                throw new RuntimeException('Подія не обробляється');
            }
        });

        $this->postMetaWebhook($this->payload('permanent-failure'))->assertOk();
        for ($attempt = 1; $attempt < 8; $attempt++) {
            $pending = DB::table(self::EVENT_TABLE)->sole();
            $this->assertSame($attempt, (int) $pending->attempts);
            $this->assertNull($pending->failed_at);

            $this->travelTo(Carbon::parse($pending->available_at)->addSecond());
            $this->artisan(self::RETRY_COMMAND)->assertSuccessful();
        }

        $failed = DB::table(self::EVENT_TABLE)->sole();
        $this->assertNotNull($failed->failed_at);
        $this->assertNull($failed->processed_at);
        $this->assertNotEmpty(DB::table(self::BATCH_TABLE)->sole()->payload);

        $this->travel(1)->day();
        $this->artisan(self::RETRY_COMMAND)->assertSuccessful();
        $this->assertSame(8, (int) DB::table(self::EVENT_TABLE)->sole()->attempts);
        $this->assertDatabaseCount('inbox_messages', 0);

        $canProcess = true;
        $this->artisan(self::RETRY_COMMAND, ['--retry' => (string) $failed->id])->assertSuccessful();
        $this->assertDatabaseHas('inbox_messages', ['external_message_id' => 'permanent-failure']);
    }

    public function test_expired_processing_lease_is_recovered_by_the_retry_command(): void
    {
        $this->freezeTime();
        $request = $this->signedRequest($this->payload('lost-worker'));
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);

        try {
            $this->assertSame(200, $response->getStatusCode());
            DB::table(self::EVENT_TABLE)->update([
                'attempts' => 1,
                'available_at' => now()->addMinute(),
                'lease_token' => (string) Str::uuid(),
            ]);
        } finally {
            $kernel->terminate($request, $response);
        }

        $this->assertDatabaseCount('inbox_messages', 0);

        $this->travel(1)->minute();
        $this->artisan(self::RETRY_COMMAND)->assertSuccessful();
        $this->assertDatabaseHas('inbox_messages', ['external_message_id' => 'lost-worker']);
        $this->assertNull(DB::table(self::EVENT_TABLE)->sole()->lease_token);
    }

    private function signedRequest(array $payload): Request
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return Request::create('/api/meta/webhook', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, config('services.meta.app_secret')),
        ], content: $body);
    }

    private function payload(string ...$ids): array
    {
        $messages = [];
        foreach ($ids as $id) {
            $messages[] = [
                'sender' => ['id' => 'delivery-customer'],
                'recipient' => ['id' => 'delivery-page'],
                'timestamp' => 1700000000000,
                'message' => ['mid' => $id, 'text' => 'Тестове повідомлення '.$id],
            ];
        }

        return [
            'object' => 'page',
            'entry' => [['id' => 'delivery-page', 'messaging' => $messages]],
        ];
    }
}
