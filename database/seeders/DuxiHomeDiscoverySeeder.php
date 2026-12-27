<?php

namespace Database\Seeders;

use App\Models\Pages;
use Illuminate\Database\Seeder;
use RuntimeException;
use Illuminate\Support\Facades\Storage;

class DuxiHomeDiscoverySeeder extends Seeder
{
    public function run(): void
    {
        $connection = (new Pages())->getConnection();

        if (config('project.name') !== 'duxi'
            || $connection->getDriverName() !== 'mysql'
            || ! in_array($connection->getDatabaseName(), ['duxi', 'xfizwzzz_sevia'], true)) {
            throw new RuntimeException('This seeder requires the DUXI project and an approved DUXI MySQL database.');
        }

        $slug = 'home-discovery';
        if (Pages::query()->where('slug', $slug)->exists()) {
            return;
        }

        $disk = Storage::disk('public');
        $source = base_path('packages/frontend-sevia/public/images/discovery-home.png');
        $bytes = file_get_contents($source);
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Cannot read the Discovery banner in frontend-sevia.');
        }

        $hash = substr(hash('sha256', $bytes), 0, 12);
        $path = "uploads/home-discovery/{$hash}-discovery-home.png";
        if (! $disk->exists($path) && ! $disk->put($path, $bytes, 'public')) {
            throw new RuntimeException('Cannot store the Discovery banner.');
        }

        $content = ['images' => ['main' => $path]];
        foreach ([
            'eyebrow' => 'Discovery · 5 × 3 ML',
            'title_line_1' => 'Збирай 5 парфумів',
            'title_line_2' => 'лови -15% на усі!',
            'description' => 'Збирай свій сет із пʼяти ароматів по 3 мл і отримай −15% на весь сет.',
            'cta' => 'Зібрати свій сет',
            'how_it_works' => 'Як це працює',
            'image_alt' => 'Discovery 5x3 мл',
        ] as $key => $default) {
            foreach (['uk', 'ru', 'en'] as $locale) {
                $content[$key][$locale] = st("home.discovery_set.{$key}", $default, $locale);
            }
        }

        Pages::query()->firstOrCreate(['slug' => $slug], [
            'template' => $slug,
            'title' => ['uk' => 'Discovery на головній'],
            'status' => 'published',
            'content' => $content,
        ]);
    }
}
