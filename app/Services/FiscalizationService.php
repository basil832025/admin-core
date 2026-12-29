<?php

namespace App\Services;

use App\Mail\CashalotReceiptMail;
use App\Models\Shop\CashalotLog;
use App\Models\Shop\Order;
use App\Models\Shop\Prro;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final class FiscalizationService extends CashalotFiscalService
{
    public function fiscalizePaidOrder(Order $order, ?array $payload = null): ?CashalotLog
    {
        return $this->prepare($order, $payload ?? [], Prro::automatic());
    }

    public function fiscalizeOfflinePaidOrder(Order $order, ?Prro $register = null): ?CashalotLog
    {
        return $this->prepare($order, [], $register ?? Prro::automatic(), null, auth('admin')->id());
    }

    public function fiscalizeReturnCheck(Order $order, CashalotLog $sourceLog, ?int $userId = null): ?CashalotLog
    {
        if ($sourceLog->shop_order_id != $order->id || $sourceLog->status !== 'success'
            || $sourceLog->operation === 'return' || $sourceLog->payment_type === 'Cashalot return') {
            throw new LogicException('Потрібен успішний чек продажу цього замовлення.');
        }
        if (! $sourceLog->prro_id) {
            throw new LogicException('Для історичного чека спочатку підтвердьте касу продажу.');
        }

        return $this->prepare($order, [], $this->registerFor($sourceLog), $sourceLog, $userId);
    }

    private function registerFor(CashalotLog $log): ?Prro
    {
        $register = $log->prro_id ? Prro::findOrFail($log->prro_id) : null;
        if ($register && (! $register->is_active || $register->provider !== $log->provider
            || $register->prro_number !== $log->register_number)) {
            throw new LogicException('Перевірте вихідну касу ПРРО.');
        }

        return $register;
    }

    private function prepare(Order $order, array $payment, ?Prro $register, ?CashalotLog $sale = null, ?int $actor = null): ?CashalotLog
    {
        $provider = $register?->provider ?? 'cashalot';
        if (! $register && Prro::exists()) {
            throw new LogicException('Оберіть активний ПРРО для сайту.');
        }
        if ($provider === 'cashalot' && ! config('cashalot.enabled')) {
            return null;
        }
        if (! in_array($provider, ['checkbox', 'cashalot'], true) || ($register && ! $register->is_active)) {
            throw new LogicException('Невідома або неактивна каса.');
        }
        if ($sale && $provider === 'cashalot' && round((float) $sale->check_sum, 2) !== $this->resolveCheckSum($order)) {
            throw new LogicException('Сума замовлення змінилася після продажу. Перевірте оригінал чека.');
        }
        $operation = $sale ? 'return' : 'sale';
        // Lock only while reserving the operation. Network calls must follow commit.
        $log = DB::transaction(function () use ($order, $payment, $register, $sale, $actor, $provider, $operation) {
            Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $query = $order->cashalotLogs();
            $existing = ($sale ? $query->returns() : $query->sales())
                ->where('status', '!=', 'skipped')->orderByRaw("CASE WHEN status = 'success' THEN 0 ELSE 1 END")
                ->latest('id')->first();
            if ($existing) {
                return $existing;
            }
            $uuid = (string) Str::uuid();
            $order->loadMissing('items.product');
            $check = $sale ? null : $this->buildRequestPayload($order, $payment);
            if (! $sale && $provider === 'checkbox') {
                $codes = $order->items->filter(fn ($item) => $item->qty > 0)->values();
                foreach ($check['CHECKBODY'] as $i => &$position) {
                    $item = $codes->get($i);
                    $position['CODE'] = $item?->sku ?: ($item?->product_id ?: $item?->id);
                }
                unset($position);
            }
            $test = $sale ? (bool) $sale->test_mode : ($register?->is_test || $check['CHECKHEAD']['TESTING']);
            $validationError = null;
            if (! $sale && isset($payment['amount']) && ($payment['paytype'] ?? '') !== 'payparts'
                && ((int) round((float) $payment['amount'] * 100) !== (int) round($this->resolveCheckSum($order) * 100)
                    || strtoupper((string) ($payment['currency'] ?? 'UAH')) !== 'UAH')) {
                $validationError = 'Сума або валюта оплати не збігається із замовленням.';
            }
            if ($provider === 'checkbox') {
                try {
                    $body = $sale ? CheckboxReceipt::refund($sale, $uuid)
                        : CheckboxReceipt::sale($check, $register, $uuid, $payment);
                } catch (LogicException $e) {
                    $body = [];
                    $validationError = $e->getMessage();
                }
            } else {
                $body = $sale ? $this->buildReturnCheckPayload($order, $sale, $sale->request_payload ?? []) : $check;
                $body['CHECKHEAD']['TESTING'] = $test;
            }

            return CashalotLog::create([
                'shop_order_id' => $order->id, 'liqpay_log_id' => $sale?->liqpay_log_id ?? $order->lastLiqpayLog?->id,
                'provider' => $provider, 'prro_id' => $register?->id, 'operation' => $operation,
                'register_number' => $register?->prro_number ?? config('cashalot.numfiscal'),
                'external_id' => $uuid, 'source_id' => $sale?->id, 'operator_id' => $actor,
                'status' => $validationError ? 'failed' : 'queued',
                'error_message' => $validationError, 'error_code' => $validationError ? 'INVALID_CHECK' : null,
                'test_mode' => $test, 'request_payload' => $body,
                'check_sum' => $sale?->check_sum ?? $this->resolveCheckSum($order),
                'payment_type' => $sale?->payment_type ?? $this->resolvePaymentTypeLabel($order, $payment),
            ]);
        });
        if ($log->status === 'queued') {
            DB::afterCommit(fn () => $this->process($log));
        }

        return $log;
    }

    public function process(CashalotLog $log, bool $manual = false): void
    {
        $this->runAttempt($log, $manual);
    }

    public function assertResubmittable(CashalotLog $log): void
    {
        $payload = $log->request_payload;
        if (! $log->canResubmitCashalot() || ! $log->order()->exists()
            || $log->test_mode === null || (bool) $log->test_mode !== $this->registerFor($log)?->is_test
            || data_get($payload, 'CHECKHEAD.TESTING') !== (bool) $log->test_mode
            || data_get($payload, 'CHECKHEAD.DOCTYPE') !== 'SaleGoods'
            || data_get($payload, 'CHECKHEAD.DOCSUBTYPE') !== 'CheckGoods'
            || empty($payload['CHECKBODY']) || empty($payload['CHECKPAY'])
            || $log->check_sum <= 0 || ! is_numeric(data_get($payload, 'CHECKTOTAL.SUM'))
            || round((float) $payload['CHECKTOTAL']['SUM'], 2) !== (float) $log->check_sum) {
            throw new LogicException("Чек №{$log->id} не пройшов перевірку каси, замовлення або суми.");
        }
        if (CashalotLog::sales()->where('shop_order_id', $log->shop_order_id)->whereKeyNot($log->id)
            ->where('status', '!=', 'skipped')->exists()
            || \App\Models\Shop\CashalotCommandLog::where('command', 'RegisterCheck')
                ->where('prro_num_fiscal', $log->register_number)->where('request_payload->UID', $log->external_id)
                ->where(fn ($q) => $q->where('status', 'success')->orWhereNotNull('result_num_fiscal')
                    ->orWhereNull('error_code')->orWhereNotIn('error_code', ['ShiftNotOpened', 'CheckLocalNumberInvalid']))->exists()) {
            throw new LogicException("Замовлення №{$log->shop_order_id}: знайдено інший чек або непідтверджену спробу. Звірте журнал.");
        }
    }

    public function resubmitReviewed(CashalotLog $log, string $fingerprint): void
    {
        $this->runAttempt($log, true, $fingerprint);
    }

    private function runAttempt(CashalotLog $log, bool $manual, ?string $review = null): void
    {
        $lock = Cache::lock('fiscal:'.config('project.name').':'.$log->id, 300);
        $lock->get(function () use ($log, $manual, $review) {
            $log->refresh();
            if ($review !== null) {
                if ($log->reviewFingerprint() !== $review) {
                    throw new LogicException('Дані чека змінилися. Перевірте його повторно.');
                }
                $this->assertResubmittable($log);
            }
            $readOnly = $review === null && in_array($log->status, ['pending', 'unknown'], true);
            if (! $log->external_id || ($readOnly && $log->provider !== 'checkbox')
                || ($review === null && ! $readOnly && ! in_array($log->status, ['queued', 'retry'], true))) {
                return;
            }
            $start = microtime(true);
            $sent = $readOnly;
            try {
                $register = $this->registerFor($log);
                if ($log->provider === 'checkbox') {
                    if (! $register || (bool) $log->test_mode !== $register->is_test) {
                        throw new LogicException('Тестову оплату не можна провести через бойову касу.');
                    }
                    $client = new CheckboxApiClient($register);
                    $info = $client->connect();
                    if (! $readOnly) {
                        $client->ensureOpen();
                        if (! $this->claim($log)) {
                            return;
                        }
                        $sent = true;
                        $result = $client->request('receipts/sell', $log->request_payload);
                        // Only read the submitted receipt. The scheduler handles longer waits.
                        foreach ([400000, 800000, 1200000] as $delay) {
                            if (($result['status'] ?? null) !== 'CREATED' || ($result['id'] ?? null) !== $log->external_id) {
                                break;
                            }
                            usleep($delay);
                            $result = $client->request('receipts/'.$log->external_id);
                        }
                    } else {
                        $result = $client->request('receipts/'.$log->external_id);
                    }
                    if (($result['id'] ?? '') !== $log->external_id
                        || ($result['is_test'] ?? $register->is_test) !== $register->is_test
                        || ($result['cash_register_id'] ?? $info['id']) !== $info['id']) {
                        throw new LogicException('Відповідь Checkbox для іншого чека або каси.');
                    }
                    $state = $result['status'] ?? '';
                    $status = match ($state) {
                        'DONE' => filled($result['fiscal_code'] ?? null)
                            && abs((int) ($result['total_sum'] ?? 0)) === (int) round($log->check_sum * 100) ? 'success' : 'unknown',
                        'CREATED' => 'pending',
                        'ERROR', 'CANCELLED' => 'failed',
                        default => 'unknown',
                    };
                    if ($status === 'failed') {
                        $result = array_replace($result, $client->rejectionDetails($result));
                    }
                    $number = $result['fiscal_code'] ?? null;
                    $url = $result['tax_url'] ?? null;
                    $code = $state;
                    $diagnostics = $status === 'failed' ? ['transaction' => $result['transaction']] : [];
                    $result = $diagnostics + array_intersect_key($result, array_flip(['id', 'status', 'fiscal_code', 'fiscal_date', 'total_sum', 'tax_url', 'shift_id', 'is_test', 'ErrorMessage']));
                } else {
                    $config = app(PrroConfigService::class)->getForCashalot($register);
                    if (! config('cashalot.enabled') || $config['numfiscal'] !== $log->register_number
                        || ! $config['numfiscal'] || ! $config['key'] || ! $config['certificate'] || ! $config['password']) {
                        throw new LogicException('Перевірте налаштування Cashalot.');
                    }
                    $this->api = new CashalotApiClient($config);
                    $this->credentials = $config;
                    $options = ['uid' => $log->external_id];
                    if ($review !== null) {
                        $options['auto_open_shift'] = false;
                    }
                    $result = $this->api->registerCheck($log->request_payload, $options,
                        function () use ($log, &$sent, $review) {
                            if ($review !== null) {
                                $sent = DB::transaction(function () use ($log, $review) {
                                    Order::whereKey($log->shop_order_id)->lockForUpdate()->firstOrFail();
                                    $current = CashalotLog::whereKey($log->id)->lockForUpdate()->firstOrFail();
                                    if ($current->reviewFingerprint() !== $review) {
                                        throw new LogicException('Дані чека змінилися.');
                                    }
                                    $this->assertResubmittable($current);
                                    $this->attempt($current, 'review:'.$current->error_code, 'confirmed');
                                    if (! $current->update(['status' => 'pending'])) {
                                        throw new LogicException('Не вдалося зарезервувати чек.');
                                    }

                                    return true;
                                });

                                $log->refresh();

                                return $sent;
                            }
                            $existing = CashalotLog::where('shop_order_id', $log->shop_order_id)
                                ->where('status', 'success');
                            if (($log->operation === 'return' ? $existing->returns() : $existing->sales())->exists()) {
                                throw new LogicException('Для цієї операції вже є успішний чек. Перевірте журнал ПРРО.');
                            }
                            $sent = $this->claim($log);

                            return $sent;
                        });
                    if ($result === null) {
                        return;
                    }
                    $code = (string) ($result['ErrorCode'] ?? '');
                    $number = in_array(strtolower($code), ['', 'ok'], true) ? ($result['NumFiscal'] ?? null) : null;
                    $url = $result['Url'] ?? null;
                    $status = $number ? 'success' : 'unknown';
                }
                $log->update([
                    'status' => $status, 'num_fiscal' => $number,
                    'receipt_url' => is_string($url) && str_starts_with($url, 'https://') ? $url : null,
                    'response_payload' => $result, 'error_code' => $status === 'success' ? null : $code,
                    'error_message' => $status === 'success' ? null : ($result['ErrorMessage'] ?? $code),
                    'fiscalized_at' => $status === 'success' ? now() : null,
                ]);
            } catch (Throwable $e) {
                if ($review !== null && ! $sent) {
                    $this->attempt($log, 'resubmit', 'blocked');
                    throw new LogicException(get_class($e) === \RuntimeException::class || $e instanceof LogicException
                        ? $e->getMessage() : 'Не вдалося перевірити касу. Чек не відправлено.');
                }
                $log->update(['status' => $sent ? 'unknown' : 'retry', 'error_code' => $sent ? 'VERIFY' : 'PRECHECK',
                    'error_message' => $e instanceof LogicException || get_class($e) === \RuntimeException::class
                        ? $e->getMessage() : 'Перевірте доступність ПРРО та журнал команд.']);
            }
            $log->update(['duration_ms' => (int) ((microtime(true) - $start) * 1000)]);
            $action = $review !== null ? 'resubmit' : ($readOnly ? 'verify' : ($manual ? 'manual' : 'submit'));
            $this->attempt($log, $action, $log->status);
            if ($log->status === 'success' && $log->operation === 'sale') {
                try {
                    $this->deliver($log, $client ?? null);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }

    public function inspectRejection(CashalotLog $log): string
    {
        $log->refresh();
        if (! $log->canInspectRejection()) {
            throw new LogicException('Receipt cannot be inspected.');
        }
        $client = new CheckboxApiClient($this->registerFor($log));
        $info = $client->connect();
        $result = $client->request('receipts/'.$log->external_id);
        if (($result['id'] ?? null) !== $log->external_id
            || ($result['cash_register_id'] ?? $info['id']) !== $info['id']
            || ! in_array($result['status'] ?? '', ['ERROR', 'CANCELLED'], true)) {
            throw new LogicException('Check the receipt in Checkbox.');
        }
        $details = $client->rejectionDetails($result);
        $reason = $details['ErrorMessage'];
        $log->update(['error_message' => $reason,
            'response_payload' => array_replace($log->response_payload, $details)]);
        $this->attempt($log, 'verify', 'failed');

        return $reason;
    }

    private function claim(CashalotLog $log): bool
    {
        return CashalotLog::whereKey($log->id)->whereIn('status', ['queued', 'retry'])
            ->update(['status' => 'pending']) === 1;
    }

    private function attempt(CashalotLog $log, string $action, string $status): void
    {
        DB::table('bs_shop_fiscal_attempts')->insert(['receipt_id' => $log->id, 'action' => $action,
            'status' => $status, 'user_id' => auth('admin')->id()]);
    }

    private function deliver(CashalotLog $log, ?CheckboxApiClient $client): void
    {
        try {
            $order = $log->order;
            if (! $client) {
                $this->sendToConsumer($order, $log, $log->response_payload, (float) $log->check_sum);
            } elseif ($log->prro->checkbox_sms && ($phone = $this->normalizePhone($order->clients?->phone))) {
                $client->request('receipts/'.$log->external_id.'/sms', ['phone' => ltrim($phone, '+')]);
                $log->update(['consumer_status' => 'sent', 'consumer_service_type' => 0,
                    'consumer_phone' => $phone, 'sent_to_consumer_at' => now()]);
            } else {
                $log->update(['consumer_status' => 'skipped']);
            }
        } catch (Throwable) {
            $log->update(['consumer_status' => 'failed']);
        }
        $this->email($log);
    }

    public function email(CashalotLog $log, bool $force = false): void
    {
        if ($log->status !== 'success' || (! $force && $log->email_status)) {
            return;
        }
        $order = $log->order;
        $email = trim((string) $order->clients?->email);
        $status = 'skipped';
        if (filter_var($email, FILTER_VALIDATE_EMAIL) && ($log->num_fiscal || $log->receipt_url)) {
            try {
                Mail::to($email)->send(new CashalotReceiptMail($order, $log));
                $status = 'sent';
            } catch (Throwable) {
                $status = 'failed';
            }
        }
        $log->update(['email_status' => $status]);
        $this->attempt($log, 'email', $status);
    }
}
