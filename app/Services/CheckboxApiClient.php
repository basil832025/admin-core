<?php

namespace App\Services;

use App\Models\Shop\CashalotCommandLog;
use App\Models\Shop\Prro;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class CheckboxApiClient
{
    private string $token = '';

    public function __construct(private Prro $register) {}

    public function connect(): array
    {
        $this->token = '';
        $auth = $this->request('cashier/signinPinCode', ['pin_code' => $this->register->checkbox_pin]);
        $this->token = $auth['access_token'] ?? '';
        if (! $this->token) {
            throw new RuntimeException('Checkbox: авторизація не вдалася.');
        }
        $info = $this->request('cash-registers/info');
        if (empty($info['id']) || ($info['is_test'] ?? null) !== $this->register->is_test
            || (string) ($info['fiscal_number'] ?? '') !== $this->register->prro_number) {
            throw new RuntimeException('Номер або тестовий режим Checkbox не збігається з налаштуваннями.');
        }

        return $info;
    }

    public function request(string $path, ?array $body = null): array
    {
        $start = microtime(true);
        $status = 'failed';
        $code = null;
        $data = [];
        $error = null;
        try {
            $http = Http::acceptJson()->asJson()->timeout(15)->connectTimeout(5)
                ->withoutRedirecting()->withHeaders([
                    'X-Client-Name' => 'MyAdmin',
                    'X-Client-Version' => '1.0',
                    'X-License-Key' => $this->register->checkbox_license,
                ]);
            if ($this->token !== '') {
                $http->withToken($this->token);
            }
            $url = 'https://api.checkbox.ua/api/v1/'.$path;
            $response = $body === null ? $http->get($url) : $http->post($url, $body);
            $code = $response->status();
            if (! $response->successful()) {
                $error = "Checkbox: HTTP {$code} [{$path}]";
                if ($path === 'shifts' || str_starts_with($path, 'receipts/')) {
                    $reason = $this->apiError($response->json());
                    if ($reason !== '') {
                        $error .= ' — '.$reason;
                    }
                }
                throw new RuntimeException($error);
            }
            $data = $response->json();
            if ($data === null && ($code === 204 || trim($response->body()) === 'null')) {
                $data = [];
            }
            if (! is_array($data)) {
                throw new RuntimeException('Checkbox: некоректна відповідь');
            }
            $status = in_array($data['status'] ?? '', ['ERROR', 'CANCELLED'], true) ? 'failed' : 'success';

            if ($status === 'failed' && str_starts_with($path, 'receipts/')) {
                $error = $this->apiError($data) ?: null;
                $data['ErrorMessage'] = $error;
            }

            return $data;
        } finally {
            // Never persist headers, login data or raw API error bodies.
            CashalotCommandLog::create([
                'provider' => 'checkbox', 'prro_id' => $this->register->id,
                'prro_num_fiscal' => $this->register->prro_number,
                'admin_user_id' => auth('admin')->id(),
                'command' => $path, 'status' => $status,
                'request_payload' => array_intersect_key($body ?? [], array_flip(['id', 'payment', 'related_receipt_id'])),
                'response_payload' => is_array($data) ? array_intersect_key($data, array_flip([
                    'id', 'status', 'fiscal_code', 'online', 'is_test', 'has_shift', 'shift_open_possibility', 'type', 'total_sum',
                ])) : [],
                'error_code' => $status === 'failed' ? ($data['status'] ?? 'HTTP_'.($code ?? 'UNKNOWN')) : null,
                'result_num_fiscal' => $data['fiscal_code'] ?? null,
                'shift_id' => $data['shift_id'] ?? (str_starts_with($path, 'shifts') ? ($data['id'] ?? null) : null),
                'error_message' => $error ?? ($status === 'failed' ? 'Checkbox: '.$path.' ('.($code ?? 'connection').')' : null),
                'duration_ms' => (int) ((microtime(true) - $start) * 1000),
            ]);
        }
    }

    public function rejectionDetails(array $receipt): array
    {
        $transaction = is_array($receipt['transaction'] ?? null) ? $receipt['transaction'] : [];
        $id = $transaction['id'] ?? $receipt['transaction_id'] ?? null;
        $reason = $receipt['ErrorMessage'] ?? '';
        $fallback = 'Checkbox не повернув текст причини.';
        if (! $reason && is_string($id) && Str::isUuid($id)) {
            try {
                $details = $this->request('transactions/'.$id);
                if (($details['id'] ?? null) === $id) {
                    $transaction = $details;
                    $reason = $this->apiError($details);
                } else {
                    $fallback = 'Checkbox повернув інший ID транзакції.';
                }
            } catch (\Throwable) {
                $fallback = 'Не вдалося отримати транзакцію. Перевірте журнал команд ПРРО.';
            }
        } elseif (! $reason) {
            $fallback = 'Checkbox не повернув ID транзакції. Передайте ID чека підтримці Checkbox.';
        }
        $diagnostics = array_filter([
            'id' => is_string($id) && Str::isUuid($id) ? $id : null,
            'status' => $transaction['status'] ?? null,
            'response_status' => $transaction['response_status'] ?? null,
        ], fn ($value) => is_string($value) && strlen($value) <= 80);

        return ['transaction' => $diagnostics, 'ErrorMessage' => $reason ?: $fallback];
    }

    private function apiError(mixed $data): string
    {
        if (! is_array($data)) {
            return '';
        }
        $message = data_get($data, 'transaction.response_error_message') ?: ($data['response_error_message'] ?? $data['message'] ?? $data['detail'] ?? $data['error'] ?? null);
        if (is_array($message)) {
            $message = $message['message'] ?? $message[0]['msg'] ?? null;
        }
        if (! is_string($message)) {
            return '';
        }
        $secrets = array_filter([$this->token, $this->register->checkbox_license, $this->register->checkbox_pin], 'strlen');
        $message = str_replace($secrets, '***', $message);
        $message = preg_replace('/(?:bearer|token|password|pin|license.key|пароль|пін)\s*[:=]?\s*\S+|[a-z0-9_.-]{32,}/iu', '***', $message);

        return Str::limit(Str::squish(strip_tags($message)), 400);
    }

    private function shift(): array
    {
        $shift = $this->request('cashier/shift');
        if ($shift && (string) data_get($shift, 'cash_register.fiscal_number') !== $this->register->prro_number) {
            throw new RuntimeException('Касир має зміну на іншій касі.');
        }

        return $shift;
    }

    public function ensureOpen(): array
    {
        return Cache::lock('checkbox:shift:'.$this->register->prro_number, 120)->block(10, function () {
            $shift = $this->shift();
            if (! $shift || $shift['status'] === 'CLOSED') {
                $shift = $this->request('shifts', ['id' => (string) Str::uuid()]);
            }
            for ($i = 0; $i < 4 && ($shift['status'] ?? null) !== 'OPENED'; $i++) {
                usleep(350000);
                $shift = $this->shift();
            }
            if (($shift['status'] ?? null) !== 'OPENED'
                || (string) data_get($shift, 'cash_register.fiscal_number') !== $this->register->prro_number) {
                throw new RuntimeException('Checkbox: зміну не відкрито.');
            }

            return $shift;
        });
    }

    public function command(string $action, array $state = []): array
    {
        $info = $this->connect();
        if ($action === 'TransactionsRegistrarState') {
            $cashier = $this->request('cashier/me');
            $signature = $this->request('cashier/check-signature');
            $shift = $this->shift();

            $status = $shift['status'] ?? (! empty($info['has_shift']) ? 'OTHER_SHIFT' : 'CLOSED');
            if ($status === 'CLOSED' && empty($shift['closed_at'])) {
                try {
                    $history = $this->request('shifts?desc=true&limit=25');
                    foreach ($history['results'] ?? [] as $row) {
                        if (($row['cash_register']['id'] ?? null) === $info['id']) {
                            if (($row['status'] ?? '') === 'CLOSED' && (empty($shift['id']) || $shift['id'] === $row['id'])) {
                                $shift = $row;
                            }
                            break;
                        }
                    }
                } catch (\Throwable) {
                    // Keep the confirmed status if the history endpoint is unavailable.
                }
            }

            return ['cashier' => $cashier['full_name'], 'signature' => $signature['type'] ?? null,
                'online' => $signature['online'] ?? false,
                'shift_open_possibility' => $signature['shift_open_possibility'] ?? null,
                'has_shift' => $info['has_shift'] ?? null,
                'status' => $status, 'shift_id' => $shift['id'] ?? null, 'opened_at' => $shift['opened_at'] ?? null, 'closed_at' => $shift['closed_at'] ?? null];
        }
        if ($action === 'OpenShift') {
            $result = $this->ensureOpen();
        } else {
            $shift = $this->shift();
            if (($shift['status'] ?? '') !== 'OPENED') {
                throw new RuntimeException('Немає відкритої зміни.');
            }
            if ($action === 'XReport') {
                if (empty($shift['id'])) {
                    throw new RuntimeException('Checkbox не повернув номер зміни.');
                }
                $report = $this->request('reports', []);
                if (($report['is_z_report'] ?? null) !== false || ($report['shift_id'] ?? null) !== $shift['id']
                    || ! is_array($report['payments'] ?? null)) {
                    throw new RuntimeException('Не вдалося підтвердити X-звіт поточної зміни Checkbox.');
                }

                return ShiftXReport::checkbox($report, $shift['opened_at'] ?? null);
            }
            if ($action === 'CloseShift') {
                $result = $this->request('shifts/'.$shift['id'].'/close', ['skip_client_name_check' => false]);
                for ($i = 0; $i < 3 && ($result['status'] ?? '') === 'CLOSING'; $i++) {
                    usleep(350000);
                    $result = $this->request('shifts/'.$shift['id']);
                }
            } else {
                $value = match ($action) {
                    'RegisterCheck:ServiceDeposit' => abs((float) $state['service_deposit_sum']),
                    'RegisterCheck:ServiceIssue' => -abs((float) $state['service_issue_sum']),
                    default => throw new RuntimeException('Команда не підтримується.'),
                };
                $result = $this->request('receipts/service', ['id' => (string) Str::uuid(),
                    'payment' => ['type' => 'CASH', 'value' => (int) round($value * 100)]]);
            }
        }

        return array_intersect_key($result, array_flip(['id', 'status', 'fiscal_code', 'z_report']));
    }
}
