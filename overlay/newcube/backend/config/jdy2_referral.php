<?php

/*
| 服务商推广：注册 / 建企业链路的网关侧配置（overlay 新增文件，PR2 包；契约 product/19 §2、D3、D7）。
|
| 全部从网关 .env 读，由 apply-overlay.sh 从 jdy2.conf 写入；这里只放键名和默认值，不放任何口令。
| 注册模式 JDY2_REGISTER_MODE 在 config/jdy2_guard.php（register_mode），因为放不放行注册是守卫的事。
| partner-service 的地址和内部口令沿用 jdy2_bridge.php 的 ATOMIC_PARTNER_URL / PARTNER_INTERNAL_TOKEN（PartnerBridgeServiceProvider 合并进 atomic.*）。
*/

$int = static function (string $key, int $default, int $min = 0): int {
    $v = env($key);

    return is_numeric($v) ? max($min, (int) $v) : $default;
};

return [
    // 总开关：false 时 Jdy2ReferralCapture 只把 ref_ticket 从请求体里剥掉，不通知 partner-service。
    'capture' => filter_var(env('JDY2_GW_REFERRAL_CAPTURE', true), FILTER_VALIDATE_BOOL),

    // 通知放到响应发出之后（terminating）。测试 / 排障可以改成 false 同步调（失败照样进 spool，不影响主流程）。
    'async' => filter_var(env('JDY2_GW_REFERRAL_ASYNC', true), FILTER_VALIDATE_BOOL),

    // 网关 → partner 内部接口的超时（秒）。attach-user / bind 在响应之后跑，给得宽一点；ticket-check 在注册请求的路径上，压短。
    'notify_timeout' => $int('JDY2_GW_REFERRAL_NOTIFY_TIMEOUT', 5, 1),
    'check_timeout' => $int('JDY2_GW_REFERRAL_CHECK_TIMEOUT', 3, 1),

    // ticket-check 结果缓存秒数（同一张票据发码、注册两次检查只问一次 partner）；0 = 不缓存
    'check_cache_ttl' => $int('JDY2_GW_REFERRAL_CHECK_CACHE_TTL', 60),

    // 本地 spool：通知失败写这里，cron 每分钟 `php artisan jdy2:referral-spool-flush` 重投。
    // 空 = storage/app/jdy2-referral-spool。超过 max_age_days 还投不出去的条目丢弃并记 error（partner 侧每 10 分钟对账会补绑）。
    'spool_dir' => trim((string) env('JDY2_GW_REFERRAL_SPOOL_DIR', '')),
    'spool_max_age_days' => $int('JDY2_GW_REFERRAL_SPOOL_MAX_AGE_DAYS', 7, 1),
    'spool_batch' => $int('JDY2_GW_REFERRAL_SPOOL_BATCH', 200, 1),
];
