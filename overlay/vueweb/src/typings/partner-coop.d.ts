/**
 * 合作伙伴「名录、主页、合作、公海、新客线索、对话」接口类型（D 包；契约 product/13 §3，P3）。
 *
 * 路径前缀（网关原样转发到 partner-service）：
 *   企业端 / 伙伴端 / 对话 / 平台客服：/api/v1/partner/coop/**（伙伴端在 partner/ 子前缀下）
 *   平台端：                           /api/v1/partner/admin/coop/**（网关要求平台管理员）
 * 返回统一 {code, message, data}，code = 'OK' 才算成功。
 * 企业端看不到伙伴数字分（Z13）：名录卡片只有星级、标签、答复时长区间、服务企业数区间。
 */
declare namespace Api {
  namespace PartnerCoop {
    type CoopStatus = 'draft' | 'pending' | 'need_info' | 'accepted' | 'rejected' | 'expired' | 'withdrawn' | 'ended' | 'disputed' | 'frozen';
    type Side = 'company' | 'partner';
    type CoopAction =
      | 'accept'
      | 'reject'
      | 'need_info'
      | 'confirm'
      | 'decline'
      | 'supply'
      | 'withdraw'
      | 'end'
      | 'dispute'
      | 'contract';

    interface DictItem {
      code: string;
      name: string;
      parent_code?: string | null;
    }

    type Dicts = Record<string, DictItem[]>;

    interface Paged<T> {
      items: T[];
      total: number;
      page?: number;
      page_size?: number;
    }

    interface PartnerCard {
      subject_id: number;
      name: string | null;
      logo_url: string | null;
      slogan: string | null;
      role_codes: string[];
      tags: string[];
      score_tags: string[];
      stars: number | null;
      review_count: number;
      newcomer: boolean;
      regions: string[];
      remote_ok: boolean;
      price_band: string | null;
      response_band: string | null;
      served_band: string;
      case_count: number;
      promo: boolean;
      newcomer_slot: boolean;
    }

    interface Qualification {
      type_code: string;
      name: string;
      cert_no: string | null;
      /** 后端可能给 null；声明成可选便于绑定日期框 */
      valid_from?: string;
      valid_to?: string;
      expired?: boolean;
      file_ids: string[];
      images?: (string | null)[];
    }

    interface CaseItem {
      title: string;
      client_industry?: string;
      client_name: string | null;
      client_name_authorized: boolean;
      period: string | null;
      summary: string;
      image_file_ids: string[];
      images?: (string | null)[];
      cooperation_id?: number | null;
      verified?: boolean;
      market_product_id?: number | null;
    }

    interface ProfileVersion {
      id: number;
      status: 'draft' | 'pending' | 'approved' | 'rejected' | string;
      brand_name: string | null;
      logo_file_id: string | null;
      logo_url: string | null;
      slogan: string | null;
      intro: string | null;
      qualifications: Qualification[];
      cases: CaseItem[];
      submitted_at: string | null;
      reviewed_at: string | null;
      reject_reasons: Record<string, string> | string[];
    }

    interface ProfileFree {
      tags: string[];
      industries: string[];
      regions: string[];
      remote_ok: boolean;
      price_band?: string;
      team_size_band?: string;
      founded_year?: number;
      promise: string[] | Record<string, unknown>;
      contact_name: string | null;
      contact_mobile: string | null;
      contact_email: string | null;
      contact_email_verified: boolean;
    }

    interface ProfileView {
      free: ProfileFree;
      live: ProfileVersion | null;
      draft: ProfileVersion | null;
      pending: ProfileVersion | null;
      last_rejected: ProfileVersion | null;
      versions: { id: number; status: string; submitted_at: string | null; reviewed_at: string | null; reject_reasons: unknown }[];
      case_limit: number;
    }

    interface PartnerDetail extends PartnerCard {
      listed: boolean;
      is_self: boolean;
      home: ProfileVersion | null;
      industries: string[];
      team_size_band: string | null;
      founded_year: number | null;
      promise: unknown;
      active_cooperation: { id: number; status: CoopStatus } | null;
      blocked: boolean;
    }

    interface ListingCondition {
      key: string;
      name: string;
      passed: boolean;
      reasons: string[];
    }

    interface ListingStatus {
      listed: boolean;
      conditions: ListingCondition[];
    }

    interface DemandInput {
      type_code: string;
      title?: string;
      budget_band: string;
      expect_start?: string | null;
      expect_end?: string | null;
      description: string;
      attachment_file_ids?: string[];
      contact_name?: string;
      contact_mobile?: string;
      contact_email?: string;
      share_contact_on_accept?: boolean;
      visibility?: 'directed' | 'public';
      partner_subject_ids?: number[];
      pool_days?: number;
      submit?: boolean;
    }

    interface CoopSummary {
      id: number;
      status: CoopStatus;
      origin: string;
      initiator_side: Side;
      role_code: string | null;
      subject_id: number;
      partner_name: string;
      company_id: number | null;
      company_name: string | null;
      demand: { type_code: string; budget_band: string; title: string | null } | null;
      sla_due_at: string | null;
      expire_at: string | null;
      overdue: boolean;
      reason_code: string | null;
      accepted_at: string | null;
      ended_at: string | null;
      updated_at: string | null;
      created_at?: string | null;
      conversation_id: number | null;
      unread: boolean;
    }

    interface FileRef {
      file_id: string;
      url: string;
      name?: string | null;
    }

    interface CoopDemand {
      id: number;
      type_code: string;
      title: string | null;
      budget_band: string;
      expect_start: string | null;
      expect_end: string | null;
      description: string;
      attachments: FileRef[];
      contact_name: string | null;
      contact_mobile: string | null;
      contact_email: string | null;
      share_contact_on_accept: boolean;
      visibility: string;
      created_at: string | null;
    }

    interface CoopDetail extends CoopSummary {
      need_info_question: string | null;
      reason_text: string | null;
      proposal: { direction?: string | null; summary?: string; price_band?: string | null; file_ids?: string[] } | unknown[];
      responded_at: string | null;
      frozen_at: string | null;
      ended_by_side: Side | 'system' | 'platform' | null;
      demands: CoopDemand[];
      timeline: { type: string; from: string | null; to: string | null; side: string; at: string; payload: Record<string, unknown> }[];
      contracts: { id: number; uploader_side: Side; files: FileRef[]; signed_at: string | null; amount_cents: number | null; confirmed: boolean; created_at: string }[];
      actions: CoopAction[];
      partner?: PartnerCard | { subject_id: number; name: string };
      customer?: { company_id: number; name: string; industry_code: string | null; region_code: string | null; contact_email: string | null };
    }

    interface Outreach {
      id: number;
      status: 'pending' | 'intent' | 'declined' | 'expired' | 'blocked' | 'applied' | 'closed';
      message: string;
      direction: string | null;
      source: 'search' | 'pool' | 'lead';
      partner?: PartnerCard | { subject_id: number; name: string };
      company_name?: string;
      expire_at: string | null;
      intent_at: string | null;
      protect_until: string | null;
      created_at: string | null;
      conversation_id: number | null;
      cooperation_id: number | null;
      can_apply?: boolean;
    }

    interface Prefs {
      allow_outreach: boolean;
      in_pool: boolean;
      sms_notify: boolean;
      allow_new_lead: boolean;
      contact_email: string | null;
      contact_email_verified: boolean;
      /** 后端没填时给 null；声明成可选是为了能直接绑下拉框 */
      industry_code?: string;
      region_code?: string;
      size_band?: string;
      can_edit?: boolean;
    }

    interface BlockItem {
      id: number;
      subject_id: number;
      company_id: number | null;
      name: string;
      created_at: string | null;
    }

    interface Quota {
      limit: number;
      used: number;
      plan_limit: number;
      tier: string | null;
      tier_cap: number | null;
    }

    interface Lead {
      id: number;
      type: 'public_demand' | 'profile';
      status: string;
      company_name: string;
      company_id: number | null;
      industry_code: string | null;
      region_code: string | null;
      size_band: string | null;
      age_band: string | null;
      demand: { type_code: string; title: string | null; budget_band: string; description: string; expect_start: string | null; expect_end: string | null } | null;
      claim_count: number;
      max_claims: number;
      expire_at: string | null;
      created_at: string | null;
      claims?: { id: number; subject_id: number; status: string; claimed_at: string; release_reason: string | null; partner_name: string }[];
    }

    interface Claim {
      claim_id: number;
      status: 'claimed' | 'followed' | 'intent' | 'converted' | 'released' | string;
      claimed_at: string;
      followup_due_at: string | null;
      protect_until: string | null;
      release_reason: string | null;
      outreach_id: number | null;
      lead: Lead | null;
    }

    interface CompanyHit {
      company_ref: string;
      name: string;
      industry_code: string | null;
      region_code: string | null;
      city: string | null;
      size_band: string | null;
      age_band: string | null;
    }

    interface Followup {
      kind: 'phone' | 'chat' | 'visit' | 'note';
      content: string;
      actor_side?: string;
      created_at: string;
    }

    interface NcAssignment {
      assignment_id: number;
      lead_id: number;
      status: 'assigned' | 'contacted' | 'converted' | 'recalled' | 'handed_over' | string;
      lead_status: string | null;
      company_name: string | null;
      contact_name: string | null;
      contact_mobile: string | null;
      industry_code: string | null;
      region: string | null;
      registered_at: string | null;
      assigned_at: string;
      first_contact_due_at: string;
      contacted_at: string | null;
      protect_until: string | null;
      end_reason: string | null;
      followups: Followup[];
    }

    interface NcLeadAdmin {
      id: number;
      company_id: number;
      company_name: string;
      contact_name: string | null;
      contact_mobile: string | null;
      region: string | null;
      stage: string;
      status: string;
      assign_count: number;
      created_at: string;
      assignments: {
        id: number;
        assignee_type: 'platform' | 'partner';
        assignee_user_id: number | null;
        staff_name: string | null;
        subject_id: number | null;
        partner_name: string | null;
        status: string;
        assigned_at: string;
        first_contact_due_at: string;
        contacted_at: string | null;
        end_reason: string | null;
        followups: Followup[];
      }[];
      [k: string]: unknown;
    }

    interface NcStatRow {
      key: string | number;
      name?: string | null;
      assigned: number;
      contacted: number;
      on_time_rate: number;
      converted: number;
      conversion_rate: number;
    }

    interface NcStats {
      days: number;
      total: number;
      converted: number;
      conversion_rate: number;
      by_status: Record<string, number>;
      by_type: NcStatRow[];
      by_staff: NcStatRow[];
      by_partner: NcStatRow[];
    }

    interface Staff {
      id: number;
      user_id: number;
      name: string;
      regions: string[];
      enabled: boolean | number;
      last_assigned_at: string | null;
    }

    interface Conversation {
      id: number;
      type: 'outreach' | 'cooperation';
      ref_id: number;
      status: 'restricted' | 'open' | 'readonly' | 'archived';
      counterpart: string;
      unread: number | boolean;
      last_message: string | null;
      last_message_at: string | null;
    }

    interface Message {
      id: number;
      side: Side | 'system';
      mine: boolean;
      kind: 'text' | 'image' | 'file' | 'card' | 'system';
      body: string | null;
      file: FileRef | null;
      masked: boolean;
      created_at: string;
      read: boolean;
    }

    interface MessagePage {
      conversation: {
        id: number;
        type: 'outreach' | 'cooperation';
        ref_id: number;
        status: Conversation['status'];
        my_side: Side;
        can_send: boolean;
        masking: boolean;
        show_intent_bar: boolean;
        other_read_id: number;
      };
      items: Message[];
    }

    interface Listing {
      subject_id: number;
      name: string | null;
      listed: boolean;
      reasons: { key: string; text: string }[];
      score: number;
      tier: string | null;
      in_protection: boolean;
      paid_boost: number;
      promo: boolean;
      rank_base: number;
      response_factor: number;
      activity_factor: number;
      served_count: number;
      recomputed_at: string | null;
    }

    interface Promotion {
      id: number;
      subject_id: number;
      partner_name: string;
      starts_at: string;
      ends_at: string;
      note: string | null;
    }

    interface Hold {
      id: number;
      subject_id: number;
      partner_name: string;
      kind: 'DELIST' | 'NO_OUTREACH';
      until: string;
      reason: string;
      ref: string | null;
    }

    interface ReviewItem {
      id: number;
      subject_id: number;
      partner_name: string;
      status: string;
      submitted_at: string | null;
      overdue: boolean;
    }

    interface ReviewDetail {
      version: ProfileVersion;
      live: ProfileVersion | null;
      free: ProfileFree | null;
      partner_name: string;
    }

    interface Report {
      id: number;
      target_type: 'message' | 'outreach' | 'partner' | 'company';
      target_id: number;
      category: string;
      description: string | null;
      status: string;
      result_code: string | null;
      low_priority: boolean | number;
      subject_id: number | null;
      partner_name: string | null;
      reporter_name: string;
      conversation_id?: number | null;
      created_at: string;
      evidence: unknown;
      [k: string]: unknown;
    }

    interface AdminConfig {
      values: Record<string, unknown>;
      defaults: Record<string, unknown>;
      paid_hard_cap: number;
    }
  }
}
