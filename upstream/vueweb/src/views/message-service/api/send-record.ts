import {
  pickInboxMessageId,
  pickTaskMessageIdFromRow,
  resolveNeedConfirmFromRow,
} from '../shared/need-confirm';
import { collectPushLevelCandidates, resolvePushLevel } from '../shared/push-level';
import { normalizeMessageImagePosition } from '../shared/message-image-position';
import {
  type PlatformGroupedSendRecordPage,
  parsePlatformGroupedSendRecordPage,
} from '../shared/platform-grouped-send-record';
import {
  type PlatformDeliveryBatchPage,
  parsePlatformDeliveryBatchPage,
} from '../shared/platform-delivery-batches';
import type { MessageItem } from '../types/message';
import {
  type CrontabResponse,
  companyCrontabRequest,
  crontabRequest,
  getCrontabBaseURL,
} from './crontab';
import { resolveImageUrl } from './message-task';

/** 发送记录状态（远端约定：0 未读/待处理，1 已读/成功，2 失败等；以 result 文案兜底） */
export type SendRecordStatus = 0 | 1 | 2;

/** 发送记录列表项（字段名与远端可能不完全一致，归一化时做兼容） */
export interface SendRecordItem {
  id?: number | string;
  recordid?: number | string;
  message_id?: number | string;
  messageid?: number | string;
  taskmessage_id?: number | string;
  send_time?: string;
  sendtime?: string;
  timer?: string;
  status?: SendRecordStatus | string | number;
  receive_target?: string;
  receivetarget?: string;
  adminid?: string | number;
  result?: string;
  error?: string;
  created_at?: string;
  createdat?: string;
  /** 是否已看：0/1 或 '0'/'1' */
  used?: string | number;
  usedtime?: string;
  /** 是否已确认 */
  confirmend?: string | number;
  confirmendtime?: string;
  isdel?: string | number;
  /** 合并 taskmessage 后的常见字段 */
  title?: string;
  /** 该接收人实际写入站内信的正文快照；历史记录可能为 null */
  rendered_content?: string | null;
  /** 企业端服务号结果；只有该接收人尝试服务号投递时才返回。 */
  weixin_push_id?: string;
  weixin_status?: 'pending' | 'sent' | 'failed' | 'partial' | 'skipped';
  weixin_status_label?: string;
  weixin_error?: string;
  weixin_mode?: 'customer_service' | 'template' | '';
  openid?: string;
  /** 仅服务号、无站内信的合成记录为「微信」。 */
  channel?: string;
  /** taskmessage 的配置模板，不是逐条发送快照 */
  content?: string;
  types?: string;
  sendgrade?: string;
  level?: string;
  confirm?: string;
  image?: string;
  imageposition?: string;
  sendurl?: string;
  cid?: string | number;
  /** 平台库 cid=0 时，应由发送侧另外返回实际目标企业。 */
  target_companies?: Array<{ company_id: string | number; company_name?: string | null }>;
  target_company_id?: string | number;
  target_cid?: string | number;
  recipient_company_id?: string | number;
  target_company_name?: string;
  recipient_company_name?: string;
  recipient_name?: string;
  admin_name?: string;
  receive_name?: string;
  recipient_role?: string;
  /** group=user 的发送时命中企业快照；不代表每家企业都有独立站内信。 */
  associated_companies?: Array<{
    company_id: string | number;
    company_name?: string | null;
    user_name?: string | null;
    role?: string | null;
  }>;
  batch_id?: string | null;
}

/** 发送记录列表 - 请求参数 */
export interface SendRecordListParams {
  /**
   * @deprecated 后端 list 不认此字段。按任务查发送记录请用
   * `fetchSendRecordDetailByTask` / `fetchCompanySendRecordDetailByTask`（body.id = 任务 id）。
   */
  message_id?: number | string;
  /** 按接收人筛选；收件箱场景传当前登录用户 id（list 无 adminid 时默认当前登录人） */
  adminid?: string | number;
  used?: 0 | 1;
  confirmend?: 0 | 1;
  page?: number;
  limit?: number;
  status?: SendRecordStatus;
}

export interface UpdateSendRecordStatusParams {
  recordid: string | number;
  /** 1 = 已看（已读） */
  used?: 1;
  /** 1 = 已确认 */
  confirmend?: 1;
  /** 企业库必填 */
  cid?: string | number;
}

/** 发送记录列表 - 响应 */
export interface SendRecordListResult {
  list: SendRecordItem[];
  total: number;
  /** 接口是否明确返回总量；不能把当前数组长度当作完整投递总数。 */
  totalProvided?: boolean;
}

/** 远端可能直接返回数组，也可能包一层 { list, total } */
export function normalizeSendRecordListResult(raw: unknown): SendRecordListResult {
  if (Array.isArray(raw)) {
    return { list: raw as SendRecordItem[], total: raw.length, totalProvided: false };
  }
  if (raw && typeof raw === 'object') {
    const obj = raw as Record<string, unknown>;
    const list = obj.list ?? obj.data ?? obj.rows ?? obj.records;
    if (Array.isArray(list)) {
      const rawTotal = obj.total ?? obj.count;
      const hasTotal =
        rawTotal !== undefined &&
        rawTotal !== null &&
        String(rawTotal).trim() !== '' &&
        Number.isSafeInteger(Number(rawTotal)) &&
        Number(rawTotal) >= list.length;
      const total = hasTotal ? Number(rawTotal) : list.length;
      return {
        list: list as SendRecordItem[],
        total,
        totalProvided: hasTotal,
      };
    }
    // detail 偶发直接回单条记录
    if (obj.recordid !== undefined || obj.id !== undefined || obj.taskmessage_id !== undefined) {
      return { list: [obj as SendRecordItem], total: 1, totalProvided: false };
    }
  }
  return { list: [], total: 0, totalProvided: false };
}

export function pickSendRecordTime(item: SendRecordItem): string {
  // 优先真实触达/落库时刻。sendtime 常被写成任务创建或计划时间，会导致多批卡片显示同一时刻。
  const actual = String(item.timer || item.created_at || item.createdat || '').trim();
  if (actual) return actual;
  return String(item.send_time || item.sendtime || '').trim();
}

export function pickSendRecordTarget(item: SendRecordItem): string {
  return String(item.receive_target || item.receivetarget || item.adminid || '未知接收人').trim();
}

export function pickSendRecordResult(item: SendRecordItem): string {
  return String(item.result || '').trim();
}

export function pickSendRecordId(item: SendRecordItem): string {
  return String(item.recordid ?? item.id ?? '').trim();
}

export function isSendRecordFlagOn(value: unknown): boolean {
  if (value === true || value === 1 || value === '1') return true;
  if (typeof value === 'string' && value.trim().toLowerCase() === 'true') return true;
  return false;
}

function needsConfirmFromTask(item: SendRecordItem): boolean {
  return resolveNeedConfirmFromRow(item as Record<string, unknown>);
}

function resolveSendRecordInboxId(item: SendRecordItem, recordId: string): string {
  const fromRow = pickInboxMessageId(item as Record<string, unknown>);
  if (fromRow) return fromRow;
  const cid = String(item.cid ?? '').trim();
  return cid ? `${cid}_${recordId}` : recordId;
}

/**
 * 发送记录（合并 taskmessage）→ 消息中心模型。
 * id 使用 {cid}_{recordid}，与 mymessagelist / MQTT 去重对齐。
 */
export function mapSendRecordToMessageItem(
  item: SendRecordItem,
  origin: 'platform' | 'company',
): MessageItem | null {
  const recordId = pickSendRecordId(item);
  if (!recordId) return null;
  if (isSendRecordFlagOn(item.isdel)) return null;

  const title = String(item.title || '').trim() || '站内信';
  const content = String(item.content || item.result || '').trim() || title;

  return {
    id: resolveSendRecordInboxId(item, recordId),
    type: String(item.types || 'system').trim() || 'system',
    title,
    content,
    source: origin === 'platform' ? '平台推送' : '企业推送',
    origin,
    level: resolvePushLevel(...collectPushLevelCandidates(item as Record<string, unknown>)),
    imageUrl: resolveImageUrl(String(item.image || '').trim()),
    imagePosition: normalizeMessageImagePosition(item.imageposition),
    read: isSendRecordFlagOn(item.used),
    needConfirm: needsConfirmFromTask(item),
    confirmed: isSendRecordFlagOn(item.confirmend),
    sendTime: pickSendRecordTime(item) || new Date().toISOString(),
    actionUrl: String(item.sendurl || '').trim() || undefined,
    recordCid: origin === 'company' ? String(item.cid ?? '').trim() || undefined : undefined,
    taskMessageId: pickTaskMessageIdFromRow(item as Record<string, unknown>) || undefined,
  };
}

function filterRecordsForAdmin(list: SendRecordItem[], adminId: string): SendRecordItem[] {
  const id = adminId.trim();
  if (!id) return list;
  return list.filter((item) => {
    const rowAdmin = String(item.adminid ?? '').trim();
    // 未带回 adminid 时不做客户端剔除（依赖服务端已按人过滤）
    if (!rowAdmin) return true;
    return rowAdmin === id;
  });
}

/** 查询消息发送记录列表 */
export async function fetchSendRecordList(
  data: SendRecordListParams,
): Promise<CrontabResponse<SendRecordListResult>> {
  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.messagesendrecordlist`,
    method: 'post',
    data,
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return { data: null, error: res.error };
  return { data: normalizeSendRecordListResult(res.data), error: null };
}

/**
 * 按任务查平台发送记录（详情页用）。
 * 后端 list 不认 message_id/page/limit；查某任务须走 detail，body 为 { id: 任务id }。
 */
export async function fetchSendRecordDetailByTask(data: {
  id: string | number;
}): Promise<CrontabResponse<SendRecordListResult>> {
  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.messagesendrecorddetail`,
    method: 'post',
    data: { id: String(data.id) },
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return { data: null, error: res.error };
  return { data: normalizeSendRecordListResult(res.data), error: null };
}

/**
 * 按平台任务 ID 查询每次触发的发送批次。
 * 自动规则（package_expiry / package_grace 等）服务端会按 autotypes 合并历次任务版本。
 */
export async function fetchPlatformDeliveryBatchesByTask(data: {
  id: string | number;
  page: number;
  pageSize?: number;
}): Promise<CrontabResponse<PlatformDeliveryBatchPage>> {
  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.messagedeliverybatches`,
    method: 'post',
    data: { id: String(data.id), page: data.page, page_size: data.pageSize ?? 10 },
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return { data: null, error: res.error };
  const parsed = parsePlatformDeliveryBatchPage(res.data);
  if (!parsed || parsed.page !== data.page) {
    return { data: null, error: new Error('发送批次格式异常，请稍后重试') };
  }
  return { data: parsed, error: null };
}

/**
 * 按平台任务 ID、可选批次 ID 分页查询按人聚合的发送记录。
 * 自动规则同样按 autotypes 跨版本合并；传 batch_id 时 summary 只统计该批。
 */
export async function fetchPlatformGroupedSendRecordPageByTask(data: {
  id: string | number;
  page: number;
  pageSize?: number;
  batchId?: string;
}): Promise<CrontabResponse<PlatformGroupedSendRecordPage>> {
  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.messagesendrecorddetail`,
    method: 'post',
    data: {
      id: String(data.id),
      ...(data.batchId ? { batch_id: data.batchId } : {}),
      group: 'user',
      page: data.page,
      page_size: data.pageSize ?? 100,
    },
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return { data: null, error: res.error };
  const parsed = parsePlatformGroupedSendRecordPage(res.data);
  if (!parsed || parsed.page !== data.page) {
    return { data: null, error: new Error('发送记录详情格式异常，请稍后重试') };
  }
  return { data: parsed, error: null };
}

/** 平台推送详情展示所有接收人：顺序拉齐各页，summary 是全任务口径。 */
export async function fetchPlatformGroupedSendRecordDetailByTask(data: {
  id: string | number;
}): Promise<CrontabResponse<PlatformGroupedSendRecordPage>> {
  const users: PlatformGroupedSendRecordPage['list'] = [];
  let firstPage: PlatformGroupedSendRecordPage | null = null;
  const seen = new Set<string>();
  for (let page = 1; page <= 1000; page += 1) {
    // eslint-disable-next-line no-await-in-loop -- 分页依赖前页 total，必须顺序读取
    const res = await fetchPlatformGroupedSendRecordPageByTask({
      id: data.id,
      page,
      pageSize: 100,
    });
    if (res.error) return { data: null, error: res.error };
    const parsed = res.data;
    if (!parsed || (firstPage && parsed.total !== firstPage.total)) {
      return { data: null, error: new Error('发送记录详情格式或分页总数异常，请稍后重试') };
    }
    firstPage ??= parsed;
    for (const user of parsed.list) {
      const id = String(user.user_id).trim();
      if (seen.has(id)) {
        return { data: null, error: new Error('发送记录分页出现重复收件人，请稍后重试') };
      }
      seen.add(id);
      users.push(user);
    }
    if (users.length === parsed.total) {
      return { data: { ...parsed, list: users, summary: firstPage.summary }, error: null };
    }
    if (!parsed.list.length || users.length > parsed.total) {
      return { data: null, error: new Error('发送记录分页不完整，请稍后重试') };
    }
  }
  return { data: null, error: new Error('发送记录分页超过安全上限，请缩小查询范围') };
}

/** 企业端：查询消息发送记录列表 */
export async function fetchCompanySendRecordList(
  data: SendRecordListParams & { cid?: string },
): Promise<CrontabResponse<SendRecordListResult>> {
  const res = await companyCrontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.companymessagesendrecordlist`,
    method: 'post',
    data,
  });
  if (res.error) return { data: null, error: res.error };
  return { data: normalizeSendRecordListResult(res.data), error: null };
}

/**
 * 按任务查企业发送记录（详情页用）。
 * 对齐后端：POST Api.companymessagesendrecorddetail { cid, id: 任务id }。
 * list 不认 message_id；无 adminid 时 list 还会默认成当前登录人。
 */
export async function fetchCompanySendRecordDetailByTask(data: {
  id: string | number;
  cid?: string | number;
  /** 即时发送核对用短超时；详情页仍使用默认超时。 */
  timeoutMs?: number;
}): Promise<CrontabResponse<SendRecordListResult>> {
  const res = await companyCrontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.companymessagesendrecorddetail`,
    method: 'post',
    ...(data.timeoutMs ? { timeout: data.timeoutMs } : {}),
    data: {
      id: String(data.id),
      ...(data.cid !== undefined && data.cid !== null && String(data.cid).trim() !== ''
        ? { cid: String(data.cid) }
        : {}),
    },
  });
  if (res.error) return { data: null, error: res.error };
  return { data: normalizeSendRecordListResult(res.data), error: null };
}

/** 更新平台库发送记录：已看(used) / 已确认(confirmend) */
export function updateSendRecordStatus(data: UpdateSendRecordStatusParams) {
  return crontabRequest({
    url: `${getCrontabBaseURL()}/Api.updatemessagesendstatus`,
    method: 'post',
    data: {
      recordid: String(data.recordid),
      ...(data.used === 1 ? { used: 1 } : {}),
      ...(data.confirmend === 1 ? { confirmend: 1 } : {}),
    },
    headers: { 'Content-Type': 'application/json' },
  });
}

/** 更新企业库发送记录查看/确认状态 */
export function updateCompanySendRecordStatus(
  data: UpdateSendRecordStatusParams & { cid: string | number },
) {
  return companyCrontabRequest({
    url: `${getCrontabBaseURL()}/Api.updatecompanymessagesendstatus`,
    method: 'post',
    data: {
      cid: String(data.cid),
      recordid: String(data.recordid),
      ...(data.used === 1 ? { used: 1 } : {}),
      ...(data.confirmend === 1 ? { confirmend: 1 } : {}),
    },
  });
}

export type InboxFetchResult = {
  messages: MessageItem[];
  errors: string[];
};

function appendMappedRecords(options: {
  rows: SendRecordItem[];
  origin: 'platform' | 'company';
  pushUnique: (item: MessageItem) => void;
  defaultCid?: string;
}) {
  const { rows, origin, pushUnique, defaultCid } = options;
  for (const row of rows) {
    const mapped = mapSendRecordToMessageItem(
      origin === 'company' && defaultCid ? { ...row, cid: row.cid ?? defaultCid } : row,
      origin,
    );
    if (mapped) {
      if (origin === 'company' && defaultCid && !mapped.recordCid) {
        mapped.recordCid = defaultCid;
      }
      pushUnique(mapped);
    }
  }
}

/**
 * @deprecated 收件箱请用 Api.mymessage*（api/my-message.ts）。保留供对照/回退。
 */
export async function fetchMyInboxMessagesFromSendRecords(options: {
  adminId: string;
  companyCid?: string | number | null;
}): Promise<InboxFetchResult> {
  const adminId = options.adminId.trim();
  const errors: string[] = [];
  const merged: MessageItem[] = [];
  const seen = new Set<string>();

  const pushUnique = (item: MessageItem) => {
    if (seen.has(item.id)) return;
    seen.add(item.id);
    merged.push(item);
  };

  const platformRes = await fetchSendRecordList({ adminid: adminId });
  if (platformRes.error) {
    errors.push(`平台记录：${platformRes.error.message}`);
  } else {
    appendMappedRecords({
      rows: filterRecordsForAdmin(platformRes.data?.list ?? [], adminId),
      origin: 'platform',
      pushUnique,
    });
  }

  const cidRaw = options.companyCid;
  const cidNum = cidRaw === undefined || cidRaw === null ? Number.NaN : Number(cidRaw);
  if (Number.isFinite(cidNum) && cidNum > 0) {
    const cid = String(cidNum);
    const companyRes = await fetchCompanySendRecordList({ cid, adminid: adminId });
    if (companyRes.error) {
      errors.push(`企业记录：${companyRes.error.message}`);
    } else {
      appendMappedRecords({
        rows: filterRecordsForAdmin(companyRes.data?.list ?? [], adminId),
        origin: 'company',
        pushUnique,
        defaultCid: cid,
      });
    }
  }

  merged.sort((a, b) => {
    const ta = Date.parse(a.sendTime) || 0;
    const tb = Date.parse(b.sendTime) || 0;
    return tb - ta;
  });

  return { messages: merged, errors };
}
