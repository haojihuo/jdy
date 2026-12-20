/**
 * 应用市场 · 伙伴端（MF2）前端类型。
 * 契约：product/15-应用市场研发契约.md §3（/api/v1/market/partner/**）、§8；需求 product/market-design/M2。
 * 后端：MA（sales、after-sales，已交付）、MB（sources/works/products/builds/versions/bundles/pricing/reviews/hot-terms/stats，第 2 波并行开发）、
 * MS2（service-orders/joint-bundles/quotes/promotions/apply/marketplace，第 2 波并行开发）。
 * MB / MS2 尚未交付，字段按 M2 / M3 §9.2 先写；每个接口回包都留 `[k: string]: any`，字段名有出入时在 service/api/market-partner.ts 兜底。
 */
declare namespace Api {
  namespace MarketPartner {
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

    type ProductType = 'APP_SYSTEM' | 'TEMPLATE' | 'AI_TOOL' | 'BUNDLE' | 'SERVICE' | 'ADDON';
    type BundleKind = 'SAME_OWNER' | 'CURATED' | 'JOINT' | 'SOLUTION' | 'ADD_ON';
    type PricingMode = 'FREE' | 'ONE_TIME' | 'SUBSCRIPTION' | 'PER_SEAT' | 'FIXED_SERVICE' | 'PER_MANDAY' | 'MILESTONE' | 'QUOTE';
    type SourceType = 'own_system' | 'sandbox_work' | 'ai_generated' | 'derived' | 'ai_tool' | 'delegation_work';

    /** 可打包来源（GET /partner/sources） */
    interface Source {
      source_type: SourceType | string;
      source_id: string | number;
      name: string;
      kind?: string;
      /** 沙箱作品：客户同意状态（MZ8：reuse_grant + 包哈希同意） */
      reuse_grant?: 'none' | 'generic_only' | 'full' | string | null;
      consent_status?: 'NONE' | 'PENDING' | 'AGREED' | 'REJECTED' | 'EXPIRED' | string | null;
      ai_generated?: boolean;
      updated_at?: string | null;
      [k: string]: any;
    }

    /** 作品（作品库一行；作品 = 来源 + 最近一次打包 + 关联商品） */
    interface Work {
      id: number;
      name: string;
      source_type: string;
      source_id?: string | number | null;
      source_name?: string | null;
      product_id?: number | null;
      product_code?: string | null;
      product_status?: string | null;
      last_build_id?: number | null;
      last_build_status?: string | null;
      last_version?: string | null;
      ip_consent_ref?: string | null;
      /** MKI：委托来源作品在 partner 的作品 id（请求客户同意用） */
      work_id?: number | null;
      updated_at?: string | null;
      [k: string]: any;
    }

    /** 扫描报告的一条（kit Report / LeakScanner / PiiScanner / ContentScanner 统一形状） */
    interface ScanIssue {
      level: 'error' | 'warning' | 'info' | string;
      code: string;
      msg?: string;
      /** 对象逻辑键，如 form:xx、print:xx、qr:12 */
      ref?: string | null;
      /** JSON 路径 */
      path?: string | null;
      /** 泄漏扫描：命中的文件 / 值 / 类型 */
      file?: string | null;
      value?: string | null;
      what?: string | null;
      /** 所属闸门 G1–G8 */
      gate?: string | null;
      [k: string]: any;
    }

    /** 打包任务与报告（GET /partner/builds/{id}） */
    interface Build {
      id: number;
      product_id?: number | null;
      status: 'QUEUED' | 'RUNNING' | 'SUCCEEDED' | 'FAILED' | 'DONE' | string;
      progress?: number | null;
      package_sha256?: string | null;
      size_bytes?: number | null;
      inventory?: AnyRec | null;
      report?: ScanIssue[] | { items?: ScanIssue[] } | null;
      /** 按闸门分组的报告：{ lint:[], leak:[], pii:[], content:[] } */
      reports?: Record<string, ScanIssue[]> | null;
      error?: string | null;
      created_at?: string | null;
      finished_at?: string | null;
      [k: string]: any;
    }

    interface Sku {
      id: number;
      product_id?: number;
      sku_code?: string | null;
      name?: string | null;
      pricing_mode: PricingMode | string;
      install_mode?: 'COPY' | 'MANAGED' | string | null;
      list_price_cents: number;
      period_months?: number | null;
      seats?: number | null;
      edition?: string | null;
      update_months?: number | null;
      trial_days?: number | null;
      milestones?: AnyRec[] | null;
      status?: string | null;
      promo?: Promo | null;
      [k: string]: any;
    }

    interface Promo {
      id?: number;
      sku_id?: number;
      price_cents: number;
      from: string;
      to: string;
      status?: string;
      [k: string]: any;
    }

    interface Version {
      id: number;
      product_id?: number;
      version: string;
      edition?: string | null;
      review_status: string;
      is_major?: boolean | null;
      diff_score?: number | null;
      changelog?: string | null;
      build_id?: number | null;
      package_sha256?: string | null;
      released_at?: string | null;
      created_at?: string | null;
      /** 审核各阶段（机审 → 冒烟 → 升级演练 → 查重 → 人审 → 签名） */
      stages?: ReviewStage[] | null;
      reject_reason?: string | null;
      reject_locate?: AnyRec[] | null;
      [k: string]: any;
    }

    interface ReviewStage {
      key: string;
      name?: string;
      status: 'PENDING' | 'RUNNING' | 'PASSED' | 'FAILED' | 'SKIPPED' | string;
      started_at?: string | null;
      finished_at?: string | null;
      issues?: ScanIssue[] | null;
      log?: string | null;
      [k: string]: any;
    }

    interface Product {
      id: number;
      code: string;
      title: string;
      subtitle?: string | null;
      icon?: string | null;
      product_type: ProductType | string;
      template_subtype?: string | null;
      bundle_kind?: BundleKind | string | null;
      service_kind?: string | null;
      status: string;
      price_status?: 'OK' | 'NEEDS_ADJUST' | string | null;
      price_adjust_deadline?: string | null;
      install_mode?: string | null;
      ai_generated?: boolean | null;
      source_type?: string | null;
      listing_role_id?: number | null;
      back_category_id?: number | null;
      category_ids?: number[];
      tag_ids?: number[];
      description?: string | null;
      media?: AnyRec | null;
      meta?: AnyRec | null;
      after_sale_days?: number | null;
      allow_curated?: boolean | null;
      curated_floor_cents?: number | null;
      allow_joint?: boolean | null;
      on_sale_from?: string | null;
      on_sale_to?: string | null;
      min_price_cents?: number | null;
      sales_90d?: number | null;
      rating?: number | null;
      refund_rate?: number | null;
      install_success_rate?: number | null;
      skus?: Sku[];
      versions?: Version[];
      bundle_items?: BundleItem[];
      updated_at?: string | null;
      [k: string]: any;
    }

    interface BundleItem {
      child_product_id: number;
      child_sku_id: number;
      title?: string;
      owner_partner_id?: number | null;
      list_price_cents?: number | null;
      alloc_bp?: number | null;
      sort?: number | null;
      [k: string]: any;
    }

    /** 组合硬线试算（MA bundleCheck / MB bundles/{id}/check） */
    interface BundleCheck {
      ok: boolean;
      sum_list_cents?: number;
      floor_cents?: number;
      max_discount_pct?: number;
      errors?: { code: string; msg?: string; [k: string]: any }[];
      allocations?: AnyRec[];
      [k: string]: any;
    }

    /** 联合组合协议（M2 §3.2） */
    interface JointBundle {
      id: number;
      /** MKI：协议号（后端按它寻址）、组合商品 id 与状态 */
      no?: string;
      bundle_product_id?: number;
      product_status?: string | null;
      bundle_id?: number | null;
      title: string;
      initiator_partner_id?: number;
      initiator_name?: string | null;
      is_initiator?: boolean;
      version?: number;
      status: 'DRAFT' | 'PENDING_CONSENT' | 'ACTIVE' | 'SUSPENDED' | 'TERMINATED' | 'PAUSED' | string;
      bundle_price_cents?: number | null;
      parties: {
        partner_id: number;
        partner_name?: string;
        child_product_ids?: number[];
        children?: BundleItem[];
        share_bp: number;
        min_net_cents?: number | null;
        consent_at?: string | null;
        consent_by?: number | null;
        [k: string]: any;
      }[];
      paused_until?: string | null;
      [k: string]: any;
    }

    /** 定价校验（M2 §4.4） */
    interface PricingValidateReq {
      product_id?: number | null;
      listing_role_id?: number | null;
      product_type?: string;
      category_id?: number | null;
      sku: { pricing_mode: string; price_cents: number; [k: string]: any };
      promo?: { price_cents: number; from: string; to: string } | null;
      bundle?: AnyRec | null;
    }

    interface PricingIssue {
      code: string;
      field?: string;
      msg?: string;
      [k: string]: any;
    }

    interface TraceRow {
      field: string;
      value: any;
      rule?: string | null;
      layer?: string | null;
      locked?: boolean;
      tightened_by?: string | null;
      [k: string]: any;
    }

    interface PricingValidateResp {
      ok: boolean;
      errors: PricingIssue[];
      warnings: PricingIssue[];
      allowed: {
        pricing_modes?: string[];
        price_range_cents?: [number, number] | number[];
        suggested_cents?: number | null;
        suggested_basis?: string | null;
        promo_floor_cents?: number | null;
        discount_max_pct?: number | null;
        [k: string]: any;
      };
      fee?: {
        base_bp?: number;
        ladder_bp?: number;
        rating_bp?: number;
        campaign_bp?: number;
        final_bp: number;
        explain?: string;
        [k: string]: any;
      };
      net?: {
        list_net_cents?: number;
        promo_net_cents?: number | null;
        retention_cents?: number;
        change_quota?: { used_30d: number; max_30d: number; next_allowed_at?: string | null };
        [k: string]: any;
      };
      trace?: TraceRow[];
      [k: string]: any;
    }

    /** 我的定价规则（以可读文字列出对我生效的全部字段） */
    interface PolicyField {
      field: string;
      label?: string;
      group?: string;
      value: any;
      text?: string;
      layer?: string | null;
      rule?: string | null;
      locked?: boolean;
      [k: string]: any;
    }

    interface PriceReference {
      category_id?: number | null;
      sample_size: number;
      p25_cents?: number | null;
      p50_cents?: number | null;
      p75_cents?: number | null;
      buckets?: { from_cents: number; to_cents: number; count: number }[];
      [k: string]: any;
    }

    interface Review {
      id: number;
      product_id: number;
      product_title?: string;
      rating: number;
      content?: string | null;
      buyer_label?: string | null;
      reply?: string | null;
      replied_at?: string | null;
      append?: string | null;
      append_reply?: string | null;
      appeal_status?: string | null;
      hidden?: boolean;
      created_at?: string | null;
      [k: string]: any;
    }

    interface Question {
      id: number;
      product_id: number;
      product_title?: string;
      question: string;
      answer?: string | null;
      answered_at?: string | null;
      due_at?: string | null;
      created_at?: string | null;
      [k: string]: any;
    }

    /** 销售订单行（MA PartnerSalesController::shape，买家脱敏） */
    interface SaleLine {
      order_no: string;
      line_no: number;
      product_id?: number;
      product_title?: string;
      sku_name?: string | null;
      qty?: number;
      amount_cents?: number;
      alloc_cents?: number;
      status?: string;
      fulfill_type?: string;
      buyer_industry?: string | null;
      buyer_scale?: string | null;
      buyer_region?: string | null;
      /** 买家的脱敏代号 */
      buyer_ref?: string | null;
      paid_at?: string | null;
      delivered_at?: string | null;
      [k: string]: any;
    }

    interface AfterSale {
      id: number;
      as_no?: string;
      order_no: string;
      kind: string;
      status: string;
      reason?: string | null;
      amount_cents?: number | null;
      deadline_at?: string | null;
      created_at?: string | null;
      events?: AnyRec[];
      lines?: AnyRec[];
      [k: string]: any;
    }

    /** 服务工单（MS2） */
    interface ServiceOrder {
      id: number;
      /** MKI：业务单号（后端按它寻址） */
      no?: string;
      order_no?: string;
      line_no?: number;
      product_title?: string;
      status: string;
      accept_due_at?: string | null;
      delegation_id?: number | null;
      milestones?: Milestone[];
      pricing_mode?: string | null;
      buyer_label?: string | null;
      created_at?: string | null;
      [k: string]: any;
    }

    interface Milestone {
      no: number;
      name: string;
      pct?: number | null;
      amount_cents?: number | null;
      status: string;
      submitted_at?: string | null;
      accepted_at?: string | null;
      auto_accept_at?: string | null;
      reject_reason?: string | null;
      [k: string]: any;
    }

    interface Quote {
      id: number;
      /** MKI：业务单号（后端按它寻址） */
      no?: string;
      quote_no?: string;
      title?: string;
      requirement?: string | null;
      budget_cents?: number | null;
      status: string;
      offer_cents?: number | null;
      offer_note?: string | null;
      valid_until?: string | null;
      buyer_label?: string | null;
      product_id?: number | null;
      created_at?: string | null;
      [k: string]: any;
    }

    interface PromotionSlot {
      code: string;
      name: string;
      position?: string | null;
      price_cents_per_day?: number | null;
      max_per_page?: number | null;
      available_dates?: string[];
      [k: string]: any;
    }

    interface Promotion {
      id: number;
      /** MKI：业务单号（后端按它寻址） */
      no?: string;
      slot_code: string;
      slot_name?: string;
      product_id: number;
      product_title?: string;
      from: string;
      to: string;
      amount_cents?: number;
      status: string;
      order_no?: string | null;
      impressions?: number;
      clicks?: number;
      orders?: number;
      reject_reason?: string | null;
      [k: string]: any;
    }

    /** 自助申请上架（MS2 SelfApply） */
    interface Application {
      id?: number;
      status: 'NONE' | 'DRAFT' | 'SUBMITTED' | 'APPROVED' | 'REJECTED' | 'WHITELISTED' | string;
      category_ids?: number[];
      product_types?: string[];
      intro?: string | null;
      cases?: AnyRec[] | null;
      reject_reason?: string | null;
      gates?: { key: string; label?: string; passed: boolean; detail?: string | null; fix_url?: string | null }[];
      submitted_at?: string | null;
      [k: string]: any;
    }

    /** 伙伴市场概况：配额、闸门、开关（GET /partner/stats?scope=overview） */
    interface Overview {
      listings_used?: number;
      listings_limit?: number | null;
      bundles_used?: number;
      bundles_limit?: number | null;
      joint_used?: number;
      joint_limit?: number | null;
      /** F3：总开关 MARKET_PARTNER_LISTING_ENABLED；false = 平台暂未开放服务商上架（写接口一律 403 FEATURE_DISABLED） */
      listing_enabled?: boolean;
      whitelisted?: boolean;
      gate_reason?: string | null;
      listing_roles?: { id: number; name: string }[];
      team_roles?: string[];
      /** MKI：伙伴主体 id（联合组合判断牵头方）与资格条件（申请上架页） */
      subject_id?: number;
      gates?: { key: string; label?: string; passed: boolean; detail?: string | null; fix_url?: string | null }[];
      [k: string]: any;
    }
  }
}
