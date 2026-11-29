<?php

namespace Tests\Feature\Inbox;

use App\Models\InboxContact;
use App\Models\InboxConversation;
use App\Models\MetaConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InboxConversationRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_refresh_imports_only_missing_messages_and_preserves_local_history(): void
    {
        $conversation = $this->conversation();
        $old = $conversation->messages()->create([
            'direction' => 'in', 'sender' => 'contact', 'external_message_id' => 'old',
            'text' => 'Старе повідомлення поза відповіддю Meta', 'sent_at' => now()->subDays(2),
        ]);
        $context = ['type' => 'reply', 'mid' => 'old'];
        $attachments = [['type' => 'image', 'local' => 'inbox-media/product.jpg']];
        $reply = $conversation->messages()->create([
            'direction' => 'out', 'sender' => 'ai', 'external_message_id' => 'reply',
            'text' => 'Локальна відповідь', 'sent_at' => now()->subDay(),
            'context' => $context, 'attachments' => $attachments,
        ]);
        // Порядок ключів JSON-об’єктів після збереження залежить від СУБД.
        $storedReply = $reply->fresh();
        $conversation->update([
            'last_message_at' => $reply->sent_at, 'last_message_text' => $reply->text,
            'last_message_direction' => 'out', 'unread_count' => 2,
        ]);

        $this->fakeGraph(['data' => [$this->graphConversation('BUYER', [
            ['id' => 'new', 'message' => 'Нова репліка', 'from' => ['id' => 'BUYER'], 'created_time' => now()->toIso8601String()],
            ['id' => 'reply', 'message' => 'Текст з Meta', 'from' => ['id' => 'PAGE'], 'created_time' => $reply->sent_at->toIso8601String()],
        ])]]);

        $url = route('inbox.refresh', $conversation);
        $this->postJson($url)->assertOk()->assertJsonPath('imported', 1);
        $this->postJson($url)->assertOk()->assertJsonPath('imported', 0);

        $this->assertSame(3, $conversation->messages()->count());
        $this->assertNotNull($old->fresh());
        $reply->refresh();
        $this->assertSame('ai', $reply->sender);
        $this->assertSame('Локальна відповідь', $reply->text);
        $this->assertSame($storedReply->context, $reply->context);
        $this->assertSame($storedReply->attachments, $reply->attachments);
        $this->assertDatabaseHas('inbox_messages', [
            'inbox_conversation_id' => $conversation->id, 'external_message_id' => 'new', 'direction' => 'in',
        ]);
        $conversation->refresh();
        $this->assertSame('Нова репліка', $conversation->last_message_text);
        $this->assertSame(2, $conversation->unread_count);
    }

    public function test_empty_response_and_graph_failure_preserve_the_conversation(): void
    {
        $conversation = $this->conversation();
        $message = $conversation->messages()->create([
            'direction' => 'in', 'sender' => 'contact', 'external_message_id' => 'existing',
            'text' => 'Повідомлення зі збереженої історії', 'sent_at' => now()->subHour(),
        ]);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::sequence()->push(['data' => []])->pushStatus(503)]);

        $url = route('inbox.refresh', $conversation);
        $this->postJson($url)->assertOk()->assertJsonPath('imported', 0);
        $this->postJson($url)->assertStatus(502)->assertJsonPath('ok', false);

        $this->assertSame([$message->id], $conversation->messages()->pluck('id')->all());
    }

    public function test_refresh_keeps_newer_preview_and_ignores_another_contact_from_graph(): void
    {
        $conversation = $this->conversation();
        $conversation->messages()->create([
            'direction' => 'in', 'sender' => 'contact', 'external_message_id' => 'live',
            'text' => 'Новіша репліка з вебхука', 'sent_at' => now(),
        ]);
        $conversation->update(['last_message_at' => now(), 'last_message_text' => 'Новіша репліка з вебхука', 'last_message_direction' => 'in']);

        $this->fakeGraph(['data' => [
            $this->graphConversation('OTHER', [
                ['id' => 'other', 'message' => 'Інший діалог', 'from' => ['id' => 'OTHER'], 'created_time' => now()->subHour()->toIso8601String()],
            ]),
            $this->graphConversation('BUYER', [
                ['id' => 'older', 'message' => 'Старіша репліка', 'from' => ['id' => 'BUYER'], 'created_time' => now()->subHour()->toIso8601String()],
            ]),
        ]]);

        $this->postJson(route('inbox.refresh', $conversation))->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseMissing('inbox_messages', ['external_message_id' => 'other']);
        $this->assertSame(2, $conversation->messages()->count());
        $this->assertSame('Новіша репліка з вебхука', $conversation->fresh()->last_message_text);
    }

    private function conversation(): InboxConversation
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR, 'is_active' => true]));
        $connection = MetaConnection::create([
            'page_id' => 'PAGE', 'page_name' => 'Магазин', 'page_access_token' => 'test-token', 'status' => 'active',
        ]);
        $contact = InboxContact::create([
            'meta_connection_id' => $connection->id, 'external_id' => 'BUYER', 'channel' => 'facebook',
        ]);

        return InboxConversation::create([
            'meta_connection_id' => $connection->id, 'inbox_contact_id' => $contact->id, 'channel' => 'facebook',
        ]);
    }

    private function graphConversation(string $contactId, array $messages): array
    {
        return [
            'participants' => ['data' => [['id' => 'PAGE'], ['id' => $contactId]]],
            'messages' => ['data' => $messages],
        ];
    }

    private function fakeGraph(array $data): void
    {
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response($data)]);
    }
}
