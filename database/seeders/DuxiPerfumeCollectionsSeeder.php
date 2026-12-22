<?php

namespace Database\Seeders;

use App\Models\Shop\Characteristic;
use App\Models\SiteText;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DuxiPerfumeCollectionsSeeder extends Seeder
{
    public function run(): void
    {
        $project = config('project.name');
        if ($project !== 'duxi') {
            throw new RuntimeException("Expected APP_PROJECT=duxi, got [{$project}]. Check the configuration cache.");
        }

        // Production uses DB_DATABASE, which may include a hosting account prefix.
        $connection = DB::connection();
        $expected = app()->environment('local') ? 'duxi' : config('database.connections.mysql.database');
        if ($connection->getName() !== 'mysql' || ! is_string($expected) || trim($expected) === ''
            || $connection->getDatabaseName() !== $expected) {
            throw new RuntimeException('Check the DUXI MySQL connection, DB_DATABASE, DB_URL and configuration cache.');
        }

        DB::transaction(function (): void {
            $characteristic = Characteristic::where('slug', 'sevia-collections')->lockForUpdate()->firstOrFail();
            $values = $characteristic->values()->get();
            $collections = [
                'muskusni' => [1, 'Мускусні', 'Чисті та мускусні', 'Чистые и мускусные', 'Clean and musky'],
                'solodki' => [3, 'Солодкі', 'Солодкі та гурманські', 'Сладкие и гурманские', 'Sweet and gourmand'],
                'svigi-citrusovi' => [4, 'Свіжі/Цитрусові', 'Свіжі та цитрусові', 'Свежие и цитрусовые', 'Fresh and citrus'],
                'shkiriani' => [5, 'Шкіряні', 'Шкіряні та димні', 'Кожаные и дымные', 'Leather and smoke'],
                'fruktovi' => [7, null, 'Фруктові', 'Фруктовые', 'Fruity'],
                'skhidni' => [8, null, 'Східні та пряні', 'Восточные и пряные', 'Oriental and spicy'],
            ];

            foreach ($collections as $key => [$number, $old, $uk, $ru, $en]) {
                $translations = compact('uk', 'ru', 'en');
                // Fresh and citrus remain separate filters under one storefront card.
                if ($key !== 'svigi-citrusovi') {
                    $value = $values->first(fn ($row) => $row->getTranslation('value', 'uk') === $uk);
                    if (! $value && $old !== null) {
                        $value = $values->first(fn ($row) => $row->getTranslation('value', 'uk') === $old);
                    }
                    if ($value) {
                        $value->setTranslations('value', $translations)->save();
                    } elseif ($old === null) {
                        $characteristic->values()->create([
                            'value' => $translations,
                            'sort_order' => $number,
                            'is_active' => true,
                        ]);
                    }
                }

                SiteText::updateOrCreate(['slug' => "collections.{$key}.title"], [
                    'group' => 'collections',
                    'value' => $translations,
                ]);
                SiteText::where('slug', "home.collections.card_{$number}.title")->first()
                    ?->setTranslations('value', $translations)->save();
            }
        });
    }
}
