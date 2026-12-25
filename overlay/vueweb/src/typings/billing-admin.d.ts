/**
 * 平台端「费用」接口的数据形状（契约 product/10-套餐钱包研发契约.md §5.4，网关 /api/v1/billing/admin/* → billing-service）。
 *
 * 金额一律「分」（整数）；按量单价、单位成本用「微元」（1 元 = 1,000,000，可以表示 0.002 元这种小数单价）。
 * -1 = 不限。时间是 ISO 字符串或 `YYYY-MM-DD HH:mm:ss`（后端怎么给就怎么显示）。
 *
 * 契约只写了路径，没写字段；这里是 F 包按契约语义定的形状，billing-service（A 包）按这个返回即可，
 * 有出入以交接单 product/billing-handoff/F.md 第三、四节为准协调。页面对缺字段做了兜底（显示「-」）。
 */
declare namespace Api {
  namespace BillingAdmin {
    /** 统一返回 {code, message, data} */
    interface Envelope<T> {
      code: string;
      message?: string;
      data: T;
    }

    interface Paged<T> {
      items: T[];
      total: number;
    }

    type MeterType = 'STOCK' | 'FLOW' | 'CAP' | 'RATE' | 'FEATURE';
    type Cycle = 'MONTH' | 'YEAR' | 'FOREVER';
    type ReviewStatus = 'PENDING' | 'APPROVED' | 'REJECTED' | 'PROCESSING' | 'FAILED';

    // ---------------- 版本 / 价格 / 资源包 ----------------

    interface Edition {
      code: string;
      name: string;
      /** 模板版本号：每次保存配额都生成新版本，已售订阅仍指向旧版本 */
      version: number;
      /** 对外售卖（INTERNAL、FREE 为 false） */
      sellable: boolean;
      /** 是否可试用及天数（只有 PRO：14） */
      trial_days?: number;
      sort_order?: number;
      description?: string | null;
      /** 计量项 key → 上限（-1 不限） */
      meters: Record<string, number>;
      /** 功能开关 key → 0/1 */
      features: Record<string, number>;
      /** 当前仍指向本模板（含旧版本）的有效订阅数，只读，用来提示影响面 */
      active_subscriptions?: number;
      /** 对应的上游（rules-service）套餐 id；客户管理「更换套餐」按它找版本同步计费订阅 */
      upstream_plan_id?: number | null;
      updated_at?: string | null;
      updated_by_name?: string | null;
    }

    interface EditionInput {
      code: string;
      name: string;
      sellable: boolean;
      trial_days?: number;
      sort_order?: number;
      description?: string | null;
      meters: Record<string, number>;
      features: Record<string, number>;
    }

    interface Sku {
      code: string;
      edition_code: string;
      cycle: Cycle;
      price_cents: number;
      enabled: boolean;
      version?: number;
      updated_at?: string | null;
    }

    interface SkuInput {
      code: string;
      edition_code: string;
      cycle: Cycle;
      price_cents: number;
      enabled: boolean;
    }

    interface Pack {
      code: string;
      name: string;
      meter: string;
      qty: number;
      price_cents: number;
      /** null / 0 = 跟随主套餐剩余期；12 = 固定 12 个月（算力点包） */
      validity_months: number | null;
      /** 最低可买版本（契约：≥ BASIC） */
      min_edition?: string | null;
      enabled: boolean;
      version?: number;
      updated_at?: string | null;
    }

    interface PackInput {
      code: string;
      name: string;
      meter: string;
      qty: number;
      price_cents: number;
      validity_months: number | null;
      min_edition?: string | null;
      enabled: boolean;
    }

    // ---------------- 计量项 ----------------

    interface Meter {
      key: string;
      name: string;
      type: MeterType;
      unit: string;
      /** 超额单价（微元 / 计价单位）；STOCK / CAP / RATE / FEATURE 不按量卖，为 null */
      unit_price_micros: number | null;
      /** 平台单位成本（微元 / 计价单位），报表算毛利用 */
      unit_cost_micros: number | null;
      enforce: boolean;
      /** 执行方说明（谁调 billing），只读 */
      executors?: string | null;
      sort_order?: number;
      updated_at?: string | null;
    }

    interface MeterInput {
      key: string;
      name: string;
      unit_price_micros: number | null;
      unit_cost_micros: number | null;
      enforce: boolean;
    }

    // ---------------- 企业 ----------------

    interface CompanyBrief {
      company_id: number;
      company_name: string;
      edition_code: string | null;
      edition_name?: string | null;
      /** ACTIVE / TRIAL / GRACE / EXPIRED / NONE */
      status: string | null;
      expires_at: string | null;
      cash_cents?: number | null;
      gift_cents?: number | null;
      frozen_cents?: number | null;
      overage_enabled?: boolean;
      /** 平台企业 / 身份桥 / INTERNAL：检查一律放行 */
      exempt?: boolean;
      exempt_reason?: string | null;
    }

    interface MeterUsage {
      type: MeterType;
      limit: number;
      used?: number | null;
      unit?: string;
      name?: string;
    }

    interface Grant {
      id: number;
      meter: string;
      qty: number;
      remaining?: number | null;
      expires_at: string | null;
      reason?: string | null;
      operator_name?: string | null;
      created_at?: string | null;
    }

    interface CompanyDetail {
      company: { id: number; name: string; is_platform?: boolean; is_bridge?: boolean };
      subscription: {
        edition_code: string | null;
        edition_name?: string | null;
        template_version?: number | null;
        status: string | null;
        cycle?: Cycle | null;
        started_at?: string | null;
        expires_at: string | null;
        grace_until?: string | null;
      } | null;
      wallet: {
        cash_cents: number;
        gift_cents: number;
        frozen_cents: number;
        /** 待结算按量应付（微元） */
        pending_micros?: number;
        /** 对账不平被冻结自动扣费 */
        auto_debit_frozen?: boolean;
      } | null;
      overage_enabled?: boolean;
      exempt?: boolean;
      meters: Record<string, MeterUsage>;
      features?: Record<string, number>;
      grants?: Grant[];
      packs?: Array<{ code: string; name?: string; meter: string; qty: number; remaining?: number | null; expires_at: string | null }>;
    }

    interface AssignSubscriptionInput {
      edition_code: string;
      /** null = 永不过期（INTERNAL 常用） */
      expires_at: string | null;
      reason: string;
    }

    interface GrantInput {
      meter: string;
      qty: number;
      expires_at: string | null;
      reason: string;
    }

    // ---------------- 财务（双人审核） ----------------

    /** 双人审核单据的公共部分：发起人和审批人必须不同 */
    interface Reviewable {
      id: number;
      status: ReviewStatus;
      company_id: number;
      company_name?: string | null;
      reason?: string | null;
      initiator_id: number | string | null;
      initiator_name?: string | null;
      approver_id?: number | string | null;
      approver_name?: string | null;
      reject_reason?: string | null;
      created_at?: string | null;
      reviewed_at?: string | null;
    }

    type WalletAccount = 'CASH' | 'GIFT';

    interface WalletAdjustment extends Reviewable {
      account: WalletAccount;
      /** 正数加、负数减 */
      amount_cents: number;
      gift_expires_at?: string | null;
    }

    interface WalletAdjustmentInput {
      company_id: number;
      account: WalletAccount;
      amount_cents: number;
      reason: string;
      gift_expires_at?: string | null;
    }

    interface AdminCredit extends Reviewable {
      amount_cents: number;
      /** 线下收款凭证说明 */
      voucher?: string | null;
    }

    interface AdminCreditInput {
      company_id: number;
      amount_cents: number;
      reason: string;
      voucher?: string | null;
    }

    /** 对公转账充值单：企业上传回单 → 平台审核入账 */
    interface Transfer {
      no: string;
      company_id: number;
      company_name?: string | null;
      amount_cents: number;
      /** PENDING / PENDING_REVIEW / APPROVED / REJECTED / CLOSED（以后端为准） */
      status: string;
      receipt_url?: string | null;
      receipt_file_id?: number | null;
      payer_name?: string | null;
      remark?: string | null;
      created_at?: string | null;
      receipt_at?: string | null;
      reviewer_name?: string | null;
      reviewed_at?: string | null;
      reject_reason?: string | null;
    }

    interface Refund extends Reviewable {
      amount_cents: number;
      order_no?: string | null;
      /** 原路：原充值单号 / 渠道 */
      channel?: string | null;
      /** 微信 / 支付宝原路退款的进度说明 */
      channel_status?: string | null;
      channel_error?: string | null;
      reason_code?: string | null;
      evidence_note?: string | null;
      /** ORDER = 套餐 / 资源包订单退到企业余额；PAYOUT = 从余额退回客户付款方式（老版本不返回 = PAYOUT） */
      kind?: 'ORDER' | 'PAYOUT';
      entitlement_action?: 'REVOKE' | 'KEEP' | 'GONE' | 'MANUAL' | null;
      entitlement_note?: string | null;
    }

    interface OrderRefundPreview {
      order_no: string;
      paid_cents: number;
      refunded_cents: number;
      refundable_cents: number;
      unused_cents: number;
      suggested_cents: number;
      entitlement: 'REVOKE' | 'GONE' | 'MANUAL';
      entitlement_note: string;
    }

    interface RefundInput {
      company_id: number;
      amount_cents: number;
      reason: string;
      order_no?: string | null;
      /** 套餐不能自动收回时，财务确认已人工处理 */
      entitlement_handled?: boolean;
      reason_code?: string | null;
      evidence_note?: string | null;
    }

    // ---------------- 报表 ----------------

    interface RevenueReport {
      total_cents: number;
      recharge_cents?: number;
      refund_cents?: number;
      orders?: number;
      series: Array<{ date: string; revenue_cents: number; recharge_cents?: number; refund_cents?: number; orders?: number }>;
      by_type?: Array<{ type: string; amount_cents: number }>;
    }

    interface UsageRankRow {
      company_id: number;
      company_name?: string | null;
      meter: string;
      qty: number;
      overage_cents?: number;
    }

    interface CostRow {
      meter: string;
      name?: string;
      unit?: string;
      qty: number;
      revenue_cents: number;
      cost_cents: number;
      margin_cents?: number;
    }

    interface ReconcileAlert {
      id: number;
      company_id: number | null;
      company_name?: string | null;
      /** WALLET_BALANCE / ORDER_REVENUE / USAGE_SETTLEMENT */
      check: string;
      expected?: number | null;
      actual?: number | null;
      diff?: number | null;
      /** OPEN / RESOLVED */
      status: string;
      message?: string | null;
      created_at?: string | null;
    }

    interface ReconcileResult {
      last_run_at: string | null;
      ok: boolean | null;
      items: ReconcileAlert[];
    }
  }
}
