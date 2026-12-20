<?php

return [
    'secret_id' => env('TENCENT_OCR_SECRET_ID', ''),
    'secret_key' => env('TENCENT_OCR_SECRET_KEY', ''),
    'region' => env('TENCENT_OCR_REGION', 'ap-guangzhou'),
    'token_ttl_minutes' => (int) env('TENCENT_OCR_TOKEN_TTL_MINUTES', 10),
];
