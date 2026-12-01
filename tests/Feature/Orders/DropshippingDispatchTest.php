<?php

namespace Tests\Feature\Orders;

use App\Models\Order;
use App\Models\Status;
use App\Models\TelegramSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class DropshippingDispatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR, 'is_active' => true]));
        Http::preventStrayRequests();
        config(['services.nova_poshta.api_key' => 'private-test-key', 'services.dropshipping.contact' => null]);
    }

    private function order(): Order
    {
        $order = Order::create([
            'order_number' => 'DROP-'.Str::random(8),
            'status' => 'confirmed',
            'is_dropshipping' => true,
            'payment_status' => 'unpaid',
            'currency' => 'UAH',
        ]);
        $order->delivery()->create(['delivery_type' => 'warehouse', 'ttn' => '20450000000001']);

        return $order;
    }

    private function assertActionsBlocked(Order $order, int $status): void
    {
        $base = "/orders/{$order->id}/dropshipping";
        $this->getJson("$base/recipient")->assertStatus($status);
        $this->getJson("$base/waybill.pdf")->assertStatus($status);
    }

    public function test_all_actions_require_operator_access_a_drop_order_an_eligible_status_and_a_waybill(): void
    {
        $order = $this->order();
        $order->update(['is_dropshipping' => false]);
        $this->assertActionsBlocked($order, 404);

        $status = Status::create(['type' => 'order', 'code' => 'in_process', 'name' => 'В обробці']);
        $order->update(['is_dropshipping' => true, 'status_id' => $status->id]);
        $this->assertActionsBlocked($order, 422);

        $order->update(['status' => 'cancelled', 'status_id' => null]);
        $this->assertActionsBlocked($order, 422);

        $order->update(['status' => 'confirmed']);
        $order->delivery()->update(['ttn' => null]);
        $this->assertActionsBlocked($order, 422);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_PACKER, 'is_active' => true]));
        $this->assertActionsBlocked($order, 403);
    }

    public function test_waybill_returns_an_inline_pdf_and_rejects_an_invalid_provider_response(): void
    {
        $order = $this->order();
        $pdf = "%PDF-1.4\n%%EOF";
        Http::fake(['https://my.novaposhta.ua/*' => Http::sequence()
            ->push($pdf, 200, ['Content-Type' => 'application/pdf'])
            ->push('<html>private-test-key</html>')]);

        $url = "/orders/{$order->id}/dropshipping/waybill.pdf";
        $this->get($url)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="waybill-'.$order->id.'.pdf"')
            ->assertContent($pdf);
        $this->getJson($url)->assertStatus(502)->assertDontSee('private-test-key');
        Http::assertSentCount(2);
    }

    public function test_an_operator_sees_only_the_partner_contact_and_cannot_change_it(): void
    {
        config(['services.dropshipping.contact' => 'https://t.me/ExamplePartner']);
        $order = $this->order();
        $url = "/orders/{$order->id}/dropshipping/recipient";
        $this->getJson($url)->assertExactJson(['contact' => '@ExamplePartner', 'can_edit' => false]);
        $this->putJson($url, ['contact' => '@AnotherPerson'])->assertForbidden();
        $this->assertDatabaseCount('telegram_settings', 0);
    }

    public function test_first_contact_can_be_saved_when_there_are_no_existing_telegram_settings(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
        $url = '/orders/'.$this->order()->id.'/dropshipping/recipient';
        $this->putJson($url, ['contact' => 'https://t.me/+380671234567'])
            ->assertOk()->assertJsonPath('contact', '+380671234567');
        $this->getJson($url)->assertJsonPath('contact', '+380671234567');
    }

    public function test_owner_can_save_a_personal_contact_for_all_eligible_orders_without_changing_other_settings(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
        $order = $this->order();
        $otherOrder = $this->order();
        $url = "/orders/{$order->id}/dropshipping/recipient";
        $otherUrl = "/orders/{$otherOrder->id}/dropshipping/recipient";
        $settings = new TelegramSetting;
        $settings->id = 1;
        $settings->chat_id = '-10099999';
        $settings->save();
        $this->getJson($url)->assertExactJson(['contact' => null, 'can_edit' => true]);
        $this->putJson($url, ['contact' => '+380 (67) 123-45-67', 'chat_id' => 'overridden'])
            ->assertOk()->assertExactJson(['contact' => '+380671234567', 'can_edit' => true]);
        $this->getJson($otherUrl)->assertJsonPath('contact', '+380671234567');
        $this->putJson($url, ['contact' => 'https://t.me/ExamplePartner/'])
            ->assertOk()->assertJsonPath('contact', '@ExamplePartner');
        $this->assertSame('-10099999', $settings->fresh()->chat_id);
        foreach (['https://t.me.evil.test/partner', 'https://t.me/+InviteKey', '+12', 'someone?text=hello', '+380+671234567'] as $invalid) {
            $this->putJson($url, ['contact' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('contact');
        }
        $this->getJson($url)->assertJsonPath('contact', '@ExamplePartner');
        $order->update(['is_dropshipping' => false]);
        $this->putJson($url, ['contact' => '@AnotherPerson'])->assertNotFound();
        $this->getJson($otherUrl)->assertJsonPath('contact', '@ExamplePartner');
        Http::assertNothingSent();
    }

    public function test_local_demo_serves_only_its_order_fixture_and_never_sends_to_telegram(): void
    {
        $order = $this->order();
        $base = "/orders/{$order->id}/dropshipping";
        $originalStorage = storage_path();
        $tempStorage = sys_get_temp_dir().'/dropshipping-test-'.Str::uuid();
        $this->app->useStoragePath($tempStorage);
        $this->app->instance('env', 'local');
        config(['services.dropshipping.preview' => true]);
        try {
            $folder = storage_path('app/dropshipping-preview');
            File::makeDirectory($folder, 0755, true);
            $pdf = "%PDF-1.4\n%%EOF";
            File::put($folder.'/waybill-'.($order->id + 1).'.pdf', $pdf);
            $this->getJson("$base/waybill.pdf")->assertNotFound();
            File::put($folder.'/waybill-'.$order->id.'.pdf', $pdf);
            $this->get("$base/waybill.pdf")->assertOk()->assertContent($pdf);
            $this->getJson("$base/recipient")->assertOk()
                ->assertExactJson(['contact' => null, 'can_edit' => false]);
            Http::assertNothingSent();
        } finally {
            $this->app->instance('env', 'testing');
            $this->app->useStoragePath($originalStorage);
            File::deleteDirectory($tempStorage);
        }
    }
}
