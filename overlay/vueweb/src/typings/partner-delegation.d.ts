/**
 * 合作伙伴 · 委托（F 包）前端类型。契约 product/13 §7、§8；接口细节照 P5 §9.2（前缀按契约 §3 改为 /api/v1/partner/delegations/{customer,workbench}）。
 * 后端字段有出入时由 service/api/partner-delegation.ts 的 normalize* 兜底，页面只认这里的形状。
 */
declare namespace Api {
  namespace PartnerDelegation {
    type Status =
      | 'DRAFT'
      | 'PENDING_ACCEPT'
      | 'DECLINED'
      | 'EXPIRED'
      | 'CANCELLED'
      | 'PREPARING'
      | 'PREPARE_FAILED'
      | 'READY'
      | 'IN_PROGRESS'
      | 'PAUSED'
      | 'SUBMITTED'
      | 'REJECTED'
      | 'APPROVED'
      | 'PUBLISHING'
      | 'PUBLISHED'
      | 'PUBLISH_FAILED'
      | 'ACCEPTANCE'
      | 'ROLLED_BACK'
      | 'COMPLETED'
      | 'CLOSED'
      | 'TERMINATED';

    type Kind = 'build_new' | 'modify' | 'data';
    type DataOp = 'view' | 'create' | 'update' | 'delete';
    type SystemMode = 'new' | 'modify' | 'data' | 'reference_only';
    type AiPayer = 'PARTNER' | 'CUSTOMER';
    type StaffRole = 'lead' | 'builder' | 'data_operator' | 'viewer' | 'reviewer';
    type Target = 'sandbox' | 'production';

    interface ScopeColumn {
      column_id: number;
      column_name?: string;
      ops: DataOp[];
    }

    interface ScopeSystem {
      system_id: number;
      system_name?: string;
      mode: SystemMode;
      columns: ScopeColumn[];
    }

    interface SensitiveField {
      system_id: number;
      column_id: number;
      field_code: string;
      field_name?: string;
      mask_rule?: string;
    }

    interface Scope {
      systems: ScopeSystem[];
      objects: { publish_config: boolean; data_factory: boolean; ai_tools: boolean; ai_studio: boolean };
      sensitive_fields: SensitiveField[];
      with_sample_data: boolean;
      bulk_delete_confirm: number;
    }

    interface Milestone {
      title: string;
      done: boolean;
      note?: string | null;
    }

    interface Delegation {
      id: number;
      no: string;
      status: Status;
      flags: string[];
      types: Kind[];
      customer_company_id: number;
      customer_name: string | null;
      partner_subject_id: number;
      partner_name: string | null;
      membership_id: number | null;
      template_code: string | null;
      scope: Scope;
      accept_by: string | null;
      first_enter_by: string | null;
      deliver_by: string | null;
      access_expires_at: string | null;
      ai_payer: AiPayer;
      ai_cap_points: number | null;
      max_staff: number | null;
      reviewer_user_ids: number[];
      requirement_md: string;
      attachment_file_ids: number[];
      milestones: Milestone[];
      sandbox_company_id: number | null;
      sandbox_state: string | null;
      round: number;
      created_at: string | null;
      accepted_at: string | null;
      first_entered_at: string | null;
      submitted_at: string | null;
      published_at: string | null;
      completed_at: string | null;
      closed_at: string | null;
      terminated_reason: string | null;
      /** PAUSED 时谁暂停的：CUSTOMER 企业可自己恢复；PLATFORM / FREEZE / COOP 只能平台恢复 */
      paused_by: string | null;
      allowed_actions: string[];
      /** 伙伴工作台详情带审核记录（含驳回意见，不含审核人是谁） */
      submissions?: Submission[];
      // ---- 第二批 W4：平台 / 企业详情用 ----
      sent_at?: string | null;
      terminated_at?: string | null;
      /** CUSTOMER / PARTNER / PLATFORM / SYSTEM（伙伴侧不给） */
      terminated_by?: string | null;
      terminate_requested_at?: string | null;
      terminate_request_reason?: string | null;
      /** 授权同步失败的原因（定时任务每分钟重试；伙伴侧不给） */
      access_sync_error?: string | null;
      /** 伙伴退出 / 合作结束时正在发布：发布结束后自动终止 */
      terminate_deferred?: boolean;
      /** 平台侧：发布中的单子卡了多久 */
      publishing?: PublishingInfo | null;
      /** 平台侧：待复核的「终止卡住的发布」单 */
      pending_review?: AdminReview | null;
      /** 平台详情 */
      staff?: Staff[];
      sessions?: Session[];
      publishes?: PublishRecord[];
      force_terminate_check?: ForceTerminateCheck | null;
    }

    interface PublishingInfo {
      since: string | null;
      minutes: number;
      stuck_after_minutes: number;
      timed_out: boolean;
      task_id?: string | null;
      sandbox_state?: string | null;
    }

    interface ForceTerminateCheck extends PublishingInfo {
      /** 沙箱此刻报的任务状态；查不到为 UNKNOWN */
      task_state: string;
      task_ended: boolean;
      allowed: boolean;
      pending_review?: AdminReview | null;
    }

    /** Core 双人审核单（/admin/reviews 同形） */
    interface AdminReview {
      id: number;
      action: string;
      target_type: string;
      target_id: string;
      status: 'PENDING' | 'EXECUTED' | 'FAILED' | 'REJECTED' | string;
      reason: string | null;
      requested_by: number;
      reviewed_by: number | null;
      payload: Record<string, any>;
      result: Record<string, any> | null;
      review_note: string | null;
      created_at: string | null;
      reviewed_at: string | null;
    }

    interface PublishRecord {
      id: number;
      submission_id: number;
      /** PUBLISHING / PUBLISHED / FAILED / ABANDONED */
      status: string;
      task_id: string | null;
      rollback_task_id: string | null;
      created_at: string | null;
      published_at: string | null;
      rollback_until: string | null;
    }

    type AttentionKind = 'publishing_stuck' | 'sync_error' | 'terminate_deferred' | 'publish_abandoned' | 'pending_review';

    interface AdminSummary {
      by_status: Partial<Record<Status, number>>;
      attention: Record<AttentionKind, number>;
      open: number;
      publishing_stuck_minutes: number;
    }

    interface FeatureFlags {
      delegation_enabled: boolean;
      sandbox_enabled: boolean;
    }

    interface DraftInput {
      partner_subject_id: number | null;
      membership_id?: number | null;
      template_code: string;
      types: Kind[];
      scope: Scope;
      accept_hours?: number;
      first_enter_hours?: number;
      deliver_by: string | null;
      access_expires_at?: string | null;
      ai_payer: AiPayer;
      ai_cap_points: number | null;
      max_staff: number | null;
      reviewer_user_ids: number[];
      requirement_md: string;
      attachment_file_ids: number[];
    }

    interface Template {
      code: string;
      name: string;
      types: Kind[];
      description?: string | null;
      scope_json?: Partial<Scope> | null;
      requires_sandbox?: boolean;
      /** 后端按沙箱开关算：沙箱没开时需要沙箱的模板 available=false */
      available?: boolean;
    }

    interface PartnerOption {
      partner_subject_id: number;
      name: string;
      membership_id: number | null;
      role_type_code?: string | null;
      role_type_name?: string | null;
      capabilities: string[];
    }

    interface TimelineItem {
      seq: number;
      event: string;
      actor_side: string | null;
      actor_name?: string | null;
      from_status?: string | null;
      to_status?: string | null;
      payload?: Record<string, unknown> | null;
      created_at: string | null;
    }

    interface Staff {
      user_id: number;
      name: string | null;
      mobile_tail?: string | null;
      role: StaffRole;
      side: 'partner' | 'customer';
      status?: string | null;
      first_entered_at?: string | null;
    }

    interface Session {
      id: number;
      user_id: number;
      user_name?: string | null;
      target_kind: Target;
      ip: string | null;
      ua?: string | null;
      issued_at: string | null;
      last_seen_at?: string | null;
      expires_at?: string | null;
      revoked_at?: string | null;
      revoke_reason?: string | null;
    }

    interface AuditLog {
      id: number | string;
      request_id?: string;
      real_user_id: number;
      user_name?: string | null;
      mode: Target;
      method: string;
      path: string;
      object_type?: string | null;
      object_id?: string | null;
      status: number;
      duration_ms?: number | null;
      ip?: string | null;
      at: string;
    }

    interface DataChange {
      id: number;
      batch_id?: string | null;
      user_id: number;
      user_name?: string | null;
      op: 'create' | 'update' | 'delete';
      system_id: number;
      column_id: number;
      definition_id?: number | null;
      instance_id: string | null;
      before: Record<string, unknown> | null;
      after: Record<string, unknown> | null;
      status?: string | null;
      created_at: string | null;
      rolled_back_at: string | null;
      rollback_result: string | null;
    }

    interface RollbackResult {
      ok: number;
      skipped: { id: number; reason: string }[];
      failed: { id: number; reason: string }[];
    }

    interface Submission {
      id: number;
      round: number;
      status: 'pending' | 'approved' | 'rejected' | 'withdrawn' | string;
      partner_note?: string | null;
      lint?: { level: string; msg: string; ref?: string | null }[];
      summary?: Record<string, unknown> | null;
      reviewer_user_id?: number | null;
      comments?: unknown;
      /** 总体审核意见（驳回原因 / 通过备注） */
      comment?: string | null;
      /** 逐对象意见：键 = 差异节点键 / 数据行键 */
      comment_items?: Record<string, string>;
      /** 数据维护委托：本轮（上次提交之后到这次提交）的数据变更统计 */
      data_summary?: { create: number; update: number; delete: number; total: number; rolled_back: number } | null;
      created_at?: string | null;
      reviewed_at?: string | null;
    }

    interface Precheck {
      ok: boolean;
      quota_issues: { key?: string; name?: string; msg?: string; code?: string; limit?: number | null; used?: number | null; need?: number }[];
      conflicts: { key?: string; type?: string; name?: string; reason?: string; resolution?: string | null; ref?: string; msg?: string }[];
      blocking_lint: { level?: string; code?: string; msg: string; ref?: string | null }[];
    }

    interface EnterCode {
      code: string;
      expires_at: string | null;
    }

    interface StaffCandidate {
      user_id: number;
      name: string;
      mobile_tail?: string | null;
      roles?: string[];
      busy_count?: number;
    }

    interface DesignLock {
      id: number;
      company_id: number;
      company_name?: string | null;
      system_id: number;
      system_name?: string | null;
      delegation_id: number;
      delegation_no?: string | null;
      locked_at: string | null;
      expected_end_at?: string | null;
    }

    interface ExchangeResult {
      token: string;
      expires_at: string | null;
      idle_minutes?: number;
      delegate: {
        delegation_id: number;
        delegation_no?: string;
        mode: Target;
        target_company_id: number;
        target_company_name?: string | null;
        partner_name?: string | null;
        real_user_id?: number;
        user_display?: string | null;
        mobile_tail?: string | null;
        /** 委托访问有效期 */
        expires_at?: string | null;
        /** 本次委托 token 到期时间 */
        token_expires_at?: string | null;
      };
    }
  }
}
