<?php

/*
 * G 包（沙箱）配置，由 SandboxServiceProvider mergeConfigFrom 成 config('sandbox.*')。总开关是 A 的 config('partner.sandbox_enabled')（Z11）。
 *
 * 出站（.env 键名，值由部署脚本写；I 包）：
 *   INSTALLER_URL / INSTALLER_INTERNAL_TOKEN   installer-service（X-Installer-Internal-Token）
 *   JDY2_COMPANY_URL + INTERNAL_SERVICE_TOKEN  company-service 沙箱企业建 / 销毁（X-Internal-Service-Token；与 F 共用同一组键）
 *   JDY2_USERS_URL + INTERNAL_SERVICE_TOKEN    users-service 沙箱标记（F 实现，拒绝给沙箱企业建普通成员）
 *   BILLING_URL / BILLING_INTERNAL_TOKEN       billing H8 沙箱别名、发布预检 /check（沿用 A 的 config('partner.billing')）
 */
return [
    'installer_url' => rtrim((string) env('INSTALLER_URL', 'http://127.0.0.1:9227'), '/'),
    'installer_token' => trim((string) env('INSTALLER_INTERNAL_TOKEN', '')),
    // users-service（F 的沙箱标记接口；与 F 共用 JDY2_USERS_URL）
    'users_url' => rtrim((string) env('JDY2_USERS_URL', 'http://127.0.0.1:9206'), '/'),
    'company_url' => rtrim((string) env('JDY2_COMPANY_URL', 'http://127.0.0.1:9207'), '/'),
    'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    // 建沙箱企业要建库 + 跑租户迁移，比普通调用慢
    'company_timeout' => max(10, (int) env('SANDBOX_COMPANY_TIMEOUT', 120)),
    'installer_timeout' => max(5, (int) env('SANDBOX_INSTALLER_TIMEOUT', 15)),
    // 提交审核时同步算差异（installer run_now）
    'snapshot_timeout' => max(10, (int) env('SANDBOX_SNAPSHOT_TIMEOUT', 90)),

    'keep_days' => 30,          // 委托结束后沙箱保留天数（P5 §3.2）
    'rollback_days' => 14,      // 发布后可回滚天数（验收期；F 另按验收期判断）
];
