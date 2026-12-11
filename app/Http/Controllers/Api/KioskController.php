<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Shop\Order;
use App\Models\Shop\OrderItem;
use App\Models\Shop\Product;
use App\Models\Shop\ProductCategory;
use App\Models\Shop\ProductCharacteristicValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KioskController extends Controller
{
    private const EXCLUDED_CATEGORY_SLUG_PREFIX = 'src-pirogovaya';

    public function categories(Request $request): JsonResponse
    {
        $locale = $this->resolveLocale($request);
        $mainSite = config('project.name') === '3piroga' && $request->query('catalog') === 'main';

        $categories = ProductCategory::query()
            ->where('is_visible', true)
            ->when($mainSite, fn (Builder $query) => $query->where('slug', 'not like', 'src-%'))
            ->where('slug', 'not like', self::EXCLUDED_CATEGORY_SLUG_PREFIX.'%')
            ->whereHas('products', function ($query) use ($mainSite): void {
                $query->whereNull('parent_id')
                    ->when($mainSite, fn (Builder $query) => $this->mainSiteProducts($query))
                    ->where('in_stock', true)
                    ->whereHas('mainCategory', function ($categoryQuery): void {
                        $categoryQuery->where('slug', 'not like', self::EXCLUDED_CATEGORY_SLUG_PREFIX.'%');
                    });
            })
            ->orderBy('order')
            ->orderBy('id')
            ->get()
            ->map(function (ProductCategory $category) use ($locale): array {
                return [
                    'id' => (int) $category->id,
                    'slug' => (string) ($category->slug ?? ''),
                    'name' => self::translate($category, 'title', $locale),
                ];
            })
            ->values();

        return response()->json([
            'ok' => true,
            ...($mainSite ? ['catalog' => 'main'] : []),
            'categories' => $categories,
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $locale = $this->resolveLocale($request);
        $mainSite = config('project.name') === '3piroga' && $request->query('catalog') === 'main';
        $includeVariants = $mainSite && $request->boolean('include_variants');
        $categoryId = (int) $request->integer('category_id', 0);
        $search = trim((string) $request->query('q', ''));

        $productModels = Product::query()
            ->select(['id', 'title', 'short_name', 'description', 'price', 'main_image', 'category_id', 'sort'])
            ->when($mainSite, fn (Builder $query) => $query->with('ingredients'))
            ->whereNull('parent_id')
            ->when($mainSite, fn (Builder $query) => $this->mainSiteProducts($query))
            ->where('in_stock', true)
            ->whereHas('mainCategory', function ($query) use ($mainSite): void {
                $query->where('slug', 'not like', $mainSite ? 'src-%' : self::EXCLUDED_CATEGORY_SLUG_PREFIX.'%');
                if ($mainSite) {
                    $query->where('is_visible', true);
                }
            })
            ->when($categoryId > 0, fn ($query) => $query->where('category_id', $categoryId))
            ->when($search !== '', function ($query) use ($search, $locale): void {
                $needle = mb_strtolower($search);
                $query->where(function ($w) use ($needle, $locale): void {
                    $w->whereRaw(
                        "LOWER(CASE WHEN JSON_VALID(title) THEN JSON_UNQUOTE(JSON_EXTRACT(title, '$.\"{$locale}\"')) ELSE title END) LIKE ?",
                        ["%{$needle}%"]
                    )
                        ->orWhereRaw('LOWER(short_name) LIKE ?', ["%{$needle}%"]);
                });
            })
            ->orderBy('sort')
            ->orderBy('id')
            ->limit(300)
            ->get();

        $variants = $includeVariants
            ? $this->mainSiteProducts(Product::query())->whereIn('parent_id', $productModels->pluck('id'))
                ->orderByRaw('CASE WHEN variant_display_sort IS NULL THEN 1 ELSE 0 END')
                ->orderBy('variant_display_sort')->orderBy('sort')->orderBy('id')->get()->groupBy('parent_id')
            : collect();

        $characteristicValuesByProductId = ProductCharacteristicValue::query()
            ->with(['characteristic', 'characteristicValue'])
            ->whereIn('product_id', $productModels->pluck('id')->merge($variants->flatten(1)->pluck('id')))
            ->get()
            ->groupBy('product_id');

        $products = $productModels
            ->map(function (Product $product) use ($locale, $characteristicValuesByProductId, $mainSite, $includeVariants, $variants): array {
                $characteristicValues = $characteristicValuesByProductId->get($product->id, collect());

                return [
                    'id' => (int) $product->id,
                    'category_id' => (int) ($product->category_id ?? 0),
                    'title' => $this->productTitle($product, $locale),
                    'description' => trim(strip_tags(self::translate($product, 'description', $locale))),
                    'image' => $product->main_image_url,
                    ...($mainSite ? ['composition' => $product->ingredients
                        ->map(fn ($ingredient) => self::translate($ingredient, 'name', $locale))
                        ->filter()->implode(', ')] : []),
                    'price' => (float) ($product->price ?? 0),
                    'characteristic_values' => self::productCharacteristicValues($characteristicValues, $locale),
                    ...($includeVariants ? ['variants' => $variants->get($product->id, collect())
                        ->map(fn (Product $variant): array => [
                            'id' => (int) $variant->id,
                            'category_id' => (int) $product->category_id,
                            'sku' => $variant->sku,
                            'title' => $this->productTitle($variant, $locale),
                            'description' => trim(strip_tags(self::translate($variant, 'description', $locale))),
                            'image' => $variant->main_image_url,
                            'price' => (float) ($variant->price ?? 0),
                            'in_stock' => (bool) $variant->in_stock,
                            'characteristic_values' => self::productCharacteristicValues(
                                $characteristicValuesByProductId->get($variant->id, collect()), $locale,
                            ),
                        ])->all()] : []),
                ];
            })
            ->values();

        return response()->json([
            'ok' => true,
            ...($mainSite ? ['catalog' => 'main'] : []),
            'products' => $products,
        ]);
    }

    private function mainSiteProducts(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNull('is_imported')->orWhere('is_imported', false));
    }

    public function storeOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.comment' => ['nullable', 'string', 'max:500'],
            'items.*.removed_ingredients' => ['nullable', 'array'],
            'items.*.removed_ingredients.*.id' => ['nullable'],
            'items.*.removed_ingredients.*.name' => ['nullable', 'string', 'max:120'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'payment_method' => ['nullable', 'in:card,cash,pos'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        $items = collect($validated['items']);
        $productIds = $items->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values();

        $products = Product::query()
            ->select(['id', 'price', 'in_stock', 'title', 'short_name', 'sku'])
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $invalidIds = $productIds->filter(function (int $id) use ($products): bool {
            $product = $products->get($id);

            return ! $product || ! $product->in_stock;
        })->values();

        if ($invalidIds->isNotEmpty()) {
            return response()->json([
                'ok' => false,
                'message' => 'Some products are unavailable.',
                'unavailable_product_ids' => $invalidIds,
            ], 422);
        }

        $payment = match ($validated['payment_method'] ?? 'card') {
            'cash' => 2,
            'pos' => 9,
            default => 1,
        };

        $order = DB::transaction(function () use ($items, $products, $validated, $payment): Order {
            $order = Order::create([
                'status' => OrderStatus::New,
                'currency' => 'UAH',
                'shipping_method' => 'kiosk',
                'self_pickup' => true,
                'as_soon_possible' => true,
                'payment' => $payment,
                'notes' => $validated['comment'] ?? null,
                'short_name' => $validated['customer_name'] ?? null,
            ]);

            $subtotal = 0.0;

            foreach ($items as $item) {
                $product = $products->get((int) $item['product_id']);
                $qty = (int) $item['qty'];
                $unitPrice = (float) ($product->price ?? 0);
                $lineTotal = $unitPrice * $qty;
                $subtotal += $lineTotal;
                $removedIngredients = collect($item['removed_ingredients'] ?? [])
                    ->pluck('name')
                    ->filter()
                    ->values()
                    ->all();
                $itemComment = trim((string) ($item['comment'] ?? ''));

                OrderItem::create([
                    'shop_order_id' => $order->id,
                    'product_id' => (int) $product->id,
                    'sku' => $product->sku,
                    'qty' => $qty,
                    'currency' => 'UAH',
                    'unit_price' => $unitPrice,
                    'subtotal' => $lineTotal,
                    'total' => $lineTotal,
                    'product_snapshot' => [
                        'title' => $product->short_name ?: self::translate($product, 'title', 'ru'),
                        'price' => $unitPrice,
                        'comment' => $itemComment,
                        'removed_ingredients' => $removedIngredients,
                    ],
                ]);
            }

            $order->update([
                'subtotal' => $subtotal,
                'total_price' => $subtotal,
                'grand_total' => $subtotal,
                'discount_total' => 0,
                'shipping_total' => 0,
                'tax_total' => 0,
                'sale_prc' => 0,
                'sale_sum' => 0,
                'total_price_sale' => $subtotal,
                'notes' => trim(implode(' | ', array_filter([
                    $validated['comment'] ?? null,
                    ...$items->map(function ($item) use ($products): ?string {
                        $removedIngredients = collect($item['removed_ingredients'] ?? [])
                            ->pluck('name')
                            ->filter()
                            ->values();

                        if ($removedIngredients->isEmpty() && empty($item['comment'])) {
                            return null;
                        }

                        $product = $products->get((int) $item['product_id']);
                        $title = $product
                            ? ($product->short_name ?: self::translate($product, 'title', 'ru'))
                            : 'Product '.$item['product_id'];

                        return trim($title.': '.implode('; ', array_filter([
                            $item['comment'] ?? null,
                            $removedIngredients->isNotEmpty() ? 'Без '.$removedIngredients->implode(', ') : null,
                        ])));
                    })->filter()->all(),
                    ! empty($validated['customer_phone']) ? 'Phone: '.$validated['customer_phone'] : null,
                ]))),
            ]);

            return $order->fresh('items');
        });

        return response()->json([
            'ok' => true,
            'order' => [
                'id' => (int) $order->id,
                'number' => (string) ($order->number ?? ''),
                'status' => $order->status?->value ?? (string) $order->status,
                'items_count' => (int) $order->items->sum('qty'),
                'total' => (float) ($order->grand_total ?? $order->total_price ?? 0),
                'currency' => (string) ($order->currency ?? 'UAH'),
            ],
        ], 201);
    }

    private function resolveLocale(Request $request): string
    {
        $locale = strtolower((string) $request->query('locale', 'ru'));

        return in_array($locale, ['uk', 'ru', 'en'], true) ? $locale : 'ru';
    }

    private static function translate(Model $model, string $field, string $locale): string
    {
        if (method_exists($model, 'getTranslation')) {
            return (string) (
                $model->getTranslation($field, $locale, false)
                ?: $model->getTranslation($field, 'uk', false)
                ?: $model->getTranslation($field, 'ru', false)
                ?: $model->getTranslation($field, 'en', false)
                ?: ''
            );
        }

        return (string) ($model->{$field} ?? '');
    }

    private function productTitle(Product $product, string $locale): string
    {
        if (! empty($product->short_name)) {
            return (string) $product->short_name;
        }

        return self::translate($product, 'title', $locale);
    }

    public static function productCharacteristicValues($rows, string $locale): array
    {
        return $rows
            ->map(function (ProductCharacteristicValue $row) use ($locale): array {
                $value = $row->characteristicValue
                    ? self::translate($row->characteristicValue, 'value', $locale)
                    : '';

                if ($value === '') {
                    $value = trim((string) ($row->value_text ?? ''));
                }

                if ($value === '' && $row->value_number !== null) {
                    $value = (string) $row->value_number;
                }

                if ($value === '') {
                    return [];
                }

                return [
                    'id' => (int) $row->id,
                    'characteristic_id' => (int) ($row->characteristic_id ?? 0),
                    'characteristic' => $row->characteristic
                        ? self::translate($row->characteristic, 'name', $locale)
                        : '',
                    'characteristic_value_id' => (int) ($row->characteristic_value_id ?? 0),
                    'name' => $value,
                    'value' => $value,
                    'price_modifier' => (float) ($row->price_modifier ?? 0),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
