<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Model;

class Prro extends Model
{
    protected $table = 'bs_shop_prros';

    protected $hidden = ['checkbox_license', 'checkbox_pin', 'protected_key', 'protected_password',
        'key_base64', 'key_password', 'certificate_base64'];

    public static function options(): array
    {
        return static::where('is_active', true)->get()->mapWithKeys(fn (self $r) => [
            $r->id => $r->organization_name.' • '.$r->provider.' • '.$r->prro_number.($r->is_test ? ' (тест)' : ''),
        ])->all();
    }

    public static function automatic(): ?self
    {
        $rows = static::where('is_active', true)->where('use_for_liqpay', true)->limit(2)->get();
        throw_if($rows->count() > 1, new \LogicException('Обрано кілька автоматичних кас.'));

        return $rows->first();
    }

    protected $fillable = [
        'provider', 'is_test', 'checkbox_license', 'checkbox_pin', 'checkbox_tax', 'checkbox_sms',
        'protected_key', 'protected_password',
        'registered_at',
        'certificate_expires_at',
        'organization_name',
        'prro_number',
        'certificate_path',
        'certificate_base64',
        'key_path',
        'key_base64',
        'key_password',
        'use_for_liqpay',
        'is_active',
    ];

    protected $casts = [
        'checkbox_license' => 'encrypted', 'checkbox_pin' => 'encrypted',
        'protected_key' => 'encrypted', 'protected_password' => 'encrypted',
        'is_test' => 'boolean', 'checkbox_sms' => 'boolean',
        'registered_at' => 'date',
        'certificate_expires_at' => 'date',
        'use_for_liqpay' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $record) {
            if ($record->isDirty(['provider', 'prro_number', 'is_test']) && CashalotLog::where('prro_id', $record->id)->exists()) {
                throw new \LogicException('Для іншої каси чи режиму створіть окремий запис.');
            }
        });
        static::deleting(function (self $record) {
            if (CashalotLog::where('prro_id', $record->id)->exists()) {
                throw new \LogicException('Каса має чеки. Її можна деактивувати.');
            }
        });
        static::saved(function (self $record): void {
            if (! $record->use_for_liqpay) {
                return;
            }

            self::query()
                ->whereKeyNot($record->id)
                ->where('use_for_liqpay', true)
                ->update(['use_for_liqpay' => false]);
        });
    }
}
