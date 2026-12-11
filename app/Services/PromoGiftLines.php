<?php

namespace App\Services;

use App\Models\Shop\Order;
use App\Models\Shop\OrderItem;
use App\Models\Shop\Product;
use App\Models\Shop\PromoCode;

class PromoGiftLines
{
    public function add(Order $order, PromoCode $promo, Product $product, ?OrderItem $item): void
    {
        $meta = ['line_type' => 'promo_gift', 'promo_code_id' => $promo->id];
        if ($item && (int) $item->qty === 1) {
            $item->update([
                'unit_price' => $promo->giftUnitPrice(),
                'meta' => array_merge($item->meta ?? [], $meta, [
                    'promo_original_price' => $item->unit_price,
                    'promo_original_meta' => $item->meta,
                ]),
            ]);
        } elseif ($item) {
            $giftItem = $item->replicate();
            $giftItem->qty = 1;
            $giftItem->unit_price = $promo->giftUnitPrice();
            $giftItem->meta = array_merge($item->meta ?? [], $meta, ['promo_source_item_id' => $item->id]);
            $giftItem->save();
            foreach ($item->modifiers()->get() as $modifier) {
                $giftItem->modifiers()->save($modifier->replicate());
            }
            $item->decrement('qty');
        } else {
            $order->items()->create([
                'product_id' => $product->id,
                'sku' => $product->sku,
                'qty' => 1,
                'unit_price' => $promo->giftUnitPrice(),
                'currency' => $order->currency,
                'meta' => $meta,
            ]);
        }
        $order->unsetRelation('items');
    }

    public function remove(Order $order, OrderItem $oldGift): void
    {
        $order->unsetRelation('items');
        if (data_get($oldGift->meta, 'promo_original_price') !== null) {
            $oldGift->update([
                'unit_price' => data_get($oldGift->meta, 'promo_original_price'),
                'meta' => data_get($oldGift->meta, 'promo_original_meta'),
            ]);
            return;
        }

        if ($source = data_get($oldGift->meta, 'promo_source_item_id')) {
            $order->items()->whereKey($source)->increment('qty');
        }
        $oldGift->delete();
    }
}
