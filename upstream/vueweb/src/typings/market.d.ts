/**
 * 应用市场 · 企业端（MF1）前端类型。
 * 契约：product/15-应用市场研发契约.md §2（错误码）、§3（前缀）、§8（页面）；需求 product/market-design/M1、M3 §9.2。
 *
 * 字段来源：
 *   - MA（market-service Catalog / Trade / License / AfterSale / Promo，已交付）：按代码里的返回形状写死，见 market-service/app/Modules/**；
 *   - MB（Discovery：home / categories / search / topics / recommend / reviews / qa / notify-me）、MS2（services / quotes / 试装）、
 *     MI（安装任务进度、升级预览、字段匹配）、MK（inventory 部门占位）第 2 波并行开发：按 M1 / M3 先写，
 *     每个接口回包留 `[k: string]: any`，字段名有出入时在 service/api/market.ts 兜底（待对齐项见 product/market-handoff/MF1.md §4）。
 * 金额一律「分」（*_cents），只展示，不参与任何计算后回传（价格只信服务端）。
 */
declare namespace Api {
  namespace Market {
    interface Envelope<T> {
      code: string;
      message: string;
      data: T;
    }

    interface Paged<T> {
      items: T[];
      total: number;
      page?: number;
      per_page?: number;
    }

    type AnyRec = Record<string, any>;

    // ---------------- 枚举 ----------------
    type ProductType = 'APP_SYSTEM' | 'TEMPLATE' | 'AI_TOOL' | 'BUNDLE' | 'SERVICE' | 'ADDON';
    type TemplateSubtype = 'form' | 'section' | 'approval' | 'print' | 'dataflow' | 'dashboard';
    type BundleKind = 'SAME_OWNER' | 'CURATED' | 'JOINT' | 'SOLUTION' | 'ADD_ON';
    type PricingMode = 'FREE' | 'ONE_TIME' | 'SUBSCRIPTION' | 'PER_SEAT' | 'FIXED_SERVICE' | 'PER_MANDAY' | 'MILESTONE' | 'QUOTE';
    type LicenseType = 'FREE' | 'PERPETUAL' | 'SUBSCRIPTION' | 'TRIAL' | 'GIFT' | 'BUNDLED';
    type InstallMode = 'COPY' | 'MANAGED';
    type LicenseState = 'ACTIVE' | 'GRACE' | 'READONLY' | 'SUSPENDED' | 'TRIAL_FROZEN' | 'EXPIRED' | 'REFUNDED' | 'REVOKED';
    type OrderStatus =
      | 'PENDING_PAY'
      | 'TRANSFER_REVIEW'
      | 'PAID'
      | 'FULFILLING'
      | 'PARTIAL'
      | 'DELIVERED'
      | 'COMPLETED'
      | 'CLOSED'
      | 'REFUNDED';
    type LineStatus =
      | 'CREATED'
      | 'PENDING'
      | 'TO_INSTALL'
      | 'INSTALLING'
      | 'INSTALL_FAILED'
      | 'BLOCKED'
      | 'ENTITLED'
      | 'IN_SERVICE'
      | 'DELIVERED'
      | 'COMPLETED'
      | 'OWNED'
      | 'REFUNDED'
      | 'PART_REFUNDED'
      | 'CLOSED';
    type AfterSaleKind = 'UNUSED_REFUND' | 'BUNDLE_PARTIAL' | 'MANAGED_NO_REASON' | 'QUALITY' | 'SUB_CANCEL' | 'INSTALL_FAILED' | 'UNAVAILABLE' | 'REPAIR';
    type AfterSaleStatus =
      | 'PARTNER_HANDLING'
      | 'REPAIRING'
      | 'PARTNER_REJECTED'
      | 'PLATFORM_ARBITRATION'
      | 'REFUND_REVIEW'
      | 'REFUND_FAILED'
      | 'DONE'
      | 'CLOSED'
      | 'CANCELLED';
    /** 安装形态（MI InstallService::targetKind）：新建系统 / 装进已有系统 / 挂到已有表单 / AI 小工具库 / 组合按子项默认 */
    type TargetKind = 'new_system' | 'into_system' | 'onto_form' | 'tool' | 'bundle';

    // ---------------- 商品 ----------------
    /** 列表卡片（MB search / home / recommend / topics；字段按 M1 §6 先写） */
    interface ProductCard {
      id: number;
      code: string;
      title: string;
      subtitle?: string | null;
      icon?: string | null;
      product_type: ProductType;
      template_subtype?: TemplateSubtype | null;
      bundle_kind?: BundleKind | null;
      owner_partner_id?: number;
      partner_name?: string | null;
      /** 起售价（多个 SKU 取最低） */
      price_from_cents?: number | null;
      original_price_cents?: number | null;
      flash_price_cents?: number | null;
      pricing_mode?: PricingMode | null;
      rating?: number | null;
      rating_count?: number;
      install_count?: number;
      tags?: string[];
      /** 付费推广位（必须标「推广」） */
      promoted?: boolean;
      /** 字段命中：搜「隐患等级」→ [{term:'隐患等级', where:'隐患登记'}] */
      hits?: { term: string; source?: string; where?: string | null }[];
      /** 预检过滤结果（「我能直接装」） */
      installable?: boolean | null;
      owned?: boolean;
      [k: string]: any;
    }

    interface FlashPrice {
      campaign_id?: number;
      price_cents: number;
      ends_at?: string | null;
      stock_left?: number | null;
      [k: string]: any;
    }

    interface Sku {
      id: number;
      name: string;
      spec?: AnyRec | null;
      pricing_mode: PricingMode;
      license_type?: LicenseType | null;
      install_mode?: InstallMode | null;
      period_months?: number | null;
      seats?: number | null;
      trial_days?: number | null;
      list_price_cents: number;
      min_qty?: number | null;
      max_qty?: number | null;
      edition?: string | null;
      milestones?: { name: string; ratio_bp?: number; amount_cents?: number; days?: number; deliverables?: string }[] | AnyRec | null;
      update_months?: number | null;
      original_price_cents?: number | null;
      flash?: FlashPrice | null;
      [k: string]: any;
    }

    // —— inventory.json（MK InventoryBuilder，详情页结构可视化唯一来源）——
    interface InvField {
      label: string;
      type: string;
      code: string;
      required: boolean;
      visible: boolean;
      options: number;
      option_labels: string[];
    }

    interface InvForm {
      key: string;
      column: string;
      name: string;
      node_type: string;
      field_count: number;
      fields: InvField[];
      flow: { nodes: { id: string; name: string; type: string }[] } | null;
      prints: { key: string; name: string }[];
    }

    interface InvRole {
      key: string;
      name: string;
      used_by: string[];
    }

    /** 部门占位（MK 第 2 波补：上架包里的部门转逻辑占位，安装向导绑定） */
    interface InvDepartment {
      key: string;
      name: string;
      hint?: string | null;
      /** inventory 里是对象键；MI 向导里是 {object, name, path} */
      used_by?: (string | { object?: string; name?: string; path?: string })[];
      [k: string]: any;
    }

    interface Inventory {
      kind?: string;
      counts?: Record<string, number>;
      /** 栏目名（MK 若补 columns 则用；否则按 forms[].column 分组） */
      columns?: { key: string; name: string; parent?: string | null }[];
      forms?: InvForm[];
      pages?: { key: string; name: string; kind: string; widgets: number; uses: string[] }[];
      dataflows?: { key: string; name: string; inputs: string[]; outputs: string[]; schedule?: unknown }[];
      ai_tools?: { key: string; name: string; description?: string | null; reads?: unknown; writes?: unknown; est_points?: number | null; [k: string]: any }[];
      messages?: { key: string; name: string; types?: unknown; level?: unknown }[];
      docgen?: { key: string; name: string; split_mode?: unknown }[];
      qrcodes?: { key: string; name: string; purpose?: unknown; generation_mode?: unknown }[];
      demo?: { key: string; records: number }[];
      roles?: InvRole[];
      departments?: InvDepartment[];
      requires_fields?: AnyRec[];
      field_vocab?: string[];
      option_refs?: { form: string; code: string; option: string; refs: string[] }[];
      [k: string]: any;
    }

    interface ProductVersion {
      id: number;
      version: string;
      released_at?: string | null;
      changelog?: string | null;
      is_major?: boolean | number;
      inventory?: Inventory | null;
    }

    interface BundleItem {
      child: ProductBase;
      sku_id: number;
      qty: number;
      required: boolean;
      is_core: boolean;
      owned: boolean;
    }

    interface ProductBase {
      id: number;
      code: string;
      product_type: ProductType;
      template_subtype?: TemplateSubtype | null;
      bundle_kind?: BundleKind | null;
      service_kind?: string | null;
      title: string;
      subtitle?: string | null;
      icon?: string | null;
      media?: { type?: string; url: string; caption?: string }[] | AnyRec | null;
      description?: string | null;
      owner_partner_id?: number;
      status?: string;
      price_status?: string | null;
      install_mode?: InstallMode | null;
      ai_generated?: boolean | number;
      after_sale_days?: number | null;
      usage_cost_mode?: string | null;
      depends?: AnyRec[] | null;
      sales_count?: number;
      current_version_id?: number | null;
      [k: string]: any;
    }

    /** GET /market/products/{code}（MA CatalogController::show） */
    interface ProductDetail extends ProductBase {
      buyable: boolean;
      skus: Sku[];
      bundle_items?: BundleItem[];
      version: ProductVersion | null;
      versions: ProductVersion[];
      owned: { id: number; license_no: string; type: LicenseType; mode: InstallMode; state: LicenseState; expires_at?: string | null } | null;
      categories: { id: number; name: string }[];
      tags: { id: number; kind: string; name: string }[];
    }

    // ---------------- 预检 ----------------
    interface PrecheckItem {
      key: string;
      level: 'error' | 'warn' | 'info' | string;
      msg: string;
      fix_url?: string | null;
      /** 配额项内嵌 billing 的 402 data */
      data?: AnyRec | null;
    }

    /** 安装前用量自检：逐项需要 / 已用 / 上限；limit = -1 不限；per_app = 按每个应用算（表单） */
    interface UsageRow {
      key: string;
      name: string;
      unit: string;
      per_app: boolean;
      need: number;
      used: number | null;
      limit: number;
      remain: number | null;
      ok: boolean;
      short: number;
    }

    interface Usage {
      ok: boolean;
      plan: string | null;
      rows: UsageRow[];
      missing: { key: string; name: string }[];
      advice: string | null;
      upgrade_to?: { code: string; name: string } | null;
      [k: string]: any;
    }

    interface Precheck {
      ok: boolean;
      items: PrecheckItem[];
      usage?: Usage | null;
    }

    /** MI：target {kind, system_id?, parent_column_id?（into_system 放在哪个栏目下）, column_id?（onto_form 的目标表单栏目）, add_missing?（对不上的字段自动补建）} */
    interface InstallTarget {
      kind: TargetKind;
      system_id?: number | null;
      parent_column_id?: number | null;
      column_id?: number | null;
      add_missing?: boolean;
      name?: string | null;
      [k: string]: any;
    }

    // ---------------- 确认订单 ----------------
    interface CheckoutItem {
      sku_id: number;
      qty?: number;
      bundle_options?: AnyRec | null;
      addon_campaign_id?: number | null;
    }

    interface CheckoutInput {
      items: CheckoutItem[];
      target?: InstallTarget | null;
      coupon_nos?: string[];
      purchase_request_id?: number | null;
    }

    interface QuoteLine {
      line_no: number;
      product_id: number;
      sku_id: number;
      qty: number;
      title: string;
      product_type: ProductType;
      fulfill_type: 'INSTALL' | 'ENTITLE' | 'SERVICE' | string;
      bundle_group?: string | null;
      bundle_product_id?: number | null;
      is_core?: boolean;
      depends_on_line_no?: number | null;
      owned_license_id?: number | null;
      owner_partner_id?: number;
      list_price_cents: number;
      promo_price_cents?: number;
      alloc_cents: number;
      discount_cents: number;
      owned_deduct_cents: number;
      coupon_cents?: number;
      subsidy_cents?: number;
      pay_cents: number;
      period_months?: number | null;
      seats?: number | null;
      [k: string]: any;
    }

    interface Totals {
      list_cents: number;
      discount_cents: number;
      owned_deduct_cents: number;
      coupon_cents: number;
      subsidy_cents: number;
      pay_cents: number;
    }

    interface Quote {
      lines: QuoteLine[];
      totals: Totals;
      promos?: AnyRec[] | null;
      precheck: Precheck;
      can_submit: boolean;
      quote_hash: string;
      warnings?: unknown[];
      notices?: { line_no: number; level: string; code: string; msg: string }[];
      input?: AnyRec;
      /** 只发给财务；成员拿到 null，同时 need_purchase_request = true */
      submit_token: string | null;
      need_purchase_request?: boolean;
      /** 付款期限：余额支付多少分钟、选对公转账后保留多少天 */
      pay_limits?: { balance_minutes: number; transfer_days: number };
      /** 本企业未用的券在这张单上能不能用、能减多少（只发给财务） */
      coupon_options?: CouponOption[];
      /** 从采购清单来的：买不了、留在清单里的商品 */
      skipped?: { id: number; title: string; reason: string }[];
      [k: string]: any;
    }

    interface Cashier {
      billing_order_no: string;
      amount_cents: number;
      status?: string | null;
      cashier?: AnyRec | null;
    }

    interface SubmitResult {
      order_no: string;
      status: OrderStatus | string;
      pay_cents: number;
      cashier: Cashier | null;
      duplicate?: boolean;
    }

    // ---------------- 订单 ----------------
    interface OrderLine {
      line_no: number;
      product_id: number;
      sku_id: number;
      title: string;
      product_type: ProductType;
      fulfill_type: string;
      bundle_group?: string | null;
      bundle_product_id?: number | null;
      is_core?: boolean;
      depends_on_line_no?: number | null;
      status: LineStatus;
      license_id?: number | null;
      task_id?: string | null;
      qty: number;
      aftersale_open?: boolean;
      /** 安装失败（或没有正常结束）时才有 */
      install?: {
        reason: string;
        /** open = 付款后没开通成功；install = 安装失败 */
        stage: 'open' | 'install';
        failed_at?: string | null;
        next_retry_at?: string | null;
        auto_refund_at?: string | null;
        can_retry: boolean;
      } | null;
      delivered_at?: string | null;
      completed_at?: string | null;
      list_price_cents?: number;
      alloc_cents?: number;
      owned_deduct_cents?: number;
      coupon_cents?: number;
      pay_cents?: number;
      refunded_cents?: number;
    }

    interface Order {
      order_no: string;
      kind: string;
      status: OrderStatus;
      title: string;
      user_id: number;
      created_at: string;
      paid_at?: string | null;
      closed_at?: string | null;
      close_reason?: string | null;
      delivered_at?: string | null;
      completed_at?: string | null;
      pay_deadline_at?: string | null;
      /** TRANSFER = 选了对公转账，期限已延长 */
      pay_channel?: string | null;
      /** 安装失败的行数，列表用 */
      failed_lines?: number;
      billing_order_no?: string | null;
      /** 以下金额只有财务可见 */
      list_cents?: number;
      discount_cents?: number;
      owned_deduct_cents?: number;
      coupon_cents?: number;
      pay_cents?: number;
      paid_cents?: number;
      refunded_cents?: number;
      lines?: OrderLine[];
      logs?: { line_no?: number | null; from?: string | null; to: string; reason?: string | null; created_at: string }[];
    }

    // ---------------- 采购申请 / 采购清单 ----------------
    interface PurchaseRequest {
      id: number;
      pr_no: string;
      user_id: number;
      items: (CheckoutItem & AnyRec)[];
      purpose?: string | null;
      status: 'PENDING' | 'APPROVED' | 'ORDERED' | 'REJECTED' | 'CANCELLED' | 'EXPIRED' | string;
      handler_user_id?: number | null;
      handle_note?: string | null;
      order_no?: string | null;
      expires_at?: string | null;
      created_at: string;
    }

    interface CartItem {
      id: number;
      product_id: number;
      product_code: string;
      title: string;
      sku_id: number;
      sku_name?: string | null;
      qty: number;
      min_qty?: number;
      max_qty?: number;
      bundle_options?: AnyRec | null;
      selected: boolean;
      buyable: boolean;
      /** 现在买不了的原因；buyable = true 时为空 */
      reason?: string | null;
      pay_cents?: number | null;
      list_cents?: number | null;
    }

    interface Cart {
      cart_id: number;
      items: CartItem[];
    }

    // ---------------- 授权与安装 ----------------
    interface License {
      id: number;
      license_no: string;
      product_id: number;
      product_code: string | null;
      product_title: string | null;
      product_type: ProductType | null;
      sku_id: number | null;
      type: LicenseType;
      mode: InstallMode;
      state: LicenseState;
      source: string;
      starts_at?: string | null;
      expires_at?: string | null;
      update_until?: string | null;
      seats: number | null;
      max_instances: number;
      parent_license_id: number | null;
      /** 商品被锁（伙伴暂停 / 退出）：不能续费，可能转永久副本 */
      locked: boolean;
      copy_convert_at?: string | null;
      auto_renew: boolean;
      source_order_no?: string | null;
    }

    interface LicenseDetail extends License {
      children: License[];
      seats_assigned: number[];
      installations: { installation_id: string; state: string; system_ids: unknown; version_id: number | null; installed_at?: string | null }[];
      events: { type: string; from_state?: string | null; to_state?: string | null; reason?: string | null; created_at: string }[];
    }

    interface Installation {
      id: number;
      installation_id: string;
      license_id: number;
      product_id: number;
      version_id: number | null;
      state: 'INSTALLING' | 'ACTIVE' | 'PARTIAL' | 'FAILED' | 'ROLLED_BACK' | 'UNINSTALLED' | string;
      system_ids: number[] | null;
      tool_ids: number[] | null;
      mode: InstallMode;
      installed_at?: string | null;
      /** MKI：MA 合并 MI 实例 brief——最近一次升级时间、可回滚截止（null = 不能回滚）、已有绑定（与安装入参同形）、待办 */
      upgraded_at?: string | null;
      rollback_until?: string | null;
      bindings?: InstallerBindings | null;
      todo?: { kind: string; key: string; title: string }[];
      [k: string]: any;
    }

    interface InstallBody {
      target: InstallTarget;
      bindings?: InstallerBindings;
      field_map?: FieldMapInput;
      option_overrides?: Record<string, Record<string, string>>;
      name?: string | null;
    }

    /** 向导里编辑用的绑定（页面形状）；提交前由 market-utils toInstallerBindings 转成 MI 形状 */
    interface Bindings {
      roles: Record<string, { mode: 'installer' | 'members'; user_ids: (number | string)[]; members?: { id: string; name: string; platform_user_id?: number | null }[] }>;
      departments: Record<string, { dept_ids: (number | string)[]; names?: string[] }>;
    }

    /** MI 形状：{"role:x": [{id, name}], "dept:d1": [本企业部门 id…]}（角色与部门放同一个对象，MA 原样透传；未绑的角色默认安装人） */
    type InstallerBindings = Record<string, { id: number | string; name: string }[] | (number | string)[]>;

    /** 字段映射（FieldMapper overrides）：需求键 → 目标字段 id；对不上的用 target.add_missing 自动补建 */
    type FieldMapInput = Record<string, string>;

    /** 安装向导数据（MI Precheck wizard，经 MA field-match 透传） */
    interface InstallWizard {
      kind?: string;
      name?: string;
      version?: string;
      target_kinds: TargetKind[];
      roles: { key: string; name: string; hint?: string | null; required?: boolean; min?: number; used_by?: unknown[] }[];
      departments: { key: string; name: string; hint?: string | null; used_by?: { object?: string; name?: string; path?: string }[] }[];
      company_departments: { id: number | string; name: string; parent_id?: number | string | null; path?: string | null }[];
      field_match: FieldMatch | null;
      requires?: AnyRec;
      managed_targets?: number[];
      children?: AnyRec[];
      [k: string]: any;
    }

    /** field-match 回包：MI precheck 全量 {ok, items, wizard} */
    interface WizardResult {
      ok: boolean;
      items: PrecheckItem[];
      usage?: Usage | null;
      wizard: InstallWizard;
    }

    /** POST products/{code}/field-match（MA 转 MI precheck mode=field_match；形状按 FieldMapper::map + 目标字段先写） */
    interface FieldMatch {
      requires: { key: string; label: string; type: string[]; required: boolean; [k: string]: any }[];
      target_fields: { id: string; code?: string; label: string; type: string }[];
      map: Record<string, { id: string; code?: string; label: string; score: number; how: string }>;
      missing_required: string[];
      missing_optional: string[];
      rejected: { key: string; field: string; reason: string }[];
      [k: string]: any;
    }

    /** 安装 / 升级任务进度（MA 代理 MI，MZ14） */
    interface TaskEvent {
      seq: number;
      level?: 'info' | 'warn' | 'error' | string;
      step?: string | null;
      msg: string;
      at?: string | null;
      [k: string]: any;
    }

    interface Task {
      task_id: string;
      task_type?: string;
      status: string;
      progress?: number | null;
      events?: TaskEvent[];
      last_seq?: number;
      children?: Task[];
      title?: string | null;
      error?: string | null;
      /** install：system_ids、接下来要做的事；upgrade-preview：合并清单 */
      result?: AnyRec | null;
      [k: string]: any;
    }

    /** ThreeWayMerger::merge 的 items（升级预览三栏） */
    interface MergeItem {
      bucket: 'auto' | 'kept' | 'decide';
      id: string;
      key: string;
      type?: string | null;
      path?: string | null;
      msg: string;
      choices?: ('ours' | 'theirs')[];
      default?: 'ours' | 'theirs';
      decided?: boolean;
      decision?: 'ours' | 'theirs';
    }

    interface UpgradePreview {
      task_id?: string;
      from_version?: string | null;
      to_version?: string | null;
      items: MergeItem[];
      stats?: { auto: number; kept: number; decide: number };
      diff?: AnyRec | null;
      breaking?: boolean;
      migrations?: AnyRec[] | null;
      [k: string]: any;
    }

    // ---------------- 售后 ----------------
    interface AfterSale {
      id: number;
      as_no: string;
      order_no: string;
      kind: AfterSaleKind;
      /** 真正的类型和中文名；kind 是给旧页面看的写法，接口层已经换好 */
      kind_code?: AfterSaleKind;
      kind_name?: string;
      status: AfterSaleStatus;
      line_nos: number[] | null;
      reason: string;
      evidence: { file_id?: number; name?: string; url?: string; note?: string }[] | null;
      request_cents: number;
      refund_cents: number;
      refund_lines?: AnyRec[] | null;
      responsible?: string | null;
      partner_deadline_at?: string | null;
      buyer_deadline_at?: string | null;
      partner_reply?: AnyRec | null;
      arbitration?: AnyRec | null;
      close_reason?: string | null;
      self_run: boolean;
      created_at: string;
      logs?: { from?: string | null; to: string; actor: string; note?: string | null; created_at: string }[];
    }

    // ---------------- 优惠券 ----------------
    interface CouponOption {
      coupon_no: string;
      name: string;
      bearer: string;
      valid_to?: string | null;
      usable: boolean;
      off_cents: number;
      reason?: string | null;
    }
    /** GET licenses/{id}/auto-renew；金额字段只给有财务权限的人 */
    interface AutoRenew {
      available: boolean;
      reason?: string | null;
      status: 'ON' | 'OFF' | 'NEEDS_CONSENT';
      remind_days: number;
      charge_days: number;
      max_attempts: number;
      remind_at?: string | null;
      charge_at?: string | null;
      consent_at?: string | null;
      current_max_cents?: number | null;
      current_pay_cents?: number | null;
      period_months?: number | null;
      agreed_max_cents?: number | null;
      runs?: { period_end: string; status: string; amount_cents: number; order_no?: string | null; attempts: number; next_try_at?: string | null; last_error?: string | null }[];
    }
    interface CouponCampaign {
      id: number;
      code?: string | null;
      kind: string;
      name: string;
      bearer?: string | null;
      starts_at?: string | null;
      ends_at?: string | null;
      status: string;
      rules?: AnyRec | null;
      claimed: number;
      limit?: number;
      claimable?: boolean;
      [k: string]: any;
    }

    interface Coupon {
      coupon_no: string;
      status: string;
      valid_from?: string | null;
      valid_to?: string | null;
      order_no?: string | null;
      off_cents: number;
      name: string;
      rules?: AnyRec | null;
    }

    // ---------------- 发现（MB） ----------------
    interface Category {
      id: number;
      name: string;
      icon?: string | null;
      product_count?: number;
      children?: Category[];
    }

    interface HomeData {
      features?: Record<string, boolean>;
      viewer?: { role?: string; finance?: boolean; [k: string]: any };
      banners?: { id: number | string; title: string; image?: string | null; link?: string | null; subtitle?: string | null }[];
      recommend?: ProductCard[];
      categories?: Category[];
      topics?: TopicBrief[];
      sections?: { key: string; title: string; items: ProductCard[] }[];
      bundles?: ProductCard[];
      partners?: { subject_id: number; name: string; logo?: string | null; tags?: string[]; rating?: number | null; products_count?: number }[];
      [k: string]: any;
    }

    interface TopicBrief {
      id: number;
      title: string;
      subtitle?: string | null;
      cover?: string | null;
    }

    interface Topic extends TopicBrief {
      body?: string | null;
      items: ProductCard[];
      sections?: { title: string; body?: string | null; items: ProductCard[] }[];
      [k: string]: any;
    }

    interface SearchQuery {
      q?: string;
      cat?: number | string;
      type?: string;
      pricing_mode?: string;
      free?: 0 | 1;
      installable?: 0 | 1;
      industry?: string;
      price_min?: number;
      price_max?: number;
      partner?: number | string;
      sort?: 'composite' | 'sales' | 'newest' | 'price_asc' | 'price_desc' | 'rating';
      page?: number;
      per_page?: number;
    }

    interface SearchResult extends Paged<ProductCard> {
      /** 零结果已记进需求热词 */
      miss?: boolean;
      facets?: AnyRec;
      [k: string]: any;
    }

    interface Review {
      id: number;
      rating: number;
      dims?: Record<string, number> | null;
      content: string;
      images?: string[] | null;
      company_label?: string | null;
      used_days?: number | null;
      industry?: string | null;
      reply?: string | null;
      append?: string | null;
      useful_count?: number;
      created_at: string;
      [k: string]: any;
    }

    interface ReviewList extends Paged<Review> {
      summary?: { rating: number | null; count: number; dims?: Record<string, number> } | null;
      can_review?: boolean;
    }

    interface Question {
      id: number;
      question: string;
      answers: { id: number; content: string; by_owner?: boolean; created_at: string }[];
      created_at: string;
      [k: string]: any;
    }

    type NotifyKind = 'PRODUCT_FAVORITE' | 'PARTNER_FOLLOW' | 'KEYWORD';

    interface NotifySub {
      id: number;
      kind: NotifyKind;
      target: string;
      title?: string | null;
      product?: ProductCard | null;
      hit_count?: number;
      created_at: string;
      [k: string]: any;
    }

    // ---------------- 服务与询价（MS2） ----------------
    interface Milestone {
      id: number;
      seq: number;
      name: string;
      amount_cents?: number | null;
      status: 'PENDING' | 'IN_PROGRESS' | 'SUBMITTED' | 'ACCEPTED' | 'REJECTED' | 'REFUNDED' | string;
      due_at?: string | null;
      submitted_at?: string | null;
      accepted_at?: string | null;
      auto_accept_at?: string | null;
      deliverables?: string | null;
      [k: string]: any;
    }

    interface ServiceTicket {
      id: number;
      ticket_no: string;
      order_no: string;
      line_no: number;
      product_title: string;
      partner_name?: string | null;
      status: string;
      delegation_id?: number | null;
      /** MS2 delegation_state 在 REQUESTED / DRAFT / DISABLED / FAILED（需要进企业但委托未生效）时为 true */
      scope_pending?: boolean;
      scheduled_at?: string | null;
      milestones: Milestone[];
      created_at: string;
      [k: string]: any;
    }

    interface QuoteOffer {
      id: number;
      partner_name?: string | null;
      price_cents: number;
      spec?: string | null;
      valid_until?: string | null;
      status: string;
      sku_id?: number | null;
      /** MS2 单份报价号（接受时用） */
      quote_no?: string;
      [k: string]: any;
    }

    interface QuoteRequest {
      id: number;
      quote_no?: string;
      title: string;
      requirement: string;
      product_code?: string | null;
      budget_cents?: number | null;
      expect_at?: string | null;
      status: string;
      offers?: QuoteOffer[];
      created_at: string;
      [k: string]: any;
    }

    /** 试装演示（MS2 Trial：沙箱只读演示，72 小时） */
    interface DemoTrial {
      id: number;
      product_code: string;
      status: 'PREPARING' | 'READY' | 'FAILED' | 'DESTROYED' | string;
      enter_url?: string | null;
      expires_at?: string | null;
      [k: string]: any;
    }

    // ---------------- 作品复用同意（C10） ----------------
    interface WorkConsent {
      work_id: number;
      title?: string | null;
      partner_name?: string | null;
      package_sha256?: string | null;
      summary?: AnyRec | null;
      objects?: { type: string; name: string }[];
      status?: string | null;
      decided_at?: string | null;
      [k: string]: any;
    }

    // ---------------- 系统列表装饰（MG MarketSystemAppsDecorator） ----------------
    interface SystemLicenseInfo {
      id: number;
      name: string;
      license_state?: LicenseState | null;
      license_mode?: InstallMode | null;
      market_product_id?: number | null;
      market_license_id?: number | null;
      license_expires_at?: string | null;
      license_group?: string | null;
      protect_design?: boolean;
    }
  }
}
