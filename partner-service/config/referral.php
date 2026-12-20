<?php

/*
 * 服务商推广：邀请码 / 落地页 / 推荐票据 / 绑定引擎（PR 包，product/19 §2、§4）。全部来自 .env，只写键名和默认值，不写口令。
 *
 *   PARTNER_REFERRAL_ENABLED         总开关（默认 false）：false 时 /r/、落地页、绑定全部不生效，内部接口返回 skipped + reason=disabled
 *   REFERRAL_PUBLIC_BASE             推广短链的域名（可带 https://，不带时补 https://），例：www.example.com；为空时 ReferralLinks::url() 返回 null
 *   REFERRAL_TICKET_DAYS             票据有效期（天），默认 30
 *   REFERRAL_COMPANY_WITHIN_DAYS     注册后多少天内建的企业才绑定（判定第 3 条），默认 7
 *   REFERRAL_EFFECTIVE_ACTIVE_DAYS   「有效客户」：绑定后 30 天内活跃天数 ≥ N，默认 3
 *   REFERRAL_EFFECTIVE_PAID          「有效客户」是否也认付费（billing 企业消费汇总 total_paid_cents > 0），默认 true；billing 拿不到时只按活跃算
 *   REFERRAL_RATE_IP_PER_MIN         /r/ 每个来源 IP 每分钟最多签发次数，默认 30
 *   REFERRAL_RATE_CODE_PER_MIN       /r/ 每个邀请码每分钟最多签发次数，默认 600
 *   REFERRAL_RATE_LANDING_PER_MIN    落地页信息 / Logo 接口每个 IP 每分钟次数，默认 120
 *   REFERRAL_REGISTER_MODE           注册入口档位（与网关 JDY2_REGISTER_MODE 同值，部署脚本从 jdy2.conf 抄过来）：closed | invite_only | open；
 *                                    落地页据此显示「注册」还是「即将开放」
 *   REFERRAL_PLATFORM_NAME / REFERRAL_PLATFORM_INTRO   落地页上的平台名与简介
 *   REFERRAL_USERS_DB                中心只读库里 users / user_companies 所在库（默认 jdy2_newcube_users；只读账号要有这两张表的列级 SELECT）
 *   REFERRAL_CENTRAL_TZ              中心库时间的时区（users / company-service 的 APP_TIMEZONE），默认 UTC
 */
return [
    'enabled' => filter_var(env('PARTNER_REFERRAL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'public_base' => trim((string) env('REFERRAL_PUBLIC_BASE', '')),
    'ticket_days' => max(1, (int) env('REFERRAL_TICKET_DAYS', 30)),
    'company_within_days' => max(1, (int) env('REFERRAL_COMPANY_WITHIN_DAYS', 7)),
    'effective_active_days' => max(1, (int) env('REFERRAL_EFFECTIVE_ACTIVE_DAYS', 3)),
    'effective_window_days' => 30,
    'effective_paid' => filter_var(env('REFERRAL_EFFECTIVE_PAID', true), FILTER_VALIDATE_BOOLEAN),
    'rate' => [
        'ip_per_min' => max(1, (int) env('REFERRAL_RATE_IP_PER_MIN', 30)),
        'code_per_min' => max(1, (int) env('REFERRAL_RATE_CODE_PER_MIN', 600)),
        'landing_per_min' => max(1, (int) env('REFERRAL_RATE_LANDING_PER_MIN', 120)),
    ],
    // 点击明细保留天数（之后只留按天汇总 pr_click_daily）
    'click_retention_days' => 90,
    // 302 目标（H5 落地页，hash 路由）。票据拼在 ?t= 后面；无效码拼 ?invalid=<原因>
    'landing_path' => '/m/#/pages/invite/index',
    // 签发时顺带写的 cookie（PC 注册页 / 网关 PR2 读）。不是 HttpOnly：H5、PC 的 JS 也要读它
    'cookie' => 'jdy2_ref_ticket',
    'register_mode' => strtolower(trim((string) env('REFERRAL_REGISTER_MODE', 'closed'))) ?: 'closed',
    'platform_name' => (string) env('REFERRAL_PLATFORM_NAME', '津点云'),
    'platform_intro' => (string) env('REFERRAL_PLATFORM_INTRO', '津点云是面向中小企业的低代码数字化平台：表单、流程、报表、AI 搭建一站完成，开箱即用。'),
    // 中心只读库里 users / user_companies 所在库名（与 coop.ro.users_db 同源）
    // RP R-03：24 按设计给 PARTNER_RO_USERS_DB 写空值（Coop 不读 users 库）；推广单独用 REFERRAL_USERS_DB（30-partner-promo.sh 写，
    // 并只对 users(id,mobile,name,status,created_at)、user_companies(user_id,company_id,member_status) 授列级 SELECT，不碰口令哈希 / token）
    'users_db' => trim((string) env('REFERRAL_USERS_DB', '')) ?: (trim((string) env('PARTNER_RO_USERS_DB', '')) ?: 'jdy2_newcube_users'),
    // 中心库（users-service / company-service）写时间用的时区（它们的 APP_TIMEZONE，线上为 UTC）；读出来换成本服务时区再比较（RP R-01）
    'central_tz' => trim((string) env('REFERRAL_CENTRAL_TZ', 'UTC')) ?: 'UTC',
    // 异常看板阈值（只标记，不自动处理）
    'anomaly' => [
        'same_ip_per_day' => 3,
        'same_device_per_day' => 3,
        'same_mobile_prefix' => 5,
        'inactive_ratio' => 0.8,
        'inactive_min_samples' => 5,
    ],
];
