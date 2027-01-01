<?php

namespace Tests\Feature;

use App\Filament\Resources\Shop\SmsLogResource\Widgets\SmsProtection;
use App\Models\Shop\SmsLog;
use App\Services\Sms\SmsIpDirectory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SmsProtectionTest extends TestCase
{
    public function test_daily_stats_and_chart(): void
    {
        config(['database.default' => 'sms_stats', 'services.sms.unit_price' => 1.25,
            'database.connections.sms_stats' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::statement('create table bs_sms_logs (normalized_phone text, context text, provider_status text, created_at text)');
        $this->assertSame(0, (new TestSmsWidget())->getViewData()['total']);
        foreach ([
            ['111', '192.0.2.1', 'BLOCKED', 0],
            ['111', '192.0.2.1', 'BLOCKED', 9],
            ['111', '192.0.2.2', 'BLOCKED', 9],
            ['222', null, 'BLOCKED', 23],
            ['333', '192.0.2.3', 'OK', 1],
            ['444', '192.0.2.4', 'BLOCKED', -1],
            ['555', '192.0.2.5', 'BLOCKED', 24],
        ] as [$phone, $ip, $status, $hour]) {
            DB::table('bs_sms_logs')->insert(['normalized_phone' => $phone, 'context' => json_encode(['ip' => $ip]),
                'provider_status' => $status, 'created_at' => today()->addHours($hour)]);
        }
        $stats = (new TestSmsWidget())->getViewData();
        $this->assertSame(4, $stats['total']);
        $this->assertSame(2, $stats['ips']);
        $this->assertSame(2, $stats['hours'][9]);
        $this->assertSame('111', $stats['top']->first()->normalized_phone);
        $this->assertSame(3, $stats['top']->first()->total);
        \Livewire\Livewire::withoutLazyLoading()->test(TestSmsWidget::class)
            ->assertSee('5,00 грн')->assertSee('09:00 · 2');
    }

    public function test_midpoint_at_start_of_range_is_not_skipped(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'asn');
        try {
            $first = "130.49.75.0\t130.49.75.255\t44559\tCY\t";
            $last = "130.49.76.0\t130.49.79.255\t35830\tZA\tFast Servers\n";
            file_put_contents($path, str_pad($first, strlen($last) - 1, 'x')."\n".$last);
            $this->mock(SmsIpDirectory::class)->shouldReceive('path')->andReturn($path);
            $record = new SmsLog(['context' => ['ip' => '130.49.79.24']]);
            $page = new \App\Filament\Resources\Shop\SmsLogResource\Pages\ViewSmsLog();
            $list = $page->infolist(\Filament\Infolists\Infolist::make($page)->name('infolist')->record($record));
            $this->assertStringContainsString('(ZA)', $list->getComponent('ip_network.country')->toHtml());
            $this->assertStringContainsString('AS35830', $list->getComponent('ip_network.network')->toHtml());
        } finally {
            unlink($path);
        }
    }

    public function test_local_ip_ranges(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'asn');
        try {
            file_put_contents($path, "1.0.0.0\t1.0.0.255\t1\tUS\tFirst\n8.8.8.0\t8.8.8.255\t2\tUA\tSecond\n2606:4700::\t2606:4700::ffff\t3\tCA\tThird\n");
            $this->mock(SmsIpDirectory::class)->shouldReceive('path')->andReturn($path);
            $record = new SmsLog(['context' => ['ip' => '8.8.8.8']]);
            $this->assertStringContainsString('Україна', data_get($record, 'ip_network.country'));
            $this->assertSame('AS2 · Second', data_get($record, 'ip_network.network'));
            $this->assertNull(SmsIpDirectory::lookup('8.8.8.8', $path.'.missing'));
            $this->assertSame('US', SmsIpDirectory::lookup('1.0.0.0', $path)['country']);
            $this->assertSame('UA', SmsIpDirectory::lookup('8.8.8.255', $path)['country']);
            $this->assertSame('AS3 · Third', SmsIpDirectory::lookup('2606:4700::1', $path)['network']);
            $this->assertNull(SmsIpDirectory::lookup('8.8.9.0', $path));
            $this->assertNull(SmsIpDirectory::lookup('127.0.0.1', $path));
        } finally {
            unlink($path);
        }
    }
}

class TestSmsWidget extends SmsProtection
{
    public static function canView(): bool
    {
        return true;
    }

    public function getViewData(): array
    {
        return parent::getViewData();
    }
}
