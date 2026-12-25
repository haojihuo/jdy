/**
 * 合作伙伴核心（A 包 partner-service Core 模块 + H 包 billing 钱包类型）前端类型。
 * 契约：product/13-合作伙伴研发契约.md §2、§3、§8；接口细节照 P1 §8.2。
 * 后端字段有出入时由 service/api/partner-core.ts 的 normalize* 兜底，这里只描述页面用到的形状。
 */
declare namespace Api {
  namespace PartnerCore {
    interface Envelope<T> {
      code: string;
      message: string;
      data: T;
    }

    interface Paged<T> {
      items: T[];
      total: number;
    }

    /** Z14 身份状态 */
    type MembershipStatus =
      | 'APPLYING'
      | 'ONBOARDING'
      | 'ACTIVE'
      | 'GRACE'
      | 'SUSPENDED'
      | 'DEACTIVATED'
      | 'EXITING'
      | 'EXITED'
      | 'REJECTED'
      | 'WITHDRAWN';

    /** Z14 限制标记 */
    type HoldFlag =
      | 'PLATFORM_FROZEN'
      | 'DEPOSIT_SHORTFALL'
      | 'QUALIFICATION_EXPIRED'
      | 'PENALTY_APPEALING'
      | 'ARREARS'
      | 'OUTREACH_BLOCKED'
      | 'EXPELLED';

    type SubjectType = 'ENTERPRISE' | 'INDIVIDUAL_BUSINESS' | 'NATURAL_PERSON';
    type SubjectStatus = 'NORMAL' | 'INACTIVE' | 'BLACKLISTED';

    /** 契约 §4 staffRoles */
    type StaffRole = 'SUPER_ADMIN' | 'PARTNER_ADMIN' | 'COOP_MANAGER' | 'DELEGATE_STAFF' | 'FINANCE';

    /** P2 §3.5 用途 */
    type FlowPurpose =
      | 'onboard'
      | 'add_role'
      | 'upgrade'
      | 'downgrade'
      | 'renew'
      | 'exit'
      | 'reactivate'
      | 'profile_change';

    interface Subject {
      id: number;
      subject_type: SubjectType;
      company_id: number | null;
      user_id: number | null;
      name: string;
      credit_code?: string | null;
      status: SubjectStatus;
      first_joined_at?: string | null;
    }

    interface EntitlementUsage {
      key: string;
      name?: string;
      type?: string;
      limit: number | boolean | string | null;
      used?: number | null;
    }

    interface PlanChange {
      id: number;
      type: 'UPGRADE' | 'DOWNGRADE' | 'RENEW_SWITCH' | string;
      to_plan_code?: string | null;
      to_plan_name?: string | null;
      status: string;
      effective_at?: string | null;
    }

    interface Membership {
      id: number;
      subject_id?: number;
      role_type_id?: number;
      role_type_code: string;
      role_type_name: string;
      plan_id?: number | null;
      plan_code: string | null;
      plan_name: string | null;
      tier_rank?: number | null;
      status: MembershipStatus;
      status_reason?: string | null;
      flags: HoldFlag[];
      capabilities: string[];
      applied_at?: string | null;
      activated_at?: string | null;
      expires_at?: string | null;
      grace_ends_at?: string | null;
      suspend_ends_at?: string | null;
      exit_started_at?: string | null;
      exited_at?: string | null;
      auto_renew?: boolean;
      /** 系统已建好、待付款的续费 / 升级订单（自动续费失败时），有就直接打开收银台 */
      pending_order_no?: string | null;
      pending_change?: PlanChange | null;
      /** 正在进行中的流程实例（入驻 / 续费 / 升级……），有就跳 partner-join 看进度 */
      current_flow_instance_no?: string | null;
      entitlements?: EntitlementUsage[];
    }

    interface Me {
      subject: Subject | null;
      memberships: Membership[];
      /** 当前登录用户本人的自然人主体与身份（与企业主体分开；R3 P1-4） */
      person_subject?: Subject | null;
      person_memberships?: Membership[];
      staff_roles: StaffRole[];
      /** 当前用户能否申请（超管、非平台企业、非清退） */
      can_apply?: boolean;
      is_platform?: boolean;
      todo_count?: number;
      /** 最近一次入驻申请被驳回：原因和何时可再申请；没有、或没权限看申请时为空 */
      last_rejection?: Rejection | null;
    }

    interface Rejection {
      instance_no: string;
      role_type_code: string;
      reason: string | null;
      reapply_at: string | null;
      /** 还在不能申请的期限内（以服务端时间为准） */
      cooling: boolean;
    }

    interface Todo {
      id: number;
      kind: string;
      title: string;
      link?: string | null;
      due_at?: string | null;
      created_at?: string | null;
      status?: string;
    }

    interface Notification {
      id: number;
      title: string;
      content?: string | null;
      link?: string | null;
      read_at?: string | null;
      created_at?: string | null;
    }

    interface TeamMember {
      user_id: number;
      name: string;
      mobile?: string | null;
      company_role?: string | null;
      roles: StaffRole[];
      /** 超管自动拥有全部，不能移除 */
      locked?: boolean;
      created_at?: string | null;
    }

    interface Wallet {
      code: string;
      name: string;
      /** PREPAID / DEPOSIT（会计性质） */
      nature?: string | null;
      available_cents: number;
      gift_cents?: number;
      frozen_cents: number;
      required_cents?: number;
      arrears_cents?: number;
      can_recharge?: boolean;
      min_recharge_cents?: number | null;
      max_recharge_cents?: number | null;
      /** 退出冻结中，预计转入日期 */
      hold_until?: string | null;
    }

    interface WalletTxn {
      id: number | string;
      created_at: string;
      type: string;
      type_name?: string | null;
      amount_cents: number;
      balance_cents?: number | null;
      remark?: string | null;
      ref_no?: string | null;
    }

    interface Penalty {
      /** E 的违约账单号（PB 开头），申诉入口 partner-center_score?tab=appeals&penalty=<bill_no> 用它；billing 有而 E 没有的历史单为 null */
      bill_no?: string | null;
      /** 展示用编号：bill_no，没有时退回 billing 单号 */
      penalty_no: string;
      amount_cents: number;
      frozen_cents?: number;
      unpaid_cents?: number;
      reason: string;
      violation_type?: string | null;
      status: string;
      appeal_until?: string | null;
      created_at?: string | null;
      order_no?: string | null;
    }

    interface Gift {
      id: number;
      bundle_item_code: string;
      name?: string | null;
      item_type: string;
      amount?: number | null;
      status: string;
      release_at?: string | null;
      granted_at?: string | null;
      membership_id?: number | null;
    }

    // ---------------- 平台配置 ----------------

    interface Capability {
      code: string;
      name: string;
      group: string;
      risk_level: 'LOW' | 'MEDIUM' | 'HIGH' | string;
      phase?: string | null;
      system_requires?: string[] | null;
      requires_any?: string[] | null;
      /** 运行时硬约束：主体须是已认证企业 / 须开通某类钱包（不是能力依赖，只提示） */
      requires_certified_company?: boolean;
      requires_wallet?: string | null;
      natural_person_allowed?: boolean;
      enabled?: boolean;
      description?: string | null;
    }

    interface EntitlementKey {
      key: string;
      name: string;
      type: 'BOOL' | 'NUM' | 'DAILY' | 'MONTHLY' | 'STOCK' | 'ENUM' | string;
      unit?: string | null;
      required_caps?: string[] | null;
      enum_options?: { value: string; label: string }[] | string[] | null;
    }

    interface Qualification {
      subject_type: SubjectType;
      /** BUSINESS_LICENSE / REAL_NAME / INDUSTRY_CERT / 自定义编码 */
      documents: string[];
      remark?: string | null;
    }

    interface RoleRelation {
      other_role_type_code: string;
      relation: 'EXCLUSIVE' | 'REQUIRES' | 'UPGRADE_FROM';
    }

    interface RoleCapability {
      code: string;
      params?: Record<string, unknown> | null;
    }

    interface RoleType {
      id: number;
      code: string;
      name: string;
      icon?: string | null;
      description?: string | null;
      sort?: number;
      self_apply: boolean;
      status: 'DRAFT' | 'PUBLISHED' | 'OFFLINE' | string;
      version?: number;
      subject_types: SubjectType[];
      qualifications: Qualification[];
      capabilities: RoleCapability[];
      relations: RoleRelation[];
      default_threshold_code?: string | null;
      default_onboarding_flow_code?: string | null;
      default_renew_flow_code?: string | null;
      default_upgrade_flow_code?: string | null;
      default_exit_flow_code?: string | null;
      /** 已发布版本号；0 = 从未发布 */
      published_version?: number;
      /** 草稿相对已发布版本有改动 */
      has_draft_changes?: boolean;
      membership_count?: number;
      updated_at?: string | null;
    }

    type RoleTypeInput = Omit<RoleType, 'id' | 'status' | 'version' | 'has_draft_changes' | 'membership_count' | 'updated_at'> & {
      id?: number;
    };

    interface PublishImpact {
      added_capabilities: string[];
      removed_capabilities: string[];
      affected_memberships: number;
      /** 减少能力时：下次续费生效 / 合规强制立即生效（双人） */
      removal_mode_options?: string[];
      notes?: string[];
    }

    type CombineMode = 'ADD' | 'MAX' | 'MIN' | 'OVERRIDE' | 'OR';

    interface PlanEntitlement {
      key: string;
      /** BILLING = A 类（billing 计量项加成）；PARTNER = B 类 p_* */
      source: 'BILLING' | 'PARTNER';
      value: number | boolean | string | null;
      combine_mode?: CombineMode | null;
    }

    interface PlanPrice {
      months: number;
      price_cents: number;
      first_price_cents?: number | null;
    }

    type GiftItemType = 'METER_PACK' | 'GIFT_CASH' | 'TYPED_WALLET_GIFT' | 'EDITION_MONTHS';
    type GiftRelease = 'ON_ACTIVATE' | 'AFTER_DAYS' | 'ON_FIRST_RENEW';

    interface GiftItem {
      item_code: string;
      item_type: GiftItemType;
      meter_key?: string | null;
      edition_code?: string | null;
      wallet_code?: string | null;
      amount: number;
      validity_days?: number | null;
      release_timing: GiftRelease;
      release_after_days?: number | null;
      clawback?: 'UNUSED' | 'NONE';
    }

    interface Plan {
      id: number;
      role_type_id: number;
      role_type_code?: string;
      code: string;
      name: string;
      tier_rank: number;
      version?: number;
      visible: boolean;
      applicable: boolean;
      status?: 'ACTIVE' | 'OFFLINE' | string;
      prices: PlanPrice[];
      grace_days: number;
      suspend_days: number;
      deactivated_hold_days: number;
      deposit_wallet_code?: string | null;
      deposit_required_cents: number;
      prepay_required_cents: number;
      exit_fee_refund: 'NONE' | 'PRORATA';
      auto_renew_default: boolean;
      successor_plan_code?: string | null;
      entitlements: PlanEntitlement[];
      /** 引用的礼包（A：pt_gift_bundles）；gift_items 是该礼包的项，只读 */
      gift_bundle_id?: number | null;
      gift_items: GiftItem[];
      threshold_set_code?: string | null;
      /** 各用途绑定的流程编码，空 = 用角色类型 / 平台默认流程 */
      flows: Partial<Record<FlowPurpose, string | null>>;
      membership_count?: number;
    }

    /** 保存时不收 gift_items（A 按 gift_bundle_id 引用礼包，礼包项走 /admin/gift-bundles） */
    type PlanInput = Omit<Plan, 'id' | 'version' | 'membership_count' | 'gift_items'> & {
      id?: number;
      gift_items?: GiftItem[];
    };

    interface GiftBundle {
      id: number;
      code: string;
      name: string;
      items: GiftItem[];
    }

    /** 下拉选项（B 包 /admin/flow/* 未就绪时允许手填 code） */
    interface FlowOption {
      code: string;
      name: string;
      purpose?: string | null;
    }

    // ---------------- 平台：伙伴列表与详情 ----------------

    interface SubjectRow {
      id: number;
      subject_type: SubjectType;
      company_id: number | null;
      name: string;
      status: SubjectStatus;
      memberships: Pick<Membership, 'id' | 'role_type_code' | 'role_type_name' | 'plan_code' | 'plan_name' | 'status' | 'flags' | 'expires_at'>[];
      score?: number | null;
      first_joined_at?: string | null;
    }

    interface SubjectQuery {
      keyword?: string;
      role_type?: string;
      plan?: string;
      status?: string;
      flag?: string;
      expire_from?: string;
      expire_to?: string;
      page?: number;
      per_page?: number;
    }

    interface AuditEvent {
      id: number;
      membership_id?: number | null;
      action: string;
      from_status?: string | null;
      to_status?: string | null;
      operator_type?: string | null;
      operator_id?: number | null;
      operator_name?: string | null;
      reason?: string | null;
      created_at: string;
    }

    /** 双人复核单（强制退出 / 清退 / 解冻……） */
    interface PendingReview {
      id: number;
      membership_id?: number | null;
      action: string;
      reason?: string | null;
      payload?: Record<string, unknown> | null;
      initiator_id?: number | null;
      initiator_name?: string | null;
      status: 'PENDING' | 'APPROVED' | 'REJECTED' | string;
      created_at?: string | null;
    }

    interface SubjectDetail {
      subject: Subject;
      memberships: Membership[];
      wallets: Wallet[];
      gifts: Gift[];
      events: AuditEvent[];
      reviews: PendingReview[];
      penalties?: Penalty[];
    }

    type MembershipOp =
      | 'assign-plan'
      | 'extend'
      | 'freeze'
      | 'unfreeze'
      | 'deactivate'
      | 'restore'
      | 'force-exit';

    // ---------------- 报表 ----------------

    interface ReportKpi {
      key: string;
      name: string;
      value: number | string | null;
      unit?: string | null;
      /** cents 金额 */
      money?: boolean;
    }

    interface ReportSeriesRow {
      label: string;
      values: Record<string, number | string | null>;
    }

    interface Report {
      kpis: ReportKpi[];
      columns: { key: string; name: string; money?: boolean }[];
      rows: ReportSeriesRow[];
      /** A：该报表的数据由别的包挂接，尚未接入时为 true（数据为空） */
      pending?: boolean;
    }

    // ---------------- billing 钱包类型（H3） ----------------

    interface WalletType {
      id?: number;
      code: string;
      name: string;
      description?: string | null;
      sort?: number;
      scope: 'PARTNER' | 'ALL';
      nature: 'PREPAID' | 'DEPOSIT';
      rechargeable: boolean;
      recharge_channels: string[];
      min_recharge_cents?: number | null;
      max_recharge_cents?: number | null;
      withdraw_mode: 'NONE' | 'EXCESS_ONLY' | 'ANYTIME' | 'ON_EXIT';
      withdraw_targets: string[];
      withdraw_fee_permille?: number | null;
      withdraw_min_interval_days?: number | null;
      transfer_out_to: string[];
      transfer_in_from: string[];
      consumable: boolean;
      payable_order_types: string[];
      auto_renew_source: boolean;
      freezable: boolean;
      penalizable: boolean;
      penalty_appeal_days?: number | null;
      required_source: 'NONE' | 'FIXED' | 'FROM_PLANS';
      required_fixed_cents?: number | null;
      required_aggregate?: 'SUM' | 'MAX';
      shortfall_action: 'WARN' | 'RESTRICT' | 'SUSPEND';
      shortfall_grace_days?: number | null;
      exit_mode: 'REFUND_AFTER_HOLD' | 'TO_MAIN_CASH' | 'MANUAL';
      exit_hold_days?: number | null;
      allow_gift: boolean;
      dual_review: string[];
      invoice_mode: 'NONE' | 'ON_CONSUME' | 'ON_RECHARGE';
      status: 'ACTIVE' | 'DISABLED';
      /** 已被使用（有账户 / 流水）：部分字段锁定 */
      in_use?: boolean;
    }
  }
}
