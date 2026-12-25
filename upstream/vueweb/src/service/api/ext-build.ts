import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { type ExtMeta, syncExtFromMeta } from '@/utils/ext-name';
import { getAuthorization } from '../request/shared';
import type { AiParamType, AiToolRunResult } from './ai-tools';

/**
 * 说话生成扩展（ai-service /tools/build-sessions*，契约 product/76 第 4 节）。
 *
 * 每个接口都同步返回整个会话，页面拿到就整个换掉。慢的（说一句、试一次、新建）浏览器等不到结果时，
 * 不代表没做成：用 fetchExtSession 接着看；要重试就带**同一个 client_token**，后台不会重复做、不会重复扣点。
 */

export type ExtOrigin = 'center' | 'studio';

export interface ExtTargetField {
  id: string;
  label: string;
  type: string;
}

export interface ExtTarget {
  system_id: number;
  column_id: number;
  form_name: string;
  fields: ExtTargetField[];
}

export interface ExtAskOption {
  value: string;
  label: string;
  hint?: string | null;
  recommended?: boolean;
}

/** key 固定四种：target 填到哪张表、method 用什么识别、reuse 用现成的还是另做、fields 要认哪几项 */
export interface ExtAsk {
  key: string;
  title: string;
  options: ExtAskOption[];
  allow_text?: boolean;
}

export interface ExtTurn {
  id: number;
  role: 'user' | 'assistant';
  kind: 'text' | 'ask' | 'card' | 'trial' | 'refuse' | 'published';
  text: string;
  payload: Record<string, unknown> | null;
  points: number | null;
  at: string | null;
}

export interface ExtCardOutput {
  key: string;
  label: string;
  type: AiParamType;
  judgement?: boolean;
  target?: { field_id: string | null; label: string; is_new: boolean } | null;
  added?: boolean;
}

export interface ExtCard {
  name: string;
  inputs: { key: string; label: string; type: AiParamType; required?: boolean }[];
  outputs: ExtCardOutput[];
  steps: string[];
  provider: { key: string; label: string; text: string } | null;
  personal_data?: boolean;
  consent: { ok: boolean; missing: { key: string; label: string }[]; can_grant?: boolean } | null;
  price: { points: number | null; text: string } | null;
  attach?: { form_name: string; text: string } | null;
  changes?: string[];
}

/** 运行接口的返回，外加这次试跑的状态 */
export type ExtTrial = Omit<Partial<AiToolRunResult>, 'run_id'> & {
  /** 没跑成的是 null */
  run_id: number | null;
  status: 'succeeded' | 'failed' | 'running' | 'queued';
  confirmed: boolean | null;
  stale: boolean;
  at?: string | null;
  /** 没跑成的原因 */
  message?: string | null;
  reason?: string | null;
  error?: string | null;
  error_code?: string | null;
  inputs?: Record<string, unknown> | null;
};

export interface ExtSession {
  id: number;
  rev: number;
  status: 'active' | 'published' | 'closed';
  stage: 'ask' | 'card' | 'tested' | 'published';
  busy: boolean;
  origin: ExtOrigin;
  title: string;
  tool_id: number | null;
  tool_version: number | null;
  points: { build: number; trial: number; total: number } | null;
  /** 预计点数；null = 按用量 */
  next_cost: { message: number | null; trial: number | null } | null;
  target: ExtTarget | null;
  turns: ExtTurn[];
  asks: ExtAsk[];
  card: ExtCard | null;
  trial: ExtTrial | null;
  can: { message: boolean; trial: boolean; publish: boolean };
  blocked: { code: string; message: string } | null;
}

/** 列表里的一条：后台可能只给一部分 */
export type ExtSessionBrief = Pick<ExtSession, 'id' | 'title' | 'stage' | 'status'> & {
  origin?: ExtOrigin;
  tool_id?: number | null;
  updated_at?: string | null;
};

interface Envelope<T> {
  data: T;
  meta?: { ext?: ExtMeta };
}

/** 一次最多等这么久；等不到就去看会话，不当成失败 */
const WAIT_MS = 100_000;

async function call<T>(
  method: 'get' | 'post',
  path: string,
  data?: object,
  params?: object,
): Promise<T> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const res = await axios.request<Envelope<T>>({
    method,
    url: `${getServiceBaseURL()}/api/v1/ai-generator/tools/build-sessions${path}`,
    data,
    params,
    headers,
    timeout: method === 'get' ? 20_000 : WAIT_MS,
  });
  if (res.data.meta?.ext) syncExtFromMeta(res.data.meta);
  return res.data.data;
}

export interface ExtCreateBody {
  origin: ExtOrigin;
  studio_session_id?: number;
  target?: ExtTarget;
  template_key?: string;
  text?: string;
  client_token: string;
}

export interface ExtMessageBody {
  text?: string;
  answers?: Record<string, string>;
  target?: ExtTarget;
  sample_images?: string[];
  rev: number;
  client_token: string;
}

export const listExtSessions = () =>
  call<ExtSessionBrief[]>('get', '', undefined, { status: 'active' });
export const createExtSession = (body: ExtCreateBody) => call<ExtSession>('post', '', body);
export const fetchExtSession = (id: number) => call<ExtSession>('get', `/${id}`);
export const sendExtMessage = (id: number, body: ExtMessageBody) =>
  call<ExtSession>('post', `/${id}/messages`, body);
export const runExtTrial = (
  id: number,
  body: { inputs: Record<string, unknown>; rev: number; client_token: string },
) => call<ExtSession>('post', `/${id}/trial`, body);
export const confirmExtTrial = (
  id: number,
  body: { run_id: number; ok: boolean; wrong_keys?: string[]; rev: number },
) => call<ExtSession>('post', `/${id}/confirm`, body);
export const publishExtSession = (id: number, body: { rev: number; client_token: string }) =>
  call<ExtSession>('post', `/${id}/publish`, body);
export const markExtBound = (
  id: number,
  body: { system_id: number; column_id: number; field_id: string },
) => call<ExtSession>('post', `/${id}/bound`, body);
export const closeExtSession = (id: number) => call<ExtSession>('post', `/${id}/close`, {});
