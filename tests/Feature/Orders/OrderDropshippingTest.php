<?php

namespace Tests\Feature\Orders;

use App\Models\Order;
use App\Models\Product;
use App\Models\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderDropshippingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR, 'is_active' => true]));
    }

    public function test_order_dropshipping_flag_defaults_to_false_and_can_be_changed(): void
    {
        $payload = [
            'customer' => ['first_name' => 'Олена', 'phone' => '+380991112233'],
            'order' => ['status' => 'new', 'payment_status' => 'unpaid', 'currency' => 'UAH'],
            'items' => [['title' => 'Піжама', 'qty' => 1, 'price' => 399]],
            'payment' => ['method' => 'cod', 'currency' => 'UAH'],
            'delivery' => ['delivery_type' => 'warehouse'],
        ];

        $this->postJson('/orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.is_dropshipping', false);

        $dropshippingPayload = $payload;
        $dropshippingPayload['order']['is_dropshipping'] = true;
        $dropshippingId = $this->postJson('/orders', $dropshippingPayload)
            ->assertCreated()
            ->assertJsonPath('data.is_dropshipping', true)
            ->json('data.id');

        $this->putJson("/orders/{$dropshippingId}", $payload)->assertOk();
        $this->getJson("/orders/{$dropshippingId}")
            ->assertOk()
            ->assertJsonPath('data.is_dropshipping', true);

        $dropshippingPayload['order']['is_dropshipping'] = false;
        $this->putJson("/orders/{$dropshippingId}", $dropshippingPayload)
            ->assertOk()
            ->assertJsonPath('data.is_dropshipping', false);
        $this->getJson("/orders/{$dropshippingId}")
            ->assertOk()
            ->assertJsonPath('data.is_dropshipping', false);
    }

    public function test_dropshipping_filter_combines_with_search_status_and_pagination(): void
    {
        $status = Status::create(['name' => 'У роботі', 'code' => 'dropshipping_in_process', 'type' => 'order']);
        $otherStatus = Status::create(['name' => 'Нове', 'code' => 'dropshipping_new', 'type' => 'order']);
        $first = $this->createOrder('MATCH-A', $status, true);
        $last = $this->createOrder('MATCH-B', $status, true);
        $this->createOrder('MATCH-REGULAR', $status, false);
        $this->createOrder('MATCH-NEW', $otherStatus, true);
        $this->createOrder('OTHER-DROP', $status, true);

        $this->getJson('/orders/list')->assertOk()->assertJsonPath('total', 5);
        $this->getJson('/orders/list?is_dropshipping=1')
            ->assertOk()
            ->assertJsonPath('total', 4)
            ->assertJsonPath('status_counts.'.$status->id, 3)
            ->assertJsonPath('status_counts.'.$otherStatus->id, 1);

        $query = [
            'is_dropshipping' => 1,
            'search' => 'MATCH',
            'status_ids' => $status->id,
            'per_page' => 1,
        ];
        $this->getJson('/orders/list?'.http_build_query($query))
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $last->id)
            ->assertJsonPath('data.0.is_dropshipping', true);
        $this->getJson('/orders/list?'.http_build_query($query + ['page' => 2]))
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $first->id);
    }

    public function test_list_and_details_include_line_purchase_price_and_catalog_fallback(): void
    {
        $status = Status::create(['name' => 'Підтверджено', 'code' => 'drop_price_test', 'type' => 'order']);
        $order = $this->createOrder('DROP-COST', $status, true);
        $product = Product::create(['title' => 'Капці', 'cost_price' => 28.75, 'currency' => 'EUR']);
        $order->items()->create([
            'product_id' => $product->id, 'product_title' => $product->title,
            'qty' => 2, 'price' => 70, 'total' => 140, 'cost_price' => 24.50,
        ]);

        $list = $this->getJson('/orders/list')->assertOk()->json('data.0.items.0');
        $detail = $this->getJson("/orders/{$order->id}")->assertOk()->json('data.items.0');
        foreach ([$list, $detail] as $item) {
            $this->assertEquals(24.50, $item['cost_price']);
            $this->assertEquals(28.75, $item['product']['cost_price']);
            $this->assertSame('EUR', $item['product']['currency']);
        }
    }

    private function createOrder(string $number, Status $status, bool $isDropshipping): Order
    {
        return Order::create([
            'order_number' => $number,
            'status' => $status->code,
            'status_id' => $status->id,
            'payment_status' => 'unpaid',
            'currency' => 'UAH',
            'is_dropshipping' => $isDropshipping,
        ]);
    }
}
