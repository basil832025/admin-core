<?php

namespace App\Services;

use App\Models\Shop\Product;
use App\Models\Shop\ProductCategory;

final class SeviaBottles
{
    public static function products(): array
    {
        $category = ProductCategory::query()
            ->where('slug', 'flakoni')
            ->first();

        if (! $category) {
            return [];
        }

        return Product::query()
            ->when(config('project.name') === 'duxi', fn ($query) => $query->where('slug', 'standartnii'))
            ->where(function ($query) use ($category): void {
                $query
                    ->where('category_id', $category->id)
                    ->orWhereHas('categories', fn ($relation) => $relation->whereKey($category->id));
            })
            ->orderBy('sort')
            ->orderBy('id')
            ->get()->all();
    }

    public static function checkoutOptions(): ?array
    {
        return in_array(config('project.name'), ['duxi', 'sevia'], true)
            ? self::products()
            : null;
    }

    public static function resolve(array $meta, ?array $options): array
    {
        // Older Discovery carts predate numbered slots. Atomizers are included in both formats.
        if (! empty($meta['discovery_slot']) || (! empty($meta['discovery_53']) && ! empty($meta['discovery_set_id']))) {
            return array_diff_key($meta, array_flip(['bottle_id', 'bottle_price', 'bottle_title', 'bottle_description', 'bottle_image']));
        }
        if ($options === null) {
            return $meta;
        }

        $bottle = collect($options)->firstWhere('id', (int) ($meta['bottle_id'] ?? 0)) ?? ($options[0] ?? null);
        if (! $bottle) {
            return array_diff_key($meta, array_flip(['bottle_id', 'bottle_price', 'bottle_title', 'bottle_description', 'bottle_image']));
        }

        if ((int) ($meta['bottle_id'] ?? 0) !== (int) $bottle->id) {
            unset($meta['bottle_description'], $meta['bottle_image']);
        }
        $meta['bottle_id'] = (int) $bottle->id;
        $meta['bottle_price'] = (float) $bottle->price;
        $meta['bottle_title'] = $bottle->title ?: 'Флакон';

        return $meta;
    }
}
