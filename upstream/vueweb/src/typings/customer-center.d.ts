/**
 * 平台后台「客户中心」（W5 前端）的数据形状。
 *
 * 以 W2 的 C0 契约为准：product/admin-handoff/C0-customer-stats契约.md §4（custops 对网关 API）+ §3（各区块 data = 各服务 inventory / 批量条目）。
 * 方案依据 product/21 §2、product/admin-plan/A2 §3.1/§3.2/§3.3。契约写不到或有出入的地方记在 product/admin-handoff/W5.md。
 * 兼容原则（C0 开头）：多给字段不报错、少给字段按 null 处理；页面对 null 一律显示「—」。
 *
 * 路径：网关 /api/v1/platform/customer-center/* → custops-service。返回 {code:'OK', message, data}。
 * 隐私（契约 D4）：custops 不返回手机号；成员页签的手机号来自上游 accounts 接口，前端一律再脱敏为 138****1234。
 * 时间：ISO 8601 带 +08:00；金额：分（_cents）；容量：MB（_mb）；null = 这次取不到（0 = 确实没有）。
 */
declare namespace Api {
  namespace CustomerCenter {
    interface Envelope<T> {
      code: string | number;
      message?: string;
      data: T;
    }

    // ---------------- 枚举（C0 §4.3 / §4.4，全部小写） ----------------

    type SubStatus = 'trial' | 'active' | 'grace' | 'expired' | 'frozen' | 'none';
    type CompanyStatus = 'active' | 'suspended' | 'cancelled';
    type Source = 'natural' | 'partner' | 'bridge' | 'market' | 'platform';
    type Activity = 'active' | 'low' | 'dormant' | 'lost' | 'unknown';
    type Level3 = 'high' | 'medium' | 'low';
    type HealthColor = 'green' | 'yellow' | 'red' | 'gray';
    type CertStatus = 'none' | 'pending' | 'approved' | 'rejected';
    type HiddenKind = 'platform' | 'sandbox' | 'bridge';

    interface Tag {
      id: number;
      name: string;
      color?: string | null;
    }

    // ---------------- 列表（C0 §4.3 / §4.4） ----------------

    /** 快照一行（列表、概况的 snapshot 区块共用） */
    interface CustomerRow {
      company_id: number;
      name: string;
      code?: string | null;
      company_status: CompanyStatus | string;
      registered_at: string | null;
      cert_status?: CertStatus | string | null;
      industry?: string | null;
      region?: string | null;
      edition_code: string | null;
      edition_name: string | null;
      cycle: string | null;
      sub_status: SubStatus | string;
      is_trial?: boolean;
      is_paid?: boolean;
      expires_at: string | null;
      days_left: number | null;
      wallet_balance_cents: number | null;
      overage_pending_cents?: number | null;
      members_total: number | null;
      members_active_30d: number | null;
      active_days_30d: number | null;
      last_active_at: string | null;
      systems: number | null;
      forms_total: number | null;
      records_total: number | null;
      ai_points_month: number | null;
      storage_mb: number | null;
      licenses_active?: number | null;
      complaints_open?: number | null;
      source: Source | string | null;
      subject_id?: number | null;
      subject_name?: string | null;
      activity: Activity | string | null;
      activity_score?: number | null;
      health_score: number | null;
      health_color?: HealthColor | string | null;
      risk: Level3 | string | null;
      potential?: Level3 | string | null;
      risk_reasons: string[];
      tags: Tag[];
      follower_names: string[];
      hidden_kind?: HiddenKind | string | null;
      data_gaps?: string[];
      snapshot_at?: string | null;
      /** X3：五个子分（活跃 A / 使用深度 U / 搭建 B / 付费 P / 体验 E，0–100）与算分用的规则版本；老快照为 null */
      score_parts?: ScoreParts | null;
      rules_version?: number | null;
    }

    // ---------------- X3：评分子分、健康度趋势、评分规则 ----------------

    type ScorePartKey = 'A' | 'U' | 'B' | 'P' | 'E';
    type ScoreParts = Partial<Record<ScorePartKey, number | null>>;

    /** 标签色：custops cs_tags.color 的取值 */
    type TagColor = 'default' | 'primary' | 'success' | 'warning' | 'error' | 'info';

    /** GET /tags 的条目 */
    interface TagItem extends Tag {
      customers?: number;
    }

    /** GET /customers/{id}/health-trend（cs_health_daily，按日升序） */
    interface HealthTrendPoint {
      date: string;
      rules_version: number;
      health_score: number | null;
      health_color: HealthColor | string | null;
      activity: Activity | string | null;
      activity_score: number | null;
      risk: Level3 | string | null;
      potential: Level3 | string | null;
      risk_reasons: string[];
      parts: ScoreParts | null;
    }

    interface HealthTrend {
      company_id?: number;
      days?: number;
      items: HealthTrendPoint[];
    }

    /** 规则参数说明（GET /score-rules 的 schema） */
    interface RuleSchemaItem {
      key: string;
      label: string;
      group: string;
      min: number;
      max: number;
      step: number;
      type: 'int' | 'float' | string;
      hint: string;
    }

    type RuleConfig = Record<string, Record<string, number>>;

    interface RuleVersion {
      version: number;
      name: string;
      note: string | null;
      status: 'active' | 'retired' | string;
      source: 'seed' | 'change' | 'rollback' | string;
      change_id: number | null;
      created_by: number;
      approved_by: number;
      activated_at: string | null;
      retired_at: string | null;
      config?: RuleConfig;
      diff_from_previous?: RuleDiffItem[];
    }

    interface RuleDiffItem {
      key: string;
      label: string;
      group?: string;
      before: number | null;
      after: number | null;
    }

    /** 试算分布：各档人数 + 平均健康分 */
    interface RuleDistribution {
      health_color: Record<string, number>;
      risk: Record<string, number>;
      potential: Record<string, number>;
      activity: Record<string, number>;
      health_avg: number | null;
    }

    interface RuleSampleScores {
      health_score: number | null;
      health_color: string | null;
      activity: string | null;
      activity_score: number | null;
      risk: string | null;
      potential: string | null;
    }

    /** 试算：新旧分布对比（只统计默认可见的企业），变化最大的前 20 家样本 */
    interface RulePreview {
      total: number;
      changed: number;
      before: RuleDistribution;
      after: RuleDistribution;
      samples?: { company_id: number; name?: string | null; before: RuleSampleScores; after: RuleSampleScores }[];
      computed_at?: string;
    }

    interface ScoreRulesIndex {
      active: RuleVersion & { config: RuleConfig };
      schema: RuleSchemaItem[];
      defaults: RuleConfig;
      versions: RuleVersion[];
      pending: unknown | null;
      snapshot_companies: number;
      rescore_limit: number;
    }

    interface RulePreviewResult {
      config: RuleConfig;
      items: RuleDiffItem[];
      base_version: number;
      preview: RulePreview | null;
    }

    /** GET /customers 的 query（多选项用逗号拼） */
    interface ListQuery {
      page?: number;
      page_size?: number;
      keyword?: string;
      edition?: string;
      sub_status?: string;
      company_status?: string;
      source?: string;
      subject_id?: number;
      activity?: string;
      expire_within?: number;
      health_min?: number;
      health_max?: number;
      risk?: string;
      tag_id?: string;
      registered_from?: string;
      registered_to?: string;
      cert_status?: string;
      /** 元（后端换算分；比较 cash + gift） */
      wallet_min?: number;
      wallet_max?: number;
      has_apps?: 0 | 1;
      has_open_complaints?: 0 | 1;
      industry?: string;
      region?: string;
      include_hidden?: 0 | 1;
      sort?: string;
      order?: 'asc' | 'desc';
    }

    interface Paged<T> {
      items: T[];
      total: number;
      page?: number;
      page_size?: number;
      snapshot_date?: string | null;
      snapshot_at?: string | null;
    }

    /** GET /stats（C0 §4.8） */
    interface Stats {
      total: number;
      new_this_month: number;
      paid: number;
      trial: number;
      expiring_30d: number;
      high_risk: number;
      dormant: number;
      snapshot_date?: string | null;
    }

    /** GET /filters（C0 §4.9） */
    interface Filters {
      editions: { code: string; name: string }[];
      subjects: { id: number; name: string }[];
      tags: Tag[];
      industries: string[];
      regions: string[];
    }

    // ---------------- 详情：页签与区块（C0 §4.5） ----------------

    /** 前端 11 个页签（product/21 §2）。usage 并入 billing；followup 并入 overview；logs = 跳日志中心；platform-ops = custops tabs/logs */
    type TabKey =
      | 'overview'
      | 'members'
      | 'billing'
      | 'apps'
      | 'build'
      | 'ai'
      | 'storage'
      | 'partner'
      | 'tickets'
      | 'logs'
      | 'platform-ops';

    /** custops 的 tab 参数（C0 §4.5 表） */
    type RemoteTab = 'members' | 'billing' | 'usage' | 'apps' | 'build' | 'ai' | 'storage' | 'partner' | 'tickets' | 'followup' | 'logs';

    type SectionStatus = 'ok' | 'timeout' | 'error' | 'circuit_open' | 'not_configured';

    interface Section<T = unknown> {
      status: SectionStatus | string;
      data: T | null;
      message?: string | null;
      fetched_at?: string | null;
    }

    interface TabEnvelope {
      company_id: number;
      tab: string;
      partial?: boolean;
      sections: Record<string, Section>;
    }

    // ---------------- 各区块 data（C0 §3；只列前端用到的键，其余照收不报错） ----------------

    /** company 主数据（§3.1 名单项） */
    interface CompanyMaster {
      id: number;
      name: string;
      code?: string | null;
      status: string;
      registered_at: string | null;
      provision_status?: string | null;
      cert_status?: string | null;
      industry?: string | null;
      region?: string | null;
      follower_names?: string[];
    }

    /** company 批量条目（§3.1） */
    interface CompanyStats {
      exists?: boolean;
      tenant_db?: boolean;
      systems: number | null;
      columns_total?: number | null;
      columns_by_type?: Partial<Record<'group' | 'form' | 'flow_form' | 'dashboard' | 'aggregate' | 'custom_page' | 'other', number>> | null;
      members: number | null;
      admins: number | null;
      depts: number | null;
      dashboards?: number | null;
      aggregates?: number | null;
      qr_codes?: number | null;
      msg_tasks?: number | null;
      tenant_db_mb?: number | null;
      owner_user_id?: number | null;
      max_employees?: number | null;
    }

    interface CompanyColumn {
      id: number;
      parent_id: number;
      name: string;
      node_type: string;
      sort?: number;
      updated_at?: string | null;
    }

    interface CompanyInventory {
      summary?: CompanyStats;
      systems: { id: number; name: string; sort?: number; updated_at?: string | null; columns: CompanyColumn[] }[];
      counts?: { qr_codes?: number | null; msg_tasks?: number | null };
      truncated?: boolean;
    }

    interface UsersInventory {
      summary?: {
        memberships?: number | null;
        members_active?: number | null;
        members_frozen?: number | null;
        last_entered_at?: string | null;
        last_login_at?: string | null;
        owner_user_id?: number | null;
      };
      members: { user_id: number; member_status: string; is_owner: boolean | number; joined_at: string | null; last_entered_at: string | null }[];
      truncated?: boolean;
    }

    /** 上游 GET /api/v1/platform/customers/{id}/accounts（仅平台超管；mobile 是原值 → 前端必须脱敏） */
    interface UpstreamAccounts {
      company_id: number;
      company_name?: string;
      summary?: { total: number; super_admin_count: number; admin_count: number; employee_count: number };
      items: {
        iam_user_id?: number;
        user_id: number;
        display_name: string | null;
        mobile: string | null;
        wechat_bound?: boolean;
        permission_level: string;
        is_creator?: boolean;
      }[];
    }

    interface FormsInventory {
      summary?: { forms_total?: number | null; records_total?: number | null; records_30d?: number | null; last_record_at?: string | null; mongo_mb?: number | null };
      columns: Record<string, { records?: number | null; records_30d?: number | null; versions?: number | null; last_record_at?: string | null; updated_at?: string | null }>;
    }

    interface WorkflowInventory {
      summary?: { flows?: number | null; instances_total?: number | null; instances_30d?: number | null; todo_open?: number | null };
      columns: Record<string, { flows?: number | null; instances?: number | null; instances_30d?: number | null; flow_updated_at?: string | null }>;
    }

    interface PrintInventory {
      summary?: { templates?: number | null };
      templates: { id: number | string; name: string; system_id?: number | null; column_id?: number | null; updated_at?: string | null }[];
    }

    interface DfInventory {
      summary?: Record<string, number | null>;
      flows: {
        id: number | string;
        name: string;
        status?: string | null;
        published: boolean;
        scheduled: boolean;
        runs_30d: number | null;
        runs_failed_30d: number | null;
        last_run_at?: string | null;
        updated_at?: string | null;
      }[];
    }

    interface BillingStats {
      edition_code: string | null;
      edition_name: string | null;
      cycle: string | null;
      sub_status: string;
      is_trial?: boolean;
      is_paid?: boolean;
      expires_at: string | null;
      grace_ends_at?: string | null;
      wallet_cash_cents: number | null;
      wallet_gift_cents: number | null;
      wallet_frozen_cents?: number | null;
      overage_pending_cents?: number | null;
      ai_points_month?: number | null;
      ai_points_limit?: number | null;
      paid_12m_cents?: number | null;
      quota_max_ratio?: number | null;
    }

    interface BillingInventory {
      summary?: BillingStats;
      meters: { meter_key: string; name: string; used: number | null; limit: number | null; overage?: number | null }[];
      usage_trend: { month: string; ai_points?: number | null; max_records?: number | null; storage_mb?: number | null }[];
      packs: { id: number | string; name: string; remaining: number | null; expires_at: string | null }[];
    }

    /** billing admin 订单 / 流水（W3 新增，网关已有 /api/v1/billing/admin/*；形状未在 C0 写死，前端宽松读取） */
    interface BillingOrder {
      id?: number | string;
      order_no?: string | null;
      kind?: string | null;
      type?: string | null;
      status?: string | null;
      amount_cents?: number | null;
      created_at?: string | null;
      paid_at?: string | null;
    }

    interface BillingLedgerRow {
      id?: number | string;
      created_at?: string | null;
      at?: string | null;
      kind?: string | null;
      type?: string | null;
      amount_cents?: number | null;
      balance_cents?: number | null;
      memo?: string | null;
      remark?: string | null;
    }

    interface PartnerInventory {
      summary?: {
        source?: string | null;
        subject_id?: number | null;
        subject_name?: string | null;
        active_days_30d?: number | null;
        active_days_prev_30d?: number | null;
        dau?: number | null;
        wau?: number | null;
        mau?: number | null;
        last_active_day?: string | null;
        complaints_open?: number | null;
        complaints_open_high?: number | null;
        delegations_active?: number | null;
        sandboxes?: number | null;
      };
      binding: { subject_id: number; subject_name: string | null; source: string; status: string; bound_at: string | null; effective_at?: string | null } | null;
      binding_changes: { id: number; action: string; from_subject_id: number | null; to_subject_id: number | null; status: string; created_at: string }[];
      delegations: { id: number; partner_subject_id?: number; partner_name: string | null; status: string; scope: string | null; started_at: string | null; ended_at: string | null }[];
      complaints: { id: number; status: string; severity: string; created_at: string }[];
      active_trend_30d: { day: string; users: number }[];
    }

    interface MarketInventory {
      summary?: { licenses?: number | null; licenses_active?: number | null; orders?: number | null; orders_paid_cents?: number | null; after_sales_open?: number | null };
      licenses: { id: number; product_code?: string | null; product_name: string | null; state: string; expires_at: string | null; seats?: number | null }[];
      orders: { id: number; order_no: string; status: string; amount_cents: number | null; created_at: string }[];
      after_sales: { id: number; status: string; created_at: string }[];
    }

    interface InstallerInventory {
      summary?: { installations?: number | null; installations_active?: number | null; tasks_failed_90d?: number | null; residuals?: number | null };
      installations: {
        id: number;
        product_code: string | null;
        version: string | null;
        system_id: number | null;
        mode: string | null;
        status: string;
        sandbox?: boolean;
        demo?: boolean;
        readonly?: boolean;
        updated_at: string | null;
      }[];
      tasks: { id: number; type: string; status: string; created_at: string; finished_at: string | null }[];
    }

    interface AiInventory {
      summary?: {
        points_month?: number | null;
        calls_month?: number | null;
        failed_month?: number | null;
        gen_sessions?: number | null;
        insight_sessions?: number | null;
        tools?: number | null;
        tool_runs_30d?: number | null;
      };
      by_scene: { scene: string; calls: number; points: number; failed: number }[];
      by_model: { model: string; calls: number; points: number; tokens?: number | null }[];
      top_users: { user_id: number; points: number }[];
      gen_sessions: { id: number | string; status: string; created_at: string; duration_s: number | null }[];
      tools: { id: number | string; name: string; status?: string | null; visibility?: string | null; runs_30d: number | null }[];
    }

    interface PageInventory {
      summary?: { pages?: number | null; pages_published?: number | null };
      pages: { id: number | string; title: string; status: string; published_at?: string | null; updated_at?: string | null; versions?: number | null }[];
    }

    interface SurveyInventory {
      summary?: { surveys?: number | null; surveys_published?: number | null; responses?: number | null; responses_30d?: number | null };
      surveys: { id: number | string; title: string; status: string; responses: number | null; updated_at?: string | null }[];
    }

    interface DocgenInventory {
      summary?: { rules?: number | null; rules_enabled?: number | null; jobs_30d?: number | null; jobs_failed_30d?: number | null };
      rules: { id: number | string; name: string; enabled: boolean; source_column_id?: number | null; target_column_id?: number | null; updated_at?: string | null }[];
    }

    /** 平台操作审计（tabs/logs 的 audit 区块） */
    interface AuditItem {
      at: string;
      actor_user_id?: number | null;
      actor_name?: string | null;
      action: string;
      target?: string | null;
      result: string;
    }

    // ---------------- 只读定义（C0 §1.3 / §4.6） ----------------

    /** 前端统一的定义种类 → custops service/kind（customer-center-utils DEFINITION_ROUTE） */
    type DefinitionKind = 'form' | 'flow' | 'print' | 'page' | 'dashboard' | 'aggregate' | 'df';

    interface DefinitionRef {
      kind: DefinitionKind;
      id: string | number;
      name?: string;
      /** 打印模板按系统分表编号，多系统撞号时要带上（W3 遗留 2） */
      systemId?: number | null;
    }

    interface Definition {
      service: string;
      company_id: number;
      kind: string;
      id: string | number;
      name: string;
      updated_at?: string | null;
      definition: unknown;
    }

    /** 前端统一的「取数结果」：available=false → 页签 / 查看器显示「暂不可用」 */
    interface Result<T> {
      available: boolean;
      reason?: string | null;
      data: T | null;
    }
  }
}
