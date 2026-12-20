/**
 * 合作伙伴「评分、标签、评价、投诉、违约账单」接口类型（E 包；契约 product/13 §3、P4 §8.3）。
 *
 * 路径前缀（网关原样转发到 partner-service）：
 *   企业端 / 伙伴端：/api/v1/partner/score/**
 *   平台端：        /api/v1/partner/admin/score/**（网关要求平台管理员）
 * 返回统一 {code, message, data}，code = 'OK' 才算成功；金额一律「分」。
 * 企业端看不到数字分（Z13）：Reputation 里没有 total / band。
 */
declare namespace Api {
  namespace PartnerScore {
    interface Envelope<T> {
      code: string;
      message?: string;
      data: T;
    }

    interface Paged<T> {
      items: T[];
      total: number;
      page: number;
      per_page: number;
    }

    type Band = 'S' | 'A' | 'B' | 'C' | 'D';
    type RuleMode = 'AUTO' | 'CONFIRM' | 'NOTIFY_ONLY';
    type ScoreEventStatus = 'ACTIVE' | 'APPEALING' | 'REVOKED' | 'PENDING_APPROVAL';
    type ComplaintType =
      | 'SLOW_RESPONSE'
      | 'DELIVERY_OVERDUE'
      | 'QUALITY'
      | 'ATTITUDE'
      | 'OVERCHARGE'
      | 'DIVERSION'
      | 'DATA_ABUSE'
      | 'FALSE_CLAIM'
      | 'OTHER';
    type Severity = 'MINOR' | 'GENERAL' | 'SEVERE';
    type ComplaintStatus =
      | 'SUBMITTED'
      | 'ACCEPTED'
      | 'NOT_ACCEPTED'
      | 'DEFENDING'
      | 'MEDIATING'
      | 'RULED'
      | 'APPEALING'
      | 'CLOSED'
      | 'WITHDRAWN';
    type Ruling = 'UPHELD' | 'PARTIAL' | 'REJECTED' | 'SETTLED';
    type RelationType = 'COOP' | 'DELEGATION';
    type AppealTarget = 'SCORE_EVENT' | 'PENALTY' | 'PENALTY_BILL' | 'REVIEW' | 'TAG';
    type AppealStatus = 'PENDING' | 'UPHELD' | 'REJECTED';
    /**
     * 违约账单状态：
     * PENDING_REVIEW 待复核（双人）→ REJECTED 复核驳回 | FROZEN 已生效、申诉期内只冻结
     * FROZEN → APPEALING 伙伴申诉中 → EXECUTED 已扣（arrears_cents > 0 表示有待缴）
     * FROZEN/APPEALING → CANCEL_PENDING 撤销待复核 → CANCELLED 已撤销（billing 解冻）
     */
    type PenaltyBillStatus =
      | 'PENDING_REVIEW'
      | 'REJECTED'
      | 'FROZEN'
      | 'APPEALING'
      | 'EXECUTED'
      | 'CANCEL_PENDING'
      | 'CANCELLED'
      /** Y：已执行后经平台双人复核撤销，billing 原路退回 */
      | 'REVERSED';
    type SuggestionStatus = 'OPEN' | 'CONFIRMED' | 'DISMISSED' | 'EXECUTED' | 'SHADOW' | 'NOTIFIED';
    type RelationVerdict = 'AUTO' | 'SUSPECT' | 'CONFIRMED' | 'CLEARED';

    // ---------------- 公共 ----------------

    interface TagItem {
      id?: number;
      code: string;
      name: string;
      kind: 'RULE' | 'MANUAL' | 'SYSTEM';
      visibility: 'PUBLIC' | 'PARTNER' | 'INTERNAL';
      color?: string | null;
      priority?: number;
      status?: 'ACTIVE' | 'EXPIRED' | 'REVOKED';
      granted_at?: string | null;
      expires_at?: string | null;
      reason?: string | null;
      /** 获得条件的文字说明（悬浮提示用） */
      rule_text?: string | null;
    }

    /** 企业端看伙伴：只有标签、星级（≥3 条评价才给 stars）、客观指标区间 */
    interface Reputation {
      subject_id: number;
      partner_name: string;
      tags: TagItem[];
      /** 评价不足 3 条时为 null，前端显示「评价较少」 */
      stars: number | null;
      review_count: number;
      tag_cloud: { tag: string; count: number }[];
      indicators: {
        /** 平均响应时长区间：'30m' | '2h' | '1d' | 'gt1d' | null（样本不足） */
        response_bucket: string | null;
        /** 服务客户数区间：'1-5' | '6-20' | '20+' | null */
        clients_bucket: string | null;
        /** 入驻天数 */
        joined_days: number | null;
        /** 交付准时率（样本 ≥ 5 才有），0–100 */
        on_time_rate: number | null;
      };
    }

    // ---------------- 评价 ----------------

    interface DimStars {
      professional?: number;
      response?: number;
      quality?: number;
      communication?: number;
    }

    interface Review {
      id: number;
      subject_id: number;
      partner_name?: string;
      membership_id: number | null;
      role_code?: string | null;
      client_company_id: number;
      /** 匿名时为「某企业」之类的脱敏名 */
      client_name: string;
      /** 匿名评价在伙伴端 / 公开页为 null（防止按合作、委托反查企业）；平台端与评价企业自己可见 */
      trigger_type: 'DELEGATION' | 'COOP_END' | 'COOP_PERIODIC' | null;
      trigger_ref: string | null;
      stars: number;
      dim_stars: DimStars;
      tags: string[];
      content: string | null;
      images: string[];
      anonymous: boolean;
      status: 'PUBLISHED' | 'HIDDEN' | 'APPEALING';
      /** 权重（关联企业 = 0）；只有平台端和伙伴端返回；匿名评价在伙伴端为 null */
      weight?: number | null;
      counted?: boolean;
      edit_count: number;
      append_content: string | null;
      append_at: string | null;
      reply: string | null;
      reply_at: string | null;
      /** 匿名评价在伙伴端 / 公开页只到日期（YYYY-MM-DD），append_at 同 */
      created_at: string;
      /** 企业端：已同时考虑权限（评价人本人或企业超管、管理员）和时限 */
      can_edit?: boolean;
      can_append?: boolean;
      can_reply?: boolean;
      can_appeal?: boolean;
    }

    interface ReviewTask {
      id: number;
      subject_id: number;
      partner_name: string;
      membership_id: number | null;
      trigger_type: NonNullable<Review['trigger_type']>;
      trigger_ref: string;
      due_at: string;
      status: 'OPEN' | 'DONE' | 'EXPIRED';
      /** 真实服务记录校验是否通过（委托至少 1 次提交，或合作 ≥ 7 天且对话 ≥ 3 轮） */
      eligible: boolean;
      ineligible_reason?: string | null;
    }

    interface ReviewInput {
      task_id?: number;
      /** 也可以直接给 target（coop:<id> | delegation:<id>），后端找对应的待评价任务 */
      target?: string;
      stars: number;
      dim_stars?: DimStars;
      tags?: string[];
      content?: string;
      images?: string[];
      anonymous?: boolean;
      /** 5 星时可勾「推荐」 */
      recommend?: boolean;
    }

    /** GET /score/targets/resolve?target=coop:<id>|delegation:<id> */
    interface TargetResolve {
      target: string;
      kind: 'coop' | 'delegation';
      ref_id: string;
      subject_id: number;
      partner_name: string;
      membership_id: number | null;
      link_status: 'ACTIVE' | 'ENDED';
      review: { allowed: boolean; reason?: string | null; task_id?: number | null; existing_review_id?: number | null };
      complaint: { allowed: boolean; reason?: string | null; open_complaint_no?: string | null };
    }

    // ---------------- 投诉 ----------------

    /** GET /score/complaint-targets：本企业能投诉的对象（合作 / 委托） */
    interface ComplaintTarget {
      /** coop:<id> | delegation:<id> */
      target: string;
      kind: 'coop' | 'delegation';
      ref_id: string;
      subject_id: number;
      partner_name: string;
      status: 'ACTIVE' | 'ENDED';
      started_at: string | null;
      ended_at: string | null;
      /** 这家服务商处理中的投诉（同类问题不能再提） */
      open_complaints: { complaint_no: string; type: ComplaintType }[];
    }

    interface ComplaintTargets {
      items: ComplaintTarget[];
      /** 一条都没有的原因：没合作过 / 都结束超过 90 天 / 有但不归当前这个人管 */
      empty_reason: 'NO_RELATION' | 'EXPIRED' | 'NOT_CONTACT' | null;
    }

    interface ComplaintLog {
      action: string;
      actor_type: 'COMPANY' | 'PARTNER' | 'PLATFORM' | 'SYSTEM';
      content: string | null;
      attachments: string[];
      created_at: string;
    }

    interface Complaint {
      complaint_no: string;
      subject_id: number;
      partner_name: string;
      membership_id: number | null;
      client_company_id: number | null;
      client_name?: string | null;
      relation_type: RelationType | 'PLATFORM';
      relation_ref: string | null;
      type: ComplaintType;
      severity: Severity;
      content: string;
      evidence: string[];
      status: ComplaintStatus;
      ruling: Ruling | null;
      ruling_note?: string | null;
      sla_due_at: string | null;
      /** 平台处理超时已升级 */
      escalated: boolean;
      defense_due_at: string | null;
      appeal_due_at: string | null;
      handler_id?: number | null;
      ruled_by?: number | null;
      created_at: string;
      closed_at: string | null;
      logs?: ComplaintLog[];
      penalty?: Penalty | null;
      /** 企业端：当前用户能否撤诉 / 接受调解 / 补充（发起人本人或企业超管、管理员） */
      can_act?: boolean;
    }

    interface ComplaintInput {
      /** coop:<id> | delegation:<id>；与 subject_id + relation_type + relation_ref 二选一 */
      target?: string;
      subject_id?: number;
      relation_type?: RelationType;
      relation_ref?: string;
      type: ComplaintType;
      content: string;
      evidence?: string[];
    }

    /** 平台裁定 */
    interface RulingInput {
      ruling: Ruling;
      severity?: Severity;
      note: string;
      /** 扣分事件类型（不填按严重度默认） */
      event_type_code?: string | null;
      /** 附带违约账单金额（分），>0 时生成一张待复核的违约账单 */
      penalty_cents?: number;
      /** 状态建议：走处罚规则（AUTO/CONFIRM/NOTIFY_ONLY） */
      status_action?: 'NONE' | 'RESTRICT' | 'FREEZE' | 'EXPEL_REVIEW';
    }

    // ---------------- 处罚、违约账单、申诉 ----------------

    interface Penalty {
      penalty_no: string;
      subject_id: number;
      membership_id: number | null;
      source: 'COMPLAINT' | 'VIOLATION' | 'RISK';
      source_ref: string | null;
      score_event_ids: number[];
      status_action: 'NONE' | 'RESTRICT' | 'FREEZE' | 'EXPEL_REVIEW';
      bill_no?: string | null;
      appeal_due_at: string | null;
      status: 'PENDING_FINAL' | 'FINAL' | 'REVOKED';
      created_at: string;
    }

    interface PenaltyBill {
      bill_no: string;
      subject_id: number;
      partner_name?: string;
      membership_id: number | null;
      company_id: number | null;
      amount_cents: number;
      violation_type: string;
      description: string;
      evidence: string[];
      complaint_no: string | null;
      /** 附带扣分（负数），0 = 不扣 */
      score_points: number;
      /** 附带限制标记（Z14），null = 不打 */
      flag: string | null;
      status: PenaltyBillStatus;
      billing_no: string | null;
      frozen_cents: number;
      deducted_cents: number;
      arrears_cents: number;
      appeal_due_at: string | null;
      created_by: number;
      reviewed_by: number | null;
      review_note?: string | null;
      cancel_requested_by: number | null;
      cancel_reason: string | null;
      created_at: string;
      /** 投诉处罚单未终局：申诉期满也暂不执行，等处罚单终局 */
      held_by_penalty?: boolean;
    }

    interface PenaltyBillInput {
      subject_id: number;
      membership_id?: number | null;
      amount_cents: number;
      violation_type: string;
      description: string;
      evidence?: string[];
      complaint_no?: string | null;
      score_points?: number;
      flag?: string | null;
    }

    interface Appeal {
      appeal_no: string;
      subject_id: number;
      partner_name?: string;
      membership_id: number | null;
      target_type: AppealTarget;
      target_id: string;
      target_summary?: string | null;
      reason: string;
      evidence: string[];
      status: AppealStatus;
      result_note: string | null;
      reviewer_id: number | null;
      original_operator_id: number | null;
      due_at: string | null;
      decided_at: string | null;
      created_at: string;
    }

    interface AppealInput {
      membership_id?: number | null;
      target_type: AppealTarget;
      target_id: string;
      reason: string;
      evidence?: string[];
    }

    // ---------------- 评分（伙伴端 / 平台端） ----------------

    interface IndicatorView {
      code: string;
      name: string;
      weight: number;
      raw: number | null;
      unit?: string | null;
      sample_n: number;
      norm: number;
      good?: number | null;
      bad?: number | null;
      x_good?: number | null;
      /** 小样本收缩中 */
      shrunk: boolean;
    }

    interface DimensionView {
      code: string;
      name: string;
      weight: number;
      applicable: boolean;
      score: number;
      /** 对总分的贡献 = weight × score / Σweight */
      contribution: number;
      indicators: IndicatorView[];
    }

    interface ScoreView {
      membership_id: number;
      subject_id: number;
      partner_name?: string;
      role_code: string;
      total: number;
      band: Band;
      base: number;
      bonus: number;
      penalty: number;
      in_protection: boolean;
      protection_until: string | null;
      shadow: { active: boolean; until: string | null };
      model_version: number | null;
      stat_date: string | null;
      change_7d: number | null;
      percentile: number | null;
      dims: DimensionView[];
      advice: { text: string; gain: number }[];
      tags: TagItem[];
      next_tags: { code: string; name: string; gaps: string[] }[];
    }

    interface TrendPoint {
      date: string;
      total: number;
      band: Band;
    }

    interface ScoreEvent {
      id: number;
      membership_id: number | null;
      type_code: string;
      type_name: string;
      points: number;
      current_points: number;
      full_until: string | null;
      decay_until: string | null;
      status: ScoreEventStatus;
      reason: string | null;
      source_ref_type: string | null;
      source_ref_id: string | null;
      model_version: number | null;
      appealable: boolean;
      appeal_due_at: string | null;
      created_by: number | null;
      created_at: string;
    }

    interface Trend {
      points: TrendPoint[];
      events: { date: string; type_code: string; points: number }[];
    }

    interface ModelInfo {
      active: Model | null;
      upcoming: (Model & { estimate_total: number | null }) | null;
    }

    // ---------------- 平台配置 ----------------

    interface IndicatorConfig {
      code: string;
      name: string;
      weight: number;
      enabled: boolean;
      /** AVG / MEDIAN / COUNT / SUM / LATEST / REVIEW_BAYES / COMPLAINT_RATE / TENURE */
      agg: string;
      fact?: string | null;
      scale: 'LINEAR' | 'LOG';
      good?: number | null;
      bad?: number | null;
      x_good?: number | null;
      n_min: number;
      window_days?: number | null;
      unit?: string | null;
    }

    interface DimensionConfig {
      code: string;
      name: string;
      weight: number;
      enabled: boolean;
      window_days: number;
      indicators: IndicatorConfig[];
    }

    interface ModelConfig {
      prior: number;
      initial: number;
      b_max: number;
      protect_days: number;
      protect_exit: { clients: number; reviews: number };
      bands: { S: number; A: number; B: number; C: number };
      dims: DimensionConfig[];
    }

    interface EventType {
      code: string;
      name: string;
      /** 触发它的业务事件名（PartnerEvent type），为空 = 只能手工 / 由裁定产生 */
      trigger_event: string | null;
      points: number;
      full_days: number;
      decay_days: number;
      /** 30 天累计上限（绝对值），null = 不限 */
      cap_30d: number | null;
      scope: 'PARTNER' | 'ROLE';
      appealable: boolean;
      /** 平台故障窗口内自动作废 */
      incident_exempt: boolean;
      enabled: boolean;
    }

    interface Model {
      id: number;
      role_type_code: string;
      version: number;
      status: 'DRAFT' | 'PENDING_APPROVAL' | 'SCHEDULED' | 'ACTIVE' | 'ARCHIVED';
      config: ModelConfig;
      event_types: EventType[];
      effective_at: string | null;
      published_by: number | null;
      approved_by: number | null;
      created_at: string;
    }

    interface Simulation {
      count: number;
      histogram: { bucket: string; count: number }[];
      band_before: Record<Band, number>;
      band_after: Record<Band, number>;
      movers: { membership_id: number; partner_name: string; from_total: number; to_total: number; from_band: Band; to_band: Band }[];
    }

    interface PenaltyRule {
      code: string;
      name: string;
      description: string | null;
      /** 触发条件：band 档连续 days 天，或 total 低于 below 连续 days 天；EVENT 类由事件触发 */
      trigger: { kind: 'BAND' | 'BELOW' | 'EVENT' | 'RECOVER'; band?: Band; below?: number; days?: number; event?: string };
      action: 'SET_FLAG' | 'CLEAR_FLAG' | 'FORCE_EXIT';
      flag: string | null;
      expel: boolean;
      mode: RuleMode;
      /** 影子期也执行（合规类） */
      shadow_exempt: boolean;
      enabled: boolean;
    }

    interface Settings {
      shadow_days: number;
      shadow_started_at: string | null;
      shadow_until: string | null;
      shadow_active: boolean;
      uses: { directory: boolean; pool: boolean; search: boolean; renewal_discount: boolean; deposit_link: boolean; effects: boolean };
      directory_min_score: number;
      search_min_score: number;
      pool_band_caps: Record<Band, number>;
      renewal_discount: { S: number; A: number };
      penalty_appeal_days: number;
      penalty_deduct_order: string[];
      complaint_sla: { accept_wd: number; defense_wd: number; ruling_wd: number; appeal_days: number; review_wd: number };
      review_window_days: number;
    }

    interface TagCond {
      field: string;
      cmp: '>=' | '>' | '<=' | '<' | '=' | '!=' | 'in';
      value: number | string | (number | string)[];
    }

    interface TagRule {
      op: 'AND' | 'OR';
      conds: (TagCond | { op: 'AND' | 'OR'; conds: TagCond[] })[];
    }

    interface TagDef {
      code: string;
      name: string;
      kind: 'RULE' | 'MANUAL' | 'SYSTEM';
      roles: string[] | null;
      rule: TagRule | null;
      visibility: 'PUBLIC' | 'PARTNER' | 'INTERNAL';
      priority: number;
      color: string | null;
      /** 连续 N 天不满足才摘 */
      revoke_after_days: number;
      /** 人工标签最长有效天数（≤ 365） */
      max_valid_days: number | null;
      description: string | null;
      enabled: boolean;
    }

    interface ScoreRow {
      membership_id: number;
      subject_id: number;
      partner_name: string;
      role_code: string;
      total: number;
      band: Band;
      in_protection: boolean;
      updated_at: string | null;
      tags: TagItem[];
    }

    interface Suggestion {
      id: number;
      subject_id: number;
      partner_name?: string;
      membership_id: number | null;
      rule_code: string;
      action: string;
      trigger: string;
      mode: RuleMode;
      status: SuggestionStatus;
      handled_by: number | null;
      created_at: string;
    }

    interface Relation {
      id: number;
      company_a: number;
      company_b: number;
      signals: { kind: string; strength: 'STRONG' | 'MEDIUM' | 'WEAK'; days?: number }[];
      strength_score: number;
      verdict: RelationVerdict;
      first_seen: string;
      last_seen: string;
      reviewed_by: number | null;
    }

    interface IncidentWindow {
      id: number;
      start_at: string;
      end_at: string;
      scope: string | null;
      reason: string;
      created_by: number;
    }

    interface ManualEventInput {
      membership_id: number;
      points: number;
      reason: string;
      full_days?: number;
      decay_days?: number;
    }

    /** GET /score/me/memberships：伙伴端身份下拉 */
    interface MembershipOption {
      membership_id: number;
      role_code: string;
      role_name?: string | null;
    }

    /** GET /admin/score/scores/{membershipId}：伙伴端视图 + 奖惩明细 + 处罚单 */
    interface ScoreDetail extends ScoreView {
      events: ScoreEvent[];
      penalties: Penalty[];
    }
  }
}
