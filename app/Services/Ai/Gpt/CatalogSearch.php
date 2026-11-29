<?php

namespace App\Services\Ai\Gpt;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

final class CatalogSearch
{
    private const LIMIT = 8;

    private const PURPOSES = ['домашн', 'вуличн', 'дитяч'];

    private const COLORS = ['чорн', 'біл', 'сір', 'рожев', 'беж', 'коричнев', 'червон', 'син', 'зелен', 'жовт', 'фіолетов'];

    private const WORDS = [
        'домашн' => 'домашн|кімнатн|хатн',
        'вуличн' => 'вуличн|уличн',
        'дитяч' => 'дитяч|детск',
        'хутр' => 'хутр|пухнаст|пушист|ворсист|мохнат|мех',
        'капц' => 'капц|капець|тапк|тапоч',
        'чорн' => 'чорн|черн|чёрн',
        'біл' => 'біл|бел',
        'сір' => 'сір|сер',
        'рожев' => 'рожев|розов',
        'беж' => 'беж',
        'коричнев' => 'коричнев',
        'червон' => 'червон|красн',
        'син' => 'син',
        'зелен' => 'зелен',
        'жовт' => 'жовт|желт|жёлт',
        'фіолетов' => 'фіолетов|фиолетов',
        'halluci' => 'halluci|халучі|халучи|халлучі|халлучи',
    ];

    public function __construct(private CatalogBuilder $catalog) {}

    public function search(string $query, array $filters = [], array $contextIds = []): array
    {
        $lines = preg_split('/\R/u', mb_substr(trim($query), 0, 1000), 8, PREG_SPLIT_NO_EMPTY) ?: [];
        $contextIds = array_slice(array_values(array_filter($contextIds, fn ($id) => is_int($id) && $id > 0)), 0, self::LIMIT);
        $category = $this->terms((string) ($filters['category'] ?? ''));
        $color = $this->terms((string) ($filters['color'] ?? ''));
        $size = $this->sizeKey((string) ($filters['size'] ?? ''));
        $maxPrice = $filters['max_price'] ?? null;
        if ((! $lines && ! $contextIds && ! $category && ! $color && $size === '' && $maxPrice === null)
            || ($maxPrice !== null && (! is_numeric($maxPrice) || ! is_finite((float) $maxPrice) || $maxPrice < 0))) {
            return ['product_ids' => [], 'has_more' => false];
        }

        $products = $this->catalog->eligibleProducts()
            ->select(['id', 'title', 'sku', 'category_id', 'color_id', 'sale_price', 'currency', 'stock_qty'])
            ->withCount('variants')
            ->with(['category:id,name', 'color:id,name', 'variants' => fn ($query) => $query
                ->where('is_active', true)->select(['id', 'product_id', 'size', 'sku', 'stock_qty'])])
            ->get();
        $groups = DB::table('ai_photo_group_product as link')
            ->join('ai_photo_groups as groups', 'groups.id', '=', 'link.ai_photo_group_id')
            ->whereIntegerInRaw('link.product_id', $products->modelKeys())
            ->get(['link.product_id', 'groups.id as group_id', 'groups.name'])->groupBy('product_id');

        // Нові уточнення мають першість. Старий SKU може уточнити коротку репліку з кольором чи розміром.
        $line = trim(array_shift($lines) ?? '');
        if (preg_match('/(?:^|\s)не\s.+?,\s*а\s+(.+)$/iu', $line, $correction)) {
            $line = $correction[1];
        }
        $latestTerms = $terms = $this->terms($line);
        $aspects = [...self::COLORS, 'капц', 'хутр'];
        $exact = $this->exactIds($line, $products);
        $exactRequired = $exact !== [] || $this->explicitIdentifier($line);
        $canUseContext = ! $exactRequired && ! array_diff($latestTerms, $aspects);
        if ($canUseContext) {
            foreach ($lines as $older) {
                $olderExact = $this->exactIds($older, $products);
                $olderTerms = $this->terms($older);
                if ($olderExact || array_diff($olderTerms, $aspects)) {
                    $exact = $olderExact;
                    $terms = array_values(array_unique([...$terms, ...$olderTerms]));
                    break;
                }
            }
        }

        $purposes = array_intersect($category ?: ($exactRequired ? [] : $terms), self::PURPOSES);
        $categoryWordsRequired = array_diff($category, [...self::PURPOSES, 'капц']);
        $color = $color ?: array_intersect($latestTerms, self::COLORS);
        if ($size === '' && preg_match('~(?<![\d.,])(\d{2}\s*[/–—-]\s*\d{2})(?![\d.,/]|\s*(?:см|cm))~iu', $line, $pair)) {
            $size = $this->sizeKey($pair[1]);
        }
        if ($size === '' && preg_match('~(?<!\p{L})розмір\p{L}*\h+(\d{2})(?![\d.,/]|\h*(?:см|cm))~iu', $line, $number)) {
            $size = $number[1];
        }
        if ($maxPrice === null && ! $exactRequired
            && preg_match('~(?<!\p{L})(?:до|не більше)\h+(\d{2,6}(?:[.,]\d{1,2})?)(?![\d.,/]|\h*(?:см|cm))(?:\h*(грн|₴))?~iu', $line, $budget)
            && (strlen($budget[1]) >= 3 || isset($budget[2]))) {
            $maxPrice = str_replace(',', '.', $budget[1]);
        }
        $exactPrice = ! $exactRequired
            && preg_match('~(?<!\p{L})по\h+(\d{2,6}(?:[.,]\d{1,2})?)\h*(?:грн|₴)~iu', $line, $price)
            ? str_replace(',', '.', $price[1]) : null;

        // Уточнення розміру для вже визначеної моделі не потребує підбору інших товарів.
        $contextOnly = $canUseContext && $latestTerms === [] && ! $category && ! $color
            && $maxPrice === null && $exactPrice === null ? ($exact ?: $contextIds) : [];
        $lineIds = $canUseContext && ! $category && ($color || $size !== '') ? ($exact ?: $contextIds) : [];
        $contextGroupIds = collect($lineIds)
            ->flatMap(fn ($id) => $groups->get($id, collect())->pluck('group_id'))
            ->unique()->all();
        $results = [];
        foreach ($products as $product) {
            if ($contextOnly && ! in_array($product->id, $contextOnly, true)) {
                continue;
            }
            $title = $this->terms($product->title);
            $categoryTerms = $this->terms($product->category?->name ?? '');
            $memberships = $groups->get($product->id, collect());
            $groupTerms = $this->terms($memberships->pluck('name')->implode(' '));
            $sameLine = $contextGroupIds && $memberships->contains(fn ($group) => in_array($group->group_id, $contextGroupIds, true));
            $colorTerms = $this->terms($product->color?->name ?? $product->title);
            $isExact = in_array($product->id, $exact, true);
            $variants = $size === '' ? $product->variants
                : $product->variants->filter(fn ($variant) => $this->matchesSize((string) $variant->size, $size));
            $stock = $variants->contains(fn ($variant) => $variant->stock_qty > 0)
                || ($size === '' && $product->variants_count === 0 && $product->stock_qty > 0);
            $categoryWords = array_unique([...$categoryTerms, ...$groupTerms, ...$title]);
            $productPurposes = array_intersect($categoryTerms, self::PURPOSES)
                ?: array_intersect(array_unique([...$groupTerms, ...$title]), self::PURPOSES);

            if (($exactRequired && ! $isExact)
                || ($purposes && ! array_intersect($purposes, $productPurposes))
                || array_diff($categoryWordsRequired, $categoryWords)
                || (! $exactRequired && $color && ! array_intersect($color, $colorTerms))
                || (! $exactRequired && ! $contextOnly && $size !== '' && $variants->isEmpty())
                || ($maxPrice !== null && ($product->currency !== 'UAH' || $product->sale_price <= 0 || $product->sale_price > $maxPrice))
                || ($exactPrice !== null && ($product->currency !== 'UAH' || $product->sale_price != $exactPrice))) {
                continue;
            }

            $vocabulary = array_unique([...$title, ...$categoryTerms, ...$groupTerms, ...$colorTerms]);
            $matches = array_intersect($terms, $vocabulary);
            $inContext = $canUseContext && in_array($product->id, $contextIds, true);
            $relevant = $matches !== [] || $isExact || $sameLine || $inContext;
            $filteredBrowse = ($category || $color || $size !== '' || $maxPrice !== null || $exactPrice !== null)
                && ($terms === [] || ! array_diff($terms, [...$aspects, ...self::PURPOSES]));
            if (! $relevant && ! $filteredBrowse) {
                continue;
            }

            $results[] = [
                'id' => $product->id,
                'score' => ($isExact ? 1000 : 0) + ($sameLine ? 64 : 0) + count($matches) * 16
                    + count(array_intersect($terms, $title)) * 3 + count(array_intersect($terms, $groupTerms)) * 2
                    + ($inContext ? 4 : 0) + ($stock ? 1 : 0)
                    + ($size !== '' && $variants->contains(fn ($variant) => $this->sizeKey((string) $variant->size) === $size) ? 2 : 0),
            ];
        }

        usort($results, fn ($left, $right) => ($right['score'] <=> $left['score']) ?: ($left['id'] <=> $right['id']));

        return ['product_ids' => array_slice(array_column($results, 'id'), 0, self::LIMIT), 'has_more' => count($results) > self::LIMIT];
    }

    /** Коротке число може бути розміром, тоді як довгий окремий номер часто є SKU. */
    private function exactIds(string $line, iterable $products): array
    {
        preg_match_all('/(?<![\p{L}\p{N}])#([1-9]\d{0,17})(?![\p{L}\p{N}\/-])/u', $line, $references);
        $ids = array_map('intval', $references[1]);
        $query = $this->identifier($line);
        $marked = $this->markedSkus($query);
        foreach ($products as $product) {
            foreach ([$product->sku, ...$product->variants->pluck('sku')->all()] as $sku) {
                $sku = $this->identifier((string) $sku);
                if ($sku === '') {
                    continue;
                }

                $matchInText = preg_match('/\p{L}/u', $sku) && ($query === $sku
                    || (preg_match('/\p{N}/u', $sku)
                        && preg_match('~(?<![\p{L}\p{N}#_/\-])' . preg_quote($sku, '~') . '(?![\p{L}\p{N}_/\-])~u', $query)));
                if (in_array($sku, $marked, true) || $matchInText || ($query === $sku && strlen($sku) >= 4 && ctype_digit($sku))) {
                    $ids[] = $product->id;
                    break;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function explicitIdentifier(string $line): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])#\d/u', $line) === 1
            || $this->markedSkus($this->identifier($line)) !== [];
    }

    private function markedSkus(string $query): array
    {
        preg_match_all('~(?<![\p{L}\p{N}])(?:sku|арт(?:икул\p{L}*|\.))[\h:№#«“"\x27\x60\-]+([\p{L}\p{N}][\p{L}\p{N}_./\-]*)~u', $query, $matches);

        return array_values(array_diff(array_map(fn ($sku) => rtrim($sku, '.'), $matches[1]), ['не', 'невідомий']));
    }

    private function terms(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/(?:для (?:дому|дома|хати|квартири)|по дому)/u', ' домашні ', $text);
        $text = preg_replace('/(?:(?:для|на) (?:вулиц\p{L}*|улиц\p{L}*|двір|двору))/u', ' вуличні ', $text);
        $text = preg_replace('/(?:для дитин\p{L}*|на дитин\p{L}*)/u', ' дитячі ', $text);
        preg_match_all('/\p{L}+/u', $text, $words);

        return array_values(array_unique(array_filter(array_map(function (string $word): string {
            if (mb_strlen($word) < 3 || preg_match('/^(?:покаж\p{L}*|підкаж\p{L}*|ціна|ціну|ціни|скільки|кошту\p{L}*|добр\p{L}*|привіт\p{L}*|шука\p{L}*|купити|замовити|обрати|будь|ласка|маєте|можна|хочу|треба|потріб\p{L}*|цікав\p{L}*|варіант\p{L}*|розмір\p{L}*|колір|кольор\p{L}*|артикул\p{L}*|sku|грн|уах|uah|більше|менше|наявн\p{L}*|налич\p{L}*|доступн\p{L}*|зараз|остал\p{L}*|устіл\p{L}*|стоп\p{L}*|тоді|тепер|краще|такі|такої|такого|ось|оці|цей|також|який|яка|які|мені|вас|вам|цього|цьому)$/u', $word)) {
                return '';
            }
            foreach (self::WORDS as $key => $stems) {
                if (preg_match('/^(?:' . $stems . ')\p{L}*$/u', $word)) {
                    return $key;
                }
            }

            return $word;
        }, $words[0]))));
    }

    private function sizeKey(string $text): string
    {
        $key = preg_replace('/\h*\(\d{1,2}(?:[.,]\d{1,2})?\h*(?:см|cm)\)$/u', '', $this->identifier($text));

        return preg_replace('/^(\d{2})-(\d{2})$/', '$1/$2', $key);
    }

    private function matchesSize(string $variant, string $requested): bool
    {
        $key = $this->sizeKey($variant);

        return $key === $requested || (preg_match('/^\d{2}$/D', $requested)
            && preg_match('~^\d{2}/\d{2}$~D', $key) && in_array($requested, explode('/', $key), true));
    }

    private function identifier(string $text): string
    {
        $text = str_replace(['–', '—', '‑'], '-', mb_strtolower(trim($text)));

        return preg_replace('~\h*([/-])\h*~u', '$1', $text);
    }
}
