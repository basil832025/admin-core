<?php

namespace Tests\Unit;

use App\Models\Shop\Order;
use App\Services\LiqPayService;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LiqPayVersionTest extends TestCase
{
    public static function versions(): array
    {
        return [[3, 'sha1'], [7, 'sha3-256']];
    }

    #[DataProvider('versions')]
    public function test_checkout_status_and_callback(int $version, string $algorithm): void
    {
        $service = new class('public-test', 'secret-test', false, null, $version) extends LiqPayService
        {
            public string $posted = '';

            protected function routeUrl(string $name, array $parameters = []): string
            {
                return 'https://example.test/'.$name;
            }

            protected function client(): \LiqPay
            {
                $client = parent::client();
                $client->curlRequester = $this;

                return $client;
            }

            public function make_curl_request($url, $fields, $timeout): string
            {
                $this->posted = $fields;

                return '{"status":"success"}';
            }
        };
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->setRawAttributes(['id' => 13, 'grand_total' => '3.00']);
        $router = Route::getFacadeRoot();
        Route::swap(new class {
            public function has($name): bool { return false; }
        });
        try {
            $html = $service->formForOrder($order);
        } finally {
            Route::swap($router);
        }
        preg_match('/name="data" value="([^"]+)"/', $html, $data);
        preg_match('/name="signature" value="([^"]+)"/', $html, $signature);
        self::assertStringNotContainsString('secret-test', $html);
        self::assertSame('success', $service->statusForOrder($order)['status']);
        parse_str($service->posted, $posted);
        foreach (['pay' => [$data[1], $signature[1]], 'status' => [$posted['data'], $posted['signature']]] as $action => [$raw, $signed]) {
            $params = json_decode(base64_decode($raw), true);
            self::assertSame($action, $params['action']);
            self::assertSame($version, (int) $params['version']);
            self::assertSame('order_13', $params['order_id']);
            self::assertSame(base64_encode(hash($algorithm, 'secret-test'.$raw.'secret-test', true)), $signed);
            self::assertSame($params, $service->decodeCallback($raw, $signed));
        }
        $this->expectException(\RuntimeException::class);
        $service->decodeCallback($raw, 'invalid');
    }
}
