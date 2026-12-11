<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop\{Client, LoyaltyAccount, LoyaltyRule, Product, TimeDiscount};
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KioskDirectoryController extends Controller
{
    public function __invoke(Request $request, string $directory): JsonResponse
    {
        abort_unless(config('app.kiosk_directory_project') === '3piroga', 404);
        $key = (string) config('app.kiosk_directory_key');
        abort_unless($key !== '' && hash_equals($key, (string) $request->header('X-Kiosk-Directory-Key')), 401);

        $query = $request->validate([
            'after' => 'nullable|integer|min:0',
            'since' => 'nullable|date_format:Y-m-d H:i:s',
            'until' => 'nullable|date_format:Y-m-d H:i:s',
        ]);
        $cursor = $query['after'] ?? 0;
        $since = $query['since'] ?? null;
        $now = now()->format('Y-m-d H:i:s');
        $until = $query['until'] ?? $now;
        abort_if($until > $now || ($since !== null && $since > $until), 422);
        $pageSize = $directory === 'clients' ? 1000 : 200;
        $inWindow = function ($query) use ($since, $until) {
            $query->where(function ($dates) use ($since, $until) {
                $dates->where('updated_at', '<', $until);
                if ($since === null) $dates->orWhereNull('updated_at');
            })->when($since !== null, fn ($dates) => $dates->where('updated_at', '>=', $since));
        };
        $rows = DB::transaction(fn () => match ($directory) {
            'clients' => Client::where('id', '>', $cursor)->where($inWindow)
                ->orderBy('id')->limit($pageSize + 1)
                ->get(['id', 'name', 'surname', 'phone', 'email', 'birthday', 'gender', 'note', 'photo'])
                ->toBase()->map(function (Client $client) {
                    $avatar = filled($client->photo) ? $client->avatar_url : null;
                    if ($avatar && str_ends_with(parse_url($avatar, PHP_URL_PATH) ?: '', '/images/avatar-empty.svg')) {
                        $avatar = null;
                    }

                    return (object) [
                        'id' => $client->id, 'name' => $client->name, 'surname' => $client->surname,
                        'phone' => $client->phone, 'email' => $client->email,
                        'birthday' => $client->birthday?->format('Y-m-d'), 'gender' => $client->gender,
                        'note' => $client->note, 'photo_url' => $avatar ? url($avatar) : null,
                    ];
                }),
            'product-characteristics' => Product::where('id', '>', $cursor)
                ->with('productCharacteristicValues.characteristic', 'productCharacteristicValues.characteristicValue')
                ->orderBy('id')->limit($pageSize + 1)->get(['id'])->toBase()
                ->map(fn (Product $product) => (object) [
                    'id' => $product->id,
                    'characteristic_values' => KioskController::productCharacteristicValues($product->productCharacteristicValues, 'uk'),
                ]),
            'time-discounts' => $this->timeDiscounts($cursor, $pageSize + 1),
            'loyalty-rules' => LoyaltyRule::where('id', '>', $cursor)->orderBy('id')->limit($pageSize + 1)
                ->get(['id', 'valid_from', 'is_enabled', 'earn_percent', 'earn_expire_days',
                    'welcome_bonus_amount', 'welcome_bonus_expire_days', 'min_order_sum_for_earn']),
            'loyalty-accounts' => LoyaltyAccount::where('id', '>', $cursor)
                ->where(fn ($query) => $query->where($inWindow)->orWhereHas('transactions', $inWindow))
                ->orderBy('id')->limit($pageSize + 1)
                ->with(['transactions' => function ($query) use ($inWindow) {
                    $query->where($inWindow)->orderBy('id')->select([
                        'id', 'account_id', 'order_id', 'type', 'source', 'amount', 'remaining_amount',
                        'balance_after', 'expires_at', 'created_at',
                    ]);
                }])->get(['id', 'client_id', 'phone', 'balance']),
        });

        $hasMore = $rows->count() > $pageSize;
        $page = $rows->take($pageSize)->values();

        return response()->json([
            'ok' => true, 'project' => '3piroga', 'rows' => $page,
            ...($directory === 'clients' ? ['profile_version' => 2] : []),
            'next_after' => $hasMore ? $page->last()->id : null,
            ...(in_array($directory, ['clients', 'loyalty-accounts'], true) ? ['sync_until' => $until] : []),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function timeDiscounts(int $cursor, int $limit): \Illuminate\Support\Collection
    {
        $rules = TimeDiscount::where('id', '>', $cursor)->orderBy('id')->limit($limit)
            ->with(['products', 'categories', 'characteristics', 'characteristicValues'])->get();
        if ($rules->isEmpty()) return collect();

        $products = Product::with(['parent:id,exclude_from_promotions', 'categories', 'characteristicValues', 'productCharacteristicValues'])
            ->get(['id', 'parent_id', 'category_id', 'exclude_from_promotions'])
            ->reject(fn (Product $product) => $product->excludedFromPromotions());

        return $rules->toBase()->map(function (TimeDiscount $rule) use ($products) {
            $productIds = $rule->products->modelKeys();
            $categoryIds = $rule->categories->modelKeys();
            $valueIds = $rule->characteristicValues->modelKeys();
            $characteristicIds = $rule->characteristics->modelKeys();
            $eligible = $products->filter(function (Product $product) use ($productIds, $categoryIds, $valueIds, $characteristicIds) {
                $categories = $product->category_id ? [$product->category_id] : $product->categories->modelKeys();

                return (! $productIds || in_array($product->id, $productIds))
                    && (! $categoryIds || array_intersect($categoryIds, $categories))
                    && ($valueIds
                        ? array_intersect($valueIds, $product->characteristicValues->modelKeys())
                        : (! $characteristicIds || array_intersect($characteristicIds, $product->productCharacteristicValues->pluck('characteristic_id')->all())));
            });

            return (object) [
                'id' => $rule->id, 'name' => $rule->getTranslation('name', 'uk') ?: 'Знижка #'.$rule->id,
                'is_active' => $rule->is_active, 'days' => array_map('intval', $rule->days ?? []),
                'time_from' => $rule->time_from, 'time_to' => $rule->time_to,
                'time_type' => $rule->time_type, 'starts_at' => $rule->starts_at?->toIso8601String(),
                'ends_at' => $rule->ends_at?->toIso8601String(), 'channels' => $rule->channels ?? [],
                'nth_item' => $rule->nth_item, 'percent' => $rule->percent,
                'grouping_mode' => $rule->grouping_mode ?: TimeDiscount::GROUP_PRICE_SORTED,
                'apply_target' => $rule->apply_target ?: TimeDiscount::TARGET_CHEAPEST,
                'apply_index' => $rule->apply_index,
                'product_ids' => array_values($eligible->modelKeys()),
                'scope' => [
                    'categories' => $rule->categories->pluck('name')->values()->all(),
                    'products' => $rule->products->pluck('title')->values()->all(),
                    'characteristics' => $rule->characteristics->pluck('name')->values()->all(),
                    'values' => $rule->characteristicValues->pluck('value')->values()->all(),
                ],
            ];
        });
    }
}
