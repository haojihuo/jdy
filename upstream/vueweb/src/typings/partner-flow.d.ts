/**
 * 合作伙伴 · 流程与门槛（C 包前端）接口类型。
 *
 * 规格来源：product/partner-design/P2-门槛条件与流程引擎.md §2.3、§3、§4、§7；
 * 路由前缀按 product/13-合作伙伴研发契约.md §3：企业端 /api/v1/partner/flow/**，平台端 /api/v1/partner/admin/flow/**。
 * 返回体统一 {code, message, data}（契约 §2）。
 *
 * 字段名按 P2 推定；B 包实际返回如有出入，页面对缺字段一律容错（可选字段 + 兜底），只会少显示一项，不会白屏。
 * id 类字段用 Id（number | string），因为角色 / 套餐在契约里既有数字 id 又有 code。
 */
declare namespace Api {
  namespace PartnerFlow {
    type Id = number | string;

    interface Envelope<T> {
      code: string;
      message?: string;
      data: T;
    }

    interface Page<T> {
      items: T[];
      total: number;
      page?: number;
      page_size?: number;
    }

    /** P2 §3.5 用途 */
    type Purpose =
      | 'onboard'
      | 'add_role'
      | 'upgrade'
      | 'downgrade'
      | 'renew'
      | 'exit'
      | 'reactivate'
      | 'profile_change'
      | 'fragment';

    /** P2 §4.2 实例状态 */
    type InstanceStatus =
      | 'draft'
      | 'running'
      | 'suspended'
      | 'approved'
      | 'rejected'
      | 'withdrawn'
      | 'terminated'
      | 'expired'
      | 'discarded';

    /** P2 §4.3 节点运行状态 */
    type RunStatus =
      | 'pending'
      | 'active'
      | 'waiting'
      | 'completed'
      | 'superseded'
      | 'skipped'
      | 'cancelled'
      | 'timed_out'
      | 'failed';

    /** P2 §3.3 节点类型 */
    type NodeType =
      | 'start'
      | 'end_pass'
      | 'end_reject'
      | 'form'
      | 'upload'
      | 'esign'
      | 'review'
      | 'self_check'
      | 'payment'
      | 'exam'
      | 'wait'
      | 'condition'
      | 'goto'
      | 'action'
      | 'notify'
      | 'subflow';

    /** 办理方：E 企业、P 平台、S 系统 */
    type Actor = 'E' | 'P' | 'S';

    type Cmp = 'eq' | 'ne' | 'gte' | 'lte' | 'gt' | 'lt' | 'in' | 'not_in' | 'contains' | 'contains_any' | 'true' | 'false';
    type Logic = 'AND' | 'OR';
    type ValueType = 'bool' | 'int' | 'decimal' | 'enum' | 'string' | 'string[]' | 'date';

    // ---------------- 条件树（P2 §2.3） ----------------

    /** 叶子条件：门槛条件用 metric；流程「条件判断」节点还可以用 var（表单字段、审核结果、缴费状态、考试分数、申请上下文） */
    interface Condition {
      metric?: string;
      var?: string;
      params?: Record<string, unknown>;
      cmp: Cmp;
      value?: unknown;
      label?: string;
      /** 条件判断节点：求值前强制重算该指标 */
      refresh?: boolean;
    }

    /** 分组，最多两层（根分组下可再有分组，分组下只能是条件） */
    interface RuleGroup {
      logic: Logic;
      label?: string;
      items: RuleItem[];
    }

    type RuleItem = Condition | RuleGroup;

    interface MetricParam {
      key: string;
      name: string;
      type: ValueType;
      options?: { value: string | number; label: string }[];
      default?: unknown;
      required?: boolean;
      unit?: string;
      placeholder?: string;
    }

    interface Guide {
      text?: string | null;
      route?: string | null;
      url?: string | null;
    }

    /** GET /admin/flow/metrics 指标目录 */
    interface Metric {
      key: string;
      name: string;
      category?: string;
      category_name?: string;
      value_type: ValueType;
      params?: MetricParam[];
      /** R 实时 / D 每日 / E 事件累计 */
      mode?: string;
      unit?: string;
      options?: { value: string | number; label: string }[];
      description?: string;
      default_guide?: Guide | null;
    }

    /** 条件判断节点可引用的流程变量（前端从画布推出，也可由后端给） */
    interface FlowVariable {
      key: string;
      name: string;
      value_type: ValueType;
      group?: string;
      options?: { value: string | number; label: string }[];
    }

    /** 求值结果的一项（叶子或分组） */
    interface EvalItem {
      metric?: string;
      label: string;
      current?: unknown;
      target?: unknown;
      met: boolean;
      progress?: number | null;
      source_time?: string | null;
      guide?: Guide | null;
      group?: Logic;
      items?: EvalItem[];
    }

    interface EvalResult {
      passed: boolean;
      evaluated_at?: string | null;
      items: EvalItem[];
      met_count?: number;
      total_count?: number;
    }

    // ---------------- 企业端：可申请角色（GET /partner/flow/eligibility） ----------------

    interface TierCard {
      id: Id;
      code?: string;
      name: string;
      description?: string | null;
      annual_fee_cents?: number | null;
      deposit_cents?: number | null;
      prepay_cents?: number | null;
      highlights?: string[];
      eligibility?: EvalResult | null;
      can_apply?: boolean;
      blocked_reason?: string | null;
      /** 当前所在档位（升级 / 降级时标出来） */
      current?: boolean;
      /** 对这些主体类型不挂门槛（threshold_by_subject 里值为空的项） */
      threshold_skipped_subjects?: string[];
    }

    interface RoleCard {
      id: Id;
      code?: string;
      name: string;
      description?: string | null;
      allowed_subjects?: string[];
      /** 暂不开放申请（如硬件服务商「建好配置，暂不开放」） */
      open?: boolean;
      tiers: TierCard[];
      /** 不分档位时的门槛 */
      eligibility?: EvalResult | null;
      can_apply?: boolean;
      blocked_reason?: string | null;
      /** 被驳回后的冷却期 */
      cooldown_until?: string | null;
      /** 已有在途申请：显示「继续办理」 */
      in_flight?: { instance_no: string; status: InstanceStatus; purpose?: Purpose } | null;
      /** 已持有该角色 */
      held?: boolean;
      membership_id?: Id | null;
      current_tier_id?: Id | null;
      /** 当前企业主体类型能否申请该角色 */
      subject_type_allowed?: boolean;
      /** 本人以自然人身份已持有该角色 */
      person_held?: { membership_id: Id; status: string; plan_code?: string | null } | null;
    }

    interface PersonMembershipBrief {
      id: Id;
      role_type_code: string;
      role_type_name: string;
      plan_name?: string | null;
      status: string;
      pending_order_no?: string | null;
      current_flow_instance_no?: string | null;
    }

    interface EligibilityList {
      roles: RoleCard[];
      evaluated_at?: string | null;
      /** 当前企业主体类型（企业 / 个体户 / 自然人） */
      subject_type?: string | null;
      /** 当前登录用户本人的自然人主体与身份（/me 的 person_subject / person_memberships） */
      person_subject?: { id: Id; name?: string } | null;
      person_memberships?: PersonMembershipBrief[];
    }

    interface EligibilityQuery {
      role_id?: Id;
      tier_id?: Id;
      purpose?: Purpose;
      membership_id?: Id;
    }

    interface ApplyRequest {
      role_id: Id;
      tier_id?: Id | null;
      purpose: Purpose;
      membership_id?: Id | null;
      reuse_last?: boolean;
      /** 入驻 / 加身份时以什么主体申请；只有 NATURAL_PERSON 会传给 A */
      subject_type?: 'ENTERPRISE' | 'INDIVIDUAL_BUSINESS' | 'NATURAL_PERSON' | null;
      display_name?: string;
    }

    // ---------------- 企业端：我的申请 ----------------

    interface ApplicationRow {
      instance_no: string;
      purpose: Purpose;
      role_id?: Id;
      role_name?: string;
      from_tier_name?: string | null;
      tier_name?: string | null;
      status: InstanceStatus;
      current_node_name?: string | null;
      current_actor?: Actor | null;
      waiting_for?: string | null;
      started_at?: string | null;
      ended_at?: string | null;
      created_at?: string | null;
    }

    interface Step {
      node_id: string;
      name: string;
      type: NodeType;
      actor?: Actor;
      /** done / current / todo / skipped */
      state?: 'done' | 'current' | 'todo' | 'skipped' | string;
    }

    interface NodeRunBrief {
      run_id: Id;
      node_id: string;
      node_type: NodeType;
      name?: string;
      attempt?: number;
      status: RunStatus;
      actor?: Actor;
      entered_at?: string | null;
      finished_at?: string | null;
      due_at?: string | null;
      result?: string | null;
      rev?: number;
    }

    interface TimelineEvent {
      id?: Id;
      event_type: string;
      title?: string;
      actor_type?: string;
      actor_name?: string | null;
      node_name?: string | null;
      reason?: string | null;
      comment?: string | null;
      created_at: string;
    }

    interface ReturnInfo {
      reason?: string | null;
      by_name?: string | null;
      at?: string | null;
      from_node_name?: string | null;
    }

    interface ApplicationDetail {
      instance_no: string;
      purpose: Purpose;
      status: InstanceStatus;
      role_id?: Id;
      role_name?: string;
      from_tier_name?: string | null;
      tier_name?: string | null;
      flow_code?: string;
      flow_version?: number;
      steps: Step[];
      current?: NodeRunBrief | null;
      runs?: NodeRunBrief[];
      events?: TimelineEvent[];
      returned?: ReturnInfo | null;
      can_withdraw?: boolean;
      withdraw_hint?: string | null;
      end_reason?: string | null;
      /** 审核人驳回时写的意见（企业可见） */
      reject_comment?: string | null;
      end_text?: string | null;
      reapply_at?: string | null;
      threshold_snapshot?: EvalResult | null;
      started_at?: string | null;
      ended_at?: string | null;
    }

    // ---------------- 节点配置与数据 ----------------

    /** 轻量表单字段（P2 §3.4：FormRuntime fieldSchema 的子集，约 14 种） */
    type FieldType =
      | 'input'
      | 'textarea'
      | 'number'
      | 'money'
      | 'date'
      | 'radio'
      | 'checkbox'
      | 'select'
      | 'mobile'
      | 'email'
      | 'region'
      | 'attachment'
      | 'image'
      | 'divider';

    interface FormField {
      field: string;
      label: string;
      type: FieldType;
      required?: boolean;
      placeholder?: string;
      help?: string;
      options?: { value: string; label: string }[];
      min?: number | null;
      max?: number | null;
      max_length?: number | null;
      /** 附件 / 图片：最多几个 */
      max_count?: number | null;
      /** 预填来源：cert（企业认证资料）/ profile（伙伴档案）/ last（上一次申请） */
      prefill?: string | null;
    }

    interface FileRef {
      /** 引擎存 id；file_id 仅兼容旧数据 */
      id?: Id;
      file_id?: Id;
      type?: string;
      name?: string;
      size?: number;
      url?: string | null;
    }

    interface UploadSlot {
      key: string;
      name: string;
      required?: boolean;
      template_file_id?: Id | null;
      template_name?: string | null;
      accept?: string;
      max_mb?: number;
      multiple?: boolean;
      hint?: string;
    }

    interface CheckItem {
      key: string;
      text: string;
      required?: boolean;
      allow_note?: boolean;
    }

    interface Agreement {
      title: string;
      content?: string | null;
      url?: string | null;
      min_read_seconds?: number;
    }

    interface ExamQuestion {
      id: Id;
      type: 'single' | 'multiple' | 'judge';
      stem: string;
      options?: { key: string; text: string }[];
      score?: number;
    }

    interface ExamState {
      mode?: 'exam' | 'training';
      attempt_id?: Id | null;
      paper_name?: string;
      pass_score?: number;
      time_limit_minutes?: number | null;
      max_attempts?: number | null;
      used_attempts?: number;
      /** 作答中：题目与截止时间 */
      questions?: ExamQuestion[];
      deadline_at?: string | null;
      answers?: Record<string, string | string[]>;
      /** 已交卷 */
      last_score?: number | null;
      passed?: boolean | null;
      /** 培训 */
      trainings?: { id: Id; title: string; kind?: string; url?: string | null; min_seconds?: number; seconds?: number; done?: boolean; confirmed_at?: string | null }[];
      confirmed?: boolean;
    }

    interface PaymentInfo {
      order_no?: string | null;
      fee_kind?: string;
      fee_name?: string;
      amount_cents: number;
      paid_cents?: number;
      status: string;
      lines?: { name: string; amount_cents: number; wallet_type?: string | null }[];
      expires_at?: string | null;
      /** 退回后已付够：无需重复缴纳 */
      already_paid?: boolean;
      pay_channels?: string[];
    }

    /** GET /applications/{no}/nodes/{runId}：当前节点固定页面的数据 */
    interface NodePage {
      run_id: Id;
      node_id: string;
      type: NodeType;
      name: string;
      status: RunStatus;
      actor?: Actor;
      rev?: number;
      /** 企业能办理（否则只读） */
      editable?: boolean;
      description?: string | null;
      due_at?: string | null;
      returned?: ReturnInfo | null;
      /** 配置中企业可见的部分 */
      config?: {
        fields?: FormField[];
        allow_draft?: boolean;
        slots?: UploadSlot[];
        stamp_hint?: string | null;
        items?: CheckItem[];
        agreement?: Agreement | null;
        /** 结束节点文案 */
        message?: string | null;
        /** 旧格式兼容 */
        agreements?: Agreement[];
        sla_hours?: number | null;
        wait_mode?: string;
        wait_text?: string | null;
        until?: string | null;
        end_text?: string | null;
        benefits?: string[];
        next_steps?: { text: string; route?: string | null }[];
      };
      /** 草稿上次保存的时间、保存的人 */
      draft_saved_at?: string | null;
      draft_saved_by?: string | null;
      /** 协议节点：还要等几秒才能提交（服务端按进入时间算） */
      read_remaining_seconds?: number;
      /** 协议节点：content 有正文 / url 外部链接 / none 平台还没提供（服务端判断，空标签不算正文） */
      agreement_source?: 'content' | 'url' | 'none';
      /** 预填 / 已提交的数据 */
      data?: Record<string, unknown> | null;
      exam?: ExamState | null;
      payment?: PaymentInfo | null;
    }

    // ---------------- 平台端：流程定义 ----------------

    interface FlowRow {
      flow_code: string;
      name: string;
      purpose: Purpose;
      remark?: string | null;
      latest_version?: number | null;
      latest_published_at?: string | null;
      has_draft?: boolean;
      draft_version?: number | null;
      in_flight?: number;
      bindings?: { role_name?: string; tier_name?: string | null; purpose?: Purpose }[];
      updated_at?: string | null;
    }

    interface GraphNode {
      id: string;
      type: NodeType;
      name: string;
      position: { x: number; y: number };
      config: Record<string, any>;
    }

    interface GraphEdge {
      id: string;
      source: string;
      target: string;
      /** 出口桩：next / pass / reject / return / paid / timeout / done / fail / 分支 id / default */
      port?: string | null;
    }

    interface Graph {
      nodes: GraphNode[];
      edges: GraphEdge[];
    }

    interface FlowSettings {
      withdraw_rule?: 'none' | 'before_first_review' | 'before_payment' | 'any';
      max_visits?: number;
      draft_expire_days?: number;
    }

    interface FlowVersion {
      flow_code: string;
      version: number;
      status: 'draft' | 'published' | 'archived';
      name?: string;
      purpose?: Purpose;
      graph: Graph;
      settings?: FlowSettings;
      published_at?: string | null;
      published_by_name?: string | null;
      updated_at?: string | null;
      in_flight?: number;
      checksum?: string | null;
    }

    interface VersionRow {
      version: number;
      status: 'draft' | 'published' | 'archived';
      published_at?: string | null;
      published_by_name?: string | null;
      in_flight?: number;
      updated_at?: string | null;
    }

    interface Problem {
      rule?: string;
      level: 'error' | 'warning';
      node_id?: string | null;
      message: string;
    }

    interface ValidateResult {
      ok: boolean;
      problems: Problem[];
      /** 发布影响面：在途实例数、当前发布版本 */
      in_flight?: number;
      current_version?: number | null;
    }

    interface DryRunResult {
      path: { node_id: string; name?: string; port?: string | null }[];
      ended_at?: string | null;
      message?: string | null;
    }

    interface Binding {
      id?: Id;
      role_id: Id;
      role_name?: string;
      tier_id?: Id | null;
      tier_name?: string | null;
      purpose: Purpose;
      flow_code: string | null;
    }

    /** 选项：审核岗位、试卷、培训、合同模板、钱包类型、角色、档位 */
    interface Option {
      id: Id;
      name: string;
      code?: string;
      extra?: Record<string, unknown>;
    }

    interface RoleOption {
      id: Id;
      code?: string;
      name: string;
      tiers: Option[];
    }

    // ---------------- 平台端：门槛 ----------------

    interface Threshold {
      id?: Id;
      /** B 的门槛组编码 / 名称；同一组挂在几处 */
      code?: string;
      name?: string;
      shared_count?: number;
      status?: string;
      role_id: Id;
      tier_id?: Id | null;
      purpose: Purpose;
      rule_tree: RuleGroup;
      block_apply?: boolean;
      reapply_cooldown_days?: number;
      guide_overrides?: Record<string, string> | null;
      updated_at?: string | null;
      updated_by_name?: string | null;
    }

    // ---------------- 平台端：审核工作台 ----------------

    interface TaskRow {
      id: Id;
      instance_no: string;
      company_id?: Id;
      company_name?: string;
      applicant_name?: string | null;
      role_name?: string;
      tier_name?: string | null;
      purpose: Purpose;
      flow_code?: string;
      flow_version?: number;
      node_id?: string;
      node_name?: string;
      post_name?: string | null;
      sign_mode?: 'any' | 'all' | 'order' | string;
      claimed_by?: Id | null;
      claimed_by_name?: string | null;
      claimed_by_me?: boolean;
      status?: string;
      due_at?: string | null;
      overdue?: boolean;
      /** 该节点有必填审核字段时不能批量 */
      has_required_fields?: boolean;
      created_at?: string | null;
    }

    interface TaskQuery {
      scope?: 'mine' | 'post' | 'all';
      node_type?: string;
      node_id?: string;
      flow_code?: string;
      role_id?: Id;
      purpose?: string;
      overdue?: 0 | 1;
      keyword?: string;
      page?: number;
      page_size?: number;
    }

    interface TaskCounts {
      mine?: number;
      post?: number;
      overdue?: number;
      dual_pending?: number;
    }

    interface RunDetail extends NodeRunBrief {
      config?: Record<string, any> | null;
      data?: Record<string, unknown> | null;
      operator_name?: string | null;
      comment?: string | null;
    }

    interface InstanceDetail {
      instance_no: string;
      status: InstanceStatus;
      purpose: Purpose;
      flow_code?: string;
      flow_version?: number;
      company?: {
        id?: Id;
        name?: string;
        subject_type?: string | null;
        cert_status?: string | null;
        edition?: string | null;
        contact_name?: string | null;
        contact_mobile?: string | null;
        created_at?: string | null;
      } | null;
      applicant?: { id?: Id; name?: string; mobile?: string | null } | null;
      role_name?: string;
      from_tier_name?: string | null;
      tier_name?: string | null;
      threshold_snapshot?: EvalResult | null;
      runs: RunDetail[];
      events?: TimelineEvent[];
      current?: RunDetail | null;
      /** 当前审核任务（我能办理的那条） */
      task?: (TaskRow & { review_fields?: FormField[]; comment_required?: boolean; opinion_required?: boolean; buttons?: string[]; return_scope?: string }) | null;
      /** 退回目标候选（编译结果的 ancestors 过滤后） */
      return_targets?: { node_id: string; name: string; actor?: Actor }[];
      started_at?: string | null;
      ended_at?: string | null;
    }

    type TaskAction = 'approve' | 'reject' | 'return' | 'transfer' | 'addsign';

    interface TaskActionRequest {
      action: TaskAction;
      comment?: string;
      target_node_id?: string;
      resume_mode?: 'restart' | 'current';
      data?: Record<string, unknown>;
      transfer_to?: Id;
      addsign_user_ids?: Id[];
      addsign_mode?: 'before' | 'after' | 'parallel';
      rev?: number;
    }

    type InterveneOp =
      | 'skip'
      | 'suspend'
      | 'resume'
      | 'terminate'
      | 'force_pass'
      | 'return_to'
      | 'fix_data'
      | 'retry_action'
      | 'remind';

    interface InterveneRequest {
      op: InterveneOp;
      reason: string;
      target_node_id?: string;
      run_id?: Id;
      data?: Record<string, unknown>;
    }

    interface InterveneResult {
      /** 需要第二人复核时返回待复核单 */
      pending?: boolean;
      /** B 的实际形状：{status:'PENDING', dual_review:true} */
      status?: string;
      dual_review?: boolean;
      intervention_id?: Id;
      message?: string;
    }

    interface Intervention {
      id: Id;
      instance_no: string;
      company_name?: string;
      op: InterveneOp;
      reason?: string;
      node_name?: string | null;
      requested_by?: Id;
      requested_by_name?: string;
      requested_by_me?: boolean;
      status: 'pending' | 'approved' | 'rejected' | string;
      created_at?: string | null;
    }

    interface PlatformUser {
      id: Id;
      name: string;
    }
  }
}
