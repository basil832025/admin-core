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
