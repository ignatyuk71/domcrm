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

class DropshippingItemPhotoTest extends TestCase
{
    use RefreshDatabase;

    private string $fixture;
    private Order $order;
    private Product $product;
    private string $url;
    private int $itemId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = sys_get_temp_dir().'/drop-photo-'.Str::uuid();
        $this->app->usePublicPath($this->fixture.'/public');
        File::ensureDirectoryExists(public_path('storage/products'));
        File::put(public_path('storage/products/test.png'), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aA3sAAAAASUVORK5CYII='));
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR]));
        $this->product = Product::create(['title' => 'Капці', 'main_photo_path' => 'products/test.png']);
        $this->order = Order::create(['order_number' => 'TEST', 'is_dropshipping' => true, 'status' => 'confirmed']);
        $this->order->delivery()->create(['delivery_type' => 'warehouse', 'ttn' => '00000000001018']);
        $this->itemId = $this->order->items()->create(['product_id' => $this->product->id, 'sku' => '10-10', 'size' => 'S'])->id;
        $this->url = "/orders/{$this->order->id}/dropshipping/items/{$this->itemId}/photo";
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fixture);
        parent::tearDown();
    }

    public function test_returns_the_actual_image_as_a_named_attachment_for_a_confirmed_drop_order(): void
    {
        foreach (['products/test.png', 'storage/products/test.png', '/storage/products/test.png', 'https://domcrm.com.ua/storage/products/test.png?v=2'] as $path) {
            $this->product->update(['main_photo_path' => $path]);
            $response = $this->get($this->url)->assertOk()->assertDownload("10-10-s-{$this->itemId}.png")
                ->assertHeader('Content-Type', 'image/png');
            $this->assertSame(realpath(public_path('storage/products/test.png')), $response->baseResponse->getFile()->getRealPath());
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
    }

    public function test_enforces_order_ownership_eligibility_and_existing_operator_access(): void
    {
        $other = Order::create(['order_number' => 'OTHER', 'is_dropshipping' => true, 'status' => 'confirmed']);
        $this->get("/orders/{$other->id}/dropshipping/items/{$this->itemId}/photo")->assertNotFound();
        $this->order->update(['is_dropshipping' => false]);
        $this->get($this->url)->assertNotFound();
        $this->order->update(['is_dropshipping' => true, 'status' => 'new']);
        $this->get($this->url)->assertUnprocessable();
        $this->order->update(['status' => 'confirmed']);
        $this->order->delivery()->update(['ttn' => null]);
        $this->get($this->url)->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_PACKER]));
        $this->get($this->url)->assertForbidden();
    }

    public function test_rejects_remote_missing_non_image_and_escaping_paths(): void
    {
        Http::preventStrayRequests();
        File::copy(public_path('storage/products/test.png'), $this->fixture.'/private.png');
        symlink($this->fixture.'/private.png', public_path('storage/products/linked.png'));
        foreach (['https://cdn.example.test/photo.png', 'https://domcrm.com.ua.evil.test/storage/products/test.png', '../../private.png', 'products/linked.png', 'products/missing.png'] as $path) {
            $this->product->update(['main_photo_path' => $path]);
            $this->get($this->url)->assertNotFound();
        }
        File::put(public_path('storage/products/document.png'), '<html>Сторінка</html>');
        $this->product->update(['main_photo_path' => 'products/document.png']);
        $this->get($this->url)->assertStatus(415);
        Http::assertNothingSent();
    }
}
