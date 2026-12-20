import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/** GET /api/v1/weixin/access。edit 才显示下拉并允许进入。 */
export interface WeixinAccessDto {
  access: 'edit' | 'none';
}

/** GET/PUT /api/v1/weixin/config response */
export interface WeixinConfigDto {
  access?: 'view' | 'edit';
  company_id: number;
  company_name: string | null;
  callback_url: string;
  appid: string | null;
  /** jdy2-wxbind: appsecret_set —— 后台只说有没有存过，不回传密码 */
  appsecret_set?: boolean;
  token?: string | null;
  msg_template_id: string | null;
  enable_visitor: boolean;
  enable_cube: boolean;
  address: string | null;
  lng: number | null;
  lat: number | null;
  updated_at: string | null;
}

export interface WeixinConfigUpdateInput {
  appid?: string | null;
  appsecret?: string | null;
  token?: string | null;
  msg_template_id?: string | null;
  enable_visitor?: boolean;
  enable_cube?: boolean;
  address?: string | null;
  lng?: number | null;
  lat?: number | null;
}

function weixinHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function weixinUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/weixin${path}`;
}

/** GET /api/v1/weixin/access */
export async function fetchWeixinAccess(): Promise<WeixinAccessDto> {
  const res = await axios.get<WeixinAccessDto>(weixinUrl('/access'), {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** GET /api/v1/weixin/config */
export async function fetchWeixinConfig(): Promise<WeixinConfigDto> {
  const res = await axios.get<WeixinConfigDto>(weixinUrl('/config'), {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** PUT /api/v1/weixin/config */
export async function saveWeixinConfig(input: WeixinConfigUpdateInput): Promise<WeixinConfigDto> {
  const res = await axios.put<WeixinConfigDto>(weixinUrl('/config'), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

export type WeixinDomainVerifyBizType = 'general' | 'js_safe' | 'oauth';

/** Row of company_weixin_domain_verify */
export interface WeixinDomainVerifyDto {
  id: number;
  company_id: number;
  filename: string;
  content: string;
  biz_type: WeixinDomainVerifyBizType | string;
  public_url: string;
  created_at: string | null;
  updated_at: string | null;
}

export interface WeixinDomainVerifyInput {
  filename: string;
  content: string;
  biz_type?: WeixinDomainVerifyBizType | null;
}

/** Filename issued by WeChat, e.g. MP_verify_Ab12Cd34.txt */
export const WEIXIN_DOMAIN_VERIFY_FILENAME_PATTERN = /^MP_verify_[A-Za-z0-9]{1,64}\.txt$/;

/** GET /api/v1/weixin/domain-verify */
export async function fetchWeixinDomainVerifyList(): Promise<WeixinDomainVerifyDto[]> {
  const res = await axios.get<{ items: WeixinDomainVerifyDto[] }>(weixinUrl('/domain-verify'), {
    headers: weixinHeaders(),
  });
  return res.data.items ?? [];
}

/** PUT /api/v1/weixin/domain-verify */
export async function saveWeixinDomainVerify(
  input: WeixinDomainVerifyInput,
): Promise<WeixinDomainVerifyDto> {
  const res = await axios.put<WeixinDomainVerifyDto>(weixinUrl('/domain-verify'), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** DELETE /api/v1/weixin/domain-verify/{id} */
export async function deleteWeixinDomainVerify(id: number): Promise<void> {
  await axios.delete(weixinUrl(`/domain-verify/${id}`), {
    headers: weixinHeaders(),
  });
}

export function extractWeixinErrorMessage(
  error: unknown,
  fallback = '\u8BF7\u6C42\u5931\u8D25',
): string {
  const err = error as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors)[0];
    if (Array.isArray(first) && first[0]) return String(first[0]);
  }
  if (data?.message) return data.message;
  if (err?.message) return err.message;
  return fallback;
}

/** Parse "lng,lat" (also accepts full-width comma) into numbers; empty => nulls. */
export function parseCoordinates(raw: string): { lng: number | null; lat: number | null } {
  const text = raw.trim();
  if (text === '') {
    return { lng: null, lat: null };
  }
  const parts = text
    .split(/[,\uFF0C\s]+/)
    .map((p) => p.trim())
    .filter(Boolean);
  if (parts.length < 2) {
    throw new Error('\u5750\u6807\u683C\u5F0F\u987B\u4E3A lng,lat');
  }
  const lng = Number(parts[0]);
  const lat = Number(parts[1]);
  if (!Number.isFinite(lng) || !Number.isFinite(lat)) {
    throw new TypeError('\u5750\u6807\u987B\u4E3A\u6570\u5B57 lng,lat');
  }
  return { lng, lat };
}

export function formatCoordinates(lng: number | null, lat: number | null): string {
  if (lng === null || lat === null || Number.isNaN(lng) || Number.isNaN(lat)) {
    return '';
  }
  return `${lng},${lat}`;
}

/** GET /api/v1/weixin/inbound-messages item */
export interface WeixinInboundMessageDto {
  id: number;
  openid: string;
  nickname: string | null;
  /** Readable label: remark > nickname > 微信用户·xxxx */
  display_name?: string | null;
  avatar_url: string | null;
  msg_type: string;
  content: string | null;
  event_key: string | null;
  wechat_msg_id: string | null;
  replied: boolean;
  received_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface WeixinInboundMessageListDto {
  items: WeixinInboundMessageDto[];
  total: number;
  page: number;
  page_size: number;
}

export interface WeixinInboundMessageQuery {
  keyword?: string;
  page?: number;
  page_size?: number;
  sort_by?: string;
  sort_order?: 'asc' | 'desc';
}

/** GET /api/v1/weixin/inbound-messages */
export async function fetchWeixinInboundMessages(
  query: WeixinInboundMessageQuery = {},
): Promise<WeixinInboundMessageListDto> {
  const res = await axios.get<WeixinInboundMessageListDto>(weixinUrl('/inbound-messages'), {
    headers: weixinHeaders(),
    params: {
      keyword: query.keyword || undefined,
      page: query.page ?? 1,
      page_size: query.page_size ?? 15,
      sort_by: query.sort_by || 'received_at',
      sort_order: query.sort_order || 'desc',
    },
  });
  return res.data;
}

/** GET /api/v1/weixin/inbound-messages/{id} */
export async function fetchWeixinInboundMessage(id: number): Promise<WeixinInboundMessageDto> {
  const res = await axios.get<WeixinInboundMessageDto>(weixinUrl(`/inbound-messages/${id}`), {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** Frontend menu node (link maps to WeChat view) */
export type WeixinMenuEventType = 'none' | 'link' | 'click';

export interface WeixinMenuNodeDto {
  id: string;
  name: string;
  type: WeixinMenuEventType;
  url: string;
  key: string;
  sort: number;
  enabled: boolean;
  children?: WeixinMenuNodeDto[];
}

export interface WeixinMenuTreeDto {
  items: WeixinMenuNodeDto[];
}

export interface WeixinMenuPublishDto extends WeixinMenuTreeDto {
  published_at: string;
}

/** GET /api/v1/weixin/menus */
export async function fetchWeixinMenus(): Promise<WeixinMenuNodeDto[]> {
  const res = await axios.get<WeixinMenuTreeDto>(weixinUrl('/menus'), {
    headers: weixinHeaders(),
  });
  return res.data.items ?? [];
}

/** PUT /api/v1/weixin/menus */
export async function saveWeixinMenus(items: WeixinMenuNodeDto[]): Promise<WeixinMenuNodeDto[]> {
  const res = await axios.put<WeixinMenuTreeDto>(
    weixinUrl('/menus'),
    { items },
    { headers: weixinHeaders() },
  );
  return res.data.items ?? [];
}

/** POST /api/v1/weixin/menus/publish */
export async function publishWeixinMenus(
  items: WeixinMenuNodeDto[],
): Promise<WeixinMenuPublishDto> {
  const res = await axios.post<WeixinMenuPublishDto>(
    weixinUrl('/menus/publish'),
    { items },
    { headers: weixinHeaders() },
  );
  return res.data;
}

/** GET /api/v1/weixin/auto-replies item */
export interface WeixinAutoReplyDto {
  id: number;
  keyword: string;
  match_mode: 'exact' | 'contain' | string;
  title: string;
  description: string | null;
  link_url: string | null;
  image_url: string | null;
  content: string | null;
  enabled: boolean;
  sort_no: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface WeixinAutoReplyListDto {
  items: WeixinAutoReplyDto[];
  total: number;
  page: number;
  page_size: number;
}

export interface WeixinAutoReplyQuery {
  keyword?: string;
  page?: number;
  page_size?: number;
  sort_by?: string;
  sort_order?: 'asc' | 'desc';
}

export interface WeixinAutoReplyInput {
  keyword: string;
  title: string;
  description?: string | null;
  link_url?: string | null;
  image_url?: string | null;
  content?: string | null;
  match_mode?: 'exact' | 'contain';
  enabled?: boolean;
  sort_no?: number;
}

/** GET /api/v1/weixin/auto-replies */
export async function fetchWeixinAutoReplies(
  query: WeixinAutoReplyQuery = {},
): Promise<WeixinAutoReplyListDto> {
  const res = await axios.get<WeixinAutoReplyListDto>(weixinUrl('/auto-replies'), {
    headers: weixinHeaders(),
    params: {
      keyword: query.keyword || undefined,
      page: query.page ?? 1,
      page_size: query.page_size ?? 15,
      sort_by: query.sort_by || 'updated_at',
      sort_order: query.sort_order || 'desc',
    },
  });
  return res.data;
}

/** POST /api/v1/weixin/auto-replies */
export async function createWeixinAutoReply(
  input: WeixinAutoReplyInput,
): Promise<WeixinAutoReplyDto> {
  const res = await axios.post<WeixinAutoReplyDto>(weixinUrl('/auto-replies'), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** PUT /api/v1/weixin/auto-replies/{id} */
export async function updateWeixinAutoReply(
  id: number,
  input: WeixinAutoReplyInput,
): Promise<WeixinAutoReplyDto> {
  const res = await axios.put<WeixinAutoReplyDto>(weixinUrl(`/auto-replies/${id}`), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** DELETE /api/v1/weixin/auto-replies/{id} */
export async function deleteWeixinAutoReply(id: number): Promise<void> {
  await axios.delete(weixinUrl(`/auto-replies/${id}`), {
    headers: weixinHeaders(),
  });
}

export type WeixinArticleBizType = 'message' | 'publish';

/** GET /api/v1/weixin/articles item */
export interface WeixinArticleDto {
  id: number;
  biz_type: WeixinArticleBizType | string;
  title: string;
  description: string | null;
  link_url: string | null;
  image_url: string | null;
  content: string | null;
  enabled: boolean;
  sort_no: number;
  broadcast_status?: string | null;
  broadcast_msg_id?: string | null;
  broadcast_error?: string | null;
  broadcast_at?: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface WeixinArticleListDto {
  items: WeixinArticleDto[];
  total: number;
  page: number;
  page_size: number;
}

export interface WeixinArticleQuery {
  biz_type: WeixinArticleBizType;
  keyword?: string;
  page?: number;
  page_size?: number;
  sort_by?: string;
  sort_order?: 'asc' | 'desc';
}

export interface WeixinArticleInput {
  biz_type: WeixinArticleBizType;
  title: string;
  description?: string | null;
  link_url?: string | null;
  image_url?: string | null;
  content?: string | null;
  enabled?: boolean;
  sort_no?: number;
}

/** GET /api/v1/weixin/articles */
export async function fetchWeixinArticles(
  query: WeixinArticleQuery,
): Promise<WeixinArticleListDto> {
  const res = await axios.get<WeixinArticleListDto>(weixinUrl('/articles'), {
    headers: weixinHeaders(),
    params: {
      biz_type: query.biz_type,
      keyword: query.keyword || undefined,
      page: query.page ?? 1,
      page_size: query.page_size ?? 15,
      sort_by: query.sort_by || 'updated_at',
      sort_order: query.sort_order || 'desc',
    },
  });
  return res.data;
}

/** POST /api/v1/weixin/articles */
export async function createWeixinArticle(input: WeixinArticleInput): Promise<WeixinArticleDto> {
  const res = await axios.post<WeixinArticleDto>(weixinUrl('/articles'), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** PUT /api/v1/weixin/articles/{id} */
export async function updateWeixinArticle(
  id: number,
  input: WeixinArticleInput,
): Promise<WeixinArticleDto> {
  const res = await axios.put<WeixinArticleDto>(weixinUrl(`/articles/${id}`), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** DELETE /api/v1/weixin/articles/{id} */
export async function deleteWeixinArticle(
  id: number,
  bizType?: WeixinArticleBizType,
): Promise<void> {
  await axios.delete(weixinUrl(`/articles/${id}`), {
    headers: weixinHeaders(),
    params: bizType ? { biz_type: bizType } : undefined,
  });
}

/** POST /api/v1/weixin/articles/{id}/broadcast — mass send to all followers */
export interface WeixinBroadcastCapabilityDto {
  can_broadcast: boolean;
  mass_send_allowed: boolean | null;
  uploadnews_allowed: boolean | null;
  draft_api_allowed: boolean | null;
  reason?: string | null;
  tip: string;
  checked_at?: string | null;
  source: 'cache' | 'probe' | 'default' | string;
}

/** GET /api/v1/weixin/broadcast-capability */
export async function fetchWeixinBroadcastCapability(
  probe = false,
): Promise<WeixinBroadcastCapabilityDto> {
  const res = await axios.get<WeixinBroadcastCapabilityDto>(weixinUrl('/broadcast-capability'), {
    headers: weixinHeaders(),
    params: probe ? { probe: 1 } : undefined,
  });
  return res.data;
}

export async function broadcastWeixinArticle(id: number): Promise<WeixinArticleDto> {
  const res = await axios.post<WeixinArticleDto>(
    weixinUrl(`/articles/${id}/broadcast`),
    {},
    {
      headers: weixinHeaders(),
    },
  );
  return res.data;
}

export type WeixinPushMode = 'customer_service' | 'template';

export type WeixinPushStatus = 'pending' | 'processing' | 'success' | 'partial' | 'failed' | string;

export interface WeixinPushRecipientDto {
  id: string;
  openid: string;
  nickname: string;
  avatar: string;
  display_name?: string;
  last_interact_at?: string | null;
  within_48h?: boolean;
}

export interface WeixinPushResultDetailItem {
  openid?: string;
  display_name?: string;
  ok?: boolean;
  error?: string;
}

export interface WeixinPushDto {
  id: number;
  push_mode: WeixinPushMode | string;
  title: string;
  link_url: string | null;
  image_url: string | null;
  content: string;
  target_openids: string[];
  status: WeixinPushStatus;
  success_count: number;
  fail_count: number;
  result_detail: WeixinPushResultDetailItem[] | Array<Record<string, unknown>> | null;
  error_message: string | null;
  sent_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface WeixinPushListDto {
  items: WeixinPushDto[];
  total: number;
  page: number;
  page_size: number;
}

export interface WeixinPushQuery {
  keyword?: string;
  page?: number;
  page_size?: number;
  sort_by?: string;
  sort_order?: 'asc' | 'desc';
}

export interface WeixinPushInput {
  push_mode: WeixinPushMode;
  title: string;
  content: string;
  link_url?: string | null;
  image_url?: string | null;
  target_openids: string[];
}

/** GET /api/v1/weixin/push-recipients */
export async function fetchWeixinPushRecipients(
  limit = 200,
  keyword = '',
): Promise<WeixinPushRecipientDto[]> {
  const res = await axios.get<{ items: WeixinPushRecipientDto[] }>(weixinUrl('/push-recipients'), {
    headers: weixinHeaders(),
    params: {
      limit,
      keyword: keyword.trim() || undefined,
    },
  });
  return res.data.items ?? [];
}

/** GET /api/v1/weixin/pushes */
export async function fetchWeixinPushes(query: WeixinPushQuery = {}): Promise<WeixinPushListDto> {
  const res = await axios.get<WeixinPushListDto>(weixinUrl('/pushes'), {
    headers: weixinHeaders(),
    params: {
      keyword: query.keyword || undefined,
      page: query.page ?? 1,
      page_size: query.page_size ?? 15,
      sort_by: query.sort_by || 'updated_at',
      sort_order: query.sort_order || 'desc',
    },
  });
  return res.data;
}

/** POST /api/v1/weixin/pushes */
export async function createWeixinPush(input: WeixinPushInput): Promise<WeixinPushDto> {
  const res = await axios.post<WeixinPushDto>(weixinUrl('/pushes'), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** PUT /api/v1/weixin/pushes/{id} */
export async function updateWeixinPush(id: number, input: WeixinPushInput): Promise<WeixinPushDto> {
  const res = await axios.put<WeixinPushDto>(weixinUrl(`/pushes/${id}`), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** DELETE /api/v1/weixin/pushes/{id} */
export async function deleteWeixinPush(id: number): Promise<void> {
  await axios.delete(weixinUrl(`/pushes/${id}`), {
    headers: weixinHeaders(),
  });
}

/** POST /api/v1/weixin/pushes/{id}/send */
export async function sendWeixinPush(id: number): Promise<WeixinPushDto> {
  const res = await axios.post<WeixinPushDto>(
    weixinUrl(`/pushes/${id}/send`),
    {},
    {
      headers: weixinHeaders(),
    },
  );
  return res.data;
}

export interface WeixinMemberBindStatusDto {
  bound: boolean;
  user_id: number;
  openid?: string | null;
  member_name?: string | null;
  nickname?: string | null;
  avatar_url?: string | null;
  bind_source?: string | null;
  bound_at?: string | null;
}

export interface WeixinMemberBindTicketDto {
  authorize_url: string;
  state: string;
  expires_in: number;
  target_user_id: number;
  scope: string;
  appid: string;
}

/** GET /api/v1/weixin/member-bind/me */
export async function fetchWeixinMemberBindStatus(
  userId?: number,
): Promise<WeixinMemberBindStatusDto> {
  const res = await axios.get<WeixinMemberBindStatusDto>(weixinUrl('/member-bind/me'), {
    headers: weixinHeaders(),
    params: userId && userId > 0 ? { user_id: userId } : undefined,
  });
  return res.data;
}

/** POST /api/v1/weixin/member-bind/ticket */
export async function createWeixinMemberBindTicket(input: {
  redirect_uri: string;
  target_user_id?: number;
  scope?: 'snsapi_base' | 'snsapi_userinfo';
}): Promise<WeixinMemberBindTicketDto> {
  const res = await axios.post<WeixinMemberBindTicketDto>(weixinUrl('/member-bind/ticket'), input, {
    headers: weixinHeaders(),
  });
  return res.data;
}

/** POST /api/v1/weixin/member-bind/confirm (public; state ticket auth) */
export async function confirmWeixinMemberBind(
  code: string,
  state: string,
): Promise<WeixinMemberBindStatusDto> {
  const res = await axios.post<WeixinMemberBindStatusDto>(
    weixinUrl('/member-bind/confirm'),
    { code, state },
    {
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
    },
  );
  return res.data;
}

/** DELETE /api/v1/weixin/member-bind/me */
export async function unbindWeixinMemberBind(userId?: number): Promise<void> {
  await axios.delete(weixinUrl('/member-bind/me'), {
    headers: weixinHeaders(),
    params: userId && userId > 0 ? { user_id: userId } : undefined,
  });
}
