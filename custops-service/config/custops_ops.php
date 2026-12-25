<?php

/*
| 客户运维动作（Y2 / 契约 product/24 Y2 行、F2 / F4 / F6；方案 admin-plan/A2 §3.4、07 §2.4）。
| 只放键名与缺省值；口令一律从 .env 读（部署时由 jdy2.conf 写入，见 product/admin-handoff/Y2.md §4），这里不放任何口令值。
*/

$bool = static function (string $key, bool $default): bool {
    $v = env($key);
    if ($v === null || $v === '') {
        return $default;
    }

    return filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
};
$int = static function (string $key, int $default, int $min = 0): int {
    $v = env($key);

    return is_numeric($v) ? max($min, (int) $v) : $default;
};
$url = static fn (string $key, string $default): string => rtrim(trim((string) env($key, $default)), '/');

return [
    // 总开关（F7：本波写操作默认打开，但受 F3 权限点 / F4 二次验证约束）。false = 运维页签只读、所有提交 / 复核 404 OPS_DISABLED
    'enabled' => $bool('CS_OPS_ENABLED', true),

    // custops → billing / company / partner 的「客户运维内部接口」专用口令（X-Custops-Ops-Token；jdy2.conf JDY2_CUSTOPS_OPS_TOKEN）。
    // 只有 custops 与这三个服务持有，网关不持有。为空 = 动作执行一律失败（OPS_DOWNSTREAM_NOT_CONFIGURED），不会裸调。
    'token' => trim((string) env('CS_OPS_TOKEN', '')),
    'token_header' => 'X-Custops-Ops-Token',

    'downstream' => [
        'billing' => $url('CS_OPS_BILLING_URL', 'http://127.0.0.1:9225'),
        'billing_release' => $url('CS_OPS_BILLING_URL', 'http://127.0.0.1:9225'), // 到期与数据释放（契约 67），同一个计费服务
        'company' => $url('CS_OPS_COMPANY_URL', 'http://127.0.0.1:9207'),
        'partner' => $url('CS_OPS_PARTNER_URL', 'http://127.0.0.1:9229'),
        // company 是上游服务：另带它全局「先带后验」守卫要的 X-Internal-Service-Token（与 customer-stats 同一个值 CS_SRC_COMPANY_TOKEN）
        'company_internal_token' => trim((string) env('CS_SRC_COMPANY_TOKEN', '')),
        'timeout' => max(1, $int('CS_OPS_TIMEOUT', 15, 1)),
    ],

    // 通知客户：crontab 单人站内信（web/jdy2_partner_notify.php，同 market / partner 的用法）；地址或口令为空 = 不发（记 notify_status=skipped）
    'notify' => [
        'inbox_url' => trim((string) env('CS_NOTIFY_INBOX_URL', '')),
        'token' => trim((string) env('CS_NOTIFY_TOKEN', '')),   // = JDY2_INTERNAL_SERVICE_TOKEN（X-Internal-Service-Token）
        'max_tries' => $int('CS_NOTIFY_MAX_TRIES', 5, 1),
        // 重置超管：站内信里给的重置入口（站内相对路径；crontab 只收以 / 开头的站内路径）
        'reset_link' => (string) env('CS_OWNER_RESET_LINK', '/login/reset-pwd'),
    ],

    // 平台员工身份 / 权限点 / 二次验证（Y1 的 ops-service 127.0.0.1:9222，内部口令 X-Ops-Internal-Token = jdy2.conf JDY2_OPS_INTERNAL_TOKEN；Y1-权限点.md §5 / §6.3）
    'ops_service' => [
        'url' => $url('CS_OPS_SERVICE_URL', 'http://127.0.0.1:9222'),
        'token' => trim((string) env('CS_OPS_SERVICE_TOKEN', '')),   // X-Ops-Internal-Token
        'timeout' => 3,
        'cache_seconds' => $int('CS_OPS_STAFF_CACHE', 30, 0),
    ],
    // 权限点判定（F3 三档，跟网关 JDY2_OPS_RBAC_ENFORCE 一致）：off = 不判；shadow = 判但只记日志不拦（本波上线用）；on = 不满足一律 403
    'rbac' => in_array($m = strtolower((string) env('CS_OPS_RBAC_ENFORCE', env('JDY2_OPS_RBAC_ENFORCE', 'shadow'))), ['off', 'shadow', 'on'], true) ? $m : 'shadow',
    // F4：L3 动作的发起与复核都要 2FA 凭证（网关 X-Ops-Verified，或请求体 verify_token 交 ops-service 核验）。ops-service 未接入时 L3 一律拒绝（fail-closed）
    'require_2fa' => $bool('CS_OPS_REQUIRE_2FA', true),

    // 临时放开「不能复核自己发起的运维单」的截止时间（ISO 8601 带时区；空 / 过期 = 照常双人），见 App\Support\SelfReview
    'self_review_until' => (string) env('CS_OPS_SELF_REVIEW_UNTIL', ''),

    // 同一人发起运维单的最小间隔（秒；0 = 不限）
    'submit_throttle' => $int('CS_OPS_SUBMIT_THROTTLE', 3, 0),

    // 待审单多久没人复核就作废（小时）
    'pending_ttl_hours' => $int('CS_OPS_PENDING_TTL_HOURS', 72, 1),
];
