<?php

namespace Tests\Feature\Inbox;

use App\Models\{AiChannelSetting, AiSetting, InboxContact, InboxConversation, InboxMessage, MetaConnection};
use App\Services\Ai\Channels\Dispatcher;
use App\Services\Ai\Gpt\MessageBuffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GptBatchRetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-29 13:00:00'));
        Http::preventStrayRequests();
        $buffer = \Mockery::mock(MessageBuffer::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $buffer->shouldReceive('pause')->andReturnUsing(fn (float $seconds) =>
            Carbon::setTestNow(now()->addMicroseconds((int) ceil($seconds * 1_000_000))));
        $this->app->instance(MessageBuffer::class, $buffer);
        AiChannelSetting::current()->update([
            'gpt_enabled' => true, 'claude_enabled' => false, 'default_provider' => 'gpt',
            'gpt_api_key' => 'sk-test-retry', 'gpt_model' => 'gpt-test',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_delayed_retries_share_one_budget_when_customer_adds_messages(): void
    {
        $conversation = $this->conversation('batch');
        $first = $this->incoming($conversation, 'Яка ціна?');
        $second = $this->incoming($conversation, 'Чи є чорні?');
        $this->travel(10)->seconds();
        Http::fake([
            'api.openai.com/*' => Http::sequence()
                ->pushStatus(503)->pushStatus(503)->pushStatus(503)->push($this->answer()),
            'graph.facebook.com/*' => Http::response(['message_id' => 'second-chat-reply']),
        ]);

        $dispatcher = app(Dispatcher::class);
        $run = $dispatcher->respond($conversation, $first->id);
        $this->assertSame('error', $run->status);
        $this->assertSame($second->id, $run->inbox_message_id);
        $failedAt = now()->copy();

        Carbon::setTestNow($failedAt->copy()->addSeconds(10));
        $third = $this->incoming($conversation, 'Потрібен розмір 41.');
        $this->assertSame('skipped_retry_backoff', $dispatcher->respond($conversation->fresh(), $third->id)->status);

        Carbon::setTestNow($failedAt->copy()->addSeconds(59));
        $this->artisan('ai:sweep')->assertSuccessful();
        Http::assertSentCount(1);

        Carbon::setTestNow($failedAt->copy()->addSeconds(60));
        $this->artisan('ai:sweep')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('ai_runs', ['inbox_message_id' => $third->id, 'status' => 'error']);
        $failedAgainAt = now()->copy();

        Carbon::setTestNow($failedAgainAt->copy()->addSeconds(179));
        $this->artisan('ai:sweep')->assertSuccessful();
        Http::assertSentCount(2);
        Carbon::setTestNow($failedAgainAt->copy()->addSeconds(180));
        $this->artisan('ai:sweep')->assertSuccessful();
        Http::assertSentCount(3);

        $fourth = $this->incoming($conversation, 'Чи можна з доставкою?');
        $this->assertSame('skipped_retry_exhausted', $dispatcher->respond($conversation->fresh(), $fourth->id)->status);
        $other = $this->incoming($this->conversation('other'), 'Які розміри є?');
        $this->travel(2)->minutes();
        $this->artisan('ai:sweep', ['--max' => 1])->assertSuccessful();

        Http::assertSentCount(5);
        $this->assertDatabaseHas('ai_runs', ['inbox_message_id' => $other->id, 'status' => 'replied']);
        $this->assertDatabaseHas('gpt_inbox_retries', ['inbox_conversation_id' => $conversation->id, 'failures' => 3]);
    }

    public function test_rate_limit_retry_after_applies_to_both_entry_points(): void
    {
        $conversation = $this->conversation('rate');
        $message = $this->incoming($conversation, 'Які капці є?');
        $this->travel(10)->seconds();
        Http::fake([
            'api.openai.com/*' => Http::sequence()
                ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '120'])
                ->push($this->answer()),
            'graph.facebook.com/*' => Http::response(['message_id' => 'rate-reply']),
        ]);

        $dispatcher = app(Dispatcher::class);
        $this->assertSame('error', $dispatcher->respond($conversation, $message->id)->status);
        $failedAt = now()->copy();
        Carbon::setTestNow($failedAt->copy()->addSeconds(119));
        $this->assertSame('skipped_retry_backoff', $dispatcher->respond($conversation->fresh(), $message->id)->status);
        $this->artisan('ai:sweep')->assertSuccessful();
        Http::assertSentCount(1);

        Carbon::setTestNow($failedAt->copy()->addSeconds(120));
        $this->artisan('ai:sweep')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertDatabaseHas('ai_runs', ['inbox_message_id' => $message->id, 'status' => 'replied']);
        $this->assertDatabaseMissing('gpt_inbox_retries', ['inbox_conversation_id' => $conversation->id]);
    }

    public function test_auth_failure_stops_other_chats_until_a_new_key_is_saved(): void
    {
        $conversation = $this->conversation('auth');
        $message = $this->incoming($conversation, 'Скільки коштують?');
        $otherConversation = $this->conversation('paused');
        $other = $this->incoming($otherConversation, 'Чи є червоні?');
        $this->travel(2)->minutes();
        Http::fake([
            'api.openai.com/*' => Http::sequence()->pushStatus(401)->push($this->answer())->push($this->answer()),
            'graph.facebook.com/*' => Http::sequence()
                ->push(['message_id' => 'auth-reply-1'])->push(['message_id' => 'auth-reply-2']),
        ]);

        $dispatcher = app(Dispatcher::class);
        $this->assertSame('skipped_auth_paused', $dispatcher->respond($conversation, $message->id)->status);
        $this->assertSame('skipped_auth_paused', $dispatcher->respond($otherConversation, $other->id)->status);
        $this->artisan('ai:sweep')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('gpt_inbox_retries', 0);

        AiChannelSetting::current()->update(['gpt_api_key' => 'sk-test-rotated']);
        $this->artisan('ai:sweep')->assertSuccessful();
        Http::assertSentCount(5);
        $this->assertDatabaseHas('ai_runs', ['inbox_message_id' => $message->id, 'status' => 'replied']);
        $this->assertDatabaseHas('ai_runs', ['inbox_message_id' => $other->id, 'status' => 'replied']);
    }

    public function test_a_new_message_after_the_retry_window_starts_a_new_series(): void
    {
        $conversation = $this->conversation('window');
        $message = $this->incoming($conversation, 'Які моделі є?');
        $this->travel(10)->seconds();
        Http::fake([
            'api.openai.com/*' => Http::sequence()->pushStatus(503)->push($this->answer()),
            'graph.facebook.com/*' => Http::response(['message_id' => 'new-window-reply']),
        ]);

        $dispatcher = app(Dispatcher::class);
        $this->assertSame('error', $dispatcher->respond($conversation, $message->id)->status);
        $this->travel(13)->hours();
        $this->assertSame('skipped_retry_exhausted', $dispatcher->respond($conversation->fresh(), $message->id)->status);
        Http::assertSentCount(1);

        $newMessage = $this->incoming($conversation, 'Чи змінився асортимент?');
        $this->assertSame('replied', $dispatcher->respond($conversation->fresh(), $newMessage->id)->status);
        Http::assertSentCount(3);
    }

    private function conversation(string $name): InboxConversation
    {
        $connection = MetaConnection::create([
            'page_id' => 'PAGE-'.$name, 'page_name' => 'Магазин', 'page_access_token' => 'test-token', 'status' => 'active',
        ]);
        AiSetting::forConnection($connection->id)->update(['enabled' => true]);
        $contact = InboxContact::create([
            'meta_connection_id' => $connection->id, 'channel' => 'facebook', 'external_id' => 'USER-'.$name,
        ]);

        return InboxConversation::create([
            'meta_connection_id' => $connection->id, 'inbox_contact_id' => $contact->id, 'channel' => 'facebook', 'ai_enabled' => true,
        ]);
    }

    private function incoming(InboxConversation $conversation, string $text): InboxMessage
    {
        return $conversation->messages()->create(['direction' => 'in', 'sender' => 'contact', 'text' => $text, 'sent_at' => now()]);
    }

    private function answer(): array
    {
        return ['status' => 'completed', 'output' => [
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Підкажіть бажаний розмір.']]],
        ]];
    }
}
