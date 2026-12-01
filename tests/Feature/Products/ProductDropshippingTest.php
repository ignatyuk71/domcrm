<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductDropshippingTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_form_saves_and_clears_dropshipping_without_resetting_omitted_values(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR]));

        $formHeaders = ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data'];
        $productFormHeaders = $formHeaders + ['X-Product-Form' => '1'];

        $this->post(route('products.store'), ['title' => 'Товар без позначки'], $formHeaders)
            ->assertCreated()
            ->assertJsonPath('data.is_dropshipping', false)
            ->assertSessionMissing('success');

        $created = $this->post(route('products.store'), [
            'title' => 'Товар для дропшипінгу',
            'is_dropshipping' => '1',
        ], $productFormHeaders)
            ->assertCreated()
            ->assertJsonPath('data.is_dropshipping', true)
            ->assertSessionHas('success', 'Товар додано.');

        $this->withoutVite()->get(route('products.index'))
            ->assertOk()
            ->assertSee('data-flash-toast', false)
            ->assertSee('Товар додано.');

        $this->get(route('products.index'))->assertOk()->assertDontSee('data-flash-toast', false);

        $productId = $created->json('data.id');
        $this->get(route('products.edit', $productId))
            ->assertOk()
            ->assertViewHas('product', fn (Product $product) => $product->is_dropshipping === true);

        $updateUrl = route('products.update', $productId);
        $form = ['_method' => 'PUT', 'title' => 'Оновлений товар'];

        $this->post($updateUrl, $form, $formHeaders)
            ->assertOk()
            ->assertJsonPath('data.is_dropshipping', true)
            ->assertSessionMissing('success');

        $this->post($updateUrl, $form + ['is_dropshipping' => 'invalid'], $productFormHeaders)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_dropshipping')
            ->assertSessionMissing('success');

        $this->post($updateUrl, $form + ['is_dropshipping' => '0'], $productFormHeaders)
            ->assertOk()
            ->assertJsonPath('data.is_dropshipping', false)
            ->assertSessionHas('success', 'Зміни товару збережено.');

        $this->assertDatabaseHas('products', ['id' => $productId, 'is_dropshipping' => false]);
    }

    public function test_dropshipping_filter_combines_with_category_and_search_before_pagination(): void
    {
        $this->actingAs(User::factory()->create());

        $category = Category::create(['name' => 'Кросівки']);
        $otherCategory = Category::create(['name' => 'Черевики']);
        $marked = ['category_id' => $category->id, 'is_dropshipping' => true];

        $firstMatch = Product::create(['title' => 'Classic 1'] + $marked);
        $secondMatch = Product::create(['title' => 'Інша назва'] + $marked);
        $secondMatch->variants()->create(['size' => '38', 'sku' => 'Classic-38']);
        Product::create(['title' => 'Classic 2', 'category_id' => $category->id]);
        Product::create(['title' => 'Classic 3', 'category_id' => $otherCategory->id, 'is_dropshipping' => true]);
        Product::create(['title' => 'Товар без збігу'] + $marked);

        $filters = ['q' => 'Classic', 'category' => $category->id, 'per_page' => 1];

        $this->getJson(route('products.index', $filters))->assertOk()->assertJsonPath('total', 3);

        $filters['is_dropshipping'] = '1';
        $this->getJson(route('products.index', $filters))
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.id', $secondMatch->id)
            ->assertJsonPath('data.0.is_dropshipping', true);

        $this->getJson(route('products.index', $filters + ['page' => 2]))
            ->assertOk()
            ->assertJsonPath('data.0.id', $firstMatch->id);
    }
}
