import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { PartnerApiError } from './partner-core';

/**
 * 合作伙伴「名录、主页、合作、公海、新客线索、对话」接口（D 包；契约 product/13 §3，P3）。
 *
 *   /api/v1/partner/coop/**              企业端（名录、需求单、合作、邀约、偏好、拉黑举报）、对话、平台客服的新客线索
 *   /api/v1/partner/coop/partner/**      伙伴端（主页、合作、公海、搜索企业、邀约、新客线索）
 *   /api/v1/partner/admin/coop/**        平台端（网关要求平台管理员）
 *
 * 为什么用裸 axios：partner-service 统一返回 {code:'OK', message, data}，service/request 的实例按 '0000' 判成功不能用。
 * 错误统一转成 partner-core 的 PartnerApiError，页面用 @/components/partner 的 handlePartnerError / partnerErrorText 出文案或弹窗。
 * 伙伴身份由后端按 X-Company-Id 判，前端从不传 partner_id（P3 §7）。
 */

const COOP = '/api/v1/partner/coop';
const PARTNER = '/api/v1/partner/coop/partner';
const ADMIN = '/api/v1/partner/admin/coop';

export type Dicts = Api.PartnerCoop.Dicts;
export type DictItem = Api.PartnerCoop.DictItem;
export type PartnerCard = Api.PartnerCoop.PartnerCard;
export type PartnerDetail = Api.PartnerCoop.PartnerDetail;
export type ProfileView = Api.PartnerCoop.ProfileView;
export type ProfileVersion = Api.PartnerCoop.ProfileVersion;
export type ProfileFree = Api.PartnerCoop.ProfileFree;
export type Qualification = Api.PartnerCoop.Qualification;
export type CaseItem = Api.PartnerCoop.CaseItem;
export type ListingStatus = Api.PartnerCoop.ListingStatus;
export type DemandInput = Api.PartnerCoop.DemandInput;
export type CoopSummary = Api.PartnerCoop.CoopSummary;
export type CoopDetail = Api.PartnerCoop.CoopDetail;
export type CoopStatus = Api.PartnerCoop.CoopStatus;
export type Outreach = Api.PartnerCoop.Outreach;
export type Prefs = Api.PartnerCoop.Prefs;
export type BlockItem = Api.PartnerCoop.BlockItem;
export type Lead = Api.PartnerCoop.Lead;
export type Claim = Api.PartnerCoop.Claim;
export type Quota = Api.PartnerCoop.Quota;
export type CompanyHit = Api.PartnerCoop.CompanyHit;
export type NcAssignment = Api.PartnerCoop.NcAssignment;
export type NcLeadAdmin = Api.PartnerCoop.NcLeadAdmin;
export type NcStats = Api.PartnerCoop.NcStats;
export type Staff = Api.PartnerCoop.Staff;
export type Conversation = Api.PartnerCoop.Conversation;
export type Message = Api.PartnerCoop.Message;
export type MessagePage = Api.PartnerCoop.MessagePage;
export type Listing = Api.PartnerCoop.Listing;
export type Promotion = Api.PartnerCoop.Promotion;
export type Hold = Api.PartnerCoop.Hold;
export type ReviewItem = Api.PartnerCoop.ReviewItem;
export type ReviewDetail = Api.PartnerCoop.ReviewDetail;
export type Report = Api.PartnerCoop.Report;
export type AdminConfig = Api.PartnerCoop.AdminConfig;
export type Paged<T> = Api.PartnerCoop.Paged<T>;

function headers(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function unwrap<T>(body: unknown, status?: number): T {
  if (body && typeof body === 'object' && 'code' in body) {
    const env = body as { code: string; message?: string; data: T };
    if (env.code !== 'OK' && env.code !== 'ok') {
      throw new PartnerApiError(String(env.code), env.message || '', env.data, status);
    }
    return env.data;
  }
  return body as T;
}

/** HTTP 4xx/5xx 的回包也是信封：转成 PartnerApiError，页面只认一种错误 */
function rethrow(e: unknown): never {
  if (axios.isAxiosError(e) && e.response?.data && typeof e.response.data === 'object' && 'code' in e.response.data) {
    const d = e.response.data as { code: string; message?: string; data?: unknown };
    throw new PartnerApiError(String(d.code), d.message || '', d.data, e.response.status);
  }
  throw e;
}

async function get<T>(path: string, params?: object): Promise<T> {
  try {
    const res = await axios.get(`${getServiceBaseURL()}${path}`, { headers: headers(), params });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    if (e instanceof PartnerApiError) throw e;
    return rethrow(e);
  }
}

async function send<T>(method: 'post' | 'put' | 'delete', path: string, body?: unknown): Promise<T> {
  try {
    const url = `${getServiceBaseURL()}${path}`;
    const res =
      method === 'delete'
        ? await axios.delete(url, { headers: headers(), data: body })
        : await axios[method](url, body ?? {}, { headers: headers() });
    return unwrap<T>(res.data, res.status);
  } catch (e) {
    if (e instanceof PartnerApiError) throw e;
    return rethrow(e);
  }
}

function items<T>(d: unknown): T[] {
  if (Array.isArray(d)) return d as T[];
  if (d && typeof d === 'object' && Array.isArray((d as { items?: unknown }).items)) return (d as { items: T[] }).items;
  return [];
}

// =====================================================================
// 字典、名称与小工具（页面共用）
// =====================================================================

export const COOP_STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'danger' | 'info' | 'primary' }> = {
  draft: { label: '草稿', type: 'info' },
  pending: { label: '待答复', type: 'warning' },
  need_info: { label: '待补充信息', type: 'warning' },
  accepted: { label: '合作中', type: 'success' },
  rejected: { label: '已拒绝', type: 'info' },
  expired: { label: '已超时关闭', type: 'info' },
  withdrawn: { label: '已撤回', type: 'info' },
  ended: { label: '已结束', type: 'info' },
  disputed: { label: '争议中', type: 'danger' },
  frozen: { label: '已冻结', type: 'danger' },
};

export const OUTREACH_STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'danger' | 'info' | 'primary' }> = {
  pending: { label: '待企业回应', type: 'warning' },
  intent: { label: '企业有意向', type: 'success' },
  declined: { label: '暂不需要', type: 'info' },
  expired: { label: '已过期', type: 'info' },
  blocked: { label: '已被拉黑', type: 'danger' },
  applied: { label: '已提交申请', type: 'primary' },
  closed: { label: '已关闭', type: 'info' },
};

export const CLAIM_STATUS: Record<string, string> = {
  claimed: '已领取，待跟进',
  followed: '已发邀约',
  intent: '企业有意向',
  converted: '已成交',
  released: '已释放',
};

export const NC_STATUS: Record<string, string> = {
  assigned: '待首次联系',
  contacted: '跟进中',
  converted: '已转化',
  recalled: '已收回',
  handed_over: '已转交伙伴',
  unassigned: '待分配',
  closed: '已关闭',
  lost: '已流失',
};

export const ORIGIN_NAMES: Record<string, string> = {
  company: '企业发起',
  outreach: '伙伴邀约',
  pool: '公海线索',
  lead: '新客线索',
  market: '应用市场',
  referral: '扫码推荐',
};

export const FOLLOWUP_KINDS: Record<string, string> = { phone: '电话', chat: '在线沟通', visit: '上门拜访', note: '备注' };

export const REPORT_RESULTS: Record<string, string> = {
  REJECT: '驳回（不成立）',
  WARN: '警告',
  DEDUCT: '扣分',
  NO_OUTREACH: '限制主动联系',
  DELIST: '下架名录',
  EXPEL_PROPOSAL: '提请清退',
};

export function dictName(dicts: Dicts | null | undefined, kind: string, code: string | null | undefined): string {
  if (!code) return '';
  return dicts?.[kind]?.find(d => d.code === code)?.name ?? code;
}

export function dictNames(dicts: Dicts | null | undefined, kind: string, codes: string[] | null | undefined): string {
  return (codes ?? []).map(c => dictName(dicts, kind, c)).join('、');
}

export function fmtTime(s: string | null | undefined): string {
  if (!s) return '';
  return String(s).replace('T', ' ').slice(0, 16);
}

/** 距离截止还有多久（负数 = 已超时）；页面显示「剩 x 小时」 */
export function leftText(due: string | null | undefined): { text: string; danger: boolean } {
  if (!due) return { text: '', danger: false };
  const ms = new Date(String(due).replace(' ', 'T')).getTime() - Date.now();
  if (Number.isNaN(ms)) return { text: '', danger: false };
  if (ms <= 0) return { text: '已超时', danger: true };
  const h = Math.floor(ms / 3600000);
  if (h >= 24) return { text: `剩 ${Math.floor(h / 24)} 天 ${h % 24} 小时`, danger: false };
  return { text: `剩 ${h} 小时 ${Math.floor((ms % 3600000) / 60000)} 分`, danger: h < 2 };
}

// =====================================================================
// 企业端：名录、需求单与合作、邀约、偏好
// =====================================================================

export function fetchDicts() {
  return get<Dicts>(`${COOP}/directory/dicts`);
}

export interface DirectoryQuery {
  keyword?: string;
  role?: string;
  industry?: string;
  region?: string;
  tags?: string;
  score_tags?: string;
  price?: string;
  resp?: number | null;
  sort?: 'composite' | 'score' | 'response' | 'served' | 'newest';
  page?: number;
  page_size?: number;
}

export function fetchDirectory(q: DirectoryQuery) {
  return get<Paged<PartnerCard>>(`${COOP}/directory/partners`, q);
}

export function fetchPartnerDetail(sid: number) {
  return get<PartnerDetail>(`${COOP}/directory/partners/${sid}`);
}

export async function fetchDemands() {
  return items<Record<string, unknown>>(await get<unknown>(`${COOP}/demands`));
}

export function createDemand(body: DemandInput) {
  return send<{ demand_id: number; cooperations: { subject_id: number; cooperation_id: number; appended: boolean; sla_due_at?: string }[]; contact_hint?: boolean }>(
    'post',
    `${COOP}/demands`,
    body,
  );
}

export function closeDemand(id: number) {
  return send<unknown>('post', `${COOP}/demands/${id}/close`);
}

export function fetchCompanyCooperations(q: { status?: string; initiator?: string; page?: number; page_size?: number }) {
  return get<Paged<CoopSummary>>(`${COOP}/cooperations`, q);
}

export function fetchCompanyCooperation(id: number) {
  return get<CoopDetail>(`${COOP}/cooperations/${id}`);
}

export type CompanyCoopAction = 'withdraw' | 'supply-info' | 'confirm' | 'decline' | 'end' | 'dispute' | 'contracts';

export function companyCoopAct(id: number, action: CompanyCoopAction, body: Record<string, unknown> = {}) {
  return send<CoopDetail>('post', `${COOP}/cooperations/${id}/${action}`, body);
}

export function companyConfirmContract(id: number) {
  return send<unknown>('post', `${COOP}/contracts/${id}/confirm`);
}

export async function fetchCompanyOutreaches(status?: string) {
  return items<Outreach>(await get<unknown>(`${COOP}/outreaches`, status ? { status } : undefined));
}

export function companyOutreachAct(id: number, action: 'intent' | 'decline' | 'block') {
  return send<Outreach>('post', `${COOP}/outreaches/${id}/${action}`);
}

export function fetchPrefs() {
  return get<Prefs>(`${COOP}/preferences`);
}

export function savePrefs(body: Partial<Prefs>) {
  return send<Prefs>('put', `${COOP}/preferences`, body);
}

export function sendPrefsVerifyEmail() {
  return send<{ sent: boolean }>('post', `${COOP}/preferences/verify-email`);
}

export function confirmEmailToken(token: string) {
  return send<{ verified: boolean }>('post', `${COOP}/email/verify`, { token });
}

export async function fetchCompanyBlocks() {
  return items<BlockItem>(await get<unknown>(`${COOP}/blocks`));
}

export function companyBlock(subjectId: number) {
  return send<unknown>('post', `${COOP}/blocks`, { subject_id: subjectId });
}

export function companyUnblock(subjectId: number) {
  return send<unknown>('delete', `${COOP}/blocks/${subjectId}`);
}

export interface ReportInput {
  target_type: 'message' | 'outreach' | 'partner' | 'company';
  target_id: number;
  category: string;
  description?: string;
}

export function companyReport(body: ReportInput) {
  return send<{ id: number }>('post', `${COOP}/reports`, body);
}

// =====================================================================
// 对话（双方共用）
// =====================================================================

export async function fetchConversations(side: 'company' | 'partner') {
  return items<Conversation>(await get<unknown>(`${COOP}/chat/conversations`, { side }));
}

export function fetchMessages(id: number, q: { after_id?: number; before_id?: number } = {}) {
  return get<MessagePage>(`${COOP}/chat/conversations/${id}/messages`, q);
}

export function sendMessage(id: number, body: { kind?: 'text' | 'image' | 'file'; body?: string; file_id?: string; file_name?: string }) {
  return send<{ id: number; masked: boolean; hint: string | null; file_hint: string | null }>('post', `${COOP}/chat/conversations/${id}/messages`, body);
}

export function markRead(id: number) {
  return send<unknown>('post', `${COOP}/chat/conversations/${id}/read`);
}

export function fetchUnreadCount() {
  return get<{ company: number; partner: number }>(`${COOP}/chat/unread-count`);
}

// =====================================================================
// 平台客服（平台企业成员）：分给自己的新客线索
// =====================================================================

export async function fetchStaffLeads() {
  return items<NcAssignment>(await get<unknown>(`${COOP}/staff/nc-leads`));
}

export function staffFollowup(leadId: number, kind: string, content: string) {
  return send<unknown>('post', `${COOP}/staff/nc-leads/${leadId}/followups`, { kind, content });
}

export function staffConvert(leadId: number) {
  return send<unknown>('post', `${COOP}/staff/nc-leads/${leadId}/convert`);
}

// =====================================================================
// 伙伴端
// =====================================================================

export function fetchMyProfile() {
  return get<ProfileView>(`${PARTNER}/profile`);
}

export function saveProfileFree(body: Partial<ProfileFree>) {
  return send<ProfileView>('put', `${PARTNER}/profile/free`, body);
}

export interface DraftInput {
  brand_name?: string | null;
  logo_file_id?: string | null;
  slogan?: string | null;
  intro?: string | null;
  qualifications?: Partial<Qualification>[];
  cases?: Partial<CaseItem>[];
}

export function saveProfileDraft(body: DraftInput) {
  return send<ProfileView>('put', `${PARTNER}/profile/draft`, body);
}

export function submitProfile() {
  return send<unknown>('post', `${PARTNER}/profile/submit`);
}

export function sendProfileVerifyEmail() {
  return send<{ sent: boolean }>('post', `${PARTNER}/profile/verify-email`);
}

export function fetchProfilePreview() {
  return get<PartnerDetail>(`${PARTNER}/profile/preview`);
}

export function fetchListingStatus() {
  return get<ListingStatus>(`${PARTNER}/listing-status`);
}

export function fetchPartnerCooperations(q: { status?: string; initiator?: string; page?: number; page_size?: number }) {
  return get<Paged<CoopSummary>>(`${PARTNER}/cooperations`, q);
}

export function fetchPartnerCooperation(id: number) {
  return get<CoopDetail>(`${PARTNER}/cooperations/${id}`);
}

export type PartnerCoopAction = 'accept' | 'reject' | 'need-info' | 'withdraw' | 'end' | 'dispute' | 'contracts';

export function partnerCoopAct(id: number, action: PartnerCoopAction, body: Record<string, unknown> = {}) {
  return send<CoopDetail>('post', `${PARTNER}/cooperations/${id}/${action}`, body);
}

export function partnerConfirmContract(id: number) {
  return send<unknown>('post', `${PARTNER}/contracts/${id}/confirm`);
}

export function fetchPoolLeads(q: { industry?: string; region?: string; size?: string; type?: string }) {
  return get<{ items: Lead[]; quota: Quota }>(`${PARTNER}/pool/leads`, q);
}

export function fetchPoolClaims() {
  return get<{ items: Claim[]; quota: Quota }>(`${PARTNER}/pool/claims`);
}

export function claimLead(id: number) {
  return send<{ claim_id: number; followup_due_at: string }>('post', `${PARTNER}/pool/leads/${id}/claim`);
}

export function releaseClaim(id: number) {
  return send<unknown>('post', `${PARTNER}/pool/claims/${id}/release`);
}

export async function searchCompanies(q: { keyword?: string; industry?: string; region?: string; size?: string }) {
  return items<CompanyHit>(await get<unknown>(`${PARTNER}/companies/search`, q));
}

export async function fetchPartnerOutreaches(status?: string) {
  return items<Outreach>(await get<unknown>(`${PARTNER}/outreaches`, status ? { status } : undefined));
}

export interface OutreachInput {
  source: 'search' | 'pool' | 'lead';
  company_ref?: string;
  claim_id?: number;
  assignment_id?: number;
  direction?: string;
  message: string;
}

export function sendOutreach(body: OutreachInput) {
  return send<Outreach>('post', `${PARTNER}/outreaches`, body);
}

export function applyOutreach(id: number, body: { summary: string; direction?: string; price_band?: string; file_ids?: string[] }) {
  return send<{ cooperation_id: number }>('post', `${PARTNER}/outreaches/${id}/apply`, body);
}

export function fetchPartnerNcLeads() {
  return get<{ items: NcAssignment[]; quota: Quota }>(`${PARTNER}/nc-leads`);
}

export function partnerNcFollowup(leadId: number, kind: string, content: string) {
  return send<unknown>('post', `${PARTNER}/nc-leads/${leadId}/followups`, { kind, content });
}

export async function fetchPartnerBlocks() {
  return items<BlockItem>(await get<unknown>(`${PARTNER}/blocks`));
}

/** 伙伴拉黑企业：以会话为凭据（伙伴拿不到企业 id） */
export function partnerBlock(conversationId: number) {
  return send<unknown>('post', `${PARTNER}/blocks`, { conversation_id: conversationId });
}

export function partnerUnblock(blockId: number) {
  return send<unknown>('delete', `${PARTNER}/blocks/${blockId}`);
}

export function partnerReport(body: ReportInput) {
  return send<{ id: number }>('post', `${PARTNER}/reports`, body);
}

// =====================================================================
// 平台端
// =====================================================================

export function fetchAdminConfig() {
  return get<AdminConfig>(`${ADMIN}/config`);
}

export function saveAdminConfig(values: Record<string, unknown>) {
  return send<{ values: Record<string, unknown> }>('put', `${ADMIN}/config`, { values });
}

export async function fetchAdminDicts(kind?: string) {
  return items<DictItem & { id: number; kind: string; sort: number; enabled: boolean | number }>(await get<unknown>(`${ADMIN}/dicts`, kind ? { kind } : undefined));
}

export function saveAdminDict(body: { id?: number; kind: string; code: string; name: string; parent_code?: string | null; sort?: number; enabled?: boolean }) {
  return body.id ? send<unknown>('put', `${ADMIN}/dicts/${body.id}`, body) : send<unknown>('post', `${ADMIN}/dicts`, body);
}

export function deleteAdminDict(id: number) {
  return send<unknown>('delete', `${ADMIN}/dicts/${id}`);
}

export interface SensitiveWord {
  id?: number;
  pattern: string;
  kind: 'word' | 'regex';
  scope: 'profile' | 'message' | 'all';
  action: 'block' | 'mask' | 'flag';
  enabled: boolean | number;
}

export async function fetchSensitiveWords() {
  return items<SensitiveWord>(await get<unknown>(`${ADMIN}/sensitive-words`));
}

export function saveSensitiveWord(body: SensitiveWord) {
  return body.id ? send<unknown>('put', `${ADMIN}/sensitive-words/${body.id}`, body) : send<unknown>('post', `${ADMIN}/sensitive-words`, body);
}

export function deleteSensitiveWord(id: number) {
  return send<unknown>('delete', `${ADMIN}/sensitive-words/${id}`);
}

export async function fetchProfileReviews(status = 'pending') {
  return items<ReviewItem>(await get<unknown>(`${ADMIN}/profile-reviews`, { status }));
}

export function fetchProfileReview(id: number) {
  return get<ReviewDetail>(`${ADMIN}/profile-reviews/${id}`);
}

export function decideProfileReview(id: number, approve: boolean, reasons: Record<string, string> = {}) {
  return send<unknown>('post', `${ADMIN}/profile-reviews/${id}/${approve ? 'approve' : 'reject'}`, { reasons });
}

export async function fetchListings(listed?: '' | '0' | '1') {
  return items<Listing>(await get<unknown>(`${ADMIN}/listings`, listed ? { listed } : undefined));
}

export function recomputeDirectory(subjectId?: number) {
  return send<unknown>('post', `${ADMIN}/directory/recompute`, subjectId ? { subject_id: subjectId } : {});
}

export async function fetchPromotions() {
  return items<Promotion>(await get<unknown>(`${ADMIN}/promotions`));
}

export function savePromotion(body: { subject_id: number; starts_at: string; ends_at: string; note?: string }) {
  return send<unknown>('post', `${ADMIN}/promotions`, body);
}

export function deletePromotion(id: number) {
  return send<unknown>('delete', `${ADMIN}/promotions/${id}`);
}

export async function fetchHolds() {
  return items<Hold>(await get<unknown>(`${ADMIN}/holds`));
}

export function liftHold(id: number) {
  return send<unknown>('post', `${ADMIN}/holds/${id}/lift`);
}

export function fetchAdminCooperations(q: { status?: string; origin?: string; overdue?: number; page?: number }) {
  return get<Paged<CoopSummary> & { stats: Record<string, number> }>(`${ADMIN}/cooperations`, q);
}

export function fetchAdminCooperation(id: number) {
  return get<CoopDetail & Record<string, unknown>>(`${ADMIN}/cooperations/${id}`);
}

export function adminCoopAct(id: number, action: 'freeze' | 'unfreeze' | 'resolve-dispute', body: Record<string, unknown> = {}) {
  return send<unknown>('post', `${ADMIN}/cooperations/${id}/${action}`, body);
}

export async function fetchReports(q: { status?: string } = {}) {
  return items<Report>(await get<unknown>(`${ADMIN}/reports`, q));
}

export function resolveReport(id: number, body: { result_code: string; days?: number | null; note?: string }) {
  return send<unknown>('post', `${ADMIN}/reports/${id}/resolve`, body);
}

/** 平台查看会话：必须写原因（关联的举报 / 争议），后端记审计日志 */
export function fetchAdminConversation(id: number, reason: string) {
  return get<{ conversation: Record<string, unknown>; items: Record<string, any>[] }>(`${ADMIN}/conversations/${id}`, { reason });
}

export function fetchAdminPool(q: { status?: string; page?: number } = {}) {
  return get<Paged<Lead>>(`${ADMIN}/pool/leads`, q);
}

export function adminAssignPool(id: number, subjectId: number) {
  return send<unknown>('post', `${ADMIN}/pool/leads/${id}/assign`, { subject_id: subjectId });
}

export function fetchAdminNcLeads(q: { status?: string; stage?: string; page?: number } = {}) {
  return get<Paged<NcLeadAdmin>>(`${ADMIN}/nc-leads`, q);
}

export function adminNcScan() {
  return send<{ created: number }>('post', `${ADMIN}/nc-leads/scan`);
}

export function adminNcAssign(id: number, body: { user_id?: number; subject_id?: number }) {
  return send<unknown>('post', `${ADMIN}/nc-leads/${id}/assign`, body);
}

export function adminNcConvert(id: number) {
  return send<unknown>('post', `${ADMIN}/nc-leads/${id}/convert`);
}

export function fetchNcStats(days = 90) {
  return get<NcStats>(`${ADMIN}/nc-stats`, { days });
}

export async function fetchStaff() {
  return items<Staff>(await get<unknown>(`${ADMIN}/staff`));
}

export function saveStaff(body: { id?: number; user_id: number; name: string; regions: string[]; enabled: boolean }) {
  return body.id ? send<unknown>('put', `${ADMIN}/staff/${body.id}`, body) : send<unknown>('post', `${ADMIN}/staff`, body);
}

export function deleteStaff(id: number) {
  return send<unknown>('delete', `${ADMIN}/staff/${id}`);
}
