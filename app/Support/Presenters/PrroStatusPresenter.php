<?php

namespace App\Support\Presenters;

final class PrroStatusPresenter
{
    private static function kyivTime(mixed $value): string
    {
        if (is_string($value) && preg_match('/^[1-9]\d{3}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:?\d\d)?$/D', $value)) {
            try {
                $zone = new \DateTimeZone('Europe/Kyiv');
                $date = new \DateTimeImmutable($value, $zone);
                if (! \DateTimeImmutable::getLastErrors()) {
                    return $date->setTimezone($zone)->format('d.m.Y H:i:s');
                }
            } catch (\Exception) {
                return 'Час недоступний';
            }
        }

        return 'Час недоступний';
    }

    public static function present(array $data, string $provider, string $number, bool $test): array
    {
        $checkbox = $provider === 'checkbox';
        $base = [
            'provider' => $checkbox ? 'Checkbox' : 'Cashalot',
            'number' => $number,
            'test' => $test || ! empty($data['Testing']),
        ];
        $error = $data['ErrorCode'] ?? ($checkbox ? 'Ok' : '');
        // Failed state requests may contain zeroes for every field, including ShiftState.
        if (strtolower((string) $error) !== 'ok') {
            $mismatch = $error === 'InconsistentRegistrarState';
            return $base + [
                'title' => $mismatch ? 'Нумерація документів не збігається' : 'Не вдалося перевірити стан каси',
                'color' => 'danger',
                'hint' => $mismatch
                    ? 'Стан зміни не підтверджено. Звірте документи з ДПС перед синхронізацією. Не надсилайте чеки повторно.'
                    : 'Перевірте зв’язок із касою та повторіть запит. Стан зміни невідомий.',
                'rows' => ['Повідомлення каси' => $data['ErrorMessage'] ?? $error],
                'details' => [],
            ];
        }

        $state = $checkbox ? ($data['status'] ?? '') : match ($data['ShiftState'] ?? null) {
            0, '0' => 'CLOSED',
            1, '1' => 'OPENED',
            default => '',
        };
        $z = $checkbox ? null : ($data['ZRepPresent'] ?? null);
        [$title, $color, $hint] = match ($state) {
            'CLOSED' => ['Зміна закрита', 'success', $z === true
                ? 'Z-звіт сформовано. Повторно закривати зміну не потрібно.'
                : 'Перед наступним продажем відкрийте нову зміну.'],
            'OPENED' => $z === true
                ? ['Зміна ще відкрита', 'warning', 'Z-звіт уже сформовано. Щоб завершити зміну, натисніть «Закрити зміну».']
                : ['Зміна відкрита', 'success', 'Щоб звірити продажі та повернення без закриття зміни, відкрийте «X-звіт».'],
            'OPENING', 'CREATED' => ['Зміна відкривається', 'warning', 'Зачекайте й повторно натисніть «Стан ПРРО».'],
            'CLOSING' => ['Зміна закривається', 'warning', 'Зачекайте й повторно натисніть «Стан ПРРО».'],
            'OTHER_SHIFT' => ['На касі є інша зміна', 'warning', 'Перевірте, хто відкрив зміну та під яким касиром ви працюєте.'],
            default => ['Стан зміни невідомий', 'warning', 'Перевірте стан у кабінеті каси.'],
        };
        $rows = [];
        $details = [];
        $warnings = [];
        if ($checkbox) {
            $rows['Касир'] = $data['cashier'] ?? null;
            $rows['Підпис'] = match ($data['online'] ?? null) {
                true => 'На зв’язку', false => 'Немає зв’язку', default => 'Невідомо',
            };
            if (($data['online'] ?? null) !== true) {
                $warnings[] = 'Перевірте зв’язок із сервісом підпису Checkbox.';
            }
            $details['Тип підпису'] = $data['signature'] ?? null;
        } else {
            $rows['Z-звіт'] = match ($z) {
                true => 'Сформовано', false => 'Не сформовано', default => 'Невідомо',
            };
            $rows['Офлайн-документи'] = match ($data['OfflineDocumentsPresent'] ?? null) {
                false => 'Черга порожня', true => 'Очікують надсилання до ДПС', default => 'Стан черги невідомий',
            };
            $rows['Наступний номер документа'] = $data['NextLocalNum'] ?? null;
            if ($state === 'OPENED') {
                $rows['Касир'] = $data['Name'] ?? null;
            }
            if (($data['OfflineDocumentsPresent'] ?? null) !== false) {
                $warnings[] = 'Перевірте надсилання офлайн-документів до ДПС. Не очищайте дані каси.';
            }
            if (! empty($data['OfflineDocumentsAutoRegState'])) {
                $warnings[] = 'Помилка автоматичного надсилання офлайн-документів.';
            }
            if (! empty($data['AutoCloseShiftState'])) {
                $warnings[] = 'Перевірте помилку автоматичного закриття зміни.';
            }
            if (! empty($data['Closed'])) {
                $warnings[] = 'Реєстрацію ПРРО скасовано. Зверніться до адміністратора.';
                $hint = '';
                $color = 'danger';
            }
            $expiry = $data['LicenseExpiration'] ?? '';
            if (preg_match('/^([1-9]\d{3})-(\d\d)-(\d\d)/', $expiry, $parts)) {
                $rows['Дата завершення ліцензії'] = "$parts[3].$parts[2].$parts[1]";
            }
            $details = [
                'Номер зміни' => ($data['ShiftId'] ?? 0) ?: null,
                'Фіскальний номер відкриття' => $data['OpenShiftFiscalNum'] ?? null,
                'Перший номер документа зміни' => ($data['FirstLocalNum'] ?? 0) ?: null,
                'Останній фіскальний номер' => $data['LastFiscalNum'] ?? null,
                'Робота без інтернету' => match ($data['OfflineSupported'] ?? null) {
                    true => 'Дозволена', false => 'Не підтримується', default => null,
                },
                'Номер офлайн-сесії' => $data['OfflineSessionId'] ?? null,
                'Наступний офлайн-номер' => $data['OfflineNextLocalNum'] ?? null,
                'Офлайн за сесію, хв' => $data['OfflineSessionDuration'] ?? null,
                'Офлайн за місяць, хв' => $data['OfflineSessionsMonthlyDuration'] ?? null,
            ];
        }
        if ($warnings && $color !== 'danger') {
            $color = 'warning';
        }

        $times = [];
        if (in_array($state, ['OPENED', 'CLOSED', 'CLOSING'], true)) {
            $times['Зміну відкрито'] = self::kyivTime($data['opened_at'] ?? null);
            $times['Зміну закрито'] = match ($state) {
                'CLOSED' => self::kyivTime($data['closed_at'] ?? null),
                'CLOSING' => 'Закривається',
                default => 'Ще не закрито',
            };
        }

        return $base + compact('times', 'title', 'color', 'hint', 'rows', 'details', 'warnings');
    }
}
