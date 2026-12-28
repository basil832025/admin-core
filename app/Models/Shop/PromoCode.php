<?php
// app/Models/Shop/PromoCode.php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

class PromoCode extends Model
{
    use SoftDeletes;

    public const GIFT_PRICE = 1.0;

    protected $table = 'bs_shop_promo_codes';

    protected $fillable = [
        'code',
        'discount_type',
        'gift_product_id',
        'percent',
        'amount',
        'is_active',
        'starts_at',
        'ends_at',
        'max_uses',
        'per_client_limit',
        'fulfillment_method',
        'note',
        'rules',
    ];

    protected $casts = [
        'rules' => 'array',
        'discount_type'     => 'string',
        'percent'          => 'decimal:2',
        'amount'           => 'decimal:2',
        'is_active'        => 'boolean',
        'starts_at'        => 'datetime',
        'ends_at'          => 'datetime',
        'max_uses'         => 'integer',
        'per_client_limit' => 'integer',
        'fulfillment_method' => 'string',
    ];

    public function isGift(): bool
    {
        return $this->discount_type === 'gift';
    }

    public function hasGiftTiers(): bool
    {
        return config('project.name') === '3piroga' && $this->isGift() && ! empty($this->rules['gift_tiers']);
    }

    public function meetsMinimum(Order $order, float $programDiscount = 0): bool
    {
        if (config('project.name') !== '3piroga') {
            return true;
        }

        return $this->qualifyingSubtotal($order, $programDiscount) >= (float) ($this->rules['minimum'] ?? 0);
    }

    private function qualifyingSubtotal(Order $order, float $programDiscount): float
    {
        return round($order->items->reject(fn ($item) => $item->excludesPromotions())
            ->sum(fn ($item) => (float) $item->unit_price * (int) $item->qty) - $programDiscount, 2);
    }

    public function tierGift(Order $order, float $programDiscount = 0): ?array
    {
        if (! $this->hasGiftTiers() || ! $this->matchesFulfillmentMethod($order)) {
            return null;
        }

        $subtotal = $this->qualifyingSubtotal($order, $programDiscount);
        $tier = collect($this->rules['gift_tiers'])->sortByDesc(fn ($tier) => (float) $tier['minimum'])
            ->first(fn ($tier) => $subtotal >= (float) $tier['minimum']);
        if (! $tier) {
            return null;
        }

        $categoryIds = array_map('intval', $tier['categories'] ?? []);
        $valueIds = array_map('intval', $tier['values'] ?? []);
        $values = CharacteristicValue::whereKey($valueIds)->pluck('characteristic_id', 'id')->all();
        $productId = (int) ($tier['product_id'] ?? 0);

        $order->loadMissing(['items.product.parent.categories', 'items.product.parent.mainCategory',
            'items.product.categories', 'items.product.mainCategory', 'items.product.attributeValues']);

        $item = $order->items
            ->filter(fn ($item) => $item->product && ! $item->excludesPromotions() && $item->qty > 0
                && (float) $item->unit_price > self::GIFT_PRICE
                && (! $productId || (int) $item->product_id === $productId)
                && $this->itemMatchesConfiguredScope($item, [], $categoryIds, $valueIds, [], true, $values))
            ->sortBy(fn ($item) => (float) $item->unit_price)
            ->first();

        $product = $item?->product;
        if (! $product && $productId) {
            $candidate = Product::active()->find($productId);
            if ($candidate) {
                $row = new OrderItem(['product_id' => $productId]);
                $row->setRelation('product', $candidate);
                if ($this->itemMatchesConfiguredScope($row, [], $categoryIds, $valueIds, [], true, $values)) {
                    $product = $candidate;
                }
            }
        }

        return ['item' => $item, 'product' => $product];
    }

    public function giftProduct(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Product::class, 'gift_product_id');
    }

    public function availableGift(): ?Product
    {
        return $this->isGift() && ! $this->hasGiftTiers() ? $this->giftProduct()->active()->first() : null;
    }

    public function giftChoices()
    {
        return Product::active()->whereKey(array_map('intval', $this->rules['gift_choices'] ?? []))->get();
    }

    public function isPersonalGift(): bool
    {
        return config('project.name') === '3piroga' && $this->isGift() && ($this->rules['audience'] ?? null) === 'phone';
    }

    public function giftUnitPrice(): float
    {
        return $this->isPersonalGift() && ! $this->hasGiftTiers() ? 0.0 : self::GIFT_PRICE;
    }

    public function checkoutGift(?int $clientId, Order|string $fulfillment): ?Product
    {
        if (! $this->isGift() || ! $this->canApplyForClient($clientId) || ! $this->matchesFulfillmentMethod($fulfillment)) {
            return null;
        }

        if ($fulfillment instanceof Order) {
            if (! $this->meetsMinimum($fulfillment)) {
                return null;
            }

            return $this->hasGiftTiers() ? $this->tierGift($fulfillment)['product'] ?? null : $this->availableGift();
        }

        return $this->availableGift();
    }

    public function matchesFulfillmentMethod(Order|string|null $orderOrMethod): bool
    {
        $required = $this->fulfillment_method ?: null;

        if (! in_array($required, ['delivery', 'pickup'], true)) {
            return true;
        }

        if ($orderOrMethod instanceof Order) {
            $method = $orderOrMethod->shipping_method
                ?: ($orderOrMethod->self_pickup ? 'pickup' : 'delivery');
        } else {
            $method = $orderOrMethod ?: null;
        }

        return $method === $required;
    }

    /* ------------ Mutators / Helpers ------------ */
    /**
     * Считаем сумму промокода как % от суммы ТОЛЬКО подходящих позиций.
     * Возвращаем ОТРИЦАТЕЛЬНОЕ число.
     */
    /* ----------- расчёт суммы промокода ----------- */

    /**
     * % от суммы ТОЛЬКО подходящих позиций.
     * Возвращает ОТРИЦАТЕЛЬНОЕ число.
     */
    public function calculateAmountForOrder(Order $order): float
    {
        return -round(array_sum($this->calculateDiscountMapForOrder($order)), 2);
    }

    /**
     * @return array<string,float> Positive discount amount by order item key.
     */
    public function calculateDiscountMapForOrder(Order $order): array
    {
        if ($this->isGift() || ! $this->matchesFulfillmentMethod($order)) {
            return [];
        }

        $ids = function ($rel) {
            $tbl = $rel->getRelated()->getTable();
            return $rel->select("$tbl.id")->pluck("$tbl.id")->map(fn($v)=>(int)$v)->all();
        };

        $productIds = $ids($this->products());
        $categoryIds = $ids($this->categories());
        $combineFilters = config('project.name') === '3piroga';
        $valueCharacteristics = $combineFilters
            ? $this->characteristicValues()->get()->pluck('characteristic_id', 'id')->all()
            : [];
        $valueIdsReq = $combineFilters ? array_keys($valueCharacteristics) : $ids($this->characteristicValues());
        $charIdsReq = $ids($this->characteristics());

        $order->loadMissing([
            'items.product.parent',
            'items.product.categories',
            'items.product.mainCategory',
            'items.product.parent.categories',
            'items.product.parent.mainCategory',
        ]);

        if (method_exists(Product::class, 'attributeValues')) {
            $order->loadMissing(['items.product.attributeValues']);
        }

        $eligible = [];
        $eligibleSubtotal = 0.0;

        $unitLimit = config('project.name') === '3piroga' ? (int) ($this->rules['item_limit'] ?? 0) : 0;
        $rows = $unitLimit > 0 ? $order->items->sortBy(fn ($row) => (float) $row->unit_price) : $order->items;
        foreach ($rows as $index => $row) {
            $product = $row->product;

            if (! $product || $row->excludesPromotions() || $product->excludedFromPromotions()
                || (config('project.name') === '3piroga' && ! empty($this->rules['exclude_discounted'])
                    && (float) $product->old_price > (float) $row->unit_price)) {
                continue;
            }

            if (! $this->itemMatchesConfiguredScope($row, $productIds, $categoryIds, $valueIdsReq, $charIdsReq, $combineFilters, $valueCharacteristics)) {
                continue;
            }

            $quantity = $unitLimit > 0 ? min((int) $row->qty, $unitLimit) : (int) $row->qty;
            $subtotal = (float) $row->unit_price * $quantity;
            if ($subtotal <= 0) {
                continue;
            }

            $key = self::discountMapKey($row, (int) $index);
            $eligible[$key] = $subtotal;
            $eligibleSubtotal += $subtotal;
            if ($unitLimit > 0) {
                $unitLimit -= $quantity;
                if ($unitLimit === 0) {
                    break;
                }
            }
        }

        if ($eligibleSubtotal <= 0) {
            return [];
        }

        if ($this->discount_type === 'fixed') {
            $amount = min((float) ($this->amount ?? 0), $eligibleSubtotal);
            if ($amount <= 0) {
                return [];
            }

            return $this->allocateFixedDiscountMap($eligible, $amount);
        }

        $percent = (float) ($this->percent ?? 0);
        if ($percent <= 0) {
            return [];
        }

        $map = [];
        foreach ($eligible as $key => $subtotal) {
            $discount = round($subtotal * ($percent / 100), 2);
            if ($discount > 0) {
                $map[$key] = $discount;
            }
        }

        return $map;
    }

    public static function discountMapKey($item, int $index): string
    {
        $id = (int) ($item->id ?? 0);

        return $id > 0 ? 'id:' . $id : 'idx:' . $index;
    }

    protected function itemMatchesConfiguredScope($row, array $productIds, array $categoryIds, array $valueIdsReq, array $charIdsReq, bool $combineFilters, array $valueCharacteristics): bool
    {
        $product = $row->product;
        $matches = ! ($productIds || $categoryIds || $valueIdsReq || $charIdsReq);

        if ($productIds) {
            $matches = $this->productMatchesScope($product, $productIds);
            if ($combineFilters && ! $matches) {
                return false;
            }
        }

        if ($categoryIds && ($combineFilters || ! $matches)) {
            $matches = (bool) array_intersect($categoryIds, $this->resolveProductCategoryIds($product));
            if ($combineFilters && ! $matches) {
                return false;
            }
        }

        if (($combineFilters || ! $matches) && ($valueIdsReq || $charIdsReq)) {
            $prodValueIds = [];
            $prodCharIds = [];

            if (method_exists($product, 'attributeValues')) {
                $vals = $product->attributeValues ?? collect();
                $prodValueIds = $vals->pluck('id')->map(fn($v)=>(int)$v)->all();
                $characteristicPath = $combineFilters ? 'characteristic_id' : 'pivot.attribute_id';
                $prodCharIds = $vals->pluck($characteristicPath)->filter()->map(fn($v)=>(int)$v)->all();
                if (!$prodCharIds && $vals->first()?->attribute_id) {
                    $prodCharIds = $vals->pluck('attribute_id')->map(fn($v)=>(int)$v)->all();
                }
            }

            [$metaValueIds, $metaCharIds] = $this->extractMetaIdsStrict($row, $valueIdsReq, $charIdsReq, ! $combineFilters);

            $allValueIds = array_values(array_unique(array_merge($prodValueIds, $metaValueIds)));
            $allCharIds = array_values(array_unique(array_merge($prodCharIds, $metaCharIds)));

            $matchedValueIds = array_intersect($valueIdsReq, $allValueIds);
            if ($combineFilters) {
                foreach ($matchedValueIds as $valueId) {
                    $allCharIds[] = (int) $valueCharacteristics[$valueId];
                }

                $requiredValueGroups = array_unique(array_intersect_key($valueCharacteristics, array_flip($valueIdsReq)));
                $matchedValueGroups = array_unique(array_intersect_key($valueCharacteristics, array_flip($matchedValueIds)));

                return ! array_diff($requiredValueGroups, $matchedValueGroups)
                    && (! $valueIdsReq || $matchedValueIds)
                    && (! $charIdsReq || array_intersect($charIdsReq, $allCharIds));
            }

            return (bool) ($matchedValueIds || array_intersect($charIdsReq, $allCharIds));
        }

        return $matches;
    }

    /**
     * @param array<string,float> $subtotals
     * @return array<string,float>
     */
    protected function allocateFixedDiscountMap(array $subtotals, float $amount): array
    {
        $total = array_sum($subtotals);
        if ($total <= 0 || $amount <= 0) {
            return [];
        }

        $map = [];
        $remaining = round($amount, 2);
        $keys = array_keys($subtotals);
        $lastKey = end($keys);

        foreach ($subtotals as $key => $subtotal) {
            $discount = ($key === $lastKey)
                ? $remaining
                : round($amount * ($subtotal / $total), 2);

            $discount = min($discount, $remaining, $subtotal);
            $remaining = round($remaining - $discount, 2);

            if ($discount > 0) {
                $map[$key] = $discount;
            }
        }

        return $map;
    }
    protected function calculateEligibleSubtotalForOrder(Order $order): float
    {

        // квалифицированный pluck, чтобы не было "id is ambiguous"
        $ids = function ($rel) {
            $tbl = $rel->getRelated()->getTable();
            return $rel->select("$tbl.id")->pluck("$tbl.id")->map(fn($v)=>(int)$v)->all();
        };

        $productIds   = $ids($this->products());
        $categoryIds  = $ids($this->categories());
        $valueIdsReq  = $ids($this->characteristicValues()); // characteristic_value_id
        $charIdsReq   = $ids($this->characteristics());      // characteristic_id

        $filtersOn = (bool) ($productIds || $categoryIds || $valueIdsReq || $charIdsReq);

        // подгружаем, что есть (attributeValues может отсутствовать)
        $order->loadMissing([
            'items.product.parent',
            'items.product.categories',
            'items.product.mainCategory',
            'items.product.parent.categories',
            'items.product.parent.mainCategory',
        ]);
        if (method_exists(Product::class, 'attributeValues')) {
            $order->loadMissing(['items.product.attributeValues']);
        }

        $eligible = 0.0;

        foreach ($order->items as $row) {
            $product = $row->product;

            if (! $product || $row->excludesPromotions()) continue;

            if ($product->excludedFromPromotions()) {
                continue;
            }

            $matches = ! $filtersOn; // без фильтров — подходит всё

            // ТОВАР
            if (!$matches && $productIds && $this->productMatchesScope($product, $productIds)) {
                $matches = true;
            }

            // КАТЕГОРИИ
            if (!$matches && $categoryIds) {
                $prodCatIds = $this->resolveProductCategoryIds($product);
                if (array_intersect($categoryIds, $prodCatIds)) $matches = true;
            }

            // ХАРАКТЕРИСТИКИ / ЗНАЧЕНИЯ
            if (!$matches && ($valueIdsReq || $charIdsReq)) {
                $prodValueIds = [];
                $prodCharIds  = [];

                if (method_exists($product, 'attributeValues')) {

                    $vals = $product->attributeValues ?? collect();
                  //  dump($vals,$matches,$valueIdsReq,$charIdsReq,$product);
                    $prodValueIds = $vals->pluck('id')->map(fn($v)=>(int)$v)->all();
                    $prodCharIds  = $vals->pluck('pivot.attribute_id')->filter()->map(fn($v)=>(int)$v)->all();
                    if (!$prodCharIds && $vals->first()?->attribute_id) {
                        $prodCharIds = $vals->pluck('attribute_id')->map(fn($v)=>(int)$v)->all();
                    }
                }

                // мета строки: берём только те id, которые входят в разрешённые множества
                [$metaValueIds, $metaCharIds] = $this->extractMetaIdsStrict($row, $valueIdsReq, $charIdsReq);

                $allValueIds = array_values(array_unique(array_merge($prodValueIds, $metaValueIds)));
                $allCharIds  = array_values(array_unique(array_merge($prodCharIds,  $metaCharIds)));

                if ($valueIdsReq && array_intersect($valueIdsReq, $allValueIds)) $matches = true;
                if (!$matches && $charIdsReq && array_intersect($charIdsReq, $allCharIds)) $matches = true;
            }

            if ($matches) {
                $eligible += (float)$row->unit_price * (int)$row->qty;
            }
        }

        return round($eligible, 2);
    }


    // Удобный метод учёта
    public function markUsed(?int $clientId, ?int $orderId): void
    {
        if (!$orderId) return; // без заказа не считаем

        $this->usages()->firstOrCreate(
            ['order_id' => $orderId],                   // уникальность по order_id
            ['client_id' => $clientId, 'used_at' => now()]
        );
    }

    public function unmarkUsed(?int $orderId): void
    {
        if ($orderId) $this->usages()->where('order_id', $orderId)->delete();
    }
    protected function extractMetaIdsStrict($row, array $allowedValueIds, array $allowedCharIds, bool $allowGenericFallback = true): array
    {
        $meta = data_get($row, 'meta');

        if (is_string($meta)) {
            $decoded = json_decode($meta, true);
            if (json_last_error() === JSON_ERROR_NONE) $meta = $decoded;
        }
        if (!is_array($meta)) return [[], []];

        $vals = [];
        $chars = [];

        // 1) явные ключи, которые мы обсуждали и ты используешь
        foreach (Arr::wrap(data_get($meta, 'characteristic_value_ids', [])) as $id) {
            $id = (int)$id; if ($id && in_array($id, $allowedValueIds, true)) $vals[] = $id;
        }
        foreach (Arr::wrap(data_get($meta, 'attribute_value_ids', [])) as $id) {
            $id = (int)$id; if ($id && in_array($id, $allowedValueIds, true)) $vals[] = $id;
        }
        foreach (Arr::wrap(data_get($meta, 'characteristic_ids', [])) as $id) {
            $id = (int)$id; if ($id && in_array($id, $allowedCharIds, true)) $chars[] = $id;
        }
        foreach (Arr::wrap(data_get($meta, 'attribute_ids', [])) as $id) {
            $id = (int)$id; if ($id && in_array($id, $allowedCharIds, true)) $chars[] = $id;
        }

        // 2) options[*] с value_id / characteristic_value_id
        foreach (Arr::wrap(data_get($meta, 'options', [])) as $opt) {
            $vid = (int)($opt['value_id'] ?? $opt['characteristic_value_id'] ?? 0);
            if ($vid && in_array($vid, $allowedValueIds, true)) $vals[] = $vid;

            $aid = (int)($opt['attribute_id'] ?? $opt['characteristic_id'] ?? 0);
            if ($aid && in_array($aid, $allowedCharIds, true)) $chars[] = $aid;
        }

        // 3) shortcut для «розмір» и похожих
        $candidates = [
            data_get($meta, 'size_id'),
            data_get($meta, 'size.value_id'),
            data_get($meta, 'size.id'),
        ];
        foreach ($candidates as $v) {
            $id = (int)$v; if ($id && in_array($id, $allowedValueIds, true)) $vals[] = $id;
        }

        // 4) generic-фоллбек: берём все числа из meta, но оставляем только те, что входят в allowed-наборы
        foreach ($allowGenericFallback ? Arr::flatten($meta) : [] as $v) {
            if (!is_numeric($v)) continue;
            $n = (int)$v;
            if ($n && in_array($n, $allowedValueIds, true)) $vals[] = $n;
            if ($n && in_array($n, $allowedCharIds, true))  $chars[] = $n;
        }

        return [array_values(array_unique($vals)), array_values(array_unique($chars))];
    }
    /** Извлекает массив int из конкретных путей meta (поддерживает wildcard). */
    protected function idsFromMeta($row, array $paths): array
    {
        foreach ($paths as $path) {
            $raw = data_get($row, $path);
            if (is_null($raw)) continue;

            $arr = Arr::wrap($raw);
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (json_last_error() === JSON_ERROR_NONE) $arr = $decoded;
            }
            $flat = Arr::flatten($arr);
            $ids  = array_values(array_filter(array_map('intval', $flat), fn($v)=>$v>0));
            if ($ids) return $ids;
        }
        return [];
    }

    /**
     * Generic-фоллбек: собирает ВСЕ числовые ID из meta.
     * Нужен на случай, если ключи у тебя другие (например, meta.props.size.value_id и т.п.).
     */
    protected function idsFromMetaGeneric($row): array
    {
        $raw = data_get($row, 'meta');
        if (is_null($raw)) return [];

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE) $raw = $decoded;
        }

        $flat = Arr::flatten(Arr::wrap($raw));
        return array_values(array_filter(array_map('intval', $flat), fn($v)=>$v>0));
    }
    protected function resolveProductCategoryIds(?Product $product): array
    {
        if (! $product) return [];

        $ids = [];

        foreach ([$product, $product->parent] as $candidate) {
            if (! $candidate) continue;

            if ($candidate->category_id) {
                $ids[] = (int) $candidate->category_id;
            }

            $relationIds = $candidate->categories?->pluck('id')->map(fn($v)=>(int)$v)->all() ?? [];
            $ids = array_merge($ids, $relationIds);

            $mainCategoryId = (int) ($candidate->mainCategory?->id ?? 0);
            if ($mainCategoryId > 0) {
                $ids[] = $mainCategoryId;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }
    protected function productMatchesScope(?Product $product, array $productIds): bool
    {
        if (! $product) {
            return false;
        }

        $candidateIds = array_filter([
            (int) $product->id,
            (int) ($product->parent_id ?? 0),
            (int) ($product->parent?->id ?? 0),
        ]);

        return (bool) array_intersect($productIds, array_values(array_unique($candidateIds)));
    }
    protected function promoMatchesItem($item): bool
    {
        $product   = $item->product ?? null;
        $filtersOn = false;
        $matched   = false;

        // --- ТОВАРЫ
        $productIds = array_filter(array_map('intval', (array) ($this->product_ids ?? [])));
        if ($productIds) {
            $filtersOn = true;
            if ($this->productMatchesScope($product, $productIds)) {
                $matched = true;
            }
        }

        // --- КАТЕГОРИИ
        $categoryIds = array_filter(array_map('intval', (array) ($this->category_ids ?? [])));
        if ($categoryIds) {
            $filtersOn = true;
            $prodCatIds = $product ? $this->resolveProductCategoryIds($product) : [];
            if (array_intersect($categoryIds, $prodCatIds)) {
                $matched = true;
            }
        }

        // --- ХАРАКТЕРИСТИКИ / ЗНАЧЕНИЯ
        $attrIds      = array_filter(array_map('intval', (array) ($this->attribute_ids ?? $this->characteristic_ids ?? [])));
        $attrValueIds = array_filter(array_map('intval', (array) ($this->attribute_value_ids ?? $this->characteristic_value_ids ?? [])));
        if ($attrIds || $attrValueIds) {
            $filtersOn = true;

            // 1) из товара — только если есть такое отношение
            $prodValueIds = [];
            $prodAttrIds  = [];
            if ($product && method_exists($product, 'attributeValues')) {
                $values = $product->attributeValues ?? collect();
                $prodValueIds = $values->pluck('id')->map(fn($v)=>(int)$v)->all();
                // пробуем pivot.attribute_id, если его нет — прямое поле attribute_id
                $prodAttrIds  = $values->pluck('pivot.attribute_id')->filter()->map(fn($v)=>(int)$v)->all();
                if (!$prodAttrIds && $values->first()?->attribute_id) {
                    $prodAttrIds = $values->pluck('attribute_id')->map(fn($v)=>(int)$v)->all();
                }
            }

            // 2) из меты строки заказа (варианты/опции)
            $itemValueIds = array_map('intval', (array) data_get($item, 'meta.attribute_value_ids',
                data_get($item, 'meta.characteristic_value_ids', [])));
            $itemAttrIds  = array_map('intval', (array) data_get($item, 'meta.attribute_ids',
                data_get($item, 'meta.characteristic_ids', [])));

            $allValueIds = array_values(array_unique(array_merge($prodValueIds, $itemValueIds)));
            $allAttrIds  = array_values(array_unique(array_merge($prodAttrIds,  $itemAttrIds)));

            if ($attrValueIds && array_intersect($attrValueIds, $allValueIds)) {
                $matched = true;
            }
            if (!$attrValueIds && $attrIds && array_intersect($attrIds, $allAttrIds)) {
                $matched = true;
            }
        }

        // если фильтров нет — подходит всё; если есть — достаточно совпадения любого (OR)
        return $filtersOn ? $matched : true;
    }
    // Храним код в UPPERCASE без пробелов по краям
    public function setCodeAttribute($value): void
    {
        $this->attributes['code'] = mb_strtoupper(trim((string) $value));
    }
    public function characteristicValues()
    {
        return $this->belongsToMany(
            CharacteristicValue::class,
            'bs_shop_promo_code_characteristic_values',
            'promo_code_id',
            'characteristic_value_id'
        )->withPivot('characteristic_id')->withTimestamps();
    }
    public function getDisplayLabelAttribute(): string
    {
        if ($this->discount_type === 'fixed') {
            $amount = number_format((float) $this->amount, 2, '.', '');

            return "{$this->code} (-{$amount} грн)";
        }

        $p = number_format((float) $this->percent, 2, '.', '');
        return "{$this->code} (-{$p}%)";
    }

    /* ------------ Relations ------------ */

    public function categories()
    {
        return $this->belongsToMany(
            ProductCategory::class,
            'bs_shop_promo_code_categories',
            'promo_code_id',
            'category_id'
        )->withTimestamps();
    }

    public function products()
    {
        return $this->belongsToMany(
            Product::class,
            'bs_shop_promo_code_products',
            'promo_code_id',
            'product_id'
        )->withTimestamps();
    }

    public function characteristics()
    {
        return $this->belongsToMany(
            Characteristic::class,
            'bs_shop_promo_code_characteristics',
            'promo_code_id',
            'characteristic_id'
        )->withTimestamps();
    }

    public function usages(): HasMany
    {
        return $this->hasMany(PromoCodeUsage::class, 'promo_code_id');
    }

    /* ------------ Scopes & Business Rules ------------ */

    public function scopeActive(Builder $q): Builder
    {
        $now = now();
        return $q->where('is_active', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            });
    }

    /** Сколько раз этот код уже использован (всего). */
    public function totalUsages(): int
    {
        return (int) $this->usages()->count();
    }

    /** Сколько раз этот код использовал конкретный клиент. */
    public function clientUsages(int $clientId): int
    {
        return (int) $this->usages()->where('client_id', $clientId)->count();
    }

    /** Остаток глобального лимита (null = без лимита). */
    public function remainingGlobalUses(): ?int
    {
        if ($this->max_uses === null) return null;
        return max(0, $this->max_uses - $this->totalUsages());
    }

    /** Можно ли применить промокод этому клиенту (без учёта области действия по товарам). */
    public function canApplyForClient(?int $clientId, ?string $phone = null, ?int $orderId = null): bool
    {
        if (!$this->is_active) return false;

        $now = now();
        if ($this->starts_at && $now->lt($this->starts_at)) return false;
        if ($this->ends_at && $now->gt($this->ends_at)) return false;

        if (config('project.name') === '3piroga') {
            $audience = $this->rules['audience'] ?? 'all';
            if ($audience === 'phone') {
                $phone ??= $clientId ? Client::find($clientId)?->phone : null;
                $expected = $this->normalizeAudiencePhone($this->rules['phone'] ?? '');
                $actual = $this->normalizeAudiencePhone($phone ?? '');
                if (strlen($expected) < 9 || $actual !== $expected) {
                    return false;
                }
            }

            if (in_array($audience, ['first', 'returning'], true)) {
                if (! $clientId) {
                    return false;
                }

                $hasOrders = Order::query()->where('clients_id', $clientId)
                    ->when($orderId, fn ($query) => $query->whereKeyNot($orderId))
                    ->whereNotIn('status', ['cart', 'cancelled'])
                    ->exists();
                if ($hasOrders !== ($audience === 'returning')) {
                    return false;
                }
            }
        }

        // глобальный лимит
        $ownUsage = $orderId ? $this->usages()->where('order_id', $orderId)->first() : null;
        $rem = $this->remainingGlobalUses();
        if ($rem !== null && $rem <= 0 && ! $ownUsage) return false;

        if ($this->per_client_limit !== null) {
            if (($audience ?? null) === 'phone') {
                return $this->totalUsages() - (int) (bool) $ownUsage < $this->per_client_limit;
            }

            if ($clientId !== null) {
                $uses = $this->clientUsages($clientId) - (int) ($ownUsage && (int) $ownUsage->client_id === $clientId);

                return $uses < $this->per_client_limit;
            }
        }

        return true;
    }

    private function normalizeAudiencePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return match (true) {
            strlen($digits) === 9 => '380' . $digits,
            strlen($digits) === 10 && str_starts_with($digits, '0') => '38' . $digits,
            default => $digits,
        };
    }
}
