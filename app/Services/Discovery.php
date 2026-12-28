<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

final class Discovery
{
    public static function enabled(): bool
    {
        return config('project.name') === 'duxi' && config('discovery.enabled');
    }

    public static function settings(): array
    {
        $defaults = [
            'active' => true, 'size' => 5, 'volume' => 3, 'discount' => 15,
            'duplicates' => false, 'stack' => false, 'required' => true, 'discount_box' => false,
            'products' => [], 'brands' => [], 'start' => null, 'end' => null, 'boxes' => [],
        ];
        if (! self::enabled()) {
            return array_replace($defaults, ['required' => false, 'stack' => true]);
        }

        return once(function () use ($defaults) {
            foreach (['standard' => ['Стандарт', 100], 'premium' => ['Преміум', 300]] as $id => [$name, $price]) {
                $defaults['boxes'][] = [
                    'preset' => $id, 'name' => $name, 'price' => $price, 'active' => true,
                    'colors' => [['name' => 'Рожевий'], ['name' => 'Чорний']],
                ];
            }
            return array_replace($defaults, Setting::admin('discovery', []) ?: []);
        });
    }

    public static function available(): bool
    {
        $s = self::settings();
        return $s['active'] && (! $s['start'] || now()->gte($s['start']))
            && (! $s['end'] || now()->lte($s['end']));
    }

    public static function text(string $text): string
    {
        $s = self::settings();
        return strtr($text, [
            '5 × 3' => $s['size'].' × '.$s['volume'], '5х3' => $s['size'].'×'.$s['volume'],
            '5×3' => $s['size'].'×'.$s['volume'], '5x3' => $s['size'].'×'.$s['volume'],
            '15%' => $s['discount'].'%', '3 мл' => $s['volume'].' мл',
            '5 аромат' => $s['size'].' аромат', 'пʼяти аромат' => $s['size'].' аромат',
            'П’ять аромат' => $s['size'].' аромат', 'п’яти аромат' => $s['size'].' аромат',
            '{discount}' => $s['discount'], '{size}' => $s['size'], '{volume}' => $s['volume'],
        ]);
    }

    public static function boxes(): array
    {
        $result = [];
        $url = fn ($file) => Storage::disk('public')->url($file);
        foreach (self::settings()['boxes'] as $box) {
            if (empty($box['active'])) {
                continue;
            }
            $image = ! empty($box['image']) ? $url($box['image']) : null;
            if (! $image && in_array($box['preset'] ?? '', ['standard', 'premium'], true)) {
                $image = asset('vendor/frontend-sevia/images/discovery-'.$box['preset'].'.png');
            }
            foreach (($box['colors'] ?? []) ?: [[]] as $color) {
                $option = [
                    'name' => $box['name'], 'color' => $color['name'] ?? '',
                    'price' => round((float) $box['price'], 2),
                    'image' => ! empty($color['image']) ? $url($color['image']) : $image,
                    'gallery' => array_map($url, $box['gallery'] ?? []),
                    'description' => $box['description'][app()->getLocale()] ?? $box['description']['uk'] ?? '',
                    'default' => (bool) ($box['default'] ?? false),
                ];
                $option['label'] = trim($option['name'].' '.$option['color']);
                $result[sha1(json_encode([$option['name'], $option['color']]))] = $option;
            }
        }
        return $result;
    }

    public static function price(float $price, float $percent): float
    {
        return round($price * (100 - $percent) / 100, 2);
    }

    // One slot carries the packaging charge so existing order totals and quantities include it once.
    public static function package(array $meta, ?array $box): array
    {
        unset($meta['discovery_box']);
        if ($box) {
            $box['paid'] = self::price($box['price'], ! empty($meta['discount_box']) ? $meta['discovery_discount'] : 0);
            $meta['discovery_box'] = array_intersect_key($box, array_flip(['label','price','paid','image','key']));
        }
        return $meta;
    }
}
