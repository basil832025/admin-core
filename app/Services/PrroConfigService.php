<?php

namespace App\Services;

use App\Models\Shop\Prro;

class PrroConfigService
{
    public function getForCashalot(?Prro $record = null): array
    {
        $record ??= Prro::automatic();
        if ($record && $record->provider !== 'cashalot') {
            throw new \LogicException('Ця каса не належить Cashalot.');
        }

        return [
            'prro_id' => $record?->id, 'is_test' => $record?->is_test,
            'numfiscal' => trim((string) ($record?->prro_number ?? config('cashalot.numfiscal'))),
            'certificate' => trim((string) ($record ? $record->certificate_base64 : config('cashalot.certificate'))),
            'key' => trim((string) ($record ? ($record->protected_key ?? $record->key_base64) : config('cashalot.key'))),
            'password' => (string) ($record ? ($record->protected_password ?? $record->key_password) : config('cashalot.password')),
            'source' => $record ? 'prro' : 'config',
        ];
    }
}
