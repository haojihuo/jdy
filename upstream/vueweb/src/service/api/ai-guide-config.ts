import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { type AiAttachment, readFileAsBase64, textToBase64 } from './ai-context';

/**
 * 平台 AI 配置助手（契约 product/34 第 7 节）：确认卡和跟着消息发的附件。
 * 和教程问答同一个前缀、同一套权限，只有平台管理员能用。
 *
 * 卡片内容全在服务端：同意时只交编号和版本，页面上的任何东西都不会被当成要执行的内容。
 */
const ROOT = '/api/v1/ai-generator/platform-content/guide';

type Headers = Record<string, string>;

async function call<T>(
  method: 'get' | 'post' | 'delete',
  path: string,
  body?: unknown,
  opts: { extra?: Headers; timeout?: number } = {},
): Promise<T> {
  const headers: Headers = { 'Content-Type': 'application/json', ...opts.extra };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const res = await axios.request<{ data: T }>({
    method,
    url: `${getServiceBaseURL()}${ROOT}${path}`,
    data: method === 'get' ? undefined : (body ?? {}),
    headers,
    timeout: opts.timeout ?? 30 * 1000,
  });
  return res.data.data;
}

// ---------- 确认卡 ----------

export type GuideCardLevel = 'L1' | 'L2' | 'L3';

/** reviewing 已同意、等第二个人审核；review_rejected 审核人没同意，原因在 review.note；withdrawn 发起人撤回了；stale 现状变了作废；unknown 结果不明、系统在核对 */
export type GuideCardStatus =
  | 'pending'
  | 'executing'
  | 'reviewing'
  | 'done'
  | 'failed'
  | 'rejected'
  | 'review_rejected'
  | 'withdrawn'
  | 'expired'
  | 'stale'
  | 'unknown';

export interface GuideCardRow {
  key: string;
  label: string;
  before: string | null;
  after: string | null;
  /** 这个值来自哪个附件的哪个位置 */
  source?: string | null;
  /** 附件里读得不准，要人核对 */
  uncertain?: boolean;
}

/** 这张卡用到的附件里没读完的表 */
export interface GuideCardUnread {
  file: string;
  sheet: string;
  total_rows: number;
  read_rows: number;
  unread_rows: number;
  /** false = 实际行数可能更多，要说「至少」 */
  exact: boolean;
  /** 整张没读的表、隐藏没读的表 */
  skipped_sheets: number;
  hidden_sheets: number;
}

/** code：ZERO_PRICE、BIG_CHANGE、BELOW_COST、UNLIMITED、MANY_COMPANIES、IMPACT_UNKNOWN、DERIVED、PARTIAL_FILE */
export interface GuideCardWarning {
  code: string;
  text: string;
}

export interface GuideCardLink {
  label: string;
  path: string;
}

export interface GuideCardReview {
  id: number | string | null;
  /** 审核在哪个页面做 */
  link: GuideCardLink | null;
  submitted_at: string | null;
  reviewer_name: string | null;
  reviewed_at: string | null;
  note: string | null;
}

export interface GuideCard {
  id: number;
  version: number;
  session_id: number;
  turn_id: number;
  step: number;
  steps: number;
  action: string;
  title: string;
  summary: string;
  level: GuideCardLevel;
  level_reason: string;
  status: GuideCardStatus;
  rows: GuideCardRow[];
  impact: { companies: number | null; text: string };
  /** 什么时候生效 */
  effective: string;
  /** 怎么改回来 */
  undo: string;
  /** 会不会亏；没有成本数据时为空 */
  cost: string;
  warnings: GuideCardWarning[];
  /** 内容来自哪些附件 */
  sources: string[];
  /** 都读完是空数组；不为空时卡上要写明还有几行没读 */
  unread?: GuideCardUnread[];
  /** 同意前要重新验证身份 */
  verify: boolean;
  /** 现在还不能点的原因（前一步没做完等） */
  blocked: string;
  review: GuideCardReview | null;
  /** 要几位审核人通过；不用审核或后端没给时为空，页面就不说人数 */
  required_approvals?: number | null;
  result: { message: string; rows: GuideCardRow[] } | null;
  error: string;
  next: string;
  expires_at: string | null;
  decided_at: string | null;
  updated_at: string | null;
}

export const fetchGuideCards = (sessionId: number) =>
  call<GuideCard[]>('get', `/sessions/${sessionId}/cards`);
export const fetchGuideCard = (id: number) => call<GuideCard>('get', `/cards/${id}`);
/** 同意执行。超时不代表没执行，调用方要先查结果，不能直接再交一次 */
export const approveGuideCard = (id: number, version: number, extra: Headers = {}) =>
  call<GuideCard>('post', `/cards/${id}/approve`, { version }, { extra, timeout: 90 * 1000 });
export const declineGuideCard = (id: number, version: number) =>
  call<GuideCard>('post', `/cards/${id}/reject`, { version });

// ---------- 第二个人审核 ----------

/** 双审列表的前缀，形状同平台通用双审组件（components/admin-review） */
export const GUIDE_CONFIG_BASE = `${ROOT}/config`;
/** url 是带前缀的完整站内路径，由双审组件拼好 */
export const requestGuideReview = (
  method: 'get' | 'post',
  url: string,
  body?: unknown,
  extra: Headers = {},
) => call<unknown>(method, url.slice(ROOT.length), body, { extra, timeout: 90 * 1000 });

/** 发起人撤回还没审核的改动。返回的是审核单，卡片要重新查 */
export const withdrawGuideCard = (reviewId: number | string) =>
  call<unknown>('post', `/config/changes/${reviewId}/withdraw`, { reason: '' });

// ---------- 附件 ----------

export interface GuideFileSheet {
  name: string;
  total_rows: number;
  extracted_rows: number;
  read_rows: number;
  /** 没随消息发出时是 null，不显示 */
  unread_rows: number | null;
}

/** 表格读到第几行 */
export interface GuideFileRows extends Omit<GuideFileSheet, 'name'> {
  exact: boolean;
  skipped_sheets: number;
  hidden_sheets: number;
  sheets: GuideFileSheet[];
}

/** 附件形状同 AI 工作台，多一个 rows；没识别完是 null */
export type GuideFile = AiAttachment & { rows?: GuideFileRows | null };

export interface GuideFileRules {
  enabled: boolean;
  /** 不能传的原因 */
  reason: string;
  ext: string[];
  maxMb: number;
  /** 一条消息最多带几个 */
  max: number;
}

export const fetchGuideFiles = (sessionId: number) =>
  call<{ files: GuideFile[]; rules: GuideFileRules | null }>(
    'get',
    `/sessions/${sessionId}/attachments`,
  );
export async function uploadGuideFile(sessionId: number, file: File) {
  const body = { filename: file.name, content_base64: await readFileAsBase64(file) };
  return call<GuideFile>('post', `/sessions/${sessionId}/attachments`, body, {
    timeout: 120 * 1000,
  });
}
export const uploadGuideText = (sessionId: number, filename: string, text: string) =>
  call<GuideFile>('post', `/sessions/${sessionId}/attachments`, {
    filename,
    content_base64: textToBase64(text),
    origin: 'paste',
  });
export const retryGuideFile = (sessionId: number, id: number) =>
  call<GuideFile>('post', `/sessions/${sessionId}/attachments/${id}/retry`);
export const deleteGuideFile = (sessionId: number, id: number) =>
  call<{ deleted: boolean }>('delete', `/sessions/${sessionId}/attachments/${id}`);
