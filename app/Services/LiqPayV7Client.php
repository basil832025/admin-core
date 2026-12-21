<?php

namespace App\Services;

// The installed SDK signs both checkout forms and status requests through this method.
final class LiqPayV7Client extends \LiqPay
{
    public function str_to_sign($str): string
    {
        return base64_encode(hash('sha3-256', $str, true));
    }
}
