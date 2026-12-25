import axios, { type AxiosError } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 自动加减（表单服务，网关 /api/v1/forms/counters/*）：这张表单提交、修改、删除时，另一张表里的数跟着变。
 * 数量一律按小数字符串收发，界面只做显示，不在前端算账。
 */

export type CounterSign = '+' | '-';
/** 会超出范围时：block = 不让提交，warn = 照常提交并提醒管理员，none = 不管 */
export type CounterExceed = 'block' | 'warn' | 'none';
export type CounterRuleStatus = 'draft' | 'enabled' | 'disabled' | 'broken';
export type CounterOp = 'eq' | 'ne' | 'empty' | 'not_empty' | 'gt' | 'gte' | 'lt' | 'lte';
export type CounterNumber = number | string;

export interface CounterField {
  id: string;
  label: string;
  type: string;
  options?: string[] | null;
}

/** 「选择数据」字段：靠它知道改的是哪一条记录 */
export interface CounterRef {
  field: string;
  label: string;
  system_id: number;
  column_id: number;
}

/** 按什么算一次：整张单（root），或者某个明细的每一行 */
export interface CounterScope {
  each: string;
  label: string;
  amounts: CounterField[];
  refs: CounterRef[];
}

export interface CounterTargetNumber {
  id: string;
  label: string;
  decimals: number;
  /** 已经有规则在管这个数时，它现在的上下限；没有就是 null */
  limit: Omit<CounterLimit, 'field'> | null;
  /** 不能选的原因（公式算出来的、没有设计权限……），能选时为空 */
  blocked: string;
}

export interface CounterTarget {
  system_id: number;
  column_id: number;
  name: string;
  numbers: CounterTargetNumber[];
}

export interface CounterMeta {
  mode: 'off' | 'on' | 'pause';
  is_flow: boolean;
  can_create: boolean;
  /** 不能新建的白话原因 */
  message: string;
  max_lines: number;
  conditions: CounterField[];
  scopes: CounterScope[];
  targets: CounterTarget[];
}

export interface CounterLine {
  target: { by: 'field' | 'self'; field: string };
  field: string;
  sign: CounterSign;
  amount: { kind: 'field' | 'const'; value: string };
}

export interface CounterCondition {
  field: string;
  op: CounterOp;
  value: string;
}

export interface CounterConfig {
  each: string;
  where: CounterCondition[];
  lines: CounterLine[];
  /** 不够时把还剩多少告诉填表人；不带 = 不告诉。填表人可能没有目标表的查看权限，所以默认关 */
  show_remaining?: boolean;
}

export interface CounterLimit {
  field: string;
  system_id?: number;
  column_id?: number;
  min: CounterNumber | null;
  max: CounterNumber | null;
  on_exceed: CounterExceed;
  decimals?: number;
}

export interface CounterRuleInput {
  system_id: number;
  column_id: number;
  name: string;
  config: CounterConfig;
  limits: CounterLimit[];
  version?: number;
}

export interface CounterRule extends CounterRuleInput {
  id: number;
  status: CounterRuleStatus;
  version: number;
  /** 规则坏了的白话原因 */
  broken_reason: string;
  /** 有流水的规则只能停用，不能删 */
  can_delete: boolean;
  review_count: number;
  updated_at: string;
}

export interface CounterTrialItem {
  target_title: string;
  field_label: string;
  now: CounterNumber;
  delta: CounterNumber;
  after: CounterNumber;
  ok: boolean;
  message: string;
}

export interface CounterOpeningItem {
  record_id: string;
  title: string;
  field: string;
  field_label: string;
  now: CounterNumber | null;
}

export type CounterOpening = { opening: 'current' } | { opening: 'given'; values: Array<{ record_id: string; field: string; value: string }> };

export interface CounterLedgerItem {
  id: number;
  balance_id: number;
  at: string;
  /** 校正、核对这类不是单据引起的，没有来源 */
  source: { record_id: string; title: string; form_name: string } | null;
  actor_name: string;
  target_title: string;
  field_label: string;
  before: CounterNumber;
  delta: CounterNumber;
  after: CounterNumber;
  /** submit / edit / delete / restore / void / correct … 的中文说法，由后端给 */
  reason_text: string;
  note: string;
  exceeded: boolean;
}

export interface CounterReview {
  record_id: string;
  title: string;
  actor_name: string;
  since: string;
  message: string;
  holds: Array<{ target_title: string; field_label: string; amount: CounterNumber }>;
}

export interface CounterBalance {
  id: number;
  title: string;
  field_label: string;
  value: CounterNumber;
  seq: number;
}

export class CounterError extends Error {
  code: string;
  status: number;
  details: string[];
  constructor(message: string, info: { code: string; status: number; details: string[] }) {
    super(message);
    this.name = 'CounterError';
    this.code = info.code;
    this.status = info.status;
    this.details = info.details;
  }
}

function toError(e: unknown): CounterError {
  const ax = e as AxiosError<{ code?: string; message?: string; errors?: unknown }>;
  const status = ax?.response?.status ?? 0;
  const body = ax?.response?.data;
  const details = Array.isArray(body?.errors)
    ? body.errors.map((x) => (typeof x === 'string' ? x : String((x as { message?: string } | null)?.message ?? ''))).filter(Boolean)
    : [];
  let message = '操作没有成功，请稍后再试';
  if (typeof body?.message === 'string' && body.message) message = body.message;
  else if (status === 0) message = '没有等到服务器回应，请先刷新看一下结果，再决定要不要重做';
  else if (status >= 500) message = '自动加减暂时不可用，请稍后再试';
  return new CounterError(message, { code: String(body?.code ?? ''), status, details });
}

async function call<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, opts: { params?: object; data?: object } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  try {
    const res = await axios.request<T>({
      method,
      url: `${getServiceBaseURL()}/api/v1/forms/counters${path}`,
      headers,
      params: opts.params,
      data: opts.data,
      timeout: method === 'get' ? 20000 : 60000,
    });
    return res.data;
  } catch (e) {
    throw toError(e);
  }
}

/** 接口还没有（老后端）或没开放时返回 null，页面上不出现「自动加减」 */
export async function fetchCounterMeta(systemId: number, columnId: number): Promise<CounterMeta | null> {
  try {
    const meta = await call<CounterMeta>('get', '/meta', { params: { system_id: systemId, column_id: columnId } });
    return meta?.mode === 'on' || meta?.mode === 'pause' ? meta : null;
  } catch (e) {
    if (e instanceof CounterError && [404, 405].includes(e.status)) return null;
    throw e;
  }
}

export function fetchCounterRules(systemId: number, columnId: number) {
  return call<{ items: CounterRule[] }>('get', '/rules', { params: { system_id: systemId, column_id: columnId } });
}

export function saveCounterRule(id: number | null, input: CounterRuleInput) {
  return id ? call<{ rule: CounterRule }>('put', `/rules/${id}`, { data: input }) : call<{ rule: CounterRule }>('post', '/rules', { data: input });
}

export function deleteCounterRule(id: number) {
  return call<{ ok: boolean }>('delete', `/rules/${id}`);
}

export function trialCounterRule(id: number, recordId: string) {
  return call<{ message: string; items: CounterTrialItem[] }>('post', `/rules/${id}/trial`, { data: { record_id: recordId } });
}

export function previewCounterOpening(id: number) {
  return call<{ items: CounterOpeningItem[]; total: number }>('post', `/rules/${id}/enable`, { data: { opening: 'current', preview: true } });
}

export function enableCounterRule(id: number, opening: CounterOpening) {
  return call<{ rule: CounterRule }>('post', `/rules/${id}/enable`, { data: opening });
}

export function disableCounterRule(id: number) {
  return call<{ rule: CounterRule }>('post', `/rules/${id}/disable`);
}

export function fetchCounterLedger(ruleId: number, beforeId?: number) {
  return call<{ items: CounterLedgerItem[]; next_before_id: number | null }>('get', '/ledger', { params: { rule_id: ruleId, before_id: beforeId, limit: 50 } });
}

export function fetchCounterReviews(ruleId: number) {
  return call<{ items: CounterReview[] }>('get', '/reviews', { params: { rule_id: ruleId } });
}

export function fetchCounterBalance(id: number) {
  return call<CounterBalance>('get', `/balances/${id}`);
}

export function correctCounterBalance(id: number, input: { actual: string; reason: string; seq: number }) {
  return call<{ ok: boolean }>('post', `/balances/${id}/correct`, { data: input });
}

/** 这张表单有没有启用中的加减规则。搭建应用的人不一定是企业管理员，所以单独一个只回有无的接口；问不到按没有算 */
export async function fetchCounterActive(systemId: number, columnId: number): Promise<boolean> {
  try {
    return (await call<{ active: boolean }>('get', '/active', { params: { system_id: systemId, column_id: columnId } })).active === true;
  } catch {
    return false;
  }
}
