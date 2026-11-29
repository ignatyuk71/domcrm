<?php

namespace Tests\Feature\Inbox;

use App\Models\AiPhotoGroup;
use App\Models\AiSetting;
use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Services\Ai\Gpt\CatalogSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GptCatalogSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_lookup_respects_showcase_after_the_old_limit_and_keeps_unavailable_options(): void
    {
        AiSetting::global()->update(['catalog_mode' => 'showcase']);
        Product::insert(array_map(fn ($n) => ['title' => 'Інший товар ' . $n, 'sku' => 'M-' . $n], range(1, 305)));
        $product = $this->product('Halluci', ['sku' => 'HAL-100', 'stock_qty' => 0]);
        $product->variants()->create(['sku' => 'HAL-100-41', 'size' => '40/41', 'is_active' => true, 'stock_qty' => 0]);
        $numericSku = $this->product('Інший колір', ['sku' => (string) $product->id]);
        $line = AiPhotoGroup::create(['name' => 'Вітрина']);
        $line->products()->attach([$product->id, $numericSku->id]);

        $search = app(CatalogSearch::class);
        $this->assertSame([$product->id], $search->search('Підкажіть про артикула HAL-100-41')['product_ids']);
        $this->assertSame([$product->id], $search->search('HAL-100', ['color' => 'сірі', 'size' => '34'])['product_ids']);
        $this->assertSame([$product->id], $search->search('#' . $product->id)['product_ids']);
        $this->assertSame([$numericSku->id], $search->search('артикул ' . $product->id)['product_ids']);
        $this->assertSame([], $search->search((string) $product->id)['product_ids']);
        $this->assertSame([], $search->search('SKU M-305', [], [$product->id])['product_ids']);
    }

    public function test_latest_purpose_wins_over_older_sku_and_color_from_the_same_line_ranks_first(): void
    {
        $home = Category::create(['name' => 'Домашні капці']);
        $outdoor = Category::create(['name' => 'Вуличні капці']);
        $black = Color::create(['name' => 'Чорний']);
        $white = Color::create(['name' => 'Білий']);
        $outside = $this->product('Модель «Ранок»', ['category_id' => $outdoor->id, 'sku' => 'OUT-71', 'color_id' => $black->id]);
        $inside = $this->product('Модель «Вечір»', ['category_id' => $home->id, 'sku' => 'HOME-71', 'color_id' => $black->id]);
        $unrelatedWhite = $this->product('Ведмедики', ['category_id' => $home->id, 'color_id' => $white->id]);
        $outsideWhite = $this->product('Модель «Ранок», білі', ['category_id' => $outdoor->id, 'color_id' => $white->id]);
        foreach ([$outside, $inside, $unrelatedWhite, $outsideWhite] as $product) {
            $product->variants()->create(['size' => '40/41', 'stock_qty' => 2]);
        }
        AiPhotoGroup::create(['name' => 'Лінійка «Ранок»'])->products()->attach([$outside->id, $outsideWhite->id]);

        $search = app(CatalogSearch::class);
        $this->assertSame([$inside->id], $search->search("Ні, тепер домашні чорні 40/41\nХочу OUT-71", [], [$outside->id])['product_ids']);
        $this->assertSame($outside->id, $search->search("А ці є в 40/41?\nХочу OUT-71")['product_ids'][0]);
        $this->assertSame($outsideWhite->id, $search->search("А білі 40/41?\nХочу OUT-71")['product_ids'][0]);
        $this->assertSame($outsideWhite->id, $search->search('А білі?', [], [$outside->id])['product_ids'][0]);
        $this->assertSame([$unrelatedWhite->id], $search->search('А домашні білі?', [], [$outside->id])['product_ids']);
        $this->assertSame([$outside->id], $search->search('Є в наявності?', [], [$outside->id])['product_ids']);
        $this->assertSame([$outside->id], $search->search('А ці є в розмірі 40/41?', [], [$outside->id])['product_ids']);
        $this->assertSame([$outside->id], $search->search('А ці є в розмірі 37?', [], [$outside->id])['product_ids']);
        $this->assertSame([$outside->id], $search->search('38', [], [$outside->id])['product_ids']);
        $this->assertSame([], $search->search('Я вже оплатила доставку', [], [$outside->id])['product_ids']);
    }

    public function test_browse_honors_filters_and_reports_more_only_for_matching_products(): void
    {
        $category = Category::create(['name' => 'Домашні']);
        $group = AiPhotoGroup::create(['name' => 'Халучі Мрія']);
        $white = Color::create(['name' => 'Білий']);
        $matches = [];
        foreach (range(1, 9) as $n) {
            $product = $this->product("Капці {$n}", ['category_id' => $category->id, 'color_id' => $white->id]);
            $product->variants()->create(['size' => '40/41', 'stock_qty' => 1]);
            $group->products()->attach($product->id);
            $matches[] = $product->id;
        }
        $expensive = $this->product('Дорогі Halluci', ['category_id' => $category->id, 'color_id' => $white->id, 'sale_price' => '500.01']);
        $expensive->variants()->create(['size' => '40/41', 'stock_qty' => 5]);
        $wrongSize = $this->product('Halluci іншого розміру', ['category_id' => $category->id, 'color_id' => $white->id]);
        $wrongSize->variants()->create(['size' => '40', 'stock_qty' => 7]);

        $search = app(CatalogSearch::class);
        $filters = ['category' => 'домашні капці', 'color' => 'білі', 'size' => '40/41', 'max_price' => 500];
        $expected = ['product_ids' => array_slice($matches, 0, 8), 'has_more' => true];
        $this->assertSame($expected, $search->search('Halluci', $filters));
        $this->assertSame($expected, $search->search('', $filters));
        $this->assertSame($expected, $search->search('Білі кімнатні тапочки 40/41 до 500 грн'));
        $this->assertSame($wrongSize->id, $search->search('Halluci', array_replace($filters, ['size' => '40']))['product_ids'][0]);
        $this->assertSame($matches[0], $search->search('Устілка 26 см', [], [$matches[0]])['product_ids'][0]);
        $this->assertSame($expensive->id, $search->search('Які є по 500,01 грн?')['product_ids'][0]);
    }

    public function test_single_size_finds_a_paired_label_and_keeps_pair_requests_exact(): void
    {
        $product = $this->product('Капці Мрія', ['sku' => '10007']);
        $product->variants()->create(['size' => '38/39 (25 см)', 'stock_qty' => 2]);
        $search = app(CatalogSearch::class);

        $this->assertSame([$product->id], $search->search('10007')['product_ids']);
        $this->assertSame([$product->id], $search->search('артикул «10007»')['product_ids']);
        $this->assertSame([$product->id], $search->search('Капці Мрія, розмір 38')['product_ids']);
        $this->assertSame([$product->id], $search->search('Капці Мрія', ['size' => '38/39'])['product_ids']);
        $this->assertSame([], $search->search('Капці Мрія', ['size' => '39/40'])['product_ids']);
        $this->assertSame([], $search->search('38')['product_ids']);
    }

    private function product(string $title, array $attributes = []): Product
    {
        return Product::create($attributes + [
            'title' => $title,
            'currency' => 'UAH',
            'sale_price' => '399.50',
            'is_active' => true,
            'stock_qty' => 2,
        ]);
    }
}
