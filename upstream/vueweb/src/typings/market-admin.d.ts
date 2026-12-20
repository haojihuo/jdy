/**
 * 应用市场 · 平台端（MF2）前端类型。契约 product/15 §3（/api/v1/market/admin/**）、§7.7 双人、§8。
 * MA 已交付（categories/products/orders/licenses/after-sales/compensations/promo/reports/installer/dual-reviews），字段照其代码；
 * MB（reviews/price-rules/slots/topics/search/feedback/supervision/listing）、MS2（services/joint-bundles/quotes/promotions/applications/marketplace）
 * 按 M2 / M3 先写，回包都留 `[k: string]: any`。
 */
declare namespace Api {
  namespace MarketAdmin {
    type AnyRec = Record<string, any>;
    type Paged<T> = Api.MarketPartner.Paged<T>;

    interface Category {
      id: number;
      parent_id?: number | null;
      kind: 'FRONT' | 'BACK' | string;
      code: string;
      name: string;
      sort?: number | null;
      icon?: string | null;
      tax_code?: string | null;
      industry_tags?: any;
      admission?: any;
      status?: 'ACTIVE' | 'DISABLED' | string;
      [k: string]: any;
    }

    interface Tag {
      id: number;
      kind: 'INDUSTRY' | 'SCENE' | 'PROMISE' | string;
      name: string;
      sort?: number;
      [k: string]: any;
    }

    interface TaxCode {
      code: string;
      name: string;
      tax_rate_bp: number;
      goods_code?: string | null;
      [k: string]: any;
    }

    /** 双人审核（MA DualReview）：action 为后端字段，kind 是前端别名（= action） */
    interface DualReview {
      id: number;
      action?: string;
      kind: string;
      target_type?: string;
      target_id?: string;
      payload?: AnyRec | null;
      reason?: string | null;
      status: 'PENDING' | 'APPROVED' | 'REJECTED' | 'EXECUTED' | 'FAILED' | string;
      requested_by?: number;
      reviewed_by?: number | null;
      created_at?: string;
      [k: string]: any;
    }

    /** 审核工作台一项（MB） */
    interface ReviewTask {
      id: number;
      product_id: number;
      product_title?: string;
      product_type?: string;
      version_id?: number;
      version?: string;
      partner_id?: number | null;
      partner_name?: string | null;
      source_type?: string | null;
      is_major?: boolean | null;
      diff_score?: number | null;
      similarity?: number | null;
      stage?: string;
      status: string;
      sla_due_at?: string | null;
      submitted_at?: string | null;
      /** 详情才有 */
      stages?: Api.MarketPartner.ReviewStage[];
      machine_report?: Api.MarketPartner.ScanIssue[] | Record<string, Api.MarketPartner.ScanIssue[]> | null;
      smoke?: AnyRec | null;
      similar?: { product_id: number; title: string; score: number; owner?: string }[];
      pricing?: Api.MarketPartner.PricingValidateResp | null;
      consent?: AnyRec | null;
      product?: Api.MarketPartner.Product | null;
      [k: string]: any;
    }

    /** 定价规则（M2 §4.1） */
    interface PriceRule {
      id: number;
      code: string;
      name: string;
      version?: number;
      status: 'DRAFT' | 'PENDING_APPROVAL' | 'SCHEDULED' | 'ACTIVE' | 'RETIRED' | string;
      layer: 'L0' | 'L1' | 'L2' | 'L3' | 'L4' | 'L5' | 'L6' | 'LC' | string;
      scope: AnyRec;
      constraints: Record<string, { value: any; lock?: boolean; note?: string | null }>;
      priority?: number;
      effective_from?: string | null;
      effective_to?: string | null;
      grace_days_override?: number | null;
      created_by?: number | null;
      approved_by?: number | null;
      reason?: string | null;
      updated_at?: string | null;
      conflict?: boolean;
      [k: string]: any;
    }

    /** 字段注册表（M2 §4.2） */
    interface RuleField {
      code: string;
      group: string;
      label: string;
      type: 'set' | 'number' | 'cents' | 'bp' | 'pct' | 'bool' | 'enum' | 'struct' | 'range' | 'days' | string;
      merge?: 'O' | 'S' | 'G' | 'INTERSECT' | string;
      layers?: string[];
      options?: string[];
      unit?: string;
      phase?: string;
      [k: string]: any;
    }

    /** 首页坑位（MB mks_slots，一行 = 一个排期条目） */
    interface Slot {
      id: number;
      placement: 'BANNER' | 'RECOMMEND' | 'TOPIC' | string;
      title: string;
      image?: string | null;
      link?: string | null;
      product_id?: number | null;
      topic_id?: number | null;
      sort?: number;
      targeting?: AnyRec | null;
      is_promoted?: boolean;
      status: 'ACTIVE' | 'DISABLED' | string;
      starts_at?: string | null;
      ends_at?: string | null;
      [k: string]: any;
    }

    /** 专题（MB mks_topics）：summary / product_ids 是前端由 subtitle / items 换算的 */
    interface Topic {
      id: number;
      code?: string;
      title: string;
      subtitle?: string | null;
      items?: { kind: 'product' | 'partner' | 'text' | string; id?: number; text?: string }[];
      cover?: string | null;
      summary?: string | null;
      status?: string;
      product_ids?: number[];
      [k: string]: any;
    }

    interface Order {
      order_no: string;
      company_id: number;
      status: string;
      amount_cents?: number;
      payable_cents?: number;
      lines?: AnyRec[];
      created_at?: string;
      paid_at?: string | null;
      [k: string]: any;
    }

    interface License {
      id: number;
      company_id: number;
      product_id: number;
      product_title?: string;
      license_type: string;
      state: string;
      mode?: string;
      expires_at?: string | null;
      seats?: number | null;
      source?: string | null;
      [k: string]: any;
    }

    interface Compensation {
      id: number;
      comp_no?: string;
      order_no: string;
      amount_cents: number;
      status: string;
      reason?: string | null;
      [k: string]: any;
    }

    interface Campaign {
      id: number;
      kind: string;
      name: string;
      status: string;
      starts_at?: string | null;
      ends_at?: string | null;
      rules?: AnyRec | null;
      [k: string]: any;
    }

    interface InstallerTask {
      id: string;
      type?: string;
      kind?: string;
      lane?: string;
      company_id?: number;
      status: string;
      progress?: number;
      error?: string | null;
      created_at?: string;
      [k: string]: any;
    }

    interface SearchTerm {
      term: string;
      count: number;
      zero_result?: boolean;
      ctr?: number | null;
      last_at?: string | null;
      [k: string]: any;
    }

    interface Synonym {
      id?: number;
      words: string[];
      [k: string]: any;
    }

    interface SupervisionRow {
      partner_id: number;
      partner_name?: string;
      on_sale?: number;
      gmv_cents?: number;
      quality_refund_rate?: number | null;
      install_fail_rate?: number | null;
      score?: number | null;
      complaints?: number;
      violations?: number;
      risk_level?: string | null;
      [k: string]: any;
    }

    interface RadarItem {
      id: number;
      kind: 'PRICE_ANOMALY' | 'SIMILARITY' | 'RELATED_TRADE' | 'OFF_PLATFORM' | 'PLAGIARISM_REPORT' | string;
      partner_id?: number;
      partner_name?: string;
      product_id?: number | null;
      product_title?: string | null;
      level?: string;
      detail?: string | null;
      status?: string;
      suggestion?: string | null;
      created_at?: string;
      [k: string]: any;
    }
  }
}
