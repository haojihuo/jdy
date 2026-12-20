<?php

/**
 * Y3 只读代查看·网关（overlay 新增文件；契约 product/24 Y3 / F4 / F7；交接单 product/admin-handoff/Y3.md）。
 *
 *  - enabled：CUSTOMER_SUPPORT_VIEW_ENABLED，**缺省 false**（F7：总控安全复核通过后再开）。关着时：平台 / 企业接口 404、菜单不下发、
 *    任何只读 token（jdy2sv_…）一律 401。custops 一侧同名开关也要同时打开（32 脚本从 jdy2.conf 写两边）。
 *  - custops 地址与口令复用 jdy2_custops（ATOMIC_CUSTOPS_URL / CUSTOPS_GATEWAY_TOKEN）。
 *  - introspect_ttl：只读 token 校验结果在网关缓存几秒（默认 5，最大 10）。企业撤销 / 员工结束 / 退出走网关时立即作废缓存；
 *    到期时间每个请求都在本地比对，不受缓存影响。
 *  - two_factor（F4）：发起 / 复核 / 进入三个动作要求员工 2FA 凭证（请求头 X-Ops-Verify-Token，Y1-权限点.md §5）。校验顺序：
 *      1. 请求属性 jdy2_ops_verified（Y1 ops.perm 已验过）；2. Y1 的 App\Support\Jdy2\OpsStepUp::verify（类存在时）；
 *      3. 本地按 ovt1 格式验 HMAC（verify_secret = 网关 .env OPS_VERIFY_SECRET，与 ops-service 同一把）；
 *      4. 向 ops-service 内部口核验（ATOMIC_OPS_URL + OPS_INTERNAL_TOKEN）；5. 都没有 → 503 OPS_2FA_UNAVAILABLE（fail-closed）。
 *    mode=off 不要求 2FA（**仅限开发环境联调**，记 warning；生产不得使用）。
 *  - platform_company_ids：平台企业永远不能被代查看、也不能授权。
 */
return [
    'enabled' => filter_var(env('CUSTOMER_SUPPORT_VIEW_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'introspect_ttl' => max(0, min(10, (int) env('CUSTOMER_SUPPORT_VIEW_INTROSPECT_TTL', 5))),
    'timeout' => 5,
    'platform_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('CUSTOMER_SUPPORT_VIEW_PLATFORM_COMPANY_IDS', '1'))))),
    'spool_min_free_mb' => 20,
    // 企业授权页「访问记录」回看天数（log-service 单次最多 90 天）
    'access_log_days' => 90,
    'two_factor' => [
        'mode' => in_array(env('CUSTOMER_SUPPORT_VIEW_2FA', 'ops'), ['ops', 'off'], true) ? env('CUSTOMER_SUPPORT_VIEW_2FA', 'ops') : 'ops',
        'header' => 'X-Ops-Verify-Token',
        'verify_secret' => (string) env('OPS_VERIFY_SECRET', ''),
        'ops_url' => (string) env('ATOMIC_OPS_URL', ''),
        'ops_token' => (string) env('OPS_INTERNAL_TOKEN', ''),
        'verify_path' => (string) env('OPS_2FA_VERIFY_PATH', '/api/v1/internal/ops/2fa/check'),
        'window' => 300,
    ],
];
