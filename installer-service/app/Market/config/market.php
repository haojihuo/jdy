<?php

/*
 * installer 的应用市场增量配置（MI，契约 15 §1、§5.3）。由 MarketServiceProvider::mergeConfigFrom 并到 config('installer_market')，
 * 不改 W1 的 config/installer.php。.env 只写键名和路径，不写任何密钥值（契约 §10-6）；部署脚本 27 从 jdy2.conf 写入。
 */

$csv = static fn (string $v): array => array_values(array_filter(array_map('trim', explode(',', $v)), static fn ($x) => $x !== ''));

return [
    // market → installer 市场口专用口令（X-Installer-Internal-Token），与 G / W1 的 INSTALLER_INTERNAL_TOKEN 分开：市场口只认这一把
    'token' => trim((string) env('INSTALLER_MARKET_TOKEN', '')),

    // installer → market（installer-events、install-token/verify）。ME（S4）：这两个口 market 只认 installer 专用口令，
    // 用的是上面同一把 INSTALLER_MARKET_TOKEN（market .env 里同名同值，26 / 27 已配对），不再用公共 MARKET_INTERNAL_TOKEN
    'market' => [
        'url' => rtrim((string) env('MARKET_URL', 'http://127.0.0.1:9226'), '/'),
        'token' => trim((string) env('INSTALLER_MARKET_TOKEN', '')),
    ],

    // 网关内部口（platform-info，兼容检查用）：直连 8081，口令 = 网关的 MARKET_INTERNAL_TOKEN
    'gateway' => [
        'url' => rtrim((string) env('GATEWAY_INTERNAL_URL', 'http://127.0.0.1:8081'), '/'),
        'token' => trim((string) env('MARKET_INTERNAL_TOKEN', '')),
    ],

    // 发布签名（M3 §8.1）：私钥只按路径读；验签公钥 = 当前私钥导出的公钥 + 轮换期保留的旧公钥（公钥不是秘密，可写进 env）
    'sign' => [
        'key_id' => trim((string) env('MARKET_SIGN_KEY_ID', '')),
        'key_path' => trim((string) env('MARKET_SIGN_KEY_PATH', '')),
        // 形如 "k2025=base64pub,k2026=base64pub"
        'extra_public_keys' => (string) env('MARKET_SIGN_EXTRA_PUBLIC_KEYS', ''),
    ],

    // 托管包正文加密（AES-256-GCM，kit Archive\Envelope）：密钥文件路径；为空 = 不加密（开发 / 测试）
    'enc_key_path' => trim((string) env('MARKET_PKG_ENC_KEY_PATH', '')),

    // 包仓库与数据导出（本机盘，0600；契约 §1「storage/app/packages/<sha256>.jdpkg」）
    'package_dir' => (string) env('MARKET_PACKAGE_DIR', storage_path('app/packages')),
    'export_dir' => (string) env('MARKET_EXPORT_DIR', storage_path('app/market-exports')),
    'snapshot_dir' => (string) env('MARKET_SNAPSHOT_DIR', storage_path('app/market-snapshots')),
    'export_keep_days' => max(1, (int) env('MARKET_EXPORT_KEEP_DAYS', 30)),
    'upgrade_rollback_days' => max(1, (int) env('MARKET_UPGRADE_ROLLBACK_DAYS', 7)),

    // 二批对象（二维码、示例数据、数据迁移）开关：与 market 的 MARKET_OBJECTS_BATCH2_ENABLED 同值（MZ4）
    'batch2' => filter_var(env('MARKET_OBJECTS_BATCH2_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // 平台自身版本（包 compat 检查用）；网关 platform-info 拿不到时用这里的值
    'platform' => [
        'schema_version' => (string) env('MARKET_SCHEMA_VERSION', '1'),
    ],

    // 平台域名（ContentScanner 放行）与安装时的上限
    'platform_domains' => $csv((string) env('MARKET_PLATFORM_DOMAINS', '')),
    'limits' => [
        'df_min_schedule_minutes' => max(0, (int) env('MARKET_DF_MIN_SCHEDULE_MINUTES', 10)),
        'ai_run_max_points' => max(0, (int) env('MARKET_AI_RUN_MAX_POINTS', 200)),
    ],

    // 企业套餐快照（只读，见 Support/PlanLimits.php）；与 25-installer-service.sh 写入的键同名
    'billing' => ['url' => rtrim((string) env('BILLING_URL', ''), '/'), 'token' => trim((string) env('BILLING_INTERNAL_TOKEN', ''))],

    // 各服务的市场内部口（MG 交付）。口令名与服务端同名（部署时从 jdy2.conf JDY2_<SVC>_MARKET_TOKEN 写入两边）
    'services' => [
        'ai' => ['url' => rtrim((string) env('AI_SERVICE_URL', 'http://127.0.0.1:9213'), '/'), 'token' => trim((string) env('AI_MARKET_TOKEN', ''))],
        'datafactory' => ['url' => rtrim((string) env('DATAFACTORY_SERVICE_URL', 'http://127.0.0.1:9210'), '/'), 'token' => trim((string) env('DATAFACTORY_MARKET_TOKEN', ''))],
        'forms' => ['url' => rtrim((string) env('FORMS_SERVICE_URL', 'http://127.0.0.1:9202'), '/'), 'token' => trim((string) env('FORMS_MARKET_TOKEN', ''))],
        'docgen' => ['url' => rtrim((string) env('DOCGEN_SERVICE_URL', 'http://127.0.0.1:9223'), '/'), 'token' => trim((string) env('DOCGEN_MARKET_TOKEN', ''))],
        // crontab 走本机端口直连（经 nginx /crontab/ 会带反代头被 404）
        'crontab' => ['url' => rtrim((string) env('CRONTAB_MARKET_URL', 'http://127.0.0.1:9217/web/jdy2_market.php'), '/'), 'token' => trim((string) env('CRONTAB_MARKET_TOKEN', ''))],
        'qrstudio' => ['url' => rtrim((string) env('QRSTUDIO_MARKET_URL', 'http://127.0.0.1:9218/internal/market'), '/'), 'token' => trim((string) env('QRSTUDIO_MARKET_TOKEN', ''))],
        'timeout' => max(5, (int) env('MARKET_UPSTREAM_TIMEOUT', 30)),
    ],

    // ai-service 固定的数据工厂 app_id（04 §2.2：数据流可能挂在系统 id 或这个固定 id 下，两种都要扫）
    'data_factory_app_id' => (int) env('DATA_FACTORY_APP_ID', 1),

    // 没有「点按钮的人」时回写上游用的操作人（上游建系统要求 X-User-Id > 0；见 Support/Operator.php）
    'system_operator_id' => max(1, (int) env('MARKET_SYSTEM_OPERATOR_ID', 1)),

    // 审核沙箱（smoke_install / upgrade_drill 没给 sandbox_company_id 时由 MI 自建）：用哪家平台企业作源；0 = 不自建，调用方必须给
    'review_sandbox' => [
        'origin_company_id' => (int) env('MARKET_REVIEW_ORIGIN_COMPANY_ID', 0),
        // 合成「委托号」的起点（company-service 按 delegation_id 幂等），远离真实委托号
        'delegation_floor' => (int) env('MARKET_REVIEW_DELEGATION_FLOOR', 2000000000),
        // K1：常驻审核沙箱（运维预先建好、在 billing 设成 SANDBOX 版的沙箱企业）。配了就优先用它、不自建——
        // 自建沙箱在 billing 侧没有 SANDBOX 标记，按 FREE 版额度（单系统 10 张表单）装不下大系统（MI ⑪）。
        // 仍须是登记在册的沙箱企业（fail-closed），用完不销毁（冒烟自己撤掉安装）
        'standing_company_id' => (int) env('MARKET_REVIEW_SANDBOX_COMPANY_ID', 0),
    ],

    // 通道名额（W1 的 INSTALLER_LANE_* 同名键优先；这里只是 register() 的兜底）
    'lanes' => ['market' => 2, 'review' => 1],
];
