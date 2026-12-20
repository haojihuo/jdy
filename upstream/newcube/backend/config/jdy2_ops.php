<?php

/**
 * 平台员工与权限（overlay 新增文件，平台后台第三波 Y1；契约 product/24 F1–F5，发布稿 product/admin-handoff/Y1-权限点.md §4 / §5）。
 * 值都来自网关 .env（server/36-ops-service.sh 写；口令不在这里出现）。路由 → 权限点的表在 config/jdy2_ops_perm.php。
 */
$mode = static function (string $v, string $default): string {
    $v = strtolower(trim($v));

    return in_array($v, ['off', 'shadow', 'on'], true) ? $v : $default;
};

return [
    // ops-service 地址与网关口令（X-Ops-Gateway-Token）；任一为空 = ops-service 未接入（off/shadow 下照旧放行，on 下 503）
    'url' => (string) env('ATOMIC_OPS_URL', 'http://127.0.0.1:9222'),
    'gateway_token' => (string) env('OPS_GATEWAY_TOKEN', ''),
    // 2FA 凭证（ovt1.*）HMAC 密钥，与 ops-service 同一把（jdy2.conf JDY2_OPS_VERIFY_SECRET）
    'verify_secret' => (string) env('OPS_VERIFY_SECRET', ''),
    'verify_header' => 'X-Ops-Verify-Token',
    // F3：off = 不介入（按 platform_admin 现状）；shadow = 判定只记日志；on = fail-closed。缺省 shadow（本波上线口径）
    'enforce' => $mode((string) env('JDY2_OPS_RBAC_ENFORCE', 'shadow'), 'shadow'),
    // F4：L3 写请求的 2FA 凭证：off（紧急关闭，连 stepup=always 也不要）/ shadow（缺省：L3 只记日志，always 照样要）/ on
    'stepup_enforce' => $mode((string) env('JDY2_OPS_STEPUP_ENFORCE', 'shadow'), 'shadow'),
    // 员工画像缓存秒数（员工 / 角色变更最长这么久后在网关生效）
    'cache_ttl' => (int) env('JDY2_OPS_CACHE_TTL', 30),
    'timeout' => 3,
    // 「员工与角色」菜单：ops-service 没接入（url / 口令为空）时也不下发
    'ui_enabled' => filter_var(env('OPS_STAFF_UI_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    // 员工映射文件（OpsStaff::sameStaff 读；ops-service 写）
    'staff_map' => (string) env('JDY2_OPS_STAFF_MAP', '/opt/jdy2/run/ops/staff-map.json'),
];
