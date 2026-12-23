<?php

namespace Tests\Feature;

use App\Services\CartService;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Tests\TestCase;

class DuxiDiscoveryCartTest extends TestCase
{
    public function test_guest_cart_survives_five_separate_mobile_requests(): void
    {
        config(['project.name' => 'duxi', 'session.driver' => 'array']);
        $middleware = app(EncryptCookies::class);
        $items = [];
        $request = Request::create('/cart');
        $this->app->instance('request', $request);
        $request->cookies->set('guest_cart', '[]');

        foreach ([210, 330, 180, 300, 300] as $index => $price) {
            $name = ['Bloom Ambrosia di Fiori', 'Libre', 'Aqua Allegoria Nerolia Vetiver', 'Good Girl', 'Black Orchid'][$index];
            $items[] = [
                'product_id' => $index + 1, 'qty' => 1, 'price' => $price * 0.85,
                'meta' => [
                    'cart_label' => $name.' / 3 мл', 'volume' => '3 мл', 'brand' => 'Sevia',
                    'name' => $name, 'notes' => 'Землисті трюфелі та ніжні квіти, теплі ноти пачулі й шоколаду',
                    'discovery_53' => true, 'discovery_set_id' => 'discovery53-1234567890123',
                    'discovery_original_price' => $price,
                ],
            ];
            $row = $items[$index];
            (new \ReflectionMethod(CartService::class, 'addToSession'))->invoke(
                new CartService(), $row['product_id'], 1, $row['price'], $row['meta']
            );
            $this->readQueuedCart($middleware, $items);
        }

        $this->assertEquals(1122, array_sum(array_column($items, 'price')));
        $items[0]['meta']['notes'] = bin2hex(random_bytes(4096));
        $this->roundTrip($middleware, $items);
        $this->roundTrip($middleware, array_slice($items, 1));
    }

    private function roundTrip(EncryptCookies $middleware, array $items): void
    {
        (new \ReflectionMethod(CartService::class, 'storeGuestCartItems'))->invoke(new CartService(), $items);
        $this->readQueuedCart($middleware, $items);
    }

    private function readQueuedCart(EncryptCookies $middleware, array $items): void
    {
        $response = $middleware->handle(Request::create('/cart/add'), fn () =>
            response('')->withCookie(Cookie::queued('guest_cart'))
        );
        $cookie = $response->headers->getCookies()[0];
        $this->assertLessThan(4096, strlen((string) $cookie), count($items).' items');
        $request = Request::create('/cart', 'GET', [], ['guest_cart' => $cookie->getValue()]);
        $this->app->instance('request', $request);
        $middleware->handle($request, function () use ($items) {
            $stored = (new \ReflectionMethod(CartService::class, 'guestCartItems'))->invoke(new CartService());
            $this->assertEquals($items, $stored);

            return response('');
        });
    }
}
