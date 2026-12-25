/**
 * 企业端「费用中心」接口类型（契约 product/10-套餐钱包研发契约.md §5.3，网关 /api/v1/billing/* → billing-service）。
 *
 * 金额一律「分」（整数，字段名带 _cents）；计量值的 -1 = 不限。
 * 契约只定了路径和用途，返回体的字段名是 E 包按契约文字推定的（见 product/billing-handoff/E.md「需要别的包配合」）；
 * 前端读取时对缺字段一律容错（可选字段 + 兜底），这样 A 包字段有出入时页面只会少显示一项，不会白屏。
 *
 * 平台端（/admin/*）的类型由 F 包放在 typings/billing-admin.d.ts，命名空间是另一个，这里不碰。
 */
declare namespace Api {
  namespace Billing {
    /** 统一返回体 */
    interface Envelope<T> {
      code: string;
      message?: string;
      data: T;
    }

    type EditionCode = 'FREE' | 'BASIC' | 'PRO' | 'FLAGSHIP' | 'INTERNAL';
    /** 购买周期：月付 / 年付 */
    type Cycle = 'MONTH' | 'YEAR';
    type MeterType = 'STOCK' | 'FLOW' | 'CAP' | 'RATE' | 'FEATURE';
    /** 订阅状态（大小写都可能出现，前端统一转大写再判断） */
    type SubscriptionStatus = 'ACTIVE' | 'TRIAL' | 'GRACE' | 'EXPIRED' | 'FROZEN' | string;
    type CompanyRole = 'super_admin' | 'admin' | 'member';
    type QuoteType = 'NEW' | 'RENEW' | 'UPGRADE' | 'DOWNGRADE' | 'PACK';
    type PayChannel = 'BALANCE' | 'BANK_TRANSFER' | 'WECHAT_PAY' | 'ALIPAY' | 'HUIFU' | 'ADMIN_CREDIT';
    type OveragePolicy = 'STOP' | 'BALANCE';

    /** 契约 §5.1 的错误码 */
    type ErrorCode =
      | 'QUOTA_EXCEEDED'
      | 'INSUFFICIENT_BALANCE'
      | 'FEATURE_NOT_IN_PLAN'
      | 'FINANCE_FORBIDDEN'
      | 'CONCURRENCY_LIMIT'
      | 'BILLING_UNAVAILABLE'
      | 'CHANNEL_NOT_ENABLED';

    interface MeterUsage {
      name?: string;
      type?: MeterType;
      unit?: string;
      /** 本期套餐额度；-1 = 不限 */
      limit: number;
      /** FLOW：本月已用；STOCK：当前存量；CAP / RATE 没有已用 */
      used?: number | null;
      /** 有效资源包剩余（FLOW 为总量，不按月清零） */
      pack_remaining?: number | null;
      /** 平台赠送的额度剩余 */
      grant_remaining?: number | null;
      /** G2：现在可用（本期额度剩余 + 资源包剩余 - 冻结中；点数 meters.points 用它） */
      available?: number | null;
      /** 冻结中（预留）的量 */
      reserved?: number | null;
    }

    interface Viewer {
      role?: CompanyRole;
      /** 是否有财务权限（超管，或被超管指定的财务管理员） */
      finance?: boolean;
    }

    interface WalletBalance {
      cash_cents: number;
      gift_cents: number;
      frozen_cents?: number;
      /** 余额续用产生、还没从钱包扣走的应付（分，向上取整后展示用） */
      pending_cents?: number;
      low_balance_cents?: number | null;
    }

    interface ActivePack {
      id?: number | string;
      code: string;
      name?: string;
      meter: string;
      qty: number;
      remaining?: number | null;
      expires_at?: string | null;
      created_at?: string | null;
    }

    interface Alert {
      id: number | string;
      level?: 'info' | 'warning' | 'danger' | string;
      title?: string;
      message: string;
      created_at?: string;
    }

    interface Overview {
      company_id?: number;
      edition: EditionCode | string;
      edition_name?: string;
      status: SubscriptionStatus;
      cycle?: Cycle | null;
      started_at?: string | null;
      expires_at?: string | null;
      grace_ends_at?: string | null;
      /** 平台 / 身份桥 / 内部无限版：一律放行，不计费 */
      exempt?: boolean;
      exempt_reason?: 'platform' | 'bridge' | 'internal' | string | null;
      is_platform?: boolean;
      /** 计量开关总闸（契约 D10） */
      enforce?: boolean;
      overage_policy?: OveragePolicy;
      overage_enabled?: boolean;
      /** 当前版本是否允许「余额续用」（f_overage） */
      can_overage?: boolean;
      /** 专业版试用：available = 还能申请（每家一次） */
      trial?: { available?: boolean; used?: boolean; ends_at?: string | null } | null;
      /** 降级等「到期后生效」的待生效变更 */
      pending_change?: { edition: string; edition_name?: string; effective_at?: string | null } | null;
      viewer?: Viewer;
      meters: Record<string, MeterUsage>;
      features?: Record<string, number | boolean>;
      /** 无财务权限时不返回（D8） */
      wallet?: WalletBalance | null;
      packs?: ActivePack[];
      alerts?: Alert[];
      /** G2：统一点数模式（billing BILLING_POINTS_MODE）才有，值为 true；这时看 meters.points，老的 ai_points 不再下发 */
      points_mode?: boolean;
    }

    interface UsageQuery {
      meter: string;
      /** YYYY-MM */
      month?: string;
      group_by?: 'day' | 'user' | 'service';
    }

    interface UsageRow {
      key: string;
      label?: string;
      qty: number;
    }

    interface UsageResult {
      meter: string;
      month?: string;
      group_by?: string;
      unit?: string;
      total?: number;
      rows?: UsageRow[];
      items?: UsageRow[];
    }

    interface CatalogEdition {
      code: EditionCode | string;
      name: string;
      description?: string | null;
      /** 各周期价格（分）；没有的周期不能买 */
      prices?: Partial<Record<Cycle, number | null>>;
      sellable?: boolean;
      recommended?: boolean;
      trial_days?: number | null;
      meters?: Record<string, number>;
      features?: Record<string, number | boolean>;
      /** G2：统一点数模式下这个版本每月送多少点（-1 不限）；非点数模式没有这个键 */
      monthly_points?: number;
    }

    interface CatalogPack {
      code: string;
      name: string;
      meter: string;
      qty: number;
      price_cents: number;
      description?: string | null;
      /** 有效期说明（算力点包 12 个月，其余跟主套餐） */
      validity?: string | null;
    }

    interface ChannelInfo {
      code: PayChannel | string;
      name?: string;
      enabled: boolean;
    }

    interface Catalog {
      current?: { edition?: string; cycle?: Cycle | null; expires_at?: string | null };
      editions: CatalogEdition[];
      packs: CatalogPack[];
      meters?: Record<string, { name: string; unit?: string; type?: MeterType }>;
      features?: Record<string, { name: string }>;
      channels?: ChannelInfo[];
      /** G2：统一点数模式才有，值为 true */
      points_mode?: boolean;
    }

    interface QuoteRequest {
      type: QuoteType;
      sku_code: string;
      cycle?: Cycle;
      qty?: number;
    }

    interface AmountLine {
      label: string;
      amount_cents: number;
      note?: string | null;
    }

    interface Quote {
      quote_id: string;
      type: QuoteType;
      sku_code: string;
      title?: string;
      cycle?: Cycle | null;
      qty?: number;
      amount_cents: number;
      original_cents?: number;
      /** 升级时按剩余天数折算抵扣的金额 */
      credit_cents?: number;
      lines?: AmountLine[];
      effective_at?: string | null;
      /** 这份报价本身的有效期（约 30 分钟），不是订阅到期日 */
      expires_at?: string | null;
      note?: string | null;
      /** 明细：订阅 / 资源包的到期日在 breakdown.expires_at（续费为 to_expires_at） */
      breakdown?: { expires_at?: string | null; to_expires_at?: string | null; [k: string]: unknown } | null;
    }

    type OrderStatus = 'PENDING' | 'PAID' | 'CANCELLED' | 'CLOSED' | 'REFUNDING' | 'REFUNDED' | string;

    /** 开票字段（契约 D6：一期只预留，不开票） */
    interface InvoiceInfo {
      title?: string | null;
      tax_no?: string | null;
      tax_rate?: number | string | null;
      status?: string | null;
    }

    interface Order {
      order_no: string;
      type: QuoteType | string;
      sku_code?: string;
      title?: string;
      cycle?: Cycle | null;
      qty?: number;
      amount_cents: number;
      paid_cents?: number;
      cash_cents?: number;
      gift_cents?: number;
      status: OrderStatus;
      channel?: PayChannel | string | null;
      created_at?: string;
      paid_at?: string | null;
      /** 待支付订单的关闭时间 */
      pay_expires_at?: string | null;
      lines?: AmountLine[];
      invoice?: InvoiceInfo | null;
      invoice_title?: string | null;
      invoice_tax_no?: string | null;
      invoice_tax_rate?: number | string | null;
      invoice_status?: string | null;
      // ---- 以下为合作伙伴体系新增（product/13 H1–H4，只加字段）；原有订单没有这些字段 ----
      /** PARTNER = 伙伴年费 / 钱包充值 / 违约账单；MARKET = 应用市场订单 */
      category?: 'PARTNER' | 'MARKET' | string;
      sub_type?: string | null;
      ref_type?: string | null;
      ref_id?: string | null;
      /** 钱包充值单的目标钱包 */
      target_wallet_type?: string | null;
      order_lines?: PartnerOrderLine[];
      /** 用类型化钱包（如预存款）付掉的部分 */
      paid_typed_cents?: number;
      paid_wallet_code?: string | null;
      /** 还要付多少（违约账单 = 待缴） */
      due_cents?: number;
      /** 现在能不能付（违约账单申诉期内为 false） */
      payable_now?: boolean;
      cancellable?: boolean;
      penalty?: PenaltyInfo | null;
      // ---- 以下为应用市场新增（product/15 MH1 / MH3 / MH11，只加字段）；category = 'MARKET' 时才有 ----
      market_order_no?: string | null;
      /** 已原路退款合计 / 退款审批中合计 */
      refunded_cents?: number;
      refund_pending_cents?: number;
      /** 选了对公转账时关联的充值单；回单审核中为 true（审核通过自动付款） */
      pay_recharge_no?: string | null;
      transfer_reviewing?: boolean;
      /** 含撮合制商品（不能用余额 / 钱包付） */
      has_marketplace?: boolean;
      /** 跳市场订单详情的前端路径 */
      market_path?: string | null;
      market_lines?: MarketOrderLine[];
    }

    /** 应用市场订单行（只列企业端用得到的字段） */
    interface MarketOrderLine {
      line_no: number;
      product_id?: number;
      product_code?: string | null;
      title?: string | null;
      qty?: number;
      list_cents?: number;
      alloc_cents: number;
      owned_deduct_cents?: number;
      discount_cents?: number;
      settle_mode?: 'RESALE' | 'MARKETPLACE' | string;
      paid?: { cash_cents: number; gift_cents: number; typed_cents: number };
      refunded?: { cash_cents: number; gift_cents: number; typed_cents: number };
      refunded_cents?: number;
    }

    /** 伙伴订单的分行：credit_to = REVENUE（平台收入）或钱包类型编码（入账到该钱包） */
    interface PartnerOrderLine {
      item?: string | null;
      label: string;
      amount_cents: number;
      credit_to?: string;
    }

    type PenaltyStatus = 'FROZEN' | 'EXECUTED' | 'SETTLED' | 'CANCELLED' | string;

    interface PenaltyInfo {
      status: PenaltyStatus;
      amount_cents: number;
      frozen_cash_cents: number;
      frozen_typed_cents: number;
      typed_wallet_code?: string | null;
      /** 还欠的待缴 */
      arrears_cents: number;
      arrears_total_cents?: number;
      arrears_paid_cents?: number;
      appeal_ends_at?: string | null;
      reason?: string | null;
      executed_at?: string | null;
      cancelled_at?: string | null;
    }

    /** 付款来源：企业余额，或 TYPED:钱包编码（如 TYPED:PREPAID） */
    type PaySource = 'MAIN' | `TYPED:${string}`;

    interface PayOptions {
      use_gift?: boolean;
      source?: PaySource;
    }

    /** 类型化钱包（预存款、保证金……），钱包类型由平台配置 */
    interface TypedWallet {
      wallet_code: string;
      code?: string;
      name: string;
      /** PREPAID 预收 / DEPOSIT 押金 */
      nature: 'PREPAID' | 'DEPOSIT' | string;
      description?: string | null;
      status?: 'ENABLED' | 'DISABLED' | string;
      available_cents: number;
      gift_cents: number;
      frozen_cents: number;
      balance_cents: number;
      /** 应缴（保证金） */
      required_cents: number;
      shortfall_cents: number;
      consumable: boolean;
      rechargeable?: boolean;
      withdraw_mode?: string;
      payable_order_types?: string[];
      recharge_min_cents?: number;
      updated_at?: string | null;
    }

    interface TypedWalletTxn {
      id: number;
      txn_no?: string;
      wallet_code: string;
      /** AVAILABLE / GIFT / FROZEN */
      bucket: string;
      account?: string;
      /** 带符号：入为正，出为负 */
      change_cents: number;
      biz_type?: string;
      title?: string;
      biz_no?: string | null;
      memo?: string | null;
      created_at: string;
    }

    /** 套餐券：用在新购 / 续费 / 升级到券上的版本，付款后再顺延券上的月数 */
    interface EditionCoupon {
      id: number;
      edition_code: string;
      months: number;
      source_ref?: string | null;
      status: 'ACTIVE' | 'USED' | 'REVOKED' | 'EXPIRED' | string;
      expires_at?: string | null;
      used_order_no?: string | null;
      used_at?: string | null;
    }

    interface Page<T> {
      items: T[];
      total: number;
      page?: number;
      page_size?: number;
    }

    interface Transaction {
      id: number | string;
      created_at: string;
      type?: string;
      title?: string;
      /** CASH / GIFT */
      account?: string;
      /** 带符号：收入为正，支出为负 */
      amount_cents: number;
      balance_after_cents?: number | null;
      ref_no?: string | null;
      remark?: string | null;
    }

    interface PayeeInfo {
      account_name?: string;
      bank_name?: string;
      account_no?: string;
      /** 转账附言（一般是充值单号） */
      memo?: string;
      notice?: string;
    }

    type RechargeStatus = 'PENDING' | 'REVIEWING' | 'SUCCESS' | 'REJECTED' | 'CLOSED' | string;

    interface Recharge {
      recharge_no: string;
      amount_cents: number;
      channel: PayChannel | string;
      status: RechargeStatus;
      payee?: PayeeInfo | null;
      receipt_url?: string | null;
      receipt_file_id?: number | null;
      reject_reason?: string | null;
      created_at?: string;
      credited_at?: string | null;
      /** 在线付款：待付款时给出收款码内容（微信 / 支付宝扫码）和有效期 */
      pay?: { mode: 'QR' | string; qr_text: string; expires_at?: string | null } | null;
    }

    interface FinanceAdmin {
      user_id: number | string;
      name?: string;
    }

    interface Settings {
      overage_policy: OveragePolicy;
      /** 预警阈值（百分比），默认 [80, 100] */
      alert_thresholds: number[];
      low_balance_cents: number | null;
      finance_admins: FinanceAdmin[];
      can_overage?: boolean;
    }
  }
}
