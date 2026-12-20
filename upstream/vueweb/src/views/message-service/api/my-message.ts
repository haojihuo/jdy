/**
 * 用户收件箱 Api.mymessage*
 * @see https://crontab.jdyclouds.com/apidoc.html#/ （用户收件箱）
 * id：历史多为 `{companyCid}_{recordid}`；平台套餐等现网常见 `0_{recordid}`（企业归属看登录态/请求 cid）
 */

import { type MessageItem, type MessageOrigin, isMessageAttentionPending } from '../types/message';
import {
  pickInboxMessageId,
  pickTaskMessageIdFromRow,
  resolveNeedConfirmFromRow,
} from '../shared/need-confirm';
import { collectPushLevelCandidates, resolvePushLevel } from '../shared/push-level';
import {
  applyPlatformPushScope,
  parsePlatformPushScopeFromRow,
  requiresPlatformPushScope,
} from '../shared/platform-push-scope';
import {
  isPackageAutoMessage,
  messageBelongsToCompanyInbox,
  resolveInboxCid,
  resolveInboxRecordCid,
} from '../shared/inbox-company-filter';
import { withInboxCompanyCid } from '../shared/inbox-request-scope';
import { applyTaskConfirmToInboxMessages } from '../shared/task-confirm-lookup';
import { readMessageImagePosition } from '../shared/message-image-position';
import { normalizeAutoTemplateContent } from './auto-message';
import {
  type CrontabResponse,
  crontabRequest,
  getCrontabBaseURL,
  isCrontabMutationSuccess,
} from './crontab';
import { resolveImageUrl } from './message-task';

export { isPackageAutoMessage, messageBelongsToCompanyInbox, resolveInboxCid };

export type MyMessageOriginFilter = 'all' | 'platform' | 'company';
/**
 * 远端 crontab attention。
 * 现网已支持 unread_only（OpenAPI 枚举可能未同步）；pending_confirm / badge 与列表口径已对齐。
 */
export type MyMessageAttentionFilter = 'all' | 'unsettled' | 'pending_confirm' | 'unread_only';

export interface MyMessageBadge {
  attention: number;
  pendingConfirm: number;
  unreadOnly: number;
}

export interface MyMessageListParams {
  cid?: string | number;
  page?: number;
  page_size?: number;
  origin?: MyMessageOriginFilter;
  attention?: MyMessageAttentionFilter;
  days?: number;
  keyword?: string;
}

export interface MyMessageListResult {
  list: MessageItem[];
  total: number;
  badge?: MyMessageBadge;
}

export type InboxFetchResult = {
  messages: MessageItem[];
  errors: string[];
  total: number;
  badge?: MyMessageBadge;
  /** 接口本页条数，用于判断是否已取全当前企业的结果 */
  rawCount?: number;
  /** 接口返回的当前企业作用域 total */
  apiTotal?: number;
  /** 当前查询的全部记录已取回，可从本页计算精确角标 */
  scopedComplete?: boolean;
  /** 仅 attention=all 且 scopedComplete 时提供 */
  scopedBadge?: MyMessageBadge;
};

function pickString(value: unknown): string {
  if (typeof value === 'string') return value.trim();
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  return '';
}

function pickBool(value: unknown): boolean {
  if (value === true || value === 1 || value === '1') return true;
  if (typeof value === 'string' && value.trim().toLowerCase() === 'true') return true;
  return false;
}

function isPackageAutoToken(value: string): boolean {
  return value === 'package_expiry' || value === 'package_grace';
}

function looksLikePlatformPackagePush(title: string, content: string): boolean {
  return (
    /套餐(到期|宽限)/.test(title) ||
    /【津点云平台】/.test(content) ||
    /套餐(即将到期|已进入宽限)/.test(content)
  );
}

function originFromCid(cid: string): MessageOrigin | undefined {
  if (cid && cid !== '0') return 'company';
  if (cid === '0') return 'platform';
  return undefined;
}

function originFromSource(source: string): MessageOrigin | undefined {
  if (source.includes('平台')) return 'platform';
  if (source.includes('企业')) return 'company';
  return undefined;
}

function resolveOrigin(raw: Record<string, unknown>): MessageOrigin | undefined {
  const origin = pickString(raw.origin).toLowerCase();
  // 只认标准值；忽略 system/push/data 等脏 origin
  if (origin === 'platform' || origin === 'company') return origin;
  // 平台自动推送（套餐到期/宽限）：执行时 cid 常为企业 ID，但仍属平台分类
  const autotypes = pickString(raw.autotypes ?? raw.autoTypes ?? raw.autotype).toLowerCase();
  if (isPackageAutoToken(autotypes)) return 'platform';
  const types = pickString(raw.types ?? raw.type ?? raw.msgtype).toLowerCase();
  if (isPackageAutoToken(types) || types === 'push') return 'platform';
  // 企业端 A/B/C 为 auto/form/data，勿按 cid 误归企业
  if (types === 'data' || types === 'form') return 'company';
  // 收件箱快照可能缺 autotypes：用标题/正文识别平台自动推送
  if (
    types === 'auto' &&
    looksLikePlatformPackagePush(pickString(raw.title), pickString(raw.content ?? raw.result))
  ) {
    return 'platform';
  }
  return (
    originFromCid(pickString(raw.cid ?? raw.recordCid ?? raw.company_id)) ??
    originFromSource(pickString(raw.source))
  );
}

/** 侧栏/筛选：origin 缺失时用 recordCid / source 兜底归类 */
export function matchMessageOrigin(
  item: { origin?: MessageOrigin; source?: string; recordCid?: string },
  target: 'platform' | 'company',
): boolean {
  if (item.origin === target) return true;
  if (item.origin) return false;
  const cid = String(item.recordCid ?? '').trim();
  if (cid === '0') return target === 'platform';
  if (cid && cid !== '0') return target === 'company';
  const source = String(item.source || '');
  if (target === 'platform') return source.includes('平台');
  return source.includes('企业') || !source.includes('平台');
}

function isPackageAutoRow(row: Record<string, unknown>): boolean {
  const autotypes = pickString(row.autotypes ?? row.autoTypes ?? row.autotype).toLowerCase();
  if (autotypes === 'package_expiry' || autotypes === 'package_grace') return true;
  const types = pickString(row.types ?? row.type ?? row.msgtype).toLowerCase();
  if (types === 'package_expiry' || types === 'package_grace') return true;
  const title = pickString(row.title);
  return title === '套餐到期提醒' || title === '套餐宽限提醒';
}

function resolveNeedConfirm(row: Record<string, unknown>): boolean {
  // 平台套餐到期/宽限产品固定不要求确认（配置与远端默认均为不要求）
  if (isPackageAutoRow(row)) return false;
  return resolveNeedConfirmFromRow(row);
}

function resolveSourceText(
  origin: MessageOrigin | undefined,
  row: Record<string, unknown>,
): string {
  const explicit = pickString(row.source);
  if (explicit) return explicit;
  if (origin === 'platform') return '平台推送';
  if (origin === 'company') return '企业推送';
  return '站内信';
}

function resolveSendTime(row: Record<string, unknown>): string {
  return (
    pickString(row.sendTime ?? row.send_time ?? row.sendtime ?? row.timer ?? row.created_at) ||
    new Date().toISOString()
  );
}

function buildMessageItemFromRow(row: Record<string, unknown>, id: string): MessageItem {
  const origin = resolveOrigin(row);
  const title = pickString(row.title) || '站内信';
  const rawContent = pickString(row.content ?? row.result) || title;
  // 远端历史任务可能仍带 {{platformName}} / 24h 未确认文案；展示侧先清洗
  const content =
    isPackageAutoRow(row) || /\{\{|\}\}|24\s*小时未确认|未确认处理/.test(rawContent)
      ? normalizeAutoTemplateContent(rawContent) || rawContent
      : rawContent;
  const imageRaw = pickString(row.imageUrl ?? row.image_url ?? row.image);
  const taskMessageId = pickTaskMessageIdFromRow(row) || undefined;
  const item: MessageItem = {
    id,
    type: pickString(row.msgtype ?? row.type ?? row.types) || 'system',
    title,
    content,
    source: resolveSourceText(origin, row),
    origin,
    level: resolvePushLevel(...collectPushLevelCandidates(row)),
    imageUrl: imageRaw ? resolveImageUrl(imageRaw) : undefined,
    imagePosition: readMessageImagePosition(row),
    read: pickBool(row.read ?? row.used),
    needConfirm: resolveNeedConfirm(row),
    confirmed: pickBool(row.confirmed ?? row.confirmend),
    sendTime: resolveSendTime(row),
    actionUrl: pickString(row.actionUrl ?? row.action_url ?? row.sendurl) || undefined,
    recordCid: resolveInboxRecordCid(id, row),
    taskMessageId,
    platformPushScopeRequired: requiresPlatformPushScope(row, origin),
  };
  return item.platformPushScopeRequired
    ? applyPlatformPushScope(item, parsePlatformPushScopeFromRow(row))
    : item;
}

/** 远端列表项 → MessageItem（兼容 PRD 字段与发送记录快照别名） */
export function mapMyMessageItem(raw: unknown): MessageItem | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
  const row = raw as Record<string, unknown>;
  // 合并 TaskMessage 后 id 常是任务自增号；收件箱须用 {cid}_{recordid}
  const id = pickInboxMessageId(row);
  if (!id) return null;
  return buildMessageItemFromRow(row, id);
}

function normalizeBadge(raw: unknown): MyMessageBadge | undefined {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return undefined;
  const obj = raw as Record<string, unknown>;
  const attention = Number(obj.attention ?? 0);
  const pendingConfirm = Number(obj.pendingConfirm ?? obj.pending_confirm ?? 0);
  const unreadOnly = Number(obj.unreadOnly ?? obj.unread_only ?? 0);
  const a = Number.isFinite(attention) ? attention : 0;
  const p = Number.isFinite(pendingConfirm) ? pendingConfirm : 0;
  const u = Number.isFinite(unreadOnly) ? unreadOnly : 0;
  // 三个数量相等可能完全合法（例如四条均未读且待确认），不能仅凭相等丢弃。
  return { attention: a, pendingConfirm: p, unreadOnly: u };
}

export function normalizeMyMessageListResult(raw: unknown): MyMessageListResult {
  if (Array.isArray(raw)) {
    const list = raw.map(mapMyMessageItem).filter((item): item is MessageItem => Boolean(item));
    return { list, total: list.length };
  }
  if (!raw || typeof raw !== 'object') {
    return { list: [], total: 0 };
  }
  const obj = raw as Record<string, unknown>;
  const rows = obj.list ?? obj.data ?? obj.rows;
  const list = Array.isArray(rows)
    ? rows.map(mapMyMessageItem).filter((item): item is MessageItem => Boolean(item))
    : [];
  const total = Number(obj.total ?? obj.count ?? list.length);
  return {
    list,
    total: Number.isFinite(total) ? total : list.length,
    badge: normalizeBadge(obj.badge),
  };
}

/** POST /Api.mymessagelist */
export async function fetchMyMessageList(
  params: MyMessageListParams = {},
): Promise<CrontabResponse<MyMessageListResult>> {
  const data: Record<string, unknown> = {
    page: params.page ?? 1,
    page_size: params.page_size ?? 10,
    origin: params.origin ?? 'all',
    attention: params.attention ?? 'all',
  };
  if (params.cid !== undefined && params.cid !== null && String(params.cid).trim() !== '') {
    data.cid = String(params.cid);
  }
  if (params.days !== undefined && Number(params.days) > 0) {
    data.days = Number(params.days);
  }
  if (params.keyword?.trim()) {
    data.keyword = params.keyword.trim();
  }

  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.mymessagelist`,
    method: 'post',
    data,
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return { data: null, error: res.error };
  return { data: normalizeMyMessageListResult(res.data), error: null };
}

/** POST /Api.mymessagebadge */
export async function fetchMyMessageBadge(params?: {
  cid?: string | number | null;
}): Promise<CrontabResponse<MyMessageBadge>> {
  const data: Record<string, unknown> = {};
  if (params?.cid !== undefined && params?.cid !== null && String(params.cid).trim() !== '') {
    data.cid = String(params.cid);
  }
  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.mymessagebadge`,
    method: 'post',
    data,
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return { data: null, error: res.error };
  return {
    data: normalizeBadge(res.data) ?? { attention: 0, pendingConfirm: 0, unreadOnly: 0 },
    error: null,
  };
}

/** POST /Api.mymessagemarkread */
export async function markMyMessagesRead(ids: string[]) {
  const clean = ids.map((id) => String(id).trim()).filter(Boolean);
  if (!clean.length) return { data: { ok: true, updated: 0 }, error: null };
  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.mymessagemarkread`,
    method: 'post',
    data: { ids: clean },
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return res;
  return { data: res.data, error: null };
}

/** POST /Api.mymessagemarkconfirm（同时已读） */
export async function markMyMessagesConfirm(ids: string[]) {
  const clean = ids.map((id) => String(id).trim()).filter(Boolean);
  if (!clean.length) return { data: { ok: true, updated: 0 }, error: null };
  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.mymessagemarkconfirm`,
    method: 'post',
    data: { ids: clean },
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return res;
  return { data: res.data, error: null };
}

export function isMyMessageMutationSuccess(data: unknown): boolean {
  // markread/confirm：updated=0 视为幂等成功（已读再点 / 并发重复），避免误报「标记已读失败」
  if (data && typeof data === 'object' && 'updated' in (data as object)) {
    const obj = data as Record<string, unknown>;
    const updated = Number(obj.updated);
    if (Number.isFinite(updated)) {
      return obj.ok !== false;
    }
  }
  if (isCrontabMutationSuccess(data)) return true;
  return false;
}

function countScopedBadge(messages: MessageItem[]): MyMessageBadge {
  return {
    attention: messages.filter(isMessageAttentionPending).length,
    pendingConfirm: messages.filter((item) => item.needConfirm && !item.confirmed).length,
    unreadOnly: messages.filter((item) => !item.read).length,
  };
}

function buildInboxListParams(options: {
  page?: number;
  pageSize?: number;
  origin?: MyMessageOriginFilter;
  attention?: MyMessageAttentionFilter;
  days?: number;
  keyword?: string;
}) {
  const page = Math.max(1, options.page ?? 1);
  const pageSize = Math.max(10, Math.min(options.pageSize ?? 20, 50));
  return {
    page,
    page_size: pageSize,
    origin: options.origin ?? ('all' as MyMessageOriginFilter),
    attention: options.attention ?? ('all' as MyMessageAttentionFilter),
    ...(options.days && options.days > 0 ? { days: options.days } : {}),
    ...(options.keyword?.trim() ? { keyword: options.keyword.trim() } : {}),
  };
}

/**
 * 收件箱单页拉取（服务端分页）。勿再全量循环翻页，量大时会卡死首屏。
 */
export async function fetchMyInboxMessages(options: {
  adminId?: string;
  companyCid?: string | number | null;
  page?: number;
  pageSize?: number;
  origin?: MyMessageOriginFilter;
  attention?: MyMessageAttentionFilter;
  days?: number;
  keyword?: string;
  /** 兼容现有调用方；列表与角标数量以服务端 cid 作用域为准 */
  fullScan?: boolean;
}): Promise<InboxFetchResult> {
  const errors: string[] = [];
  const cid = resolveInboxCid(options.companyCid);
  const listParams = buildInboxListParams(options);

  // 按文档：传入 cid 后，平台库 cid=0 的消息也由服务端按目标企业筛选，list/total 同口径。
  const res = await fetchMyMessageList(withInboxCompanyCid(listParams, cid));

  if (res.error) {
    errors.push(res.error.message);
    return { messages: [], errors, total: 0, rawCount: 0, apiTotal: 0 };
  }

  const sourceList = res.data?.list || [];
  const apiTotal = res.data?.total ?? sourceList.length;
  const rawCount = sourceList.length;
  const enriched = await applyTaskConfirmToInboxMessages(sourceList, { companyCid: cid });
  const scopedComplete = listParams.page === 1 && rawCount >= apiTotal && Boolean(cid);

  return {
    messages: enriched,
    errors,
    total: apiTotal,
    badge: res.data?.badge,
    rawCount,
    apiTotal,
    scopedComplete,
    scopedBadge:
      scopedComplete && listParams.attention === 'all' ? countScopedBadge(enriched) : undefined,
  };
}

function readListTotal(res: { error: Error | null; data: { total?: number } | null }): number {
  if (res.error || !res.data) return 0;
  return Number(res.data.total) || 0;
}

export type ScopedOriginTotals = {
  all: number;
  platform: number;
  company: number;
};

/**
 * 侧栏三数：各 origin 一次 page_size=1 取 total；平台和企业查询均传当前 cid。
 */
export async function fetchScopedOriginTotals(params: {
  companyCid?: string | number | null;
  attention?: MyMessageAttentionFilter;
  days?: number;
  keyword?: string;
}): Promise<ScopedOriginTotals> {
  const cid = resolveInboxCid(params.companyCid);
  const attention = params.attention ?? ('all' as MyMessageAttentionFilter);
  const extra = {
    ...(params.days && params.days > 0 ? { days: params.days } : {}),
    ...(params.keyword?.trim() ? { keyword: params.keyword.trim() } : {}),
  };

  const [platform, company, allFallback] = await Promise.all([
    readListTotal(
      await fetchMyMessageList(
        withInboxCompanyCid(
          {
            page: 1,
            page_size: 1,
            origin: 'platform' as const,
            attention,
            ...extra,
          },
          cid,
        ),
      ),
    ),
    readListTotal(
      await fetchMyMessageList(
        withInboxCompanyCid(
          {
            page: 1,
            page_size: 1,
            origin: 'company' as const,
            attention,
            ...extra,
          },
          cid,
        ),
      ),
    ),
    cid
      ? Promise.resolve(0)
      : readListTotal(
          await fetchMyMessageList({ page: 1, page_size: 1, origin: 'all', attention, ...extra }),
        ),
  ]);
  const summed = platform + company;
  return { all: summed > 0 ? summed : allFallback, platform, company };
}

/** 仅取某一 origin 的 total；有企业上下文时与 {@link fetchScopedOriginTotals} 同口径 */
export async function fetchMyMessageListTotal(params: {
  companyCid?: string | number | null;
  origin?: MyMessageOriginFilter;
  attention?: MyMessageAttentionFilter;
  days?: number;
  keyword?: string;
}): Promise<number> {
  const origin = params.origin ?? 'all';
  const scoped = await fetchScopedOriginTotals(params);
  if (origin === 'platform') return scoped.platform;
  if (origin === 'company') return scoped.company;
  return scoped.all;
}
