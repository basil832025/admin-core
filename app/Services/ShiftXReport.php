<?php

namespace App\Services;

use RuntimeException;

final class ShiftXReport
{
    // Store monetary values in kopecks for both providers. Missing fields stay unknown.
    private static function money(mixed $value): ?int
    {
        return is_numeric($value) ? (int) round((float) $value * 100) : null;
    }

    public static function cashalot(array $response): array
    {
        $totals = $response['Totals'] ?? [];
        $sales = $totals['ZREPREALIZ'] ?? [];
        $returns = $totals['ZREPRETURN'] ?? [];
        $text = base64_decode($response['Visualization'] ?? '', true);
        $text = $text && mb_check_encoding($text, 'UTF-8') ? trim($text) : '';
        if (! is_numeric($sales['SUM'] ?? null) && ! is_numeric($returns['SUM'] ?? null) && $text === '') {
            throw new RuntimeException('Cashalot не повернув підсумків зміни.');
        }

        $payments = [];
        foreach (['sales' => $sales, 'returns' => $returns] as $side => $section) {
            foreach ($section['PAYFORMS'] ?? [] as $row) {
                $label = trim($row['PAYFORMNM'] ?? '') ?: 'Форма №'.($row['PAYFORMCD'] ?? '—');
                $key = ($row['PAYFORMCD'] ?? '').':'.$label;
                $payments[$key] ??= ['label' => $label, 'sales' => 0, 'returns' => 0];
                $payments[$key][$side] += self::money($row['SUM'] ?? null)
                    ?? throw new RuntimeException('Неповна сума за формою оплати.');
            }
        }

        return [
            'opened' => $response['ShiftOpened'], 'text' => $text,
            'sales' => self::money($sales['SUM'] ?? null), 'returns' => self::money($returns['SUM'] ?? null),
            'salesCount' => $sales['ORDERSCNT'] ?? null, 'returnsCount' => $returns['ORDERSCNT'] ?? null,
            'in' => self::money($totals['ZREPBODY']['SERVICEINPUT'] ?? null),
            'out' => self::money($totals['ZREPBODY']['SERVICEOUTPUT'] ?? null),
            'payments' => array_values($payments),
        ];
    }

    public static function checkbox(array $report, ?string $opened): array
    {
        if (! isset($report['sell_receipts_count'], $report['return_receipts_count'])
            || (! $report['payments'] && ($report['sell_receipts_count'] || $report['return_receipts_count']))) {
            throw new RuntimeException('Checkbox повернув неповні підсумки зміни.');
        }
        $result = ['opened' => $opened, 'text' => '', 'salesCount' => $report['sell_receipts_count'],
            'returnsCount' => $report['return_receipts_count'], 'payments' => [],
            'sales' => 0, 'returns' => 0, 'in' => 0, 'out' => 0];
        foreach ($report['payments'] as $row) {
            foreach (['sales' => 'sell_sum', 'returns' => 'return_sum', 'in' => 'service_in', 'out' => 'service_out'] as $key => $field) {
                if (! is_numeric($row[$field] ?? null)) {
                    throw new RuntimeException('Checkbox повернув неповні суми за формою оплати.');
                }
                $result[$key] += (int) $row[$field];
            }
            $result['payments'][] = ['label' => $row['label'] ?? $row['type'] ?? 'Інше',
                'sales' => $row['sell_sum'], 'returns' => $row['return_sum']];
        }

        return $result;
    }
}
