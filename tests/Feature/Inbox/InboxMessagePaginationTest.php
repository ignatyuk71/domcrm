<?php

namespace Tests\Feature\Inbox;

use App\Models\InboxContact;
use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\MetaConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboxMessagePaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_long_conversation_opens_at_latest_messages_and_reaches_oldest_without_gaps(): void
    {
        $conversation = $this->conversation();
        $conversation->update(['unread_count' => 17]);
        $start = CarbonImmutable::parse('2026-11-01 10:00:00');
        $history = [];

        for ($number = 1; $number <= 501; $number++) {
            $timestamp = $start->addSeconds($number)->toDateTimeString();
            $history[] = [
                'inbox_conversation_id' => $conversation->id,
                'direction' => 'in',
                'text' => "Повідомлення {$number}",
                'sent_at' => $timestamp,
                'created_at' => $timestamp,
            ];
        }
        foreach (array_chunk($history, 100) as $messages) {
            InboxMessage::query()->insert($messages);
        }

        $parameters = ['conversation' => $conversation];
        for ($last = 501; $last > 0; $last -= 50) {
            $first = max(1, $last - 49);
            $response = $this->getJson(route('inbox.messages', $parameters))
                ->assertOk()
                ->assertJsonPath('pagination.has_more', $first > 1);
            $this->assertSame(
                array_column(array_slice($history, $first - 1, $last - $first + 1), 'text'),
                array_column($response->json('messages'), 'text'),
            );

            $cursor = $response->json('pagination.before');
            if ($first > 1) {
                $this->assertIsString($cursor);
                $parameters['before'] = $cursor;
            } else {
                $this->assertNull($cursor);
            }
        }

        $this->assertSame(17, $conversation->fresh()->unread_count);
    }

    public function test_history_cursor_breaks_timestamp_ties_and_stays_stable_after_new_message(): void
    {
        $conversation = $this->conversation();
        $timestamp = CarbonImmutable::parse('2026-11-01 10:00:00');
        $tiedIds = [];
        for ($index = 0; $index < 52; $index++) {
            $tiedIds[] = $this->message($conversation, $timestamp)->id;
        }

        $older = $this->message($conversation, $timestamp->subSecond());
        $withoutSentAt = $this->message($conversation, null, createdAt: $timestamp->addSecond());
        $latest = $this->getJson(route('inbox.messages', $conversation))->assertOk();
        $this->assertSame([...array_slice($tiedIds, 3), $withoutSentAt->id], array_column($latest->json('messages'), 'id'));

        $this->message($conversation, $timestamp->addSeconds(2));
        $previous = $this->getJson(route('inbox.messages', [
            'conversation' => $conversation,
            'before' => $latest->json('pagination.before'),
        ]))->assertOk()->assertJsonPath('pagination.has_more', false);

        $this->assertSame([$older->id, ...array_slice($tiedIds, 0, 3)], array_column($previous->json('messages'), 'id'));
    }

    public function test_polling_fetches_all_new_ids_and_keeps_late_messages_in_chronological_order(): void
    {
        $conversation = $this->conversation();
        $timestamp = CarbonImmutable::parse('2026-11-01 10:00:00');
        $original = $this->message($conversation, $timestamp);
        $this->getJson(route('inbox.messages', $conversation))
            ->assertOk()->assertJsonPath('pagination.after', $original->id);

        $newIds = [$this->message($conversation, $timestamp->addSecond())->id];
        $late = $this->message($conversation, $timestamp->subSecond());
        $newIds[] = $late->id;
        for ($offset = 2; $offset < 50; $offset++) {
            $newIds[] = $this->message($conversation, $timestamp->addSeconds($offset))->id;
        }
        $remaining = $this->message($conversation, $timestamp->subSeconds(2));

        $first = $this->getJson(route('inbox.messages', ['conversation' => $conversation, 'after' => $original->id]))
            ->assertOk()
            ->assertJsonPath('pagination.has_newer', true)
            ->assertJsonPath('pagination.after', $newIds[49])
            ->assertJsonPath('messages.0.id', $late->id);
        $this->assertIsNumeric($first->json('messages.0.sort_at'));
        $this->assertSame([$late->id, $newIds[0], ...array_slice($newIds, 2)], array_column($first->json('messages'), 'id'));

        $second = $this->getJson(route('inbox.messages', ['conversation' => $conversation, 'after' => $newIds[49]]))
            ->assertOk()
            ->assertJsonPath('pagination.has_newer', false)
            ->assertJsonPath('pagination.after', $remaining->id);
        $this->assertSame([$remaining->id], array_column($second->json('messages'), 'id'));
    }

    public function test_reading_an_older_cursor_preserves_newer_incoming_and_does_not_restore_unread(): void
    {
        $conversation = $this->conversation();
        $timestamp = CarbonImmutable::parse('2026-11-01 10:00:00');
        $incoming = $this->message($conversation, $timestamp);
        $shownLast = $this->message($conversation, $timestamp->addSecond(), 'out');
        $conversation->update(['unread_count' => 1]);

        $this->getJson(route('inbox.messages', $conversation))->assertOk()->assertJsonPath('messages.1.id', $shownLast->id);
        $this->assertSame(1, $conversation->fresh()->unread_count);

        $this->message($conversation, $timestamp->addSeconds(2));
        $this->message($conversation, $timestamp->addSeconds(3), 'out');
        $newest = $this->message($conversation, $timestamp->addSeconds(4));
        $conversation->increment('unread_count', 2);

        $url = route('inbox.read', $conversation);
        $this->postJson($url, ['message_id' => $shownLast->id])->assertSuccessful()->assertJsonPath('unread', 2);
        $this->assertSame(2, $conversation->fresh()->unread_count);

        $this->postJson($url, ['message_id' => $incoming->id])->assertSuccessful();
        $this->assertSame(2, $conversation->fresh()->unread_count);

        $this->postJson($url, ['message_id' => $newest->id])->assertSuccessful()->assertJsonPath('unread', 0);
        $this->assertSame(0, $conversation->fresh()->unread_count);
    }

    public function test_invalid_cursor_and_message_from_another_conversation_do_not_mark_read(): void
    {
        $conversation = $this->conversation('first');
        $conversation->update(['unread_count' => 1]);
        $this->message($conversation, CarbonImmutable::parse('2026-11-01 10:00:00'));
        $other = $this->conversation('second');
        $message = $this->message($other, CarbonImmutable::parse('2026-11-01 10:00:01'));

        $this->getJson(route('inbox.messages', ['conversation' => $conversation, 'before' => 'not-a-cursor']))
            ->assertUnprocessable();
        $this->postJson(route('inbox.read', $conversation), ['message_id' => $message->id])->assertUnprocessable();
        $this->assertSame(1, $conversation->fresh()->unread_count);
    }

    public function test_read_preserves_late_and_chronologically_newer_messages_until_their_cursor(): void
    {
        $conversation = $this->conversation();
        $timestamp = CarbonImmutable::parse('2026-11-01 10:00:00');
        $legacy = $this->message($conversation, $timestamp);
        $legacy->update(['operator_unread' => null]);
        $visible = $this->message($conversation, $timestamp->addSeconds(2), 'out');
        $newer = $this->message($conversation, $timestamp->addSeconds(3));
        $late = $this->message($conversation, $timestamp->addSecond());
        $imported = $this->message($conversation, $timestamp->addSeconds(4));
        $imported->update(['operator_unread' => false]);
        $conversation->update(['unread_count' => 3]);

        $url = route('inbox.read', $conversation);
        $this->postJson($url, ['message_id' => $visible->id])->assertOk()->assertJsonPath('unread', 2);
        $this->postJson($url, ['message_id' => $late->id])->assertOk()->assertJsonPath('unread', 1);
        $this->postJson($url, ['message_id' => $newer->id])->assertOk()->assertJsonPath('unread', 0);
    }

    private function conversation(string $suffix = 'page'): InboxConversation
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR, 'is_active' => true]));
        $connection = MetaConnection::create([
            'page_id' => "PAGE-{$suffix}", 'page_name' => 'Магазин', 'page_access_token' => 'test-token', 'status' => 'active',
        ]);
        $contact = InboxContact::create([
            'meta_connection_id' => $connection->id, 'external_id' => "BUYER-{$suffix}", 'channel' => 'facebook',
        ]);

        return InboxConversation::create([
            'meta_connection_id' => $connection->id, 'inbox_contact_id' => $contact->id, 'channel' => 'facebook',
        ]);
    }

    private function message(InboxConversation $conversation, ?CarbonImmutable $sentAt, string $direction = 'in', ?CarbonImmutable $createdAt = null): InboxMessage
    {
        $message = $conversation->messages()->make([
            'direction' => $direction, 'sender' => $direction === 'out' ? 'agent' : 'contact', 'sent_at' => $sentAt,
        ]);
        $message->created_at = $createdAt ?? $sentAt;
        $message->save();

        return $message;
    }
}
