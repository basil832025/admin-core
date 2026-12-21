<?php

namespace App\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CashalotApiClient
{
    public function __construct(private ?array $credentials = null) {}

    protected function prroConfig(): array
    {
        return $this->credentials ?? app(PrroConfigService::class)->getForCashalot();
    }

    public function registerCheck(array $check, array $options = []): array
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


        return $this->send($payload);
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

    public function openShift(array $options = []): array
    {
        $prro = $this->prroConfig();

        return $this->send([
            'Command' => 'OpenShift',
            'UID' => (string) ($options['uid'] ?? Str::uuid()),
            'NumFiscal' => (string) ($prro['numfiscal'] ?? ''),
        ]);
    }

    public function closeShift(bool $zRepAuto = true, bool $visualization = true, array $options = []): array
    {
        $prro = $this->prroConfig();

        return $this->send([
            'Command' => 'CloseShift',
            'UID' => (string) ($options['uid'] ?? Str::uuid()),
            'NumFiscal' => (string) ($prro['numfiscal'] ?? ''),
            'ZRepAuto' => $zRepAuto,
            'Visualization' => $visualization,
        ]);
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

        return $this->send($payload);
    }

    /**
     * Cleanup local registrar state in Cashalot module.
     * When $remove is false, Cashalot may auto-close shift if open.
     */
    public function cleanup(bool $remove = false, bool $visualization = true, array $options = []): array
    {
        $prro = $this->prroConfig();

        return $this->send([
            'Command' => 'Cleanup',
            'UID' => (string) ($options['uid'] ?? Str::uuid()),
            'NumFiscal' => (string) ($prro['numfiscal'] ?? ''),
            'Remove' => $remove,
            'Visualization' => $visualization,
        ]);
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
