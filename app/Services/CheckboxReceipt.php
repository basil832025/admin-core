<?php

namespace App\Services;

use App\Models\Shop\CashalotLog;
use App\Models\Shop\Prro;
use LogicException;

final class CheckboxReceipt
{
    public static function sale(array $check, Prro $register, string $uuid, array $payment): array
    {
        $total = (int) round($check['CHECKTOTAL']['SUM'] * 100);
        $cash = $check['CHECKPAY'][0]['PAYFORMCD'] === 0;
        $pay = ['type' => $cash ? 'CASH' : 'CASHLESS', 'value' => $total];
        if (! $cash) {
            foreach (['transaction_id' => 'transaction_id', 'sender_card_mask2' => 'card_mask',
                'rrn_debit' => 'rrn', 'sender_card_type' => 'payment_system', 'sender_bank' => 'bank_name'] as $from => $to) {
                if ($to === 'card_mask' && ! preg_match('/[*xX]/', (string) ($payment[$from] ?? ''))) {
                    continue;
                }
                if (filled($payment[$from] ?? null)) {
                    $pay[$to] = (string) $payment[$from];
                }
            }
        }

        $body = ['id' => $uuid, 'goods' => [], 'payments' => [$pay]];
        $sum = 0;
        foreach ($check['CHECKBODY'] as $item) {
            $price = (int) round($item['PRICE'] * 100);
            $quantity = (int) round($item['AMOUNT'] * 1000);
            if ($price <= 0 || $quantity <= 0) {
                throw new LogicException('Перевірте ціну і кількість позицій Checkbox.');
            }
            $good = ['code' => (string) ($item['CODE'] ?? substr(hash('sha256', $item['NAME']), 0, 20)),
                'name' => $item['NAME'], 'price' => $price];
            if ($register->checkbox_tax !== null) {
                $good['tax'] = [(int) $register->checkbox_tax];
            }
            $body['goods'][] = ['good' => $good, 'quantity' => $quantity];
            $sum += (int) round($price * $quantity / 1000);
        }
        $discount = (int) round($check['CHECKTOTAL']['DISCOUNTSUM'] * 100);
        if ($sum - $discount !== $total || $total <= 0 || ! $body['goods']) {
            throw new LogicException('Сума позицій Checkbox не збігається із сумою чека.');
        }
        if ($discount) {
            $body['discounts'] = [['type' => 'DISCOUNT', 'mode' => 'VALUE', 'value' => $discount]];
        }

        return $body;
    }

    public static function refund(CashalotLog $sale, string $uuid): array
    {
        $body = $sale->request_payload;
        if (! $sale->external_id || empty($body['goods'])) {
            throw new LogicException('Відсутні дані вихідного чека.');
        }
        $body['id'] = $uuid;
        $body['related_receipt_id'] = $sale->external_id;
        foreach ($body['goods'] as &$line) {
            $line['is_return'] = true;
        }

        return $body;
    }
}
