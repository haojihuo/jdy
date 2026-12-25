<?php

/*
 * 费用服务（套餐 / 权益 / 用量账本 / 钱包 / 支付）配置，全部来自 .env，契约见 product/10-套餐钱包研发契约.md。
 *
 *   BILLING_GATEWAY_TOKEN        入站口令：网关转发企业端、平台端、支付回调时带（X-Billing-Gateway-Token）。只有网关和本服务两处有。
 *   BILLING_INTERNAL_TOKEN       入站口令：各自研服务调 /api/v1/internal/billing/* 时带（X-Billing-Internal-Token）。
 *   BILLING_PARTNER_CALLER_TOKEN 入站口令（X1 复核修复，R1 P1-4）：只有 partner-service 持有，同一个头 X-Billing-Internal-Token。
 *                                合作伙伴体系的资金 / 权益接口（H1–H10：伙伴订单、违约账单、类型化钱包、加成、礼包、沙箱、代付、汇总）
 *                                只认这把口令；公共口令调这些路由一律 403。为空时这些路由全部拒绝（不退回公共口令）。
 *   BILLING_ENFORCE              总开关：false 时只记账不拦截（各计量项自己还有 enforce 开关，两个都为 true 才拦）。
 *   BILLING_PLATFORM_COMPANY_IDS 平台企业编号（逗号分隔）。和 company-service 的 PLATFORM_COMPANY_ID 同值；
 *                                另外会问 company-service 的订阅快照 is_platform（缓存），两边任一认定就算平台企业。
 *   BILLING_BRIDGE_COMPANY_IDS   身份桥企业编号（逗号分隔），一期不计费（D5）。平台端也可以逐家标记。
 *   COMPANY_SERVICE_URL / RULES_SERVICE_URL  写回上游套餐（§6）。
 *   INTERNAL_SERVICE_TOKEN       平台服务之间的公共内部口令（X-Internal-Service-Token），调 company / rules 时带；为空就不带。
 */

$ids = static fn (string $raw): array => array_values(array_filter(array_map('intval', explode(',', $raw)), static fn (int $v): bool => $v > 0));

return [
    // 财务手工退款必须选原因、写凭证（契约 69 §5）。要先有新页面，旧页面会提交不了
    'refund_reason_required' => (bool) env('BILLING_REFUND_REASON_REQUIRED', true),
    'gateway_token' => trim((string) env('BILLING_GATEWAY_TOKEN', '')),
    'internal_token' => trim((string) env('BILLING_INTERNAL_TOKEN', '')),
    // 伙伴专用入站口令（见文件头）；调用方身份由口令决定，不信 X-Service-Name 自报
    'partner_caller_token' => trim((string) env('BILLING_PARTNER_CALLER_TOKEN', '')),
    // 应用市场专用入站口令（product/15 §2）：只有 market-service 持有，同一个头 X-Billing-Internal-Token。
    // 市场资金接口（/internal/billing/market/*、settlement-items*）只认它；为空时这些路由全部拒绝
    'market_caller_token' => trim((string) env('BILLING_MARKET_CALLER_TOKEN', '')),
    'enforce' => filter_var(env('BILLING_ENFORCE', true), FILTER_VALIDATE_BOOLEAN),

    // 部署脚本写的是 PLATFORM_COMPANY_ID（和 company-service 同名）；BILLING_PLATFORM_COMPANY_IDS 可以给多个，优先
    'platform_company_ids' => $ids(trim((string) env('BILLING_PLATFORM_COMPANY_IDS', '')) !== '' ? (string) env('BILLING_PLATFORM_COMPANY_IDS') : (string) env('PLATFORM_COMPANY_ID', '1')),
    'bridge_company_ids' => $ids((string) env('BILLING_BRIDGE_COMPANY_IDS', '')),
    // 是否问 company-service 的订阅快照来认平台企业（问不到时只看上面的名单）
    'platform_probe' => filter_var(env('BILLING_PLATFORM_PROBE', true), FILTER_VALIDATE_BOOLEAN),
    'platform_probe_ttl' => max(60, (int) env('BILLING_PLATFORM_PROBE_TTL', 3600)),
    // company-service 问不到时，多久之内不再问（负缓存，秒）
    'platform_probe_fail_ttl' => max(1, (int) env('BILLING_PLATFORM_PROBE_FAIL_TTL', 30)),
    // 首次被问到、本地还没有订阅时，先问 company-service 上游套餐：UNLIMITED(100) 的开 INTERNAL，不开 FREE（复核 P1-3）；
    // 问不到时本次按豁免处理、不落库，下次再问。只有测试环境才关它。
    'auto_provision_check_upstream' => filter_var(env('BILLING_AUTO_PROVISION_CHECK_UPSTREAM', true), FILTER_VALIDATE_BOOLEAN),

    // 报表 / 数据流 / 单据规则已用数去哪问（installer-service）；空 = 不问，显示未知
    'live_usage_url' => trim((string) env('BILLING_LIVE_USAGE_URL', 'http://127.0.0.1:9227')),

    // ---- 生命周期 ----
    'grace_days' => 7,
    'trial_days' => 14,
    'trial_edition' => 'PRO',
    'quote_ttl_minutes' => 30,
    // 待支付订单多久不付就关：默认 7 天，要覆盖「差额走对公转账充值 → 平台人工审核入账 → 再用余额付」的周期
    'order_ttl_minutes' => max(5, (int) env('BILLING_ORDER_TTL_MINUTES', 10080)),
    // 在线渠道（微信 / 支付宝）支付单多久不付就关
    'pay_intent_ttl_minutes' => max(5, (int) env('BILLING_PAY_INTENT_TTL_MINUTES', 30)),
    // 对公转账充值单：多少天没上传回单就关
    'transfer_ttl_days' => max(1, (int) env('BILLING_TRANSFER_TTL_DAYS', 7)),
    // 到期前几天提醒
    'expiry_remind_days' => [7, 3, 1],
    // 预留默认多久过期（秒）
    'reservation_ttl' => 1800,
    'reservation_ttl_max' => 86400,

    // ---- 充值 ----
    'recharge_min_cents' => max(1, (int) env('BILLING_RECHARGE_MIN_CENTS', 100)),
    'recharge_max_cents' => max(1, (int) env('BILLING_RECHARGE_MAX_CENTS', 100000000)),
    // 低余额提醒的默认值（分），企业可以在设置里改
    'low_balance_default_cents' => 10000,

    // ---- 支付渠道（D9）----
    // 上线准备（product/32 C1）：23 脚本写
    'launch' => [
        // 微信、支付宝把付款结果通知到这个网址；空 = 在线付款不开
        'public_base_url' => (string) env('BILLING_PUBLIC_BASE_URL', ''),
        // 各应用机上 billing 的内网地址（逗号分隔），切换收款资料时逐台核对；空 = 单机
        'peers' => array_values(array_filter(array_map('trim', explode(',', (string) env('BILLING_LAUNCH_PEERS', ''))))),
    ],

    'channels' => [
        'BANK_TRANSFER' => [
            // 对公转账收款账户：企业下充值单后看到的信息，全部来自部署配置
            // 键名和部署脚本（jdy2.conf 的 JDY2_BILLING_BANK_* 去前缀）一致；旧名 BILLING_BANK_PAYEE_* 也认
            'payee_name' => (string) env('BILLING_BANK_ACCOUNT_NAME', env('BILLING_BANK_PAYEE_NAME', '')),
            'payee_account' => (string) env('BILLING_BANK_ACCOUNT_NO', env('BILLING_BANK_PAYEE_ACCOUNT', '')),
            'payee_bank' => (string) env('BILLING_BANK_NAME', env('BILLING_BANK_PAYEE_BANK', '')),
            'payee_branch' => (string) env('BILLING_BANK_BRANCH', env('BILLING_BANK_PAYEE_BRANCH', '')),
            'remark_hint' => (string) env('BILLING_BANK_REMARK_HINT', '转账时请在附言里填写充值单号'),
        ],
        // 微信 / 支付宝：商户资料只在平台端「上线准备」里填（加密存库），不从 .env 读。
        // base_url 只给测试环境接模拟网关用，APP_ENV=production 时不认
        'WECHAT_PAY' => ['base_url' => (string) env('WECHAT_PAY_BASE_URL', '')],
        'ALIPAY' => ['base_url' => (string) env('ALIPAY_BASE_URL', '')],
        // H4：汇付托管支付，资料同样只在「上线准备」里填
        'HUIFU' => ['base_url' => (string) env('HUIFU_BASE_URL', '')],
    ],

    // ---- 上游（§6 同步写回）----
    'company_url' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
    'rules_url' => rtrim((string) env('RULES_SERVICE_URL', 'http://127.0.0.1:9204'), '/'),
    'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    'upstream_sync' => filter_var(env('BILLING_UPSTREAM_SYNC', true), FILTER_VALIDATE_BOOLEAN),
    'upstream_timeout' => max(1, (int) env('BILLING_UPSTREAM_TIMEOUT', 10)),
    // 内部无限版在上游对应已有的 UNLIMITED 套餐（id=100），不另建，免得把几十家存量企业在上游全改一遍
    'upstream_internal_plan_code' => (string) env('BILLING_UPSTREAM_INTERNAL_PLAN_CODE', 'UNLIMITED'),
    // 存量迁移：上游哪个套餐算「无限」（D4）
    'legacy_unlimited_plan_id' => max(1, (int) env('BILLING_LEGACY_UNLIMITED_PLAN_ID', 100)),
    // 上游配额里「不限」用的大数（上游没有 -1 的约定，见 study/04 §3.4）
    'upstream_unlimited_value' => 2000000000,

    // ---- 合作伙伴体系（product/13 §5 H 包）----
    'partner' => [
        // 支付结果回调 partner-service 的完整地址（POST），如 http://127.0.0.1:9229/api/v1/internal/partner/billing-callback；为空不回调（只排队）
        'callback_url' => trim((string) env('BILLING_PARTNER_CALLBACK_URL', '')),
        // 出站口令：billing → partner-service（X-Partner-Internal-Token），jdy2.conf 的 JDY2_PARTNER_INTERNAL_TOKEN
        'internal_token' => trim((string) env('BILLING_PARTNER_INTERNAL_TOKEN', '')),
        // 支付结果回调专用口令（X1，R1 P1-5）：partner-service 的 billing-callback 只认这把，和上面的公共口令分开；
        // jdy2.conf 的 JDY2_PARTNER_BILLING_CALLBACK_TOKEN。为空时回调只排队不发（配好后自动补发）
        'callback_token' => trim((string) env('BILLING_PARTNER_CALLBACK_TOKEN', '')),
        // partner-service 根地址（委托上下文 delegate-context 用）；为空时从回调地址取协议 + 主机 + 端口
        'service_url' => rtrim(trim((string) env('BILLING_PARTNER_SERVICE_URL', '')), '/'),
        'timeout' => max(1, (int) env('BILLING_PARTNER_TIMEOUT', 5)),
        // 回调失败重试：第 n 次失败后隔多少分钟再试（用完就 DEAD + 平台告警，partner-service 每 5 分钟兜底查单）
        'callback_backoff_minutes' => [1, 2, 5, 10, 30, 60, 120, 240, 480, 720],
        // 委托上下文缓存秒数（契约 H7：30 秒）
        'delegate_cache_ttl' => max(1, (int) env('BILLING_PARTNER_DELEGATE_CACHE_TTL', 30)),
        // 违约账单：默认申诉期（天）、冻结 / 扣款顺序（CASH = 企业现金余额，其余是钱包类型编码）
        'penalty_appeal_days' => max(0, (int) env('BILLING_PENALTY_APPEAL_DAYS', 7)),
        'penalty_deduct_order' => array_values(array_filter(array_map('trim', explode(',', strtoupper((string) env('BILLING_PENALTY_DEDUCT_ORDER', 'CASH,DEPOSIT')))))),
        // 内部建单的默认有效期（分钟），和企业自己下的订单一样默认 7 天
        'order_ttl_minutes' => max(5, (int) env('BILLING_PARTNER_ORDER_TTL_MINUTES', 10080)),
    ],

    // 沙箱版（SANDBOX）的硬上限：运行时覆盖版本模板里的同名项（契约 H8「配额走配置的硬上限」）
    'sandbox_quotas' => [
        'max_cube_systems' => (int) env('BILLING_SANDBOX_MAX_SYSTEMS', 20),
        'max_forms_per_system' => (int) env('BILLING_SANDBOX_MAX_FORMS', 100),
        'max_records' => (int) env('BILLING_SANDBOX_MAX_RECORDS', 5000),
        'storage_mb' => (int) env('BILLING_SANDBOX_STORAGE_MB', 2048),
    ],

    // ---- 应用市场（product/15 §5.2 MH1–MH11；M2 §5 经销制结算）----
    'market' => [
        // 支付 / 关单 / 退款结果回调 market 的完整地址（POST），如 http://127.0.0.1:9226/api/v1/internal/market/billing-callback；为空只排队不发
        'callback_url' => trim((string) env('BILLING_MARKET_CALLBACK_URL', '')),
        // 回调专用出站口令（X-Market-Internal-Token），market 的 billing-callback 只认它；jdy2.conf 的 JDY2_MARKET_BILLING_CALLBACK_TOKEN
        'callback_token' => trim((string) env('BILLING_MARKET_CALLBACK_TOKEN', '')),
        // billing → market 其他内部口（套餐赠品投递、赠品扣减查询）用的公共口令；jdy2.conf 的 JDY2_MARKET_INTERNAL_TOKEN
        'internal_token' => trim((string) env('BILLING_MARKET_INTERNAL_TOKEN', '')),
        // market-service 根地址；为空时从回调地址取协议 + 主机 + 端口
        'service_url' => rtrim(trim((string) env('BILLING_MARKET_SERVICE_URL', '')), '/'),
        'timeout' => max(1, (int) env('BILLING_MARKET_TIMEOUT', 5)),
        'callback_backoff_minutes' => [1, 2, 5, 10, 30, 60, 120, 240, 480, 720],
        // 余额支付的市场订单多久不付就关（M1 §3.4：30 分钟）；选对公转账后延长到 transfer_ttl_days
        'order_ttl_minutes' => max(5, (int) env('BILLING_MARKET_ORDER_TTL_MINUTES', 30)),
        // 撮合制（MZ3）：默认关。关时撮合行（settle_mode=MARKETPLACE）建单 / 推结算明细一律 403 FEATURE_DISABLED
        'marketplace_enabled' => filter_var(env('BILLING_MARKETPLACE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // ---- 伙伴结算（M2 §5；K12）----
    'settlement' => [
        // MONTHLY_ONLY（默认，一律月结）/ BY_ENTITLEMENT（按伙伴权益 p_settlement_cycle：金牌可半月 / 周结）
        'cycle_mode' => strtoupper(trim((string) env('BILLING_SETTLEMENT_CYCLE_MODE', 'MONTHLY_ONLY'))),
        // 起付额（分）：本期合计小于它就滚入下期
        'min_payout_cents' => max(0, (int) env('BILLING_SETTLEMENT_MIN_PAYOUT_CENTS', 10000)),
        // 伙伴确认期（工作日，逾期视为无异议）
        'confirm_workdays' => max(1, (int) env('BILLING_SETTLEMENT_CONFIRM_WORKDAYS', 3)),
        // 欠款：抵后续最多几期、最少逾期多少天才能扣保证金、反向结算单宽限天数
        'debt_netting_cycles' => max(0, (int) env('BILLING_SETTLEMENT_DEBT_NETTING_CYCLES', 2)),
        'debt_deposit_after_days' => max(0, (int) env('BILLING_SETTLEMENT_DEBT_DEPOSIT_AFTER_DAYS', 30)),
        'receivable_grace_days' => max(1, (int) env('BILLING_SETTLEMENT_RECEIVABLE_GRACE_DAYS', 15)),
        // 扣保证金用的钱包类型
        'deposit_wallet_code' => strtoupper(trim((string) env('BILLING_SETTLEMENT_DEPOSIT_WALLET', 'DEPOSIT'))),
        // 结算款抵销可以转入的钱包类型（P6 A.4.3：预存款、补保证金）
        'offset_wallet_codes' => array_values(array_filter(array_map('trim', explode(',', strtoupper((string) env('BILLING_SETTLEMENT_OFFSET_WALLETS', 'PREPAID,DEPOSIT')))))),
        // 伙伴身份（X-Company-Id → 伙伴主体）由 partner-service 的 seller-context 解析，缓存秒数
        'seller_context_ttl' => max(1, (int) env('BILLING_SELLER_CONTEXT_TTL', 60)),
    ],

    // ---- 服务商体系 V2 · N2 推广佣金（product/20 V1–V3、V7）----
    'commission' => [
        // 计提开关（V7：默认开）。关时付款不记计提来源，已有明细照常冷静期 / 出账 / 审核
        'enabled' => filter_var(env('BILLING_REFERRAL_COMMISSION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // 冷静期（天）：覆盖无理由退款窗口；冷静期满才进月度账单
        'cooling_days' => max(0, (int) env('BILLING_COMMISSION_COOLING_DAYS', 15)),
        // 佣金入账的类型化钱包（种子 PROMO_EARNINGS「推广收益」）
        'wallet_code' => strtoupper(trim((string) env('BILLING_COMMISSION_WALLET', 'PROMO_EARNINGS'))),
        // 查归属失败（partner-service 不通）时的重试：最多重试多少小时后标 ERROR（平台可在明细页重试）
        'retry_hours' => max(1, (int) env('BILLING_COMMISSION_RETRY_HOURS', 72)),
        // 月度账单按哪个时区切月
        'timezone' => (string) env('BILLING_COMMISSION_TZ', 'Asia/Shanghai'),
        // 分成规则每条比例上限（万分比，默认 5000 = 50%）；超过 422 RATE_ABOVE_CAP。规则修改须两位平台管理员（提交 + 复核）
        'max_rate_bp' => max(1, min(10000, (int) env('BILLING_COMMISSION_MAX_RATE_BP', 5000))),
        // 官网 Q4 商品分销佣金（product/29 J6）：关时不再登记新的分销计提来源；已登记的照常冷静期 / 出账，退款冲销不受影响
        'distribution_enabled' => filter_var(env('BILLING_DISTRIBUTION_COMMISSION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // 分销比例上限（万分比，J6：0–30%）
        'distribution_max_rate_bp' => max(0, min(3000, (int) env('BILLING_DISTRIBUTION_MAX_RATE_BP', 3000))),
    ],
];
