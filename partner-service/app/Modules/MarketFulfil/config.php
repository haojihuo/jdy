<?php

/*
 * MS2 · MarketFulfil（契约 product/15 §5.1 P8、P9 + 总控补充「试装」）的配置，ServiceProvider 合并为 config('market_fulfil')。
 * 只写键名与默认地址，不写口令值（契约 §10.6）。出站 market 与 MB 的 MarketListing 共用同一组环境变量：
 *   MARKET_URL / MARKET_INTERNAL_TOKEN（X-Market-Internal-Token；为空 = 只记日志不外发）
 */
return [
    'market' => [
        'url' => rtrim((string) env('MARKET_URL', 'http://127.0.0.1:9226'), '/'),
        'token' => trim((string) env('MARKET_INTERNAL_TOKEN', '')),
        'timeout' => max(1, (int) env('MARKET_TIMEOUT', 5)),
    ],
    // 试装沙箱企业用的伪委托号段：company-service / users-service 的沙箱口要求 delegation_id ≥ 1 且按它幂等，
    // 真实委托单 id 远小于这个基数，用 基数 + pmf_trial_sandboxes.id 区分（不会撞号）
    'trial_delegation_base' => 8000000000,
];
