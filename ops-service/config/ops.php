<?php

/*
 * ops-service（平台员工与权限，平台后台第三波 Y1；契约 product/24 F1–F5，发布稿 product/admin-handoff/Y1-权限点.md）。
 * 值只从 .env 读：server/36-ops-service.sh 从 jdy2.conf 写，不在这里放任何真实口令。
 */
$csv = static fn (string $v): array => array_values(array_filter(array_map('intval', explode(',', $v)), static fn (int $i): bool => $i > 0));

return [
    // 网关 → ops（X-Ops-Gateway-Token）：/api/v1/ops/*、/api/v1/internal/ops/staff/resolve；jdy2.conf JDY2_OPS_GATEWAY_TOKEN
    'gateway_token' => (string) env('OPS_GATEWAY_TOKEN', ''),
    // 其他业务服务 → ops（X-Ops-Internal-Token）：staff/check、2fa/check、staff/map；jdy2.conf JDY2_OPS_INTERNAL_TOKEN
    'internal_token' => (string) env('OPS_INTERNAL_TOKEN', ''),
    // 2FA 短期凭证（ovt1.*）的 HMAC 密钥，网关持有同一把；jdy2.conf JDY2_OPS_VERIFY_SECRET
    'verify_secret' => (string) env('OPS_VERIFY_SECRET', ''),
    'verify_ttl' => 300,
    // 本服务自己的 L3 接口（角色变更提交 / 复核、重置 2FA）是否要求 2FA 凭证：on（缺省）| off（紧急关闭，与网关 JDY2_OPS_STEPUP_ENFORCE=off 一起用）
    'stepup_enforce' => strtolower((string) env('OPS_STEPUP_ENFORCE', 'on')) === 'off' ? 'off' : 'on',
    // 平台企业 id（只有这些企业的用户能成为员工）
    'platform_company_ids' => $csv((string) env('OPS_PLATFORM_COMPANY_IDS', '1')) ?: [1],
    // 平台企业超管来访时自动登记为员工并授「超级管理员」。R18 / S13-2 起缺省关：超管也要由另一位超管在员工管理里登记。
    // 关着时只有一个例外：全平台一位在职超管都没有（新装、或全被停用），第一位来访的平台企业超管仍会登记，免得锁死；他没有登记证件，参加不了两人审核。
    'auto_enroll_super' => filter_var(env('OPS_AUTO_ENROLL_SUPER', false), FILTER_VALIDATE_BOOL),
    // R18 / S13-2：员工证件摘要的 HMAC 密钥（jdy2.conf JDY2_OPS_IDENTITY_KEY，多机同一把；丢了要全部重新登记）
    'identity_key' => (string) env('OPS_IDENTITY_KEY', ''),
    'totp' => [
        'issuer' => (string) env('OPS_TOTP_ISSUER', 'jdy2-platform'),
        'window' => 1,          // 允许前后各 1 步（±30 秒）
        'max_fails' => 5,       // 连续错 5 次锁 15 分钟
        'lock_minutes' => 15,
    ],
    // 「不能自审」的员工映射文件（packages/jdy-ops-client 读）；空 = 不写
    'staff_map_path' => (string) env('OPS_STAFF_MAP_PATH', '/opt/jdy2/run/ops/staff-map.json'),
    // 临时放开「不能复核自己提交的员工角色调整」的截止时间（ISO 8601 带时区；空 / 过期 = 照常双人），见 App\Support\SelfReview
    'self_review_until' => (string) env('OPS_SELF_REVIEW_UNTIL', ''),
    'rate_per_minute' => (int) env('OPS_RATE_PER_MINUTE', 240),
    // FD8 F2：「添加员工」核对平台企业成员用的 users-service 地址与服务间口令（36-ops-service.sh 写）
    'users_url' => (string) env('OPS_USERS_URL', ''),
    'users_token' => (string) env('OPS_USERS_TOKEN', ''),
];
