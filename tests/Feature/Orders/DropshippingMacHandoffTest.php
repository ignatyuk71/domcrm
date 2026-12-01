<?php

namespace Tests\Feature\Orders;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class DropshippingMacHandoffTest extends TestCase
{
    use RefreshDatabase;

    private const LOCAL = 'http://127.0.0.1:8786';

    private const REDEEM = self::LOCAL.'/local/dropshipping/mac-handoff/redeem';

    private const PRODUCTION = 'https://domcrm.com.ua';

    private const PROD_REDEEM = self::PRODUCTION.'/dropshipping/mac-handoff/redeem';

    private string $fixture;

    private Order $order;

    private User $operator;

    private string $issue;

    private string $pdf = "%PDF-1.4\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'local');
        $this->fixture = sys_get_temp_dir().'/domcrm-handoff-'.Str::uuid();
        $this->app->useStoragePath($this->fixture.'/storage');
        $this->app->usePublicPath($this->fixture.'/public');
        File::ensureDirectoryExists(public_path('storage/products'));
        File::ensureDirectoryExists(storage_path('app/dropshipping-preview'));
        File::put(public_path('storage/products/a.png'), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aA3sAAAAASUVORK5CYII='));
        config(['services.dropshipping.contact' => '@ExampleRecipient', 'services.dropshipping.preview' => true, 'services.dropshipping.mac_helper' => true]);
        Http::preventStrayRequests();
        $this->operator = User::factory()->create(['role' => User::ROLE_OPERATOR, 'is_active' => true]);
        $this->actingAs($this->operator);
        $this->withSession(['_token' => 'demo-token']);
        $this->order = Order::create(['order_number' => '1018', 'is_dropshipping' => true, 'status' => 'confirmed']);
        $this->order->delivery()->create(['delivery_type' => 'warehouse', 'ttn' => '123456789']);
        $product = Product::create(['title' => 'Капці', 'main_photo_path' => 'products/a.png']);
        $this->order->items()->create(['product_id' => $product->id, 'sku' => '10-10', 'size' => 'S', 'qty' => 1]);
        File::put(storage_path('app/dropshipping-preview/waybill-'.$this->order->id.'.pdf'), $this->pdf);
        $this->issue = self::LOCAL."/orders/{$this->order->id}/dropshipping/mac-handoff";
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fixture);
        $this->app->instance('env', 'testing');
        parent::tearDown();
    }

    private function issueToken(): string
    {
        $response = $this->postJson($this->issue, ['_token' => 'demo-token'])
            ->assertOk()->assertJsonPath('expires_in', 120);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $response->json('token'));

        return $response->json('token');
    }

    public function test_native_helper_receives_verified_attachments_once_without_browser_auth(): void
    {
        $token = $this->issueToken();
        $this->app['auth']->guard()->logout();
        $headers = ['Authorization' => 'Bearer '.$token];
        $response = $this->postJson(self::REDEEM, [], $headers)->assertOk()
            ->assertJsonPath('order_id', $this->order->id)
            ->assertJsonPath('username', 'ExampleRecipient')
            ->assertJsonPath('caption', "Замовлення №1018\nАртикул 10-10 · Розмір S · 1 шт.\nТТН 123456789")
            ->assertJsonPath('files.0.content_base64', base64_encode(File::get(public_path('storage/products/a.png'))))
            ->assertJsonPath('files.1.content_base64', base64_encode($this->pdf));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->postJson(self::REDEEM, [], $headers)->assertGone();
        $this->postJson($this->issue, ['_token' => 'demo-token'])->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_valid_local_browser_session_and_token_are_required(): void
    {
        $this->postJson($this->issue)->assertStatus(419);
        $this->postJson(str_replace('127.0.0.1', 'fake.test', $this->issue), ['_token' => 'demo-token'])->assertNotFound();
        $this->postJson(self::REDEEM, ['token' => str_repeat('a', 64)])->assertUnauthorized();
        $this->postJson(self::REDEEM, [], ['Authorization' => 'Bearer '.str_repeat('a', 64)])->assertGone();
        $token = $this->issueToken();
        $this->travel(121)->seconds();
        $this->postJson(self::REDEEM, [], ['Authorization' => 'Bearer '.$token])->assertGone();
        $this->app->instance('env', 'production');
        $this->postJson($this->issue, ['_token' => 'demo-token'])->assertNotFound();
        $this->postJson(self::REDEEM)->assertNotFound();
    }

    public function test_production_session_hands_off_shared_product_photo_and_provider_pdf_once(): void
    {
        $this->app->instance('env', 'production');
        $this->issue = str_replace(self::LOCAL, self::PRODUCTION, $this->issue);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
        $this->postJson($this->issue)->assertStatus(419);

        // Деплой посилається з public/storage поточного релізу на спільний каталог.
        $shared = $this->fixture.'/shared/public';
        File::ensureDirectoryExists($shared);
        rename(public_path('storage'), $shared.'/storage');
        symlink($shared.'/storage', public_path('storage'));

        // Демонстраційний PDF існує та прапорець увімкнено, але production бере документ перевізника.
        $providerPdf = "%PDF-1.6\nНакладна\n%%EOF";
        config(['services.nova_poshta.api_key' => 'test-only']);
        Http::fake(['https://my.novaposhta.ua/*' => Http::response($providerPdf, 200)]);
        $bearer = ['Authorization' => 'Bearer '.$this->issueToken()];
        $this->app['auth']->guard()->logout();
        $this->postJson(self::PRODUCTION.'/local/dropshipping/mac-handoff/redeem', [], $bearer)->assertNotFound();
        $this->postJson(self::PROD_REDEEM, [], $bearer + ['Origin' => 'https://other.example'])->assertNotFound();
        $response = $this->postJson(self::PROD_REDEEM, [], $bearer)->assertOk()
            ->assertJsonPath('username', 'ExampleRecipient')
            ->assertJsonPath('files.0.content_base64', base64_encode(File::get($shared.'/storage/products/a.png')))
            ->assertJsonPath('files.1.name', 'ТТН-123456789.pdf')
            ->assertJsonPath('files.1.content_base64', base64_encode($providerPdf))
            ->assertDontSee(base64_encode($this->pdf))->assertDontSee('test-only');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->postJson(self::PROD_REDEEM, [], $bearer)->assertGone();
        Http::assertSentCount(1);
    }

    public function test_grants_require_the_matching_environment_https_host_origin_and_feature_flag(): void
    {
        $localToken = $this->issueToken();
        $this->app->instance('env', 'production');
        $path = "/orders/{$this->order->id}/dropshipping/mac-handoff";
        $csrf = ['_token' => 'demo-token'];
        foreach (['http://domcrm.com.ua', 'https://domcrm.com.ua:8443', 'https://domcrm.com.ua.example', self::LOCAL] as $origin) {
            $this->postJson($origin.$path, $csrf)->assertNotFound();
        }
        $this->postJson(self::PRODUCTION.$path, $csrf, ['Origin' => 'https://other.example'])->assertNotFound();
        $this->postJson(self::PROD_REDEEM, [], ['Authorization' => 'Bearer '.$localToken])->assertGone();
        $this->issue = self::PRODUCTION.$path;
        $prodToken = $this->issueToken();
        config(['services.dropshipping.mac_helper' => false]);
        $this->postJson($this->issue, $csrf)->assertNotFound();
        $this->postJson(self::PROD_REDEEM, [], ['Authorization' => 'Bearer '.$prodToken])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_changed_waybill_and_deactivated_employee_are_rechecked_before_reading_any_files(): void
    {
        $token = $this->issueToken();
        $this->order->delivery()->update(['ttn' => '999999']);
        $this->postJson(self::REDEEM, [], ['Authorization' => 'Bearer '.$token])->assertConflict()->assertJsonMissingPath('files');
        $token = $this->issueToken();
        $this->operator->update(['is_active' => false]);
        $this->postJson(self::REDEEM, [], ['Authorization' => 'Bearer '.$token])->assertForbidden()->assertJsonMissingPath('files');
        Http::assertNothingSent();
    }

    public function test_order_and_address_are_rechecked_before_exposing_any_files(): void
    {
        $token = $this->issueToken();
        config(['services.dropshipping.contact' => '@AnotherRecipient']);
        $this->postJson(self::REDEEM, [], ['Authorization' => 'Bearer '.$token])->assertConflict()->assertJsonMissingPath('files');
        $token = $this->issueToken();
        $this->order->update(['status' => 'new']);
        $this->postJson(self::REDEEM, [], ['Authorization' => 'Bearer '.$token])->assertUnprocessable();
        $this->postJson($this->issue, ['_token' => 'demo-token'])->assertUnprocessable();
        $this->order->update(['is_dropshipping' => false, 'status' => 'confirmed']);
        $this->postJson($this->issue, ['_token' => 'demo-token'])->assertNotFound();
    }

    public function test_revoked_access_and_missing_images_block_the_package(): void
    {
        $token = $this->issueToken();
        File::delete(public_path('storage/products/a.png'));
        $this->postJson(self::REDEEM, [], ['Authorization' => 'Bearer '.$token])->assertNotFound()->assertJsonMissingPath('files');
        $token = $this->issueToken();
        $this->operator->update(['role' => User::ROLE_PACKER]);
        $this->postJson(self::REDEEM, [], ['Authorization' => 'Bearer '.$token])->assertForbidden();
        $this->postJson($this->issue, ['_token' => 'demo-token'])->assertForbidden();
    }
}
