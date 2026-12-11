<?php

namespace App\Services\Callcenter;

use App\Models\Shop\Order;
use App\Models\Shop\PromoCode;
use App\Services\DeliveryCalculationService;
use App\Services\OrderPricing;
use App\Services\PromoGiftLines;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderCouponService
{
    public function __construct(
        private readonly OrderPricing $pricing,
        private readonly PromoGiftLines $gifts,
        private readonly DeliveryCalculationService $delivery,
    ) {}

    public function apply(Order $order, string $code, ?int $giftProductId, string $selection, Carbon $moment, bool $strict = true): void
    {
        if (config('project.name') !== '3piroga') {
            return;
        }

        DB::transaction(function () use ($order, $code, $giftProductId, $selection, $moment, $strict): void {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $previous = $lockedOrder->adjustments()->where('type', 'coupon')->first();
            $oldGift = $lockedOrder->items()->where('meta->line_type', 'promo_gift')->first();

            $code = mb_strtoupper(trim($code));
            $promoId = $code !== '' ? PromoCode::active()->where('code', $code)->value('id') : null;
            $previousIds = collect([$previous?->promo_code_id, data_get($oldGift?->meta, 'promo_code_id')])->filter()->unique();
            $promoIds = $previousIds->merge([$promoId])->filter()->unique()->values()->all();
            $promos = PromoCode::withTrashed()->whereKey($promoIds)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($previousIds->filter(fn ($id) => (int) $id !== (int) $promoId) as $previousId) {
                $promos->get($previousId)?->unmarkUsed($lockedOrder->id);
            }

            if ($oldGift) {
                $this->gifts->remove($lockedOrder, $oldGift);
            }

            $lockedOrder->adjustments()->where('type', 'coupon')->delete();
            $this->pricing->recalc($lockedOrder);
            $promo = $promos->get($promoId);
            if ($code !== '' && ! $this->applyCoupon($lockedOrder, $promo, $giftProductId, $selection, $moment)) {
                if ($strict) {
                    throw ValidationException::withMessages([
                        'code' => 'Промокод не діє для цього замовлення. Перевірте умови та вибір подарунка.',
                    ]);
                }

                $promo?->unmarkUsed($lockedOrder->id);
                if ($promo && ! $promo->trashed()) {
                    $this->storeCoupon($lockedOrder, $promo, $giftProductId, 0.0);
                }
            }

            $lockedOrder->unsetRelation('adjustments');
            $lockedOrder->recalculateTotalPrice();
            $this->pricing->recalc($lockedOrder);

            if ($lockedOrder->shipping_method === 'delivery' && ! $lockedOrder->self_pickup) {
                $quote = $this->delivery->calculateDelivery($lockedOrder);
                if ($quote['zone']) {
                    $lockedOrder->shipping_price = (float) $quote['price'];
                    $this->pricing->recalc($lockedOrder);
                }
            }
        });

        $order->refresh();
    }

    private function applyCoupon(Order $order, ?PromoCode $promo, ?int $giftProductId, string $selection, Carbon $moment): bool
    {
        if (! $promo || $promo->trashed() || ! $promo->canApplyForClient($order->clients_id, $order->clients?->phone, $order->id)
            || ! $promo->matchesFulfillmentMethod($order)) {
            return false;
        }

        $amount = 0.0;
        if ($promo->isGift()) {
            $programDiscount = $this->pricing->selectedPromoDiscount($order, $selection, $moment);
            if (! $promo->meetsMinimum($order, $programDiscount)) {
                return false;
            }

            $tier = $promo->tierGift($order, $programDiscount);
            $product = $promo->hasGiftTiers() ? ($tier['product'] ?? null) : $promo->availableGift();
            if ($promo->isPersonalGift() && ! $promo->hasGiftTiers()) {
                $choices = $promo->giftChoices();
                if ($choices->isNotEmpty()) {
                    $product = $choices->firstWhere('id', $giftProductId);
                }
            }

            if (! $product) {
                return false;
            }

            $this->gifts->add($order, $promo, $product, $tier['item'] ?? null);
        } else {
            $amount = $this->pricing->calculateCouponAmountWithSelectedPromo($order, $promo, $selection, $moment);
            if ($amount >= 0) {
                return false;
            }
        }

        $this->storeCoupon($order, $promo, $giftProductId, $amount);
        $promo->markUsed($order->clients_id, $order->id);

        return true;
    }

    private function storeCoupon(Order $order, PromoCode $promo, ?int $giftProductId, float $amount): void
    {
        $order->adjustments()->create([
            'type' => 'coupon',
            'label' => 'Промокод ' . $promo->code,
            'amount' => $amount,
            'promo_code_id' => $promo->id,
            'meta' => ['code' => $promo->code, 'callcenter' => true, 'gift_product_id' => $giftProductId],
        ]);
    }
}
