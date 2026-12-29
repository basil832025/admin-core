<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Services\TelegramOrders;
use PHPUnit\Framework\TestCase;

class TelegramOrdersTest extends TestCase
{
    public function test_cart_and_unrelated_changes_are_silent(): void
    {
        $this->assertSame([], TelegramOrders::events(null, OrderStatus::Cart, false));
        $this->assertSame([], TelegramOrders::events(OrderStatus::New, OrderStatus::New, false));
    }

    public function test_checkout_and_payment_can_be_combined(): void
    {
        $this->assertSame(['new'], TelegramOrders::events(null, OrderStatus::New, false));
        $this->assertSame(['new', 'paid'], TelegramOrders::events(OrderStatus::Cart, OrderStatus::New, true));
        $this->assertSame(['paid'], TelegramOrders::events(OrderStatus::New, OrderStatus::New, true));
    }

    public function test_cancellation_has_a_separate_subscription(): void
    {
        $this->assertSame(['cancel'], TelegramOrders::events(OrderStatus::New, OrderStatus::Cancelled, false));
        $this->assertSame(['status'], TelegramOrders::events(OrderStatus::New, OrderStatus::Processing, false));
    }
}
