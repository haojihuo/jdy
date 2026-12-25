<?php

use App\Http\Controllers\Admin\CatalogAdminController;
use App\Http\Controllers\Admin\CommissionAdminController;
use App\Http\Controllers\Admin\CompaniesAdminController;
use App\Http\Controllers\Admin\FinanceAdminController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\Admin\SettlementAdminController;
use App\Http\Controllers\Admin\WalletTypesAdminController;
use App\Http\Controllers\CommissionInternalController;
use App\Http\Controllers\EnterpriseController;
use App\Http\Controllers\InternalController;
use App\Http\Controllers\LaunchController;
use App\Http\Controllers\MarketInternalController;
use App\Http\Controllers\OrdersController;
use App\Http\Controllers\PartnerInternalController;
use App\Http\Controllers\PartnerSettlementController;
use App\Http\Controllers\PayNotifyController;
use App\Http\Controllers\TypedWalletController;
use App\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Route;

/*
 * 三组入口（契约 product/10-套餐钱包研发契约.md §2、§5）：
 *   /api/v1/internal/billing/*  各自研服务直调（X-Billing-Internal-Token）
 *   /api/v1/billing/*           网关转发的企业端；/api/v1/billing/admin/* 平台端（另要 X-Platform-Admin: 1）
 *   /api/v1/pay/notify/{channel} 网关原样转发的支付回调（网关口令 + 渠道验签）
 */

// ---- 内部接口（§5.2）----
Route::prefix('v1/internal/billing')->middleware(['billing.internal', 'throttle:billing-internal'])->group(function (): void {
    Route::get('/entitlements/{companyId}', [InternalController::class, 'entitlements'])->whereNumber('companyId');
    Route::post('/check', [InternalController::class, 'check']);
    Route::post('/fit', [InternalController::class, 'fit']);
    Route::post('/reserve', [InternalController::class, 'reserve']);
    Route::post('/commit', [InternalController::class, 'commit']);
    Route::post('/release', [InternalController::class, 'release']);
    Route::post('/concurrency/acquire', [InternalController::class, 'acquire']);
    Route::post('/concurrency/release', [InternalController::class, 'releaseSlot']);
    Route::post('/stock-report', [InternalController::class, 'stockReport']);
    // 上线准备：切换收款资料前后，逐台核对这台机器读得到、解得开（只回 ok，不回内容）
    Route::post('/launch/verify', [LaunchController::class, 'verify']);

    // ---- 合作伙伴体系增量（product/13 §5 H1–H10）----
    // X1（R1 P1-4）：只认 partner-service 的专用口令（BILLING_PARTNER_CALLER_TOKEN）。其他服务拿公共口令调这些资金 / 权益接口一律 403
    Route::middleware('billing.caller:partner-service')->group(function (): void {
        Route::post('/orders', [PartnerInternalController::class, 'createOrder']);
        Route::get('/orders/{no}', [PartnerInternalController::class, 'showOrder']);
        // 按幂等键反查，只查不建
        Route::get('/orders-by-key', [PartnerInternalController::class, 'findOrder']);
        Route::post('/orders/{no}/close', [PartnerInternalController::class, 'closeOrder']);
        // A 包：自动续费代扣、已付伙伴订单退款
        Route::post('/orders/{no}/pay', [PartnerInternalController::class, 'payOrder']);
        Route::post('/orders/{no}/refund', [PartnerInternalController::class, 'refundOrder']);
        Route::post('/penalties', [PartnerInternalController::class, 'createPenalty']);
        Route::post('/penalties/{no}/execute', [PartnerInternalController::class, 'executePenalty']);
        Route::post('/penalties/{no}/cancel', [PartnerInternalController::class, 'cancelPenalty']);
        // X1（R2 P2-9）：执行后原路退回，双人
        Route::post('/penalties/{no}/reverse', [PartnerInternalController::class, 'reversePenalty']);
        Route::get('/typed-wallets/{companyId}', [PartnerInternalController::class, 'typedWallets'])->whereNumber('companyId');
        Route::put('/typed-wallets/{companyId}/{code}/requirement', [PartnerInternalController::class, 'typedWalletRequirement'])->whereNumber('companyId');
        Route::post('/typed-wallets/{op}', [PartnerInternalController::class, 'typedWalletOp'])
            ->where('op', 'freeze|unfreeze|deduct|release|transfer-to-cash|refund-to-cash');
        Route::get('/grants', [PartnerInternalController::class, 'listGrants']);
        Route::put('/grants', [PartnerInternalController::class, 'putGrants']);
        Route::delete('/grants', [PartnerInternalController::class, 'deleteGrants']);
        Route::post('/gifts', [PartnerInternalController::class, 'gifts']);
        Route::post('/gifts/{key}/revoke', [PartnerInternalController::class, 'revokeGift']);
        Route::post('/coupons', [PartnerInternalController::class, 'coupons']);
        Route::delete('/coupons/{id}', [PartnerInternalController::class, 'revokeCoupon'])->whereNumber('id');
        Route::put('/sandbox-companies', [PartnerInternalController::class, 'putSandbox']);
        Route::delete('/sandbox-companies/{id}', [PartnerInternalController::class, 'deleteSandbox'])->whereNumber('id');
        Route::get('/companies/{id}/summary', [PartnerInternalController::class, 'summary'])->whereNumber('id');
        Route::get('/companies/{id}/receivables', [PartnerInternalController::class, 'receivables'])->whereNumber('id');
        // 服务商体系 V2 · N2：伙伴推广收益（概览 / 明细 / 账单），partner-service 确认主体后调
        Route::get('/commission/subjects/{subjectId}/overview', [CommissionInternalController::class, 'overview'])->whereNumber('subjectId');
        Route::get('/commission/subjects/{subjectId}/items', [CommissionInternalController::class, 'items'])->whereNumber('subjectId');
        Route::get('/commission/subjects/{subjectId}/statements', [CommissionInternalController::class, 'statements'])->whereNumber('subjectId');
        Route::get('/commission/subjects/{subjectId}/statements/{id}', [CommissionInternalController::class, 'statement'])->whereNumber('subjectId')->whereNumber('id');
        // 官网 Q4：分销中心的分销佣金汇总
        Route::get('/commission/subjects/{subjectId}/distribution', [\App\Billing\Commission\DistributionController::class, 'subject'])->whereNumber('subjectId');
    });

    // ---- 应用市场增量（product/15 §5.2 MH1–MH6、MH9）----
    // 组合预检：只读，任何内部调用方都能问
    Route::post('/check-batch', [MarketInternalController::class, 'checkBatch']);
    // 市场资金接口只认 market-service 的专用口令（BILLING_MARKET_CALLER_TOKEN）
    Route::middleware('billing.caller:market-service')->group(function (): void {
        Route::post('/market/orders', [MarketInternalController::class, 'createOrder']);
        Route::get('/market/orders/{no}', [MarketInternalController::class, 'showOrder']);
        Route::post('/market/orders/{no}/close', [MarketInternalController::class, 'closeOrder']);
        Route::post('/market/orders/{no}/auto-pay', [MarketInternalController::class, 'autoPay']);
        Route::post('/market/orders/{no}/invoice-request', [MarketInternalController::class, 'invoiceRequest']);
        Route::post('/market/orders/{no}/refunds', [MarketInternalController::class, 'refund']);
        Route::get('/market/orders/{no}/refunds', [MarketInternalController::class, 'refundList']);
        Route::post('/settlement-items', [MarketInternalController::class, 'settlementItems']);
        Route::post('/settlement-items/hold', [MarketInternalController::class, 'hold']);
        Route::post('/settlement-items/release', [MarketInternalController::class, 'release']);
        Route::post('/settlement-items/reverse', [MarketInternalController::class, 'reverse']);
        // K5 先行赔付追偿（也可 reverse 带 recover_mode=COMPENSATION）
        Route::post('/settlement-items/compensation-recover', [MarketInternalController::class, 'compensationRecover']);
        // 企业财务权限判断（与费用中心同一规则）
        Route::get('/market/finance-check', [MarketInternalController::class, 'financeCheck']);
    });
    // 伙伴应付平台款汇总：market（P6 上架闸门）与 partner（P1 退出）都要问
    Route::get('/partners/{subjectId}/receivable-summary', [MarketInternalController::class, 'receivableSummary'])
        ->whereNumber('subjectId')->middleware('billing.caller:market-service,partner-service');
});

// ---- 支付回调（§2）----
Route::post('v1/pay/notify/{channel}', PayNotifyController::class)->middleware(['billing.gateway_token', 'throttle:billing-notify'])
    ->where('channel', '[A-Za-z_]{2,24}');

// ---- 上线准备（product/32 C1）：网关 /ops/launch 专用；不在 /billing/* 下面，通用转发够不着 ----
Route::prefix('v1/launch')->middleware(['billing.gateway', 'billing.platform', 'throttle:billing-api'])->group(function (): void {
    Route::get('/', [LaunchController::class, 'index']);
    Route::put('/{item}', [LaunchController::class, 'save'])->where('item', '[A-Z_]{3,32}');
    Route::post('/{item}/{action}', [LaunchController::class, 'act'])->where('item', '[A-Z_]{3,32}')->where('action', 'test|preview|disable');
});

// ---- 企业端 + 平台端（§5.3、§5.4）----
Route::prefix('v1/billing')->middleware(['billing.gateway', 'throttle:billing-api'])->group(function (): void {
    // 全员
    Route::get('/overview', [EnterpriseController::class, 'overview']);
    Route::get('/usage', [EnterpriseController::class, 'usage']);
    Route::get('/catalog', [EnterpriseController::class, 'catalog']);
    Route::get('/settings', [EnterpriseController::class, 'settings']);
    Route::post('/alerts/{id}/read', [EnterpriseController::class, 'readAlert'])->whereNumber('id');

    // 超级管理员
    Route::middleware('billing.finance:super')->group(function (): void {
        Route::put('/settings', [EnterpriseController::class, 'updateSettings']);
        Route::post('/trial', [EnterpriseController::class, 'trial']);
    });

    // 财务权限（D8）
    Route::middleware('billing.finance')->group(function (): void {
        Route::post('/quote', [OrdersController::class, 'quote']);
        Route::get('/orders', [OrdersController::class, 'index']);
        Route::post('/orders', [OrdersController::class, 'store']);
        Route::get('/orders/{no}', [OrdersController::class, 'show']);
        Route::post('/orders/{no}/pay', [OrdersController::class, 'pay']);
        Route::post('/orders/{no}/cancel', [OrdersController::class, 'cancel']);
        Route::get('/wallet', [WalletController::class, 'show']);
        Route::get('/wallet/transactions', [WalletController::class, 'transactions']);
        Route::get('/recharges', [WalletController::class, 'recharges']);
        Route::post('/recharges', [WalletController::class, 'recharge']);
        Route::get('/recharges/{no}', [WalletController::class, 'showRecharge'])->where('no', '[A-Za-z0-9]{1,40}');
        Route::post('/recharges/{no}/receipt', [WalletController::class, 'receipt']);
        // 合作伙伴体系：类型化钱包（预存款、保证金）与套餐券
        Route::get('/typed-wallets', [TypedWalletController::class, 'index']);
        Route::get('/typed-wallets/{code}/transactions', [TypedWalletController::class, 'transactions'])->where('code', '[A-Za-z0-9_]{1,32}');
        Route::get('/coupons', [TypedWalletController::class, 'coupons']);
        // 应用市场：对公转账付市场订单（MH1）
        Route::post('/orders/{no}/transfer', [OrdersController::class, 'transfer']);
        // 伙伴端「订单与结算」（MH6 / MH7）：伙伴主体由 seller-context 推导
        Route::prefix('partner')->group(function (): void {
            Route::get('/settlement-summary', [PartnerSettlementController::class, 'summary']);
            Route::get('/settlement-items', [PartnerSettlementController::class, 'settlementItems']);
            Route::get('/statements', [PartnerSettlementController::class, 'statements']);
            Route::get('/statements/{id}', [PartnerSettlementController::class, 'show'])->whereNumber('id');
            Route::post('/statements/{id}/confirm', [PartnerSettlementController::class, 'confirm'])->whereNumber('id');
            Route::post('/statements/{id}/dispute', [PartnerSettlementController::class, 'dispute'])->whereNumber('id');
            Route::post('/statements/{id}/invoice', [PartnerSettlementController::class, 'invoice'])->whereNumber('id');
            Route::post('/statements/{id}/offset', [PartnerSettlementController::class, 'offset'])->whereNumber('id');
            Route::get('/debts', [PartnerSettlementController::class, 'debts']);
        });
    });

    // 平台端
    Route::prefix('admin')->middleware('billing.platform')->group(function (): void {
        Route::get('/editions', [CatalogAdminController::class, 'editions']);
        Route::put('/editions', [CatalogAdminController::class, 'updateEditions']);
        Route::get('/skus', [CatalogAdminController::class, 'skus']);
        Route::put('/skus', [CatalogAdminController::class, 'updateSkus']);
        Route::get('/packs', [CatalogAdminController::class, 'packs']);
        Route::put('/packs', [CatalogAdminController::class, 'updatePacks']);
        Route::get('/meters', [CatalogAdminController::class, 'meters']);
        Route::put('/meters', [CatalogAdminController::class, 'updateMeters']);

        Route::get('/companies', [CompaniesAdminController::class, 'index']);
        Route::get('/companies/{id}', [CompaniesAdminController::class, 'show'])->whereNumber('id');
        Route::post('/companies/{id}/subscription', [CompaniesAdminController::class, 'assign'])->whereNumber('id');
        Route::post('/companies/{id}/grant', [CompaniesAdminController::class, 'grant'])->whereNumber('id');
        Route::put('/companies/{id}/flags', [CompaniesAdminController::class, 'flags'])->whereNumber('id');

        Route::get('/wallet-adjustments', [FinanceAdminController::class, 'adjustments']);
        Route::post('/wallet-adjustments', [FinanceAdminController::class, 'requestAdjustment']);
        Route::post('/wallet-adjustments/{id}/approve', [FinanceAdminController::class, 'approveAdjustment'])->whereNumber('id');
        Route::post('/wallet-adjustments/{id}/reject', [FinanceAdminController::class, 'rejectAdjustment'])->whereNumber('id');
        Route::get('/credits', [FinanceAdminController::class, 'credits']);
        Route::post('/credits', [FinanceAdminController::class, 'credit']);
        Route::post('/credits/{id}/approve', [FinanceAdminController::class, 'approveCredit'])->whereNumber('id');
        Route::post('/credits/{id}/reject', [FinanceAdminController::class, 'rejectCredit'])->whereNumber('id');
        Route::get('/transfers', [FinanceAdminController::class, 'transfers']);
        Route::post('/transfers/{no}/approve', [FinanceAdminController::class, 'approveTransfer']);
        Route::post('/transfers/{no}/reject', [FinanceAdminController::class, 'rejectTransfer']);
        Route::get('/refunds', [FinanceAdminController::class, 'refunds']);
        Route::post('/refunds', [FinanceAdminController::class, 'requestRefund']);
        Route::post('/refunds/{id}/approve', [FinanceAdminController::class, 'approveRefund'])->whereNumber('id');
        Route::post('/refunds/{id}/reject', [FinanceAdminController::class, 'rejectRefund'])->whereNumber('id');

        Route::get('/reports/revenue', [ReportsController::class, 'revenue']);
        Route::get('/reports/usage', [ReportsController::class, 'usage']);
        Route::get('/reports/cost', [ReportsController::class, 'cost']);
        Route::get('/reconcile', [ReportsController::class, 'reconcile']);

        // 合作伙伴体系：全局钱包类型
        Route::get('/wallet-types', [WalletTypesAdminController::class, 'index']);
        Route::post('/wallet-types', [WalletTypesAdminController::class, 'store']);
        Route::put('/wallet-types', [WalletTypesAdminController::class, 'update']);
        Route::put('/wallet-types/{code}', [WalletTypesAdminController::class, 'update'])->where('code', '[A-Za-z0-9_]{1,32}');

        // 服务商体系 V2 · N2：推广佣金（分成规则带版本、明细、计提来源、月度账单双审入钱包、欠款）
        Route::prefix('commission')->group(function (): void {
            Route::get('/rules', [CommissionAdminController::class, 'rules']);
            Route::put('/rules', [CommissionAdminController::class, 'saveRules']);
            Route::get('/rules/changes', [CommissionAdminController::class, 'ruleChanges']);
            Route::post('/rules/changes/{id}/approve', [CommissionAdminController::class, 'approveRuleChange'])->whereNumber('id');
            Route::post('/rules/changes/{id}/reject', [CommissionAdminController::class, 'rejectRuleChange'])->whereNumber('id');
            Route::get('/rules/versions/{version}', [CommissionAdminController::class, 'ruleVersion'])->whereNumber('version');
            Route::get('/summary', [CommissionAdminController::class, 'summary']);
            Route::get('/items', [CommissionAdminController::class, 'items']);
            Route::get('/sources', [CommissionAdminController::class, 'sources']);
            Route::post('/sources/{id}/retry', [CommissionAdminController::class, 'retrySource'])->whereNumber('id');
            Route::get('/statements', [CommissionAdminController::class, 'statements']);
            Route::post('/statements/generate', [CommissionAdminController::class, 'generate']);
            Route::get('/statements/{id}', [CommissionAdminController::class, 'statement'])->whereNumber('id');
            Route::post('/statements/{id}/approve', [CommissionAdminController::class, 'approve'])->whereNumber('id');
            Route::post('/statements/{id}/reject', [CommissionAdminController::class, 'reject'])->whereNumber('id');
            Route::get('/debts', [CommissionAdminController::class, 'debts']);
            // 官网 Q4：平台「分销」报表（资金部分 + 对账恒等式）
            Route::get('/distribution', [\App\Billing\Commission\DistributionController::class, 'report']);
        });

        // 应用市场：市场退款审批（MH3，审批人 ≠ 发起人）
        Route::get('/market-refunds', [SettlementAdminController::class, 'marketRefunds']);
        Route::post('/market-refunds/{no}/approve', [SettlementAdminController::class, 'approveMarketRefund']);
        Route::post('/market-refunds/{no}/reject', [SettlementAdminController::class, 'rejectMarketRefund']);
        // 伙伴结算（MH6；付款 / 扣保证金 / 调账 / 确认收款走 settlement_ops 双人）
        Route::get('/settlements', [SettlementAdminController::class, 'index']);
        Route::post('/settlements/generate', [SettlementAdminController::class, 'generate']);
        Route::get('/settlements/items', [SettlementAdminController::class, 'itemList']);
        Route::post('/settlements/items/{id}/resolve-dispute', [SettlementAdminController::class, 'resolveDispute'])->whereNumber('id');
        Route::post('/settlements/adjustments', [SettlementAdminController::class, 'adjust']);
        Route::get('/settlements/ops', [SettlementAdminController::class, 'ops']);
        Route::post('/settlements/ops/{opNo}/approve', [SettlementAdminController::class, 'approveOp']);
        Route::post('/settlements/ops/{opNo}/reject', [SettlementAdminController::class, 'rejectOp']);
        Route::get('/settlements/debts', [SettlementAdminController::class, 'debtList']);
        Route::post('/settlements/debts/{id}/deduct-deposit', [SettlementAdminController::class, 'deductDeposit'])->whereNumber('id');
        Route::post('/settlements/debts/{id}/receivable', [SettlementAdminController::class, 'issueReceivable'])->whereNumber('id');
        Route::post('/settlements/debts/{id}/to-penalty', [SettlementAdminController::class, 'toPenalty'])->whereNumber('id');
        Route::get('/settlements/reconcile', [SettlementAdminController::class, 'reconcile']);
        Route::get('/settlements/partners/{subjectId}/summary', [SettlementAdminController::class, 'summary'])->whereNumber('subjectId');
        Route::get('/settlements/{id}', [SettlementAdminController::class, 'show'])->whereNumber('id');
        Route::post('/settlements/{id}/review', [SettlementAdminController::class, 'review'])->whereNumber('id');
        Route::post('/settlements/{id}/verify-invoice', [SettlementAdminController::class, 'verifyInvoice'])->whereNumber('id');
        Route::post('/settlements/{id}/pay-request', [SettlementAdminController::class, 'payRequest'])->whereNumber('id');
        Route::post('/settlements/{id}/receivable-received', [SettlementAdminController::class, 'receivableReceived'])->whereNumber('id');
        Route::post('/settlements/{id}/close', [SettlementAdminController::class, 'close'])->whereNumber('id');
    });
});

// W3 客户中心：customer-stats 内部统计 + 平台端企业订单 / 流水（只读）
require __DIR__.'/customer_stats.php';

// Y2 客户运维动作：custops 复核通过后调的最小内部接口（X-Custops-Ops-Token + Idempotency-Key）
require __DIR__.'/customer_ops.php';

// 成本核算器：平台端 /billing/admin/cost/* + 埋点上报 /internal/billing/cost-events（product/billing-handoff/CC-成本核算器.md）
require __DIR__.'/cost.php';

// 开票（H5 2026-12-20）：企业端 /billing/invoice/* + 平台端 /billing/admin/invoice/*，规则全部在平台开票配置里
require __DIR__.'/invoice.php';

// AI 换角色试用：试用间登记成沙箱版、拆除后收回（product/88 §10.1），默认关
require __DIR__.'/tryrun.php';
