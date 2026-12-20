<?php

return [
    'default_driver' => env('OSS_DEFAULT_DRIVER', 'local'),
    'local_disk' => env('OSS_LOCAL_DISK', 'public'),
    'object_disk' => env('OSS_OBJECT_DISK', 's3'),
    // 网关拉取合同附件时携带。与 backend config/oss.php 保持一致，生产用 OSS_RAW_TOKEN 同时覆盖两边。
    'raw_token' => env('OSS_RAW_TOKEN', 'newcube-oss-raw'),
    'domain_driver_mapping' => [],
    // jdy2-audit: Z-039 no default raw token —— 覆盖上面的字面量缺省值；没配 OSS_RAW_TOKEN 时 raw 接口一律 403
    'raw_token' => (string) env('OSS_RAW_TOKEN', ''),
];
