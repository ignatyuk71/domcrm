<?php

namespace Tests\Feature\Inbox;

use App\Models\{AiPhoto, AiPhotoGroup, AiSetting, Color, Product};
use App\Services\Ai\Gpt\CatalogBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class GptCatalogCardsTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        File::delete($this->files);
        parent::tearDown();
    }

    public function test_cards_respect_catalog_mode_and_keep_candidate_order(): void
    {
        $black = Product::create(['title' => 'Чорні капці', 'is_active' => true]);
        $gray = Product::create(['title' => 'Сірі капці', 'is_active' => true]);
        $outside = Product::create(['title' => 'Поза вітриною', 'is_active' => true]);
        $inactive = Product::create(['title' => 'Неактивний', 'is_active' => false]);
        $line = AiPhotoGroup::create(['name' => 'Домашні']);
        $line->products()->attach([$black->id, $gray->id, $inactive->id]);
        $catalog = app(CatalogBuilder::class);
        $requested = [$outside->id, $gray->id, $black->id, $gray->id, $inactive->id, PHP_INT_MAX];

        $this->assertSame([$outside->id, $gray->id, $black->id], array_column($catalog->candidateCards($requested), 'id'));

        AiSetting::global()->update(['catalog_mode' => 'showcase']);

        $this->assertSame([$gray->id, $black->id], array_column($catalog->candidateCards($requested), 'id'));
        $this->assertNull($catalog->productCard($outside->id));
        $this->assertNull($catalog->productCard($inactive->id));
    }

    public function test_exact_cards_only_expose_tagged_media_and_keep_live_sizes_and_line_descriptions(): void
    {
        $color = Color::create(['name' => 'Чорний']);
        $black = Product::create(['title' => 'Чорні капці', 'sku' => 'FIXTURE-38', 'currency' => 'UAH',
            'sale_price' => '399.50', 'is_active' => true, 'stock_qty' => 10, 'color_id' => $color->id, 'description' => 'Штучне хутро']);
        $black->variants()->createMany([
            ['size' => '38/39', 'sku' => 'FIXTURE-38-39', 'stock_qty' => 2, 'is_active' => true],
            ['size' => '40/41', 'stock_qty' => 0, 'is_active' => true],
            ['size' => '36/37', 'stock_qty' => 4, 'is_active' => false],
        ]);
        $gray = Product::create(['title' => 'Сірі капці', 'is_active' => true]);
        $white = Product::create(['title' => 'Білі капці', 'is_active' => true]);
        $primary = AiPhotoGroup::create(['name' => 'Домашні', 'ai_description' => 'М’яка підошва', 'sort_order' => 1]);
        $secondary = AiPhotoGroup::create(['name' => 'Домашні з бортиком', 'ai_description' => 'Бортик 8 мм', 'sort_order' => 2]);
        $primary->products()->attach([$black->id, $gray->id, $white->id]);
        $secondary->products()->attach([$black->id]);
        $photo = $this->photo($primary, [$black->id]);
        $collage = $this->photo($primary, [$gray->id, $white->id]);
        $guide = $this->photo($secondary, [$black->id], AiPhoto::PURPOSE_SIZE_GUIDE);

        $catalog = app(CatalogBuilder::class);
        [$blackCard, $grayCard] = $catalog->candidateCards([$black->id, $gray->id]);

        $this->assertSame([$photo->id], $blackCard['фото']);
        $this->assertSame([$guide->id], $blackCard['пояснення_розміру']);
        $this->assertNull($blackCard['колаж']);
        $this->assertNull($blackCard['колажі_групи']);
        $this->assertSame($collage->id, $grayCard['колаж']);
        $this->assertSame($collage->id, $catalog->photoInfoFor([$black->id])[$black->id]['колаж']);
        $this->assertSame('FIXTURE-38', $blackCard['sku']);
        $this->assertSame('Чорний', $blackCard['колір']);
        $this->assertSame('399,50 грн', $blackCard['ціна']);
        $this->assertSame('38/39', $blackCard['розміри_в_наявності']);
        $this->assertSame(['М’яка підошва', 'Бортик 8 мм'], array_column($blackCard['лінійки'], 'опис'));

        $full = $catalog->productCard($black->id);
        $this->assertSame('Штучне хутро', $full['опис']);
        $this->assertSame([
            ['розмір' => '38/39', 'sku' => 'FIXTURE-38-39', 'залишок' => 2, 'наявність' => 'є'],
            ['розмір' => '40/41', 'sku' => null, 'залишок' => 0, 'наявність' => 'немає'],
        ], $full['розміри']);
        $this->assertSame([$guide->id], $full['пояснення_розміру']);
    }

    private function photo(AiPhotoGroup $group, array $productIds, string $purpose = AiPhoto::PURPOSE_PRODUCT): AiPhoto
    {
        File::ensureDirectoryExists(public_path('ai-gallery'));
        $path = 'ai-gallery/'.Str::uuid().'.png';
        $this->files[] = public_path($path);
        File::put(public_path($path), UploadedFile::fake()->image('photo.png', 8, 8)->get());
        $photo = $group->photos()->create(['path' => $path, 'purpose' => $purpose]);
        $photo->products()->attach($productIds);

        return $photo;
    }
}
