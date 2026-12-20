<?php

/*
| Y3 只读代查看（契约 product/24 Y3 / F7）。开关默认关：总控安全复核通过后在 jdy2.conf 打开（32 脚本写 CUSTOMER_SUPPORT_VIEW_ENABLED）。
| 关着时所有 support 接口 404（企业授权页、平台发起、网关会话校验都不可用），已有会话在网关一侧也立即失效。
*/

$int = static function (string $key, int $default, int $min, int $max): int {
    $v = env($key);

    return is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
};

return [
    'enabled' => filter_var(env('CUSTOMER_SUPPORT_VIEW_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // 企业授权时长（分钟）：契约 ≤ 4 小时，硬上限 240 不可配大
    'grant_min_minutes' => 15,
    'grant_max_minutes' => 240,
    // 单次代查看会话时长（分钟）：同样 ≤ 240，且不超过授权剩余时间
    'session_max_minutes' => $int('CS_SUPPORT_SESSION_MAX_MINUTES', 120, 15, 240),
    // 一次性进入码有效期（秒）
    'enter_code_ttl' => $int('CS_SUPPORT_ENTER_CODE_TTL', 60, 15, 120),
    // 员工 2FA 凭证有效期（秒；网关校验后把校验时间带过来，custops 再核一遍时效）。F4：5 分钟
    'two_factor_window' => 300,
];
