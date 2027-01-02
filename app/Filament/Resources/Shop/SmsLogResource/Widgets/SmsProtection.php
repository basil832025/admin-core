<?php

namespace App\Filament\Resources\Shop\SmsLogResource\Widgets;

use App\Filament\Resources\Shop\SmsLogResource;
use App\Models\Shop\SmsBlockedIp;
use App\Models\Shop\SmsLog;
use App\Services\Sms\SmsIpDirectory;
use Filament\Widgets\Widget;

class SmsProtection extends Widget
{
    protected static string $view = 'filament.widgets.sms-protection';
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return SmsLogResource::canViewAny();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canView(), 403);

        $start = today();
        $blocked = SmsLog::query()->where('provider_status', 'BLOCKED')
            ->where('created_at', '>=', $start)->where('created_at', '<', $start->copy()->addDay());

        $hourly = (clone $blocked)->selectRaw('substr(created_at, 12, 2) as bucket, count(*) as total')
            ->groupBy('bucket')->pluck('total', 'bucket');
        $hours = [];
        foreach (range(0, 23) as $hour) {
            $hours[] = (int) $hourly->get(sprintf('%02d', $hour), 0);
        }

        $phones = (clone $blocked)->selectRaw('normalized_phone, count(*) as total')
            ->groupBy('normalized_phone')->pluck('total', 'normalized_phone');
        $sources = (clone $blocked)->whereNotNull('context->ip')->where('context->ip', '!=', '')
            ->distinct()->pluck('context->ip as ip')->flip();
        if (SmsBlockedIp::installed()) {
            $entries = SmsBlockedIp::where('last_blocked_at', '>=', $start)
                ->whereNotNull('daily_repeats')->select('ip', 'daily_repeats')->cursor();
            foreach ($entries as $entry) {
                $daily = $entry->daily_repeats;
                if ($daily['date'] !== $start->toDateString()) {
                    continue;
                }
                $sources->put($entry->ip, true);
                foreach ($daily['hours'] as $hour => $hits) {
                    $hours[$hour] += $hits;
                }
                foreach ($daily['phones'] as $phone => $hits) {
                    $phones->put($phone, $phones->get($phone, 0) + $hits);
                }
            }
        }
        $ips = $sources->count();
        $top = $phones->sortKeys()->sortDesc()->take(5)->map(fn ($hits, $phone) =>
            (object) ['normalized_phone' => (string) $phone, 'total' => $hits]);
        $price = max(0, (float) config('services.sms.unit_price'));
        $total = array_sum($hours);
        $directory = app(SmsIpDirectory::class)->available();

        return compact('start', 'total', 'hours', 'ips', 'top', 'price', 'directory');
    }
}
