<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class Department extends Model
{
    protected $table = 'bs_departments';

    protected $fillable = ['name', 'api_base_url', 'api_key', 'tenant_code', 'printer_selector', 'is_active'];

    protected $hidden = ['api_key'];

    protected $casts = ['api_key' => 'encrypted', 'is_active' => 'boolean'];

    public static function createWithPrintSettings(array $data): self
    {
        return DB::transaction(function () use ($data) {
            $settings = Setting::query()->lockForUpdate()->first() ?? Setting::current();
            $first = ! Department::query()->exists();
            $admin = $settings->admin_settings ?? [];
            if (Arr::pull($data, 'import_key')) {
                $data['api_key'] = $first ? data_get($admin, 'printservice.api_key') : null;
            }
            if (blank($data['api_key'] ?? null)) {
                throw ValidationException::withMessages(['api_key' => 'Укажите Site API Key.']);
            }

            $department = Department::create($data);
            if ($first) {
                PrintOperationProfile::whereNull('department_id')->update(['department_id' => $department->id]);
                Arr::forget($admin, [
                    'printservice.api_key', 'printservice.api_base_url', 'printservice.tenant_code',
                    'printservice.printer_selector', 'printservice.printer_id', 'printservice.printer_name',
                ]);
                $settings->update(['admin_settings' => $admin]);
            }

            return $department;
        });
    }

    public static function available(): bool
    {
        return config('project.name') === '3piroga' && once(fn () => Schema::hasTable('bs_departments'));
    }

    public static function routesPrinting(): bool
    {
        return static::available() && static::query()->exists();
    }
}
