<?php

namespace App\Services;

use App\Models\Shop\Order;
use Illuminate\Support\Facades\Route;
use LiqPay;

class LiqPayService
{
    public function __construct(
        protected string $publicKey,
        protected string $privateKey,
        protected bool $sandbox,
        protected ?string $publicBaseUrl,
        protected int $apiVersion = 3,
    ) {
        if (! in_array($this->apiVersion, [3, 7], true)) {
            throw new \InvalidArgumentException('LIQPAY_API_VERSION must be 3 or 7.');
        }
    }

    public static function make(): self
    {
        return new self(
            trim((string) config('liqpay.public_key')),
            trim((string) config('liqpay.private_key')),
            (bool) config('liqpay.sandbox'),
            config('liqpay.public_base_url') ? rtrim((string) config('liqpay.public_base_url'), '/') : null,
            (int) config('liqpay.api_version', 3),
        );
    }

    protected function client(): LiqPay
    {
        return $this->apiVersion === 7
            ? new LiqPayV7Client($this->publicKey, $this->privateKey)
            : new LiqPay($this->publicKey, $this->privateKey);
    }

    public function formForOrder(Order $order, string $lang = 'uk'): string
    {
        $liqpay = $this->client();

        $lang = in_array($lang, ['uk', 'ru', 'en'], true) ? $lang : 'uk';
        $description = match ($lang) {
            'ru' => 'Оплата заказа №' . $order->id,
            'en' => 'Order payment #' . $order->id,
            default => 'Оплата замовлення №' . $order->id,
        };

        $resultRouteName = Route::has('checkout.pay.liqpay.result')
            ? 'checkout.pay.liqpay.result'
            : 'checkout.success';
        $resultRoute = in_array($lang, ['ru', 'en'], true) && Route::has('localized.'.$resultRouteName)
            ? ['localized.'.$resultRouteName, ['locale' => $lang, 'order' => $order]]
            : [$resultRouteName, ['order' => $order]];

        $params = [
            'action' => 'pay',
            'amount' => $order->grand_total,
            'currency' => 'UAH',
            'description' => $description,
            'order_id' => 'order_' . $order->id,
            'version' => $this->apiVersion === 3 ? '3' : 7,
            'result_url' => $this->routeUrl($resultRoute[0], $resultRoute[1]),
            'server_url' => $this->routeUrl('liqpay.callback'),
            'language' => $lang,
        ];

        if ($this->sandbox) {
            $params['sandbox'] = 1;
        }

        return $liqpay->cnb_form($params);
    }

    protected function routeUrl(string $name, array $parameters = []): string
    {
        if ($this->publicBaseUrl) {
            return $this->publicBaseUrl . route($name, $parameters, false);
        }

        return route($name, $parameters, true);
    }

    public function statusForOrder(Order $order): array
    {
        $response = $this->client()->api('request', [
            'action' => 'status',
            'version' => $this->apiVersion,
            'order_id' => 'order_' . $order->id,
        ]);

        return json_decode(json_encode($response), true) ?: [];
    }

    public function decodeCallback(string $data, string $signature): array
    {
        $expected = $this->client()->str_to_sign($this->privateKey.$data.$this->privateKey);

        if (! hash_equals($expected, $signature)) {
            throw new \RuntimeException('Invalid LiqPay signature');
        }

        return json_decode(base64_decode($data), true) ?? [];
    }
}
