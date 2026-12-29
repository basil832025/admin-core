<?php

namespace App\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CashalotApiClient
{
    public function __construct(private ?array $credentials = null) {}

    protected function prroConfig(): array
    {
        return $this->credentials ?? app(PrroConfigService::class)->getForCashalot();
    }

    public function registerCheck(array $check, array $options = [], ?callable $claim = null): ?array
    {
        $prro = $this->prroConfig();

        $payload = [
            'Command' => 'RegisterCheck',
            'UID' => (string) ($options['uid'] ?? Str::uuid()),
            'NumFiscal' => (string) ($prro['numfiscal'] ?? ''),
            'Check' => $check,
            'AutoOpenShift' => (bool) Arr::get($options, 'auto_open_shift', config('cashalot.auto_open_shift', true)),
            'GetQrCode' => (bool) Arr::get($options, 'get_qr_code', config('cashalot.get_qr_code', true)),
            'QrSize' => max(256, min(2048, (int) Arr::get($options, 'qr_size', config('cashalot.qr_size', 512)))),
            'Visualization' => (bool) Arr::get($options, 'visualization', config('cashalot.visualization', true)),
            'VisAsHtml' => (bool) Arr::get($options, 'vis_as_html', config('cashalot.vis_as_html', false)),
        ];

        return $this->exclusive(function () use ($payload, $claim) {
            $state = $this->checkedState();
            if ((int) $state['ShiftState'] === 0 && ! $payload['AutoOpenShift']) {
                throw new \RuntimeException('Зміну закрито. Відкрийте зміну перед відправкою чека.');
            }
            if ($claim && ! $claim()) {
                return null;
            }

            $result = $this->send($payload);
            if (($result['ErrorCode'] ?? '') === 'CheckLocalNumberInvalid') {
                $result['ErrorMessage'] = ($result['ErrorMessage'] ?? 'Некоректний номер документа.')
                    .' '.$this->diagnose($result['ErrorMessage'] ?? '', $state);
            }

            return $result;
        });
    }

    private function exclusive(callable $action): mixed
    {
        $key = 'cashalot:'.config('project.name').':'.$this->prroConfig()['numfiscal'];
        $lock = Cache::lock($key, 60 + 12 * max(1, (int) config('cashalot.timeout', 20)));
        if (! $lock->get()) {
            throw new \RuntimeException('Каса зайнята. Дочекайтеся завершення попередньої операції.');
        }
        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    private function checkedState(): array
    {
        return $this->validateState($this->transactionsRegistrarState());
    }

    private function validateState(array $state): array
    {
        if (($state['ErrorCode'] ?? '') === 'InconsistentRegistrarState') {
            throw new \RuntimeException('Розбіжність стану каси. '.($state['ErrorMessage'] ?? '').' Перевірте документи у керуванні змінами.');
        }
        if (strtolower($state['ErrorCode'] ?? '') !== 'ok'
            || ! in_array($state['ShiftState'] ?? null, [0, 1, '0', '1'], true)
            || ! filter_var($state['NextLocalNum'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            || ! empty($state['Closed'])) {
            throw new \RuntimeException('Не вдалося підтвердити стан ПРРО. Перевірте журнал команд.');
        }

        return $state;
    }

    public function documentInfoByLocalNum(int $number): array
    {
        return $this->send([
            'Command' => 'DocumentInfoByLocalNum',
            'UID' => (string) Str::uuid(),
            'NumFiscal' => $this->prroConfig()['numfiscal'],
            'NumLocal' => $number,
        ]);
    }

    private function diagnose(string $message, array $before): string
    {
        $parts = ['До відправки NextLocalNum = '.$before['NextLocalNum'].'.'];
        try {
            $state = $this->checkedState();
            $parts[] = 'Після відмови = '.$state['NextLocalNum'].'.';
            // Only use the explicit range in the rejection, never infer missing sales.
            if (preg_match('/документа\s+(\d{1,10})\b.*?дорівнювати\s+(\d{1,10})\b/isu', $message, $m)) {
                $end = (int) $m[2];
                $start = max(1, (int) $m[1], $end - 3);
                if ($start > (int) $m[1]) {
                    $parts[] = 'Показано останні три документи.';
                }
                for ($n = $start; $n < $end; $n++) {
                    $doc = $this->documentInfoByLocalNum($n);
                    $parts[] = "#$n: ".(strtolower($doc['ErrorCode'] ?? '') === 'ok'
                        ? ($doc['CheckDocType'] ?? $doc['DocClass'] ?? 'документ').' ФН '.($doc['NumFiscal'] ?? '—')
                        : 'немає підтвердження').'.';
                }
            }
        } catch (\Throwable) {
            $parts[] = 'Діагностику не завершено.';
        }
        $parts[] = 'Звірте чек у журналі ПРРО перед повторною відправкою.';

        return implode(' ', $parts);
    }

    public function transactionsRegistrarState(array $options = []): array
    {
        $prro = $this->prroConfig();

        return $this->send([
            'Command' => 'TransactionsRegistrarState',
            'UID' => (string) ($options['uid'] ?? Str::uuid()),
            'NumFiscal' => (string) ($prro['numfiscal'] ?? ''),
        ]);
    }

    public function stateWithShiftTimes(): array
    {
        $state = $this->transactionsRegistrarState();
        if (strtolower($state['ErrorCode'] ?? '') !== 'ok' || empty($state['ShiftId'])) {
            return $state;
        }

        try {
            $now = now('Europe/Kyiv');
            $history = $this->send([
                'Command' => 'Shifts', 'UID' => (string) Str::uuid(),
                'NumFiscal' => $this->prroConfig()['numfiscal'],
                'From' => $now->copy()->subDays(30)->toIso8601String(), 'To' => $now->toIso8601String(),
            ]);
            if (strtolower($history['ErrorCode'] ?? '') === 'ok') {
                foreach ($history['Shifts'] ?? [] as $row) {
                    if ((string) ($row['ShiftId'] ?? '') !== (string) $state['ShiftId']
                        || (! empty($state['OpenShiftFiscalNum']) && (string) ($row['OpenShiftFiscalNum'] ?? '') !== (string) $state['OpenShiftFiscalNum'])) {
                        continue;
                    }
                    $state['opened_at'] = $row['Opened'] ?? null;
                    $state['closed_at'] = $row['Closed'] ?? null;
                    break;
                }
            }
        } catch (\Throwable) {
            // History errors are logged by send(). Keep the confirmed state.
        }

        return $state;
    }

    public function xReport(): array
    {
        return $this->exclusive(function () {
            $state = $this->checkedState();
            if ((int) $state['ShiftState'] !== 1) {
                throw new \RuntimeException('Немає відкритої зміни.');
            }
            $response = $this->send([
                'Command' => 'LastShiftTotals',
                'UID' => (string) Str::uuid(),
                'NumFiscal' => $this->prroConfig()['numfiscal'],
                'Visualization' => true,
            ]);
            if (strtolower($response['ErrorCode'] ?? '') !== 'ok') {
                throw new \RuntimeException($response['ErrorMessage'] ?? 'Не вдалося отримати X-звіт Cashalot.');
            }
            if (empty($response['ShiftOpened'])) {
                throw new \RuntimeException('Cashalot не підтвердив відкриту зміну.');
            }

            return ShiftXReport::cashalot($response);
        });
    }

    public function openShift(array $options = []): array
    {
        $prro = $this->prroConfig();

        return $this->exclusive(fn () => $this->send([
            'Command' => 'OpenShift',
            'UID' => (string) ($options['uid'] ?? Str::uuid()),
            'NumFiscal' => (string) ($prro['numfiscal'] ?? ''),
        ]));
    }

    public function closeShift(bool $zRepAuto = true, bool $visualization = true, array $options = []): array
    {
        $prro = $this->prroConfig();

        return $this->exclusive(fn () => $this->send([
            'Command' => 'CloseShift',
            'UID' => (string) ($options['uid'] ?? Str::uuid()),
            'NumFiscal' => (string) ($prro['numfiscal'] ?? ''),
            'ZRepAuto' => $zRepAuto,
            'Visualization' => $visualization,
        ]));
    }

    /**
     * Register a Z-report. If ZRep is omitted (null), Cashalot will generate it automatically.
     */
    public function registerZRep(?array $zRep = null, bool $visualization = true, array $options = []): array
    {
        $prro = $this->prroConfig();

        $payload = [
            'Command' => 'RegisterZRep',
            'UID' => (string) ($options['uid'] ?? Str::uuid()),
            'NumFiscal' => (string) ($prro['numfiscal'] ?? ''),
            'Visualization' => $visualization,
        ];

        if (is_array($zRep)) {
            $payload['ZRep'] = $zRep;
        } else {
            $payload['ZRep'] = null;
        }

        return $this->exclusive(fn () => $this->send($payload));
    }

    private function assertNoOfflineDocuments(array $state): void
    {
        if (($state['OfflineDocumentsPresent'] ?? null) !== false || ! empty($state['Offline'])
            || ! empty($state['OfflineDocumentsAutoRegState']) || ! empty($state['Closed'])) {
            throw new \RuntimeException('Синхронізацію заблоковано. Не підтверджено порожню чергу офлайн-документів.');
        }
    }

    private function mismatchRange(array $state): array
    {
        // The numeric state fields are placeholders on InconsistentRegistrarState.
        $this->assertNoOfflineDocuments($state);
        if (($state['ErrorCode'] ?? '') !== 'InconsistentRegistrarState'
            || ! preg_match('/^NextLocalNum\s*-\s*локальний\s+([1-9]\d{0,9}),\s*на сервері:\s*([1-9]\d{0,9})\s*\+\s*кількість офлайн документів:\s*0\s*$/iu',
                trim($state['ErrorMessage'] ?? ''), $m)
            || $m[2] <= $m[1] || $m[2] - $m[1] > 6) {
            throw new \RuntimeException('Не підтверджено діапазон 1–6 документів із нульовою офлайн-чергою. Зверніться до підтримки Cashalot.');
        }

        return [(int) $m[1], (int) $m[2]];
    }

    private function verifyGap(array $state): array
    {
        [$local, $server] = $this->mismatchRange($state);
        $documents = [];
        for ($n = $local; $n < $server; $n++) {
            $doc = $this->documentInfoByLocalNum($n);
            // A Z-report can also carry the default CheckDocType SaleGoods.
            $type = match ($doc['DocClass'] ?? '') {
                'ZRep' => 'ZRep',
                'Check' => $doc['CheckDocType'] ?? '',
                default => '',
            };
            if (strtolower($doc['ErrorCode'] ?? '') !== 'ok' || empty($doc['NumFiscal'])
                || ($doc['Revoked'] ?? null) !== false || ($doc['Storned'] ?? null) !== false
                || ! in_array($type, ['ZRep', 'OpenShift', 'CloseShift'], true)) {
                throw new \RuntimeException("Документ №$n потребує ручної звірки. Дозволені лише Z-звіти, відкриття та закриття зміни.");
            }
            $documents[$n] = ['Type' => $type, 'Fiscal' => (string) $doc['NumFiscal']];
        }
        $last = $documents[$server - 1];
        $confirmedFiscal = $last['Fiscal'];
        $open = $last['Type'] === 'OpenShift';
        if ($last['Type'] === 'ZRep') {
            throw new \RuntimeException('Останній документ — Z-звіт. Закриття зміни не підтверджено.');
        }

        $now = now('Europe/Kyiv');
        $history = $this->send([
            'Command' => 'Shifts', 'UID' => (string) Str::uuid(),
            'NumFiscal' => $this->prroConfig()['numfiscal'],
            'From' => $now->copy()->subDays(7)->toIso8601String(), 'To' => $now->toIso8601String(),
        ]);
        $shifts = $history['Shifts'] ?? [];
        if (strtolower($history['ErrorCode'] ?? '') !== 'ok' || ! is_array($shifts) || ! $shifts) {
            throw new \RuntimeException('Не вдалося підтвердити історію змін за 7 днів.');
        }
        $matched = false;
        foreach ($shifts as $shift) {
            if (empty($shift['OpenShiftFiscalNum']) || ! array_key_exists('CloseShiftFiscalNum', $shift)
                || ! array_key_exists('Closed', $shift) || empty($shift['Closed']) !== empty($shift['CloseShiftFiscalNum'])) {
                throw new \RuntimeException('Неповні дані про зміни. Очищення скасовано.');
            }
            $active = empty($shift['CloseShiftFiscalNum']);
            $same = (string) $shift[$open ? 'OpenShiftFiscalNum' : 'CloseShiftFiscalNum'] === $confirmedFiscal;
            if (($active && ! $same) || ($same && ($active !== $open || $matched
                || ($shift['Testing'] ?? null) !== (bool) ($this->prroConfig()['is_test'] ?? false)))) {
                throw new \RuntimeException('Історія змін не відповідає підтвердженому документу.');
            }
            $matched = $matched || $same;
        }
        if (! $matched || $this->mismatchRange($this->transactionsRegistrarState()) !== [$local, $server]) {
            throw new \RuntimeException('Стан каси змінився або документ не знайдено в історії змін. Повторіть перевірку.');
        }

        return ['Before' => $local, 'ServerNext' => $server, 'Documents' => $documents, 'WasOpen' => $open];
    }

    public function previewSynchronization(): array
    {
        return $this->exclusive(fn () => $this->inspectSynchronization());
    }

    private function inspectSynchronization(): array
    {
        $config = $this->prroConfig();
        $register = ['Register' => (string) $config['numfiscal'], 'RegisterId' => $config['prro_id'] ?? null,
            'Testing' => (bool) ($config['is_test'] ?? false)];
        $state = $this->transactionsRegistrarState();
        if (($state['ErrorCode'] ?? '') === 'InconsistentRegistrarState') {
            return $register + $this->verifyGap($state);
        }

        $this->validateState($state);
        $this->assertNoOfflineDocuments($state);
        if ((int) $state['ShiftState'] !== 0) {
            throw new \RuntimeException('Синхронізацію заблоковано. Зміна відкрита, розбіжності номерів не виявлено.');
        }

        return $register + ['Before' => (int) $state['NextLocalNum'], 'Documents' => [], 'WasOpen' => false];
    }

    public function synchronize(array $preview, bool $confirmed): array
    {
        if (! $confirmed || ! $preview) {
            throw new \RuntimeException('Потрібні попередня перевірка та підтвердження синхронізації.');
        }

        return $this->exclusive(function () use ($preview) {
            $audit = $this->inspectSynchronization();
            if ($audit !== $preview) {
                throw new \RuntimeException('Каса, зміна або документи змінилися. Відкрийте синхронізацію повторно.');
            }
            $result = $this->send([
                'Command' => 'Cleanup',
                'UID' => (string) Str::uuid(),
                'NumFiscal' => $this->prroConfig()['numfiscal'],
                'Remove' => false,
                'Visualization' => false,
            ]);
            if (strtolower($result['ErrorCode'] ?? '') !== 'ok') {
                return $result + ['ErrorCode' => 'UNCONFIRMED'];
            }
            try {
                $after = $this->checkedState();
                $this->assertNoOfflineDocuments($after);
                if ((int) $after['ShiftState'] !== 0 || $after['NextLocalNum'] < ($audit['ServerNext'] ?? 1)) {
                    throw new \RuntimeException('Стан не підтверджено.');
                }
            } catch (\Throwable) {
                throw new \RuntimeException('Cleanup виконано. Повторно перевірте стан ПРРО, не повторюйте очищення.');
            }

            return $audit + ['ErrorCode' => 'Ok', 'NextLocalNum' => $after['NextLocalNum'],
                'ShiftState' => $after['ShiftState']];
        });
    }

    public function sendCheckToConsumer(array $payload): array
    {
        $prro = $this->prroConfig();

        return $this->send([
            'Command' => 'SendCheckToConsumer',
            'UID' => (string) ($payload['uid'] ?? Str::uuid()),
            'ServiceType' => (int) ($payload['service_type'] ?? config('cashalot.consumer_service_type', 0)),
            'PhoneNumber' => (string) ($payload['phone_number'] ?? ''),
            'RegistrarNumFiscal' => (string) ($payload['registrar_num_fiscal'] ?? ($prro['numfiscal'] ?? '')),
            'OrderNumFiscal' => (string) ($payload['order_num_fiscal'] ?? ''),
            'OrderSum' => (float) ($payload['order_sum'] ?? 0),
            'OrderDateTime' => (string) ($payload['order_date_time'] ?? ''),
        ]);
    }

    protected function send(array $payload): array
    {
        $start = microtime(true);
        $config = $this->prroConfig();
        if (($config['is_test'] ?? false) && isset($payload['Check'])) {
            $payload['Check']['CHECKHEAD']['TESTING'] = true;
        }
        $result = ['ErrorCode' => 'CONNECTION_ERROR'];
        try {
            $response = Http::timeout((int) config('cashalot.timeout', 20))
                ->withoutRedirecting()->acceptJson()->asJson()
                ->post(config('cashalot.api_url'), array_merge($this->authPayload(), $payload));
            $result = $response->ok() && is_array($response->json())
                ? \App\Models\Shop\CashalotCommandLog::sanitize($response->json())
                : ['ErrorCode' => 'HTTP_'.$response->status(), 'ErrorMessage' => 'Некоректна відповідь Cashalot'];

            return $result;
        } finally {
            $ok = strtolower((string) ($result['ErrorCode'] ?? '')) === 'ok' || !empty($result['NumFiscal']);
            \App\Models\Shop\CashalotCommandLog::create([
                'provider' => 'cashalot', 'prro_id' => $config['prro_id'] ?? null,
                'admin_user_id' => auth('admin')->id(), 'command' => $payload['Command'],
                'prro_num_fiscal' => $config['numfiscal'], 'status' => $ok ? 'success' : 'failed',
                'request_payload' => \App\Models\Shop\CashalotCommandLog::sanitize($payload),
                'response_payload' => $result, 'error_code' => $result['ErrorCode'] ?? null,
                'error_message' => $result['ErrorMessage'] ?? null, 'shift_id' => $result['ShiftId'] ?? null,
                'result_num_fiscal' => $result['NumFiscal'] ?? null,
                'duration_ms' => (int) ((microtime(true) - $start) * 1000),
            ]);
        }
    }

    protected function authPayload(): array
    {
        $payload = [];
        $prro = $this->prroConfig();

        $certificate = trim((string) ($prro['certificate'] ?? ''));
        $privateKey = trim((string) ($prro['key'] ?? ''));
        $password = (string) ($prro['password'] ?? '');
        $useSmartId = (bool) config('cashalot.use_smart_id', false);
        $keyPin = trim((string) config('cashalot.key_pin', ''));

        if ($certificate !== '') {
            $payload['Certificate'] = $certificate;
        }

        if ($privateKey !== '') {
            $payload['PrivateKey'] = $privateKey;
        }

        if ($password !== '') {
            $payload['Password'] = $password;
        }

        if ($useSmartId) {
            $payload['UseSmartId'] = true;
        }

        if ($keyPin !== '') {
            $payload['KeyPin'] = $keyPin;
        }

        return $payload;
    }
}
