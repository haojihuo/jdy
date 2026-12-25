<?php

/**
 * jdy2 overlay 新增文件（审计修复 2026-12，C 包）：forms-service 这一侧的开关和口令。
 *
 * 放在 config/ 而不是在 Provider 里 env()：以后如果对本服务做 config:cache，env() 在运行期取不到值，
 * 口令会变成空串、强制开关会悄悄变成 false。写成配置文件就没有这个问题。
 * 值都来自 .env（由 apply-overlay.sh 写，键名见 audit/fix-handoff/C.md），这里不写任何默认口令。
 */
return [
    // 服务间共享口令（请求头 X-Internal-Service-Token）。和 users / company 已有的同一个键。
    'internal_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),

    // 强制开关：false 时缺口令 / 口令不对 / 缺 X-User-Id 只记一条 warning，请求照常处理；
    // true 时一律拒绝（口令没配也拒绝，不放行）。等网关、数据工厂、docgen、AI 发布器都带上口令后再打开。
    'internal_token_enforce' => filter_var(env('INTERNAL_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOLEAN),

    // Z-018 服务这一层的栏目核对（Jdy2FormAccessColumnGuard）：enforce 拒绝 | log 只记日志 | off 不检查。
    // 写错的值按 enforce 处理，不会因为手误变成放行。
    'access_column_guard' => (static function (): string {
        $v = strtolower(trim((string) env('JDY2_FORM_ACCESS_COLUMN_GUARD', 'enforce')));

        return in_array($v, ['enforce', 'log', 'off'], true) ? $v : 'enforce';
    })(),

    // 业务时区：流水号里的日期段、按日 / 月 / 年重置的周期都按它算（Z-069）。
    // 不改 APP_TIMEZONE——那会让已有 created_at 的含义整体变化。
    'business_timezone' => (string) env('JDY2_BUSINESS_TIMEZONE', 'Asia/Shanghai'),

    // 表单提交后的消息推送是在本进程里同步发的（响应返回之后），crontab 慢的时候会占住一个 fpm 进程。
    // 这里给 services.crontab.timeout 设一个上限（秒）；.env 的 CRONTAB_TIMEOUT 比它小就用 .env 的。0 表示不设上限。
    'form_push_timeout_cap' => (int) env('JDY2_FORM_PUSH_TIMEOUT_CAP', 8),

    // 按日期字段发的提醒：字段只有日期、没有时分的，按当天几点算（北京时间，HH:MM）。空着或写错按 FormMessageFieldHelper::DAY_REMIND_AT
    'date_remind_at' => trim((string) env('JDY2_DATE_REMIND_AT', '')),

    // 公开建单接口的防重复键（请求头 Idempotency-Key）占位多久算「上一次中途断了」
    'idempotency_pending_stale_seconds' => (int) env('JDY2_IDEMPOTENCY_STALE_SECONDS', 120),
];
