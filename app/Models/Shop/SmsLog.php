<?php

namespace App\Models\Shop;

use App\Services\Sms\SmsIpDirectory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsLog extends Model
{
    protected $table = 'bs_sms_logs';

    protected $fillable = [
        'client_id',
        'channel',
        'message_type',
        'phone',
        'normalized_phone',
        'sender',
        'provider_request_id',
        'provider_status',
        'delivery_status',
        'http_status',
        'success',
        'error_message',
        'message_preview',
        'message_text',
        'context',
        'provider_payload',
        'provider_response',
        'delivery_checked_at',
    ];

    protected $casts = [
        'success' => 'boolean',
        'context' => 'array',
        'provider_payload' => 'array',
        'provider_response' => 'array',
        'delivery_checked_at' => 'datetime',
    ];

    protected function ipNetwork(): Attribute
    {
        return Attribute::get(function () {
            $ip = $this->context['ip'] ?? null;
            $network = is_string($ip) ? SmsIpDirectory::lookup($ip) : null;
            if ($network && preg_match('/^[A-Z]{2}$/', $network['country'])) {
                $code = $network['country'];
                $network['country'] = \Locale::getDisplayRegion('und_'.$code, 'uk').' ('.$code.')';
            }

            return $network;
        })->shouldCache();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }
}
