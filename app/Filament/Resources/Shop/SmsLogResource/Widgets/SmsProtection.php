<?php

namespace App\Filament\Resources\Shop\SmsLogResource\Widgets;

use App\Filament\Resources\Shop\SmsLogResource;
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

        $top = (clone $blocked)->selectRaw('normalized_phone, count(*) as total')
            ->groupBy('normalized_phone')->orderByDesc('total')->orderBy('normalized_phone')->limit(5)->get();
        $ips = (clone $blocked)->whereNotNull('context->ip')->where('context->ip', '!=', '')
            ->distinct()->count('context->ip');
        $price = max(0, (float) config('services.sms.unit_price'));
        $total = array_sum($hours);
        $directory = is_readable(app(SmsIpDirectory::class)->path());

        return compact('start', 'total', 'hours', 'ips', 'top', 'price', 'directory');
    }
}
