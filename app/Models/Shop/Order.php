<?php

namespace App\Models\Shop;

use App\Models\DeliveryZone;
use App\Enums\OrderStatus;
use App\Models\Callcenter\Source;
use App\Models\Shop\Client;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
use Illuminate\Support\Carbon;
use App\Enums\PaymentMethodEnum;
use App\Services\LoyaltyService;
use App\Models\Shop\LoyaltyTransaction;
use App\Models\Shop\LiqPayLog;
use App\Models\Shop\CashalotLog;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use HasFactory;
    use SoftDeletes;
    use LogsActivity;

    public const AWAITING_PAYMENT_TIME = 'awaiting_payment';
    public const AWAITING_PAYPARTS_STATUSES = ['pending_payment', 'payment_redirected'];

    /**
     * @var string
     */
    protected $table = 'bs_shop_orders';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
      //  'number',
        'total_price',
        'subtotal',
        'discount_total',
        'shipping_total',
        'tax_total',
        'grand_total',
        'status',
        'client_address_id',
        'client_recipient_id',
        'recipient_surname',
        'recipient_name',
        'recipient_patronymic',
        'recipient_phone',
        'confirm_without_call',
        'gift_no_receipt',
        'extra_reason',
        'clients_id',
        'currency',
        'shipping_price',
        'shipping_method',
        'nova_delivery_type',
        'nova_city',
        'nova_city_details',
        'nova_city_ref',
        'nova_warehouse',
        'nova_warehouse_ref',
        'nova_ttn',
        'nova_status',
        'nova_payer',
        'nova_declared_value',
        'nova_cod_amount',
        'nova_ttn_created_at',
        'nova_tariff_type',
        'notes',
        'kitchen_note',
        'courier_comment',
        'courier_comment_changed_at',
        'courier_comment_read_at',
        'dat',
        'time_start',
        'time_order',
        'time_issue',
        'date_order',
        'self_pickup',
        'as_soon_possible',
        'payment',
        'payparts_bank_id',
        'payparts_status',
        'fiscalize_in_cashalot',
        'cash_from',
        'reason_non_payment',
        'sale_prc',
        'sale_sum',
        'total_price_sale',
        'short_name',
        'source_id',
        'external_order_id',
        'has_unmatched_items',
        'synced_at',
        'kitchen_print_count',
        'kitchen_last_printed_at',
        'delivery_zone_id',
        'zone_resolution_method',
        'zone_resolved_at',
    ];

    protected $casts = [
        'payment' => PaymentMethodEnum::class,
        'payparts_bank_id' => 'integer',
        'payparts_status' => 'string',
        'fiscalize_in_cashalot' => 'boolean',
        'status'       => OrderStatus::class, // раз ты уже используешь enum
        'status_times' => 'array',
        'dat' => 'date',
        'date_order' => 'date',
        'time_start' => 'datetime:H:i',
        'time_order' => 'datetime:H:i',
        'time_issue' => 'datetime:H:i',
        'self_pickup' => 'boolean',
        'as_soon_possible' => 'boolean',
        'sale_prc' => 'decimal:2',
        'cash_from' => 'decimal:2',
        'nova_declared_value' => 'decimal:2',
        'nova_cod_amount' => 'decimal:2',
        'nova_ttn_created_at' => 'datetime',
        'sale_sum' => 'decimal:2',
        'total_price_sale' => 'decimal:2',
        'source_id' => 'integer',
        'has_unmatched_items' => 'boolean',
        'confirm_without_call' => 'boolean',
        'gift_no_receipt' => 'boolean',
        'synced_at' => 'datetime',
        'kitchen_print_count' => 'integer',
        'kitchen_last_printed_at' => 'datetime',
        'courier_comment_changed_at' => 'datetime',
        'courier_comment_read_at' => 'datetime',
        'delivery_zone_id' => 'integer',
        'client_recipient_id' => 'integer',
        'zone_resolution_method' => 'string',
        'zone_resolved_at' => 'datetime',

    ];

    /** @return MorphOne<OrderAddress> */
  /*  public function address(): MorphOne
    {
        return $this->morphOne(OrderAddress::class, 'addressable');
    }*/
    // app/Models/Shop/Order.php
    /** Зафиксировать время для статуса в статус-таймлайне (JSON). */
    public function touchStatusTime(OrderStatus|string $status, ?\Carbon\Carbon $at = null, bool $overwrite = true): void
    {
        $status = $status instanceof OrderStatus ? $status->value : (string) $status;

        $times = $this->status_times ?? [];
        if ($overwrite || !isset($times[$status])) {
            $times[$status] = ($at ?? now())->format('Y-m-d H:i:s');
            $this->status_times = $times;
        }
    }
    public function clientOrders(): HasMany
    {
        // все заказы того же клиента (включая текущий — исключим его в менеджере)
        return $this->hasMany(self::class, 'clients_id', 'clients_id');
    }
    /**
     * Бонусные операции, связанные с этим заказом.
     */

    public function paymentLogs()
    {
        return $this->hasMany(\App\Models\Shop\LiqPayLog::class, 'shop_order_id');
    }
    public function paypartsTransactions(): HasMany
    {
        return $this->hasMany(PaypartsTransaction::class, 'shop_order_id');
    }
    public function lastPaypartsTransaction(): HasOne
    {
        return $this->hasOne(PaypartsTransaction::class, 'shop_order_id')->latestOfMany();
    }
    public function paypartsRefunds(): HasMany
    {
        return $this->hasMany(PaypartsRefund::class, 'shop_order_id');
    }
    public function paypartsBank(): BelongsTo
    {
        return $this->belongsTo(PaypartsBank::class, 'payparts_bank_id');
    }
    public function loyaltyTransactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class, 'order_id');
    }
    public function clientAddress()
    {
        return $this->belongsTo(\App\Models\Shop\ClientAddress::class, 'client_address_id');
    }

    public function clientRecipient(): BelongsTo
    {
        return $this->belongsTo(ClientRecipient::class, 'client_recipient_id');
    }
    public function kitchenTicket()
    {
        return $this->hasOne(\App\Models\Kitchen\KitchenTicket::class, 'order_id');
    }

    public function adjustments()
    {
        return $this->hasMany(\App\Models\Shop\OrderAdjustment::class, 'shop_order_id');
    }
    public function liqpayLogs(): HasMany
    {
        return $this->hasMany(LiqPayLog::class, 'shop_order_id');
    }

    public function lastLiqpayLog(): HasOne
    {
        // последний лог по этому заказу
        return $this->hasOne(LiqPayLog::class, 'shop_order_id')->latestOfMany();
    }

    public function cashalotLogs(): HasMany
    {
        return $this->hasMany(CashalotLog::class, 'shop_order_id');
    }

    public function lastCashalotLog(): HasOne
    {
        return $this->hasOne(CashalotLog::class, 'shop_order_id')->latestOfMany();
    }

    public function resolveSpentBonuses(): float
    {
        $spentFromTransactions = (float) abs(
            $this->loyaltyTransactions()->where('amount', '<', 0)->sum('amount')
        );

        $spentFromAdjustments = (float) abs(
            $this->adjustments()
                ->whereNull('shop_order_item_id')
                ->whereIn('type', ['loyalty', 'loyalty_spent', 'bonus_spent'])
                ->sum('amount')
        );

        $spentFromSaleSum = max(0, (float) ($this->sale_sum ?? 0));

        return max($spentFromTransactions, $spentFromAdjustments, $spentFromSaleSum);
    }

    public function resolveDiscountAmount(): float
    {
        $recordDiscount = (float) ($this->discount_total ?? 0);

        if (abs($recordDiscount) < 0.0001) {
            $recordDiscount = (float) $this->adjustments()->sum('amount');
        }

        return (float) $recordDiscount;
    }

    public function resolveDeliveryBaseAmount(
        ?float $baseTotal = null,
        ?float $discountTotal = null,
        ?float $bonuses = null,
    ): float {
        $baseTotal ??= (float) ($this->subtotal ?? 0);

        if ($baseTotal <= 0.0001) {
            $baseTotal = (float) ($this->total_price ?? 0);
        }

        $discountTotal ??= $this->resolveDiscountAmount();
        $bonuses ??= $this->resolveSpentBonuses();

        return max(0, round($baseTotal + $discountTotal - $bonuses, 2));
    }

    public function resolveDeliveryAmount(?float $override = null): float
    {
        if ((bool) ($this->self_pickup ?? false)) {
            return 0.0;
        }

        if ($override !== null) {
            return max(0, (float) $override);
        }

        return max(
            (float) ($this->shipping_total ?? 0),
            (float) ($this->shipping_price ?? 0)
        );
    }

    public function resolvePayableAmount(?float $baseTotal = null, ?float $deliveryPrice = null): float
    {
        $bonuses = $this->resolveSpentBonuses();
        $recordDelivery = $this->resolveDeliveryAmount();
        $deliveryPrice = $this->resolveDeliveryAmount($deliveryPrice);

        $recordSubtotal = (float) ($this->subtotal ?? 0);
        $recordDiscount = $this->resolveDiscountAmount();

        $baseTotal ??= $recordSubtotal > 0
            ? $recordSubtotal
            : (float) ($this->total_price ?? 0);

        if ($bonuses <= 0.0001) {
            $baseNoBonusFromRecord = $recordSubtotal + $recordDiscount + $recordDelivery;
            $grand = (float) ($this->grand_total ?? 0);

            if (abs($grand - $baseNoBonusFromRecord) < 0.01) {
                $final = $grand + ($deliveryPrice - $recordDelivery);
            } else {
                $final = $baseTotal + $deliveryPrice + $recordDiscount;
            }

            return max(0, (float) $final);
        }

        $baseNoBonusFromRecord = $recordSubtotal + $recordDiscount + $recordDelivery;
        $grand = (float) ($this->grand_total ?? 0);
        $grandAdjustedToFormDelivery = $grand + ($deliveryPrice - $recordDelivery);

        $grandIncludesBonuses = $bonuses > 0
            && abs($grand - ($baseNoBonusFromRecord - $bonuses)) < 0.01;
        $grandExcludesBonuses = $bonuses > 0
            && abs($grand - $baseNoBonusFromRecord) < 0.01;

        if ($grandIncludesBonuses) {
            $final = $grandAdjustedToFormDelivery;
        } elseif ($grandExcludesBonuses) {
            $final = $baseNoBonusFromRecord - $bonuses + ($deliveryPrice - $recordDelivery);
        } else {
            $final = $baseTotal + $deliveryPrice - $bonuses;
        }

        return max(0, (float) $final);
    }
    private ?string $deletionReason = null;

    public function deleteWithReason(string $reason): bool
    {
        $this->deletionReason = trim(validator(['reason' => $reason], [
            'reason' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
        ])->validate()['reason']);

        try {
            return (bool) $this->delete();
        } finally {
            $this->deletionReason = null;
        }
    }

    public function tapActivity(\Spatie\Activitylog\Contracts\Activity $activity, string $event): void
    {
        if ($event === 'deleted' && $this->deletionReason !== null) {
            $activity->properties = $activity->properties->merge([
                'order_id' => $this->getKey(),
                'deletion_reason' => $this->deletionReason,
            ]);
        }
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('order')
            ->logFillable()          // или ->logAttributes([...])
            ->logOnlyDirty()         // только изменённые поля
            ->dontSubmitEmptyLogs(); // пустые не пишем
    }

    // Человекочитаемое описание
    public function getDescriptionForEvent(string $event): string
    {
        return match ($event) {
            'created' => 'Создание заказа',
            'updated' => 'Изменение заказа',
            'deleted' => 'Удаление заказа',
            'restored'=> 'Восстановление заказа',
            default   => ucfirst($event).' заказа',
        };
    }
    /** @return BelongsTo<Customer,self> */
    public function clients(): BelongsTo //Один заказ принадлежит одному клиенту.
    {
        return $this->belongsTo(Client::class, 'clients_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class, 'source_id');
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }

    /** @return HasMany<OrderItem> */
    public function items(): HasMany //Один заказ (Order) имеет много товаров (OrderItem).
    {
        return $this->hasMany(OrderItem::class, 'shop_order_id');
    }
    // когда создаётся заказ — ставим отметку времени для стартового статуса
    public static function fulfillmentLeadMinutes(bool $pickup): int
    {
        if (! $pickup) {
            return 60;
        }

        return config('project.name') === '3piroga' ? 20 : 15;
    }

    protected static function booted(): void
    {
        // при создании — зафиксировать время старта статуса
        static::creating(function (self $order) {
            if ($order->getKey()) {
                $order->setAttribute($order->getKeyName(), null);
            }
            if (blank($order->currency)) {
                $order->currency = 'UAH';
            }
            // если статус ещё не выставлен — берём дефолт
            $status = $order->status ?? OrderStatus::New;        // enum-объект
            $times = [$status->value => now()->toDateTimeString()];
            $order->status_times = $order->withAwaitingPaymentTime($times);
            if (blank($order->dat)) {
                $order->dat = now()->toDateString();
            }
            if (blank($order->time_start)) {
                $order->time_start = now()->format('H:i');
            }
            if (blank($order->time_order) && $order->time_start) {
                $start = Carbon::parse($order->time_start);

                $order->time_order = $start->addMinutes(static::fulfillmentLeadMinutes((bool) $order->self_pickup))->format('H:i');
            }

            // date_order по умолчанию = dat
            if (! $order->date_order && $order->dat) {
                $order->date_order = $order->dat;
            }
            static::created(function (self $order) {
                // присваиваем номер вида OR-00025 после того как БД дала auto-id
                if (blank($order->number) || $order->number === 'OR-00000') {
                    $order->forceFill([
                        'number' => 'OR-' . str_pad((string) $order->getKey(), 5, '0', STR_PAD_LEFT),
                    ])->saveQuietly();
                }
            });
        });

        // при обновлении — дописывать время смены статуса
        static::updating(function (self $order) {
            $times = $order->status_times ?? [];
            if (is_string($times)) {
                $decoded = json_decode($times, true);
                $times = is_array($decoded) ? $decoded : [];
            }
            if (! is_array($times)) {
                $times = [];
            }
            if (! isset($times[OrderStatus::New->value]) && $order->created_at) {
                $times[OrderStatus::New->value] = $order->created_at->format('Y-m-d H:i:s');
            }

            if ($order->isDirty('status')) {
                $status = $order->status ?? OrderStatus::New;
                $times[$status->value] = now()->toDateTimeString();
            }

            $order->status_times = $order->withAwaitingPaymentTime($times);
            $originalStatus = $order->getOriginal('status');
            $newStatus      = $order->status;

            // приводим к строкам (на случай enum / строки)
            $oldCode = $originalStatus instanceof OrderStatus ? $originalStatus->value : $originalStatus;
            $newCode = $newStatus      instanceof OrderStatus ? $newStatus->value      : $newStatus;

            if (config('project.name') === 'duxi'
                && $oldCode === OrderStatus::Cart->value
                && $newCode === OrderStatus::New->value) {
                $placedAt = now();
                $order->created_at = $placedAt;
                $order->dat = $placedAt->toDateString();
                $order->time_start = $placedAt->format('H:i');
                $order->date_order = $placedAt->toDateString();
                $order->time_order = $placedAt->format('H:i');
                $times[OrderStatus::New->value] = $placedAt->toDateTimeString();
                $order->status_times = $times;
            }

            // интересует только первый переход В "delivered"
            if ($newCode !== OrderStatus::Delivered->value || $oldCode === OrderStatus::Delivered->value) {
                return;
            }

        // если paid_at ещё пустой — считаем, что оплата произошла сейчас
        if (empty($order->paid_at)) {
            $order->paid_at = now();
            // saveQuietly — без повторного срабатывания событий, чтобы не зациклиться
            $order->saveQuietly();
        }

        /** @var LoyaltyService $loyalty */
        $loyalty = app(LoyaltyService::class);

        // начисление X% от чека
        $loyalty->accrueOnPaidOrder($order);

        // приветственный бонус за первый заказ
        $loyalty->grantWelcomeBonusIfNeeded($order);
        });
        static::saving(function (self $order) {
            // базовая сумма из items (если связь подгружена)
            $order->loadMissing('items.modifiers');

            $base = $order->items->sum(function ($item) {
                $qty  = (float) $item->qty;
                $price = (float) $item->unit_price;
                $mods  = collect($item->modifiers ?? []);
                $modsSum = $mods->sum(fn ($m) => (float) ($m['price_modifier'] ?? 0));
                return $qty * ($price + $modsSum);
            });

            $salePrc = max(0, min(100, (float) ($order->sale_prc ?? 0)));
            $saleSum = max(0, (float) ($order->sale_sum ?? 0));

            $discPrc = round($base * $salePrc / 100, 2);
            $order->total_price_sale = max(0, round($base - $discPrc - $saleSum, 2));
        });
    }

    private function withAwaitingPaymentTime(array $times): array
    {
        if (config('project.name') !== '3piroga') {
            return $times;
        }

        $awaitingPayment = static fn ($status, $payment, $paypartsStatus): bool =>
            $status === OrderStatus::Cart
            && ($payment === PaymentMethodEnum::LIQPAY
                || ($payment === PaymentMethodEnum::PAYPARTS
                    && in_array($paypartsStatus, self::AWAITING_PAYPARTS_STATUSES, true)));

        if ($awaitingPayment($this->status, $this->payment, $this->payparts_status)
            && ! $awaitingPayment($this->getOriginal('status'), $this->getOriginal('payment'), $this->getOriginal('payparts_status'))) {
            $times[self::AWAITING_PAYMENT_TIME] = now()->toDateTimeString();
        }

        return $times;
    }

    /** Удобный геттер: когда впервые/в последний раз был установлен данный статус */
    public function statusTime(OrderStatus|string $status): ?Carbon
    {
        $code = $status instanceof OrderStatus ? $status->value : $status;
        $ts = data_get($this->status_times, $code);

        return $ts ? Carbon::parse($ts) : null;
    }

    /**
     * Когда заказ был фактически оформлен (переход в статус New).
     */
    public function placedAt(): ?Carbon
    {
        $placedAt = $this->statusTime(OrderStatus::New);
        if ($placedAt) {
            return $placedAt;
        }

        if ($this->dat) {
            $placedAt = $this->dat instanceof Carbon
                ? $this->dat->copy()
                : Carbon::parse((string) $this->dat);

            if ($this->time_start) {
                try {
                    $time = $this->time_start instanceof Carbon
                        ? $this->time_start->format('H:i:s')
                        : (string) $this->time_start;

                    $placedAt->setTimeFromTimeString($time);
                } catch (\Throwable) {
                    // Оставляем только дату, если время не удалось распарсить.
                }
            }

            return $placedAt;
        }

        return $this->created_at ? $this->created_at->copy() : null;
    }

    public function recalculateTotalPrice(): void
    {
        $this->loadMissing('items.modifiers');

        $this->total_price = $this->items->sum(function ($item) {
            $qty = (float) $item->qty;
            $unitPrice = (float) $item->unit_price;
            $modifiers = $item->modifiers ?? collect();
            $modifierSum = $modifiers->sum(fn ($m) => (float) $m['price_modifier'] ?? 0);
            return $qty * ($unitPrice + $modifierSum);
        });

        $this->saveQuietly();
    }

  /*  protected static function booted()
    {
        static::saving(function (Order $order) {
            $order->total_price = $order->items->sum(function ($item) {
                $qty = (float) $item->qty;
                $unitPrice = (float) $item->unit_price;

                $modifiers = $item->modifiers ?? collect();

                $modifierSum = $modifiers->sum(function ($mod) {
                    return (float) $mod->price_modifier;
                });

                return $qty * ($unitPrice + $modifierSum);
            });
        });

    }*/
    /** @return HasMany<Payment> */
   /* public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }*/
}
