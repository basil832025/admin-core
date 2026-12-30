<?php

namespace Tests\Unit;

use App\Services\Discovery;
use App\Services\SeviaBottles;
use PHPUnit\Framework\TestCase;

class DiscoveryTest extends TestCase
{
    public function test_legacy_discovery_includes_atomizers_but_regular_decants_still_pay(): void
    {
        $options = [(object) ['id' => 86, 'price' => 25, 'title' => 'Стандартний']];
        $set = ['discovery_53' => true, 'discovery_set_id' => 'discovery53-123', 'volume' => '3 мл'];
        $this->assertSame($set, SeviaBottles::resolve($set + ['bottle_id' => 86, 'bottle_price' => 25], $options));
        $this->assertSame(25.0, SeviaBottles::resolve(['volume' => '3 мл'], $options)['bottle_price']);
    }

    public function test_replacing_packaging_does_not_accumulate_charges(): void
    {
        $meta = ['discovery_slot' => 1, 'discovery_discount' => 15, 'discount_box' => false];
        $meta = Discovery::package($meta, ['price' => 300, 'label' => 'Premium']);
        $this->assertSame(1150.0, 5 * Discovery::price(200, 15) + $meta['discovery_box']['paid']);
        $meta = Discovery::package($meta, ['price' => 100, 'label' => 'Standard']);
        $this->assertSame(1900.0, 2 * (5 * Discovery::price(200, 15) + $meta['discovery_box']['paid']));
        $this->assertArrayNotHasKey('discovery_box', Discovery::package($meta, null));
    }

    public function test_packaging_uses_saved_discount_and_includes_atomizers(): void
    {
        $meta = ['discovery_slot' => 1, 'discovery_discount' => 12.5, 'discount_box' => true];
        $meta = Discovery::package($meta, ['price' => 105, 'label' => 'Standard']);
        $this->assertSame(91.88, $meta['discovery_box']['paid']);
        $this->assertSame($meta, SeviaBottles::resolve($meta, [(object) ['id' => 1, 'price' => 35]]));
    }
}
