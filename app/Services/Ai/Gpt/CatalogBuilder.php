<?php

namespace App\Services\Ai\Gpt;

use App\Models\AiPhotoGroup;
use App\Models\AiSetting;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * Побудова каталогу-вітрини для системного промпта та безпечних карток товару.
 * Незалежна реалізація робочого каналу GPT. Цифри завжди з бази, службові слова чистить TextScrubber.
 */
class CatalogBuilder
{
    public function __construct(private TextScrubber $scrubber, private \App\Services\Ai\Gpt\CatalogReader $reader)
    {
    }

    private function scrub(?string $text): ?string
    {
        return $this->scrubber->scrub($text);
    }

    public function eligibleProducts(): Builder
    {
        return Product::query()->where('products.is_active', true)
            ->when($this->showcaseOnly(), fn (Builder $query) => $query->whereExists(fn ($membership) => $membership
                ->selectRaw('1')->from('ai_photo_group_product as catalog_membership')
                ->whereColumn('catalog_membership.product_id', 'products.id')));
    }

    private function showcaseOnly(): bool
    {
        return AiSetting::query()->whereNull('ai_settings.meta_connection_id')->value('ai_settings.catalog_mode') === 'showcase';
    }

    /** Стислі картки в порядку пошуку. */
    public function candidateCards(array $productIds): array
    {
        return $this->cards($productIds);
    }

    /** Повна картка для точного запиту про товар, розмір чи залишок. */
    public function productCard(int $productId): ?array
    {
        return $this->cards([$productId], includeDetails: true)[0] ?? null;
    }

    private function cards(array $productIds, bool $includeDetails = false): array
    {
        $productIds = array_unique(array_filter($productIds, fn ($id) => is_int($id) && $id > 0));
        if ($productIds === []) return [];

        $columns = ['products.id', 'products.title', 'products.category_id', 'products.color_id', 'products.sku',
            'products.sale_price', 'products.currency', 'products.stock_qty'];
        $variantColumns = ['id', 'product_id', 'size', 'stock_qty', 'is_active'];
        if ($includeDetails) {
            $columns[] = 'products.description';
            $variantColumns[] = 'sku';
        }

        $products = $this->eligibleProducts()->whereIn('products.id', $productIds)->select($columns)->withCount('variants')
            ->with(['category:id,name', 'color:id,name', 'variants' => fn ($query) => $query->where('product_variants.is_active', true)
                ->select($variantColumns)->orderBy('product_variants.id')])->get()->keyBy('id');
        $photoInfo = $this->photoInfoFor($products->keys()->all(), exactCollage: true);
        $cards = [];

        foreach ($productIds as $productId) {
            $product = $products->get($productId);
            if ($product === null) continue;

            $card = $this->productSummary($product, $photoInfo);
            if ($product->currency !== null && $product->currency !== 'UAH') $card['ціна'] = 'ціну уточнюйте';
            $card['лінійки'] = $photoInfo[$productId]['лінійки'] ?? [];
            if ($includeDetails) {
                $card['опис'] = $this->scrub($product->description ?: null);
                $card['розміри'] = $product->variants->map(fn ($variant) => [
                    'розмір' => $variant->size, 'sku' => $variant->sku, 'залишок' => (int) $variant->stock_qty,
                    'наявність' => $variant->stock_qty > 0 ? 'є' : 'немає',
                ])->values()->all();
            }
            $cards[] = $card;
        }

        return $cards;
    }

    /**
     * Повний каталог для системного промпта, структурований по ЛІНІЯХ (вітрина):
     * заголовок лінії → «Від магазину» (знання продавчині з ai_description) →
     * кольори лінії з живими цінами/розмірами/фото. Товари поза лініями — внизу
     * блоком «ІНШІ ТОВАРИ». Цифри завжди з бази, слова — від власника.
     */
    public function buildCatalog(): string
    {
        $products = Product::query()
            ->where('is_active', true)
            ->withCount('variants')
            ->with(['category:id,name', 'color:id,name', 'variants' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('category_id')
            ->orderBy('title')
            ->limit(300)
            ->get()
            ->keyBy('id');

        if ($products->isEmpty()) {
            return '(каталог порожній)';
        }

        $photoInfo = $this->photoInfoFor($products->keys()->all());

        $line = function (Product $p) use ($photoInfo): string {
            $sizes = $p->variants->filter(fn ($v) => $v->stock_qty > 0)->pluck('size')->implode(',');
            $i = $photoInfo[$p->id] ?? [];
            $available = $p->variants->contains(fn ($variant) => $variant->stock_qty > 0)
                || ($p->variants_count === 0 && $p->stock_qty > 0);

            $parts = array_filter([
                '#' . $p->id,
                $this->scrub($p->title),
                $this->scrub($p->category?->name),
                $p->color?->name,
                'SKU ' . $p->sku,
                Money::label($p->sale_price),
                $sizes !== '' ? "розміри: {$sizes}" : ($available ? 'є в наявності' : 'НЕМАЄ в наявності'),
                !empty($i['фото']) ? 'фото:[' . implode(',', $i['фото']) . ']' : null,
                !empty($i['колаж']) ? 'колаж:' . $i['колаж'] : null,
                !empty($i['пояснення_розміру']) ? 'фото заміру:[' . implode(',', $i['пояснення_розміру']) . ']' : null,
            ], fn ($x) => $x !== null && $x !== '');

            return implode(' | ', $parts);
        };

        $sections = [];
        $used = [];

        $groups = AiPhotoGroup::with('products:products.id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        foreach ($groups as $g) {
            $ids = $g->products->pluck('id')
                ->filter(fn ($id) => $products->has($id) && !isset($used[$id]))
                ->values();
            if ($ids->isEmpty()) {
                continue;
            }

            $head = '═ ЛІНІЯ: ' . $this->scrub($g->name) . ' ═';
            $collages = array_values(array_unique(array_merge(...array_map(fn ($id) => $photoInfo[$id]['колажі_групи'] ?? [], $ids->all()))));
            if ($collages) {
                $head .= "\nКолажі лінії: [" . implode(',', $collages) . ']';
            }
            if (trim((string) $g->ai_description) !== '') {
                $head .= "\nВід магазину: " . trim((string) $this->scrub($g->ai_description));
            }

            $sections[] = $head . "\n" . $ids->map(fn ($id) => '  ' . $line($products[$id]))->implode("\n");
            foreach ($ids as $id) {
                $used[$id] = true;
            }
        }

        // Жорсткий режим «лише вітрина»: що не розкладено по лініях — того для ШІ не існує.
        if (!$this->showcaseOnly()) {
            $rest = $products->keys()->reject(fn ($id) => isset($used[$id]))->values();
            if ($rest->isNotEmpty()) {
                $sections[] = "═ ІНШІ ТОВАРИ (поза лініями, без опису від магазину) ═\n"
                    . $rest->map(fn ($id) => '  ' . $line($products[$id]))->implode("\n");
            }
        }

        if (empty($sections)) {
            return '(вітрина порожня — додай групи з товарами в Галереї ШІ)';
        }

        return implode("\n\n", $sections);
    }

    /** Безпечний підсумок товару: БЕЗ собівартости, ваги і службових полів. */
    public function productSummary(Product $p, array $photoInfo = []): array
    {
        $inStockSizes = $p->variants
            ->filter(fn ($v) => $v->is_active !== false && $v->stock_qty > 0)
            ->pluck('size')
            ->implode(', ');

        $info = $photoInfo[$p->id] ?? [];

        return [
            'id' => $p->id,
            'назва' => $this->scrub($p->title),
            'sku' => $p->sku,
            'ціна' => Money::label($p->sale_price),
            'категорія' => $this->scrub($p->category?->name),
            'колір' => $p->color?->name,
            'наявність' => ($p->variants->contains(fn ($variant) => $variant->is_active !== false && $variant->stock_qty > 0)
                || ($p->variants_count === 0 && $p->stock_qty > 0)) ? 'є в наявності' : 'немає в наявності',
            'розміри_в_наявності' => $inStockSizes ?: null,
            'група' => $info['група'] ?? null,
            'фото' => $info['фото'] ?? null,
            'колаж' => $info['колаж'] ?? null,
            'колажі_групи' => $info['колажі_групи'] ?? null,
            'пояснення_розміру' => $info['пояснення_розміру'] ?? null,
        ];
    }

    /**
     * Мапа товар → його фото з галереї ШІ: «фото» (де він один),
     * «колаж» (перше спільне фото групи), «група» (назва лінійки).
     */
    public function photoInfoFor(array $productIds, bool $exactCollage = false): array
    {
        if (empty($productIds)) {
            return [];
        }

        $groups = AiPhotoGroup::query()->whereHas('products', fn ($q) => $q->whereIn('products.id', $productIds))
            ->with(['products' => fn ($q) => $q->select('products.id')->whereIn('products.id', $productIds)])
            ->orderBy('sort_order')->orderBy('id')->get();
        $photos = collect($this->reader->photosForGroups($groups->modelKeys(), $exactCollage ? $productIds : []))->groupBy('group_id');
        $memberships = [];
        foreach ($groups as $group) {
            foreach ($group->products as $product) {
                $memberships[$product->id][] = $group;
            }
        }

        $map = [];
        foreach ($memberships as $productId => $lines) {
            $primary = $lines[0];
            $gallery = $exactCollage
                ? collect($lines)->flatMap(fn (AiPhotoGroup $line) => $photos->get($line->id, []))
                : $photos->get($primary->id, collect());
            $tagged = $gallery->filter(fn ($photo) => in_array($productId, $photo['product_ids'], true));
            $taggedCollages = $tagged->where('kind', 'collage');
            $collages = $exactCollage ? $taggedCollages : $gallery->where('kind', 'collage');

            $map[$productId] = ['група' => $this->scrub($primary->name),
                'фото' => $tagged->where('kind', 'product')->pluck('id')->all() ?: null,
                'колаж' => $taggedCollages->first()['id'] ?? $collages->first()['id'] ?? null,
                'колажі_групи' => $collages->pluck('id')->all() ?: null,
                'пояснення_розміру' => $tagged->where('kind', 'size_guide')->pluck('id')->all() ?: null];

            if ($exactCollage) {
                $map[$productId]['лінійки'] = array_map(fn (AiPhotoGroup $line) => [
                    'id' => $line->id, 'назва' => $this->scrub($line->name),
                    'опис' => $this->scrub($line->ai_description ?: null),
                ], $lines);
            }
        }

        return $map;
    }
}
