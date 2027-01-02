<?php
return [
    'enabled'=>env('TRIPAY_SANDBOX_ENABLED', false),
    'merchant'=>env('TRIPAY_SANDBOX_MERCHANT_CODE'),
    'key'=>env('TRIPAY_SANDBOX_API_KEY'),
    'private'=>env('TRIPAY_SANDBOX_PRIVATE_KEY'),
    'callback'=>env('TRIPAY_SANDBOX_CALLBACK_URL'),
];
