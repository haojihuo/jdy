<?php

/*
 * 联网检索（方案 §3.1b）：多路并发取并集，≥ 2 来源互证。
 * 一期接三路：博查 web-search、智谱 Search-Pro、Kimi tools/search；网页抓取用 Kimi tools/fetch。
 */
return [
    'enabled' => array_values(array_filter(explode(',', (string) env('SEARCH_PROVIDERS', 'bocha,zhipu,kimi')))),
    'default_count' => (int) env('SEARCH_DEFAULT_COUNT', 8),
    'timeout' => (int) env('SEARCH_TIMEOUT', 30),

    'providers' => [
        'bocha' => [
            'url' => env('BOCHA_SEARCH_URL', 'https://api.bochaai.com/v1/web-search'),
            'key' => env('BOCHA_API_KEY'),
        ],
        'zhipu' => [
            'url' => env('ZHIPU_SEARCH_URL', 'https://open.bigmodel.cn/api/paas/v4/web_search'),
            'key' => env('ZHIPU_API_KEY_A', env('ZHIPU_API_KEY_B')),
            'engine' => env('ZHIPU_SEARCH_ENGINE', 'search_pro'),
        ],
        'kimi' => [
            'search_url' => env('MOONSHOT_SEARCH_URL', 'https://api.moonshot.cn/v1/tools/search'),
            'fetch_url' => env('MOONSHOT_FETCH_URL', 'https://api.moonshot.cn/v1/tools/fetch'),
            'key' => env('MOONSHOT_API_KEY_A', env('MOONSHOT_API_KEY_B')),
        ],
    ],

    // 抓取白 / 黑名单（主机后缀匹配）；空白名单 = 全放行，黑名单优先
    'fetch_denylist' => array_values(array_filter(explode(',', (string) env('SEARCH_FETCH_DENY', '127.0.0.1,localhost,169.254.169.254')))),
    'fetch_allowlist' => array_values(array_filter(explode(',', (string) env('SEARCH_FETCH_ALLOW', '')))),
];
