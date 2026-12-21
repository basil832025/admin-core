<?php

return [
    'api_version' => env('LIQPAY_API_VERSION', in_array(env('APP_PROJECT'), ['duxi', 'sevia'], true) ? 7 : 3),
    'public_key'  => env('LIQPAY_PUBLIC_KEY', ''),
    'private_key' => env('LIQPAY_PRIVATE_KEY', ''),
    'sandbox'     => (bool) env('LIQPAY_SANDBOX', true),
    'public_base_url' => env('LIQPAY_PUBLIC_BASE_URL'),
];
