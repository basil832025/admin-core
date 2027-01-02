<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SmsBlockedIp extends Model
{
    protected $table = 'bs_sms_blocked_ips';

    protected $fillable = ['ip', 'country', 'network', 'reason', 'last_phone', 'last_blocked_at'];

    protected $casts = [
        'last_blocked_at' => 'datetime',
        'released_at' => 'datetime',
        'daily_repeats' => 'array',
    ];

    public static function installed(): bool
    {
        // Each project database may be migrated at a different time.
        return Schema::hasTable('bs_sms_blocked_ips');
    }

    public static function rejectRepeat(string $ip, string $phone): bool
    {
        if (! static::installed() || ! static::where('ip', $ip)->whereNull('released_at')->exists()) {
            return false;
        }

        return DB::transaction(function () use ($ip, $phone) {
            $entry = static::where('ip', $ip)->whereNull('released_at')->lockForUpdate()->first();
            if (! $entry) {
                return false;
            }
            $entry->countRepeat($phone);

            return true;
        }, 3);
    }

    public function countRepeat(string $phone): void
    {
        // Only today's breakdown is needed by the dashboard. Keep one row per IP.
        $now = now();
        $daily = $this->daily_repeats;
        if (($daily['date'] ?? null) !== $now->toDateString()) {
            $daily = ['date' => $now->toDateString()];
        }
        $hour = $now->hour;
        $daily['hours'][$hour] = ($daily['hours'][$hour] ?? 0) + 1;
        $daily['phones'][$phone] = ($daily['phones'][$phone] ?? 0) + 1;
        $this->daily_repeats = $daily;
        $this->last_phone = $phone;
        $this->last_blocked_at = $now;
        $this->blocks++;
        $this->save();
    }
}
