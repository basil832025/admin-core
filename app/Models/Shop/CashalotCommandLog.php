<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Model;

class CashalotCommandLog extends Model
{
    protected $table = 'bs_cashalot_command_logs';

    public function prro(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Prro::class);
    }

    protected $fillable = [
        'provider', 'prro_id', 'duration_ms',
        'admin_user_id',
        'command',
        'prro_num_fiscal',
        'request_payload',
        'response_payload',
        'status',
        'error_code',
        'error_message',
        'result_num_fiscal',
        'shift_id',
    ];

    public static function recordShiftState(Prro $register, string $operation, array $response): void
    {
        $opening = $operation === 'OpenShift';
        if (! in_array($operation, ['OpenShift', 'CloseShift', 'Cleanup'], true)
            || strtolower($response['ErrorCode'] ?? ($register->provider === 'checkbox' ? 'ok' : '')) !== 'ok') {
            return;
        }
        $confirmed = $register->provider === 'checkbox'
            ? ($response['status'] ?? '') === ($opening ? 'OPENED' : 'CLOSED')
            : (string) ($response['ShiftState'] ?? '') === ($opening ? '1' : '0');
        if (! $confirmed) {
            return;
        }

        static::create([
            'provider' => $register->provider, 'prro_id' => $register->id,
            'prro_num_fiscal' => $register->prro_number, 'admin_user_id' => auth('admin')->id(),
            'command' => $opening ? 'ShiftOpened' : 'ShiftClosed', 'status' => 'success',
            'shift_id' => $response['ShiftId'] ?? $response['shift_id'] ?? null,
            'request_payload' => ['operation' => $operation, 'test' => (bool) $register->is_test],
            'response_payload' => array_intersect_key($response, array_flip([
                'ErrorCode', 'ShiftState', 'ShiftId', 'ZRepPresent', 'Testing', 'opened_at', 'closed_at',
                'status', 'shift_id', 'NextLocalNum', 'OpenShiftFiscalNum', 'LastFiscalNum',
            ])),
        ]);
    }

    public static function lastShiftState(Prro $register): ?self
    {
        return static::where('provider', $register->provider)->where('prro_id', $register->id)
            ->where('prro_num_fiscal', $register->prro_number)->where('status', 'success')
            ->whereIn('command', ['ShiftOpened', 'ShiftClosed'])->latest('id')->first();
    }

    public static function sanitize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (preg_match('/password|key|certificate|pin|token|authorization|secret|OfflineSeed/i', (string) $key)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::sanitize($value);
            }
        }

        return $data;
    }

    public function getRequestPayloadAttribute($value): array
    {
        return self::sanitize(json_decode($value ?? '[]', true) ?: []);
    }

    public function getResponsePayloadAttribute($value): array
    {
        return self::sanitize(json_decode($value ?? '[]', true) ?: []);
    }

    protected $casts = [
        'request_payload' => 'array',
        'response_payload' => 'array',
    ];
}
