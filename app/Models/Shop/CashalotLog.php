<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashalotLog extends Model
{
    protected $table = 'bs_cashalot_logs';

    public function scopeSales(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where(fn ($q) => $q->where('operation', 'sale')->orWhere(fn ($legacy) => $legacy
            ->whereNull('operation')->where(fn ($type) => $type->whereNull('payment_type')
            ->orWhere('payment_type', '!=', 'Cashalot return'))));
    }

    public function scopeReturns(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where(fn ($q) => $q->where('operation', 'return')->orWhere('payment_type', 'Cashalot return'));
    }

    public function canResubmitCashalot(): bool
    {
        return $this->provider === 'cashalot' && $this->operation === 'sale' && $this->status === 'unknown'
            && $this->shop_order_id && $this->prro_id && $this->register_number && $this->external_id
            && ! $this->num_fiscal && ! $this->fiscalized_at && ! $this->source_id
            && in_array($this->error_code, ['ShiftNotOpened', 'CheckLocalNumberInvalid'], true)
            && ($this->response_payload['ErrorCode'] ?? null) === $this->error_code
            && empty($this->response_payload['NumFiscal']) && empty($this->response_payload['Offline'])
            && (int) ($this->response_payload['NumLocal'] ?? 0) === 0;
    }

    public function reviewFingerprint(): string
    {
        $lastAttempt = \Illuminate\Support\Facades\DB::table('bs_shop_fiscal_attempts')
            ->where('receipt_id', $this->id)->max('id');

        return hash('sha256', serialize([$this->getRawOriginal(), config('project.name'), $lastAttempt]));
    }

    public function canInspectRejection(): bool
    {
        return $this->provider === 'checkbox' && $this->status === 'failed'
            && $this->prro_id && $this->external_id
            && in_array($this->response_payload['status'] ?? '', ['ERROR', 'CANCELLED'], true);
    }

    public static function allowed(string $permission): bool
    {
        $user = auth('admin')->user();

        return $user && ($user->hasRole(config('shield.super_admin.name', 'super_admin')) || $user->can($permission));
    }

    public function prro(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Prro::class);
    }

    protected $fillable = [
        'provider', 'prro_id', 'duration_ms',
        'operation', 'external_id', 'register_number', 'source_id', 'email_status', 'operator_id', 'test_mode',
        'shop_order_id',
        'liqpay_log_id',
        'status',
        'error_code',
        'error_message',
        'num_fiscal',
        'receipt_url',
        'check_sum',
        'payment_type',
        'consumer_service_type',
        'consumer_phone',
        'consumer_status',
        'consumer_error_code',
        'consumer_error_message',
        'request_payload',
        'response_payload',
        'consumer_response_payload',
        'fiscalized_at',
        'sent_to_consumer_at',
    ];

    protected $casts = [
        'request_payload' => 'array',
        'response_payload' => 'array',
        'consumer_response_payload' => 'array',
        'check_sum' => 'decimal:2',
        'fiscalized_at' => 'datetime',
        'sent_to_consumer_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'shop_order_id');
    }

    public function liqpayLog(): BelongsTo
    {
        return $this->belongsTo(LiqPayLog::class, 'liqpay_log_id');
    }
}
