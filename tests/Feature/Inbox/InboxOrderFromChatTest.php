<?php

namespace Tests\Feature\Inbox;

use App\Models\Customer;
use App\Models\InboxContact;
use App\Models\InboxConversation;
use App\Models\MetaConnection;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class InboxOrderFromChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_an_order_for_the_requested_dialogue_and_uses_its_channel(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR, 'is_active' => true]);
        $existingCustomer = Customer::create(['first_name' => 'Микола', 'phone' => '+380991112233']);
        $buyer = Customer::create(['first_name' => 'Олена', 'phone' => '+380992223344']);
        $origin = $this->conversation('origin', 'instagram');
        $other = $this->conversation('other', 'facebook', $buyer);

        $response = $this->actingAs($operator)
            ->postJson("/api/inbox/conversations/{$origin->id}/orders", $this->payload())
            ->assertCreated();

        $order = Order::findOrFail($response->json('data.id'));

        $this->assertSame($operator->id, $order->manager_id);
        $this->assertSame('instagram', $order->source);
        $this->assertSame($existingCustomer->id, $order->customer_id);
        $this->assertSame('Микола', $existingCustomer->fresh()->first_name);
        $this->assertSame($order->customer_id, $origin->contact()->firstOrFail()->customer_id);
        $this->assertSame('order', $origin->fresh()->chatStatus->code);
        $this->assertSame($buyer->id, $other->contact()->firstOrFail()->customer_id);
        $this->assertSame($other->chat_status_id, $other->fresh()->chat_status_id);
        $this->assertSame($order->id, $order->items()->sole()->order_id);
    }

    public function test_it_requires_phone_and_items_before_creating_an_order(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR, 'is_active' => true]);
        $conversation = $this->conversation('origin', 'facebook');
        $url = "/api/inbox/conversations/{$conversation->id}/orders";

        $withoutPhone = $this->payload();
        unset($withoutPhone['customer']['phone']);
        $this->actingAs($operator)->postJson($url, $withoutPhone)
            ->assertUnprocessable()->assertJsonValidationErrors('customer.phone');

        $withoutItems = $this->payload();
        $withoutItems['items'] = [];
        $this->postJson($url, $withoutItems)->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('orders', 0);
        $this->assertNull($conversation->contact()->firstOrFail()->customer_id);
        $this->assertSame($conversation->chat_status_id, $conversation->fresh()->chat_status_id);
    }

    public function test_a_failed_customer_link_rolls_back_the_order_and_customer(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR, 'is_active' => true]);
        $conversation = $this->conversation('origin', 'facebook');
        $event = 'eloquent.updating: '.InboxContact::class;
        $linkAttempted = false;

        Event::listen($event, function (InboxContact $contact) use ($conversation, &$linkAttempted): void {
            if ($contact->id === $conversation->inbox_contact_id && $contact->isDirty('customer_id')) {
                $linkAttempted = Order::where('customer_id', $contact->customer_id)->exists();
                throw new RuntimeException('Тестовий збій прив’язки клієнта.');
            }
        });

        try {
            $this->actingAs($operator)
                ->postJson("/api/inbox/conversations/{$conversation->id}/orders", $this->payload())
                ->assertServerError();
        } finally {
            Event::forget($event);
        }

        $this->assertTrue($linkAttempted);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertNull($conversation->contact()->firstOrFail()->customer_id);
        $this->assertSame($conversation->chat_status_id, $conversation->fresh()->chat_status_id);
    }

    private function conversation(string $externalId, string $channel, ?Customer $buyer = null): InboxConversation
    {
        $connection = MetaConnection::firstOrCreate(['page_id' => 'test-page'], [
            'page_name' => 'Тестовий магазин', 'page_access_token' => 'test-token', 'status' => 'active',
        ]);
        $contact = InboxContact::create([
            'meta_connection_id' => $connection->id,
            'channel' => $channel,
            'external_id' => $externalId,
            'customer_id' => $buyer?->id,
        ]);

        return InboxConversation::create([
            'meta_connection_id' => $connection->id,
            'inbox_contact_id' => $contact->id,
            'channel' => $channel,
        ]);
    }

    private function payload(): array
    {
        return [
            'customer' => ['first_name' => 'Іван', 'phone' => '+380991112233'],
            'order' => ['source' => 'facebook', 'status' => 'new', 'payment_status' => 'unpaid', 'currency' => 'UAH'],
            'items' => [['title' => 'Домашні капці', 'qty' => 1, 'price' => 399]],
            'payment' => ['method' => 'cod', 'currency' => 'UAH'],
            'delivery' => ['delivery_type' => 'warehouse'],
        ];
    }
}
