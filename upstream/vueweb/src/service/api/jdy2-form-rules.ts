import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 表单校验规则（第四波 Z2）：网关 /api/v1/forms/rules*，权限 = 表单设计器维护权限 + 该应用可搭建。
 * 运行时（新增 / 编辑 / 删除提交）违反规则时，实例接口返回 422 { code: 'FORM_RULE_VIOLATION', data: { errors } }，
 * 用 {@link extractFormRuleViolations} 取出来按字段显示。
 * 功能关闭（FORMS_RULES_ENABLED=false）时规则接口回 404 FORM_RULES_DISABLED，前端据此隐藏入口。
 */

export type FormRuleType = 'unique' | 'range' | 'pattern' | 'required_if' | 'ref_precondition' | 'lock';
export type FormRuleApplyOn = 'create' | 'update' | 'import';
export type FormRuleOp = 'eq' | 'ne' | 'in' | 'not_in' | 'empty' | 'not_empty' | 'gt' | 'lt';
export type FormRulePatternPreset = 'mobile' | 'tel' | 'email' | 'uscc' | 'id_card' | 'custom';

export interface FormRuleCondition {
  field: string;
  op: FormRuleOp;
  value?: string | number | Array<string | number> | null;
}

export interface FormRuleBound {
  kind: 'value' | 'field';
  value?: string | number | null;
  field?: string;
}

export interface FormRuleConfig {
  fields?: string[];
  include_drafts?: boolean;
  field?: string;
  min?: FormRuleBound;
  max?: FormRuleBound;
  preset?: FormRulePatternPreset;
  regex?: string;
  ignore_case?: boolean;
  when?: FormRuleCondition;
  target_field?: string;
  target_label?: string;
  op?: FormRuleOp;
  value?: string | number | Array<string | number> | null;
  /** within（默认）= 日期起 N 天内锁定；expired = 满 N 天后锁定 */
  date?: { field: string; days: number; mode: 'within' | 'expired' };
  exempt_super_admin?: boolean;
  lock_delete?: boolean;
  [key: string]: unknown;
}

export interface FormRule {
  id: string;
  type: FormRuleType;
  name: string;
  config: FormRuleConfig;
  message: string;
  enabled: boolean;
  apply_on: FormRuleApplyOn[];
  sort: number;
  broken_fields?: string[];
  effective?: boolean;
  updated_at?: string | null;
}

export interface FormRuleField {
  code: string;
  label: string;
  type: string;
  options?: Array<{ label: string; value: string }>;
  source_system_id?: number;
  source_column_id?: number;
  source_name?: string;
}

export interface FormRulesPayload {
  enabled: boolean;
  form_saved: boolean;
  rules: FormRule[];
  fields: FormRuleField[];
}

export interface FormRuleViolation {
  field: string | null;
  rule_id: string;
  message: string;
}

export type FormRuleDraft = Pick<FormRule, 'type' | 'name' | 'config' | 'message' | 'enabled' | 'apply_on'>;

function headers(systemId: number): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  if (systemId > 0) result['X-System-Id'] = String(systemId);
  return result;
}

function url(path = '') {
  return `${getServiceBaseURL()}/api/v1/forms/rules${path}`;
}

interface Scope {
  systemId: number;
  columnId: number;
}

async function call<T>(method: 'get' | 'post' | 'patch' | 'put' | 'delete', path: string, scope: Scope, body?: Record<string, unknown>): Promise<T> {
  const params = { system_id: scope.systemId, column_id: scope.columnId };
  const isQuery = method === 'get' || method === 'delete';
  const res = await axios.request<{ data: T }>({
    method,
    url: url(path),
    params: isQuery ? { ...params, ...(body ?? {}) } : undefined,
    data: isQuery ? undefined : { ...params, ...(body ?? {}) },
    headers: headers(scope.systemId),
    timeout: 30 * 1000,
  });
  return res.data.data;
}

export function fetchFormRules(scope: Scope) {
  return call<FormRulesPayload>('get', '', scope);
}

export function fetchRuleSourceFields(scope: Scope, field: string) {
  return call<{ fields: FormRuleField[] }>('get', '/source-fields', scope, { field });
}

export function createFormRule(scope: Scope, rule: FormRuleDraft) {
  return call<{ rule: FormRule }>('post', '', scope, { ...rule });
}

export function updateFormRule(scope: Scope, id: string, rule: Partial<FormRuleDraft>) {
  return call<{ rule: FormRule }>('patch', `/${encodeURIComponent(id)}`, scope, { ...rule });
}

export function deleteFormRule(scope: Scope, id: string) {
  return call<{ rule: null }>('delete', `/${encodeURIComponent(id)}`, scope);
}

export function reorderFormRules(scope: Scope, ids: string[]) {
  return call<{ rules: FormRule[] }>('put', '/order', scope, { ids });
}

export function dryRunFormRules(
  scope: Scope,
  values: Record<string, unknown>,
  options: { mode?: 'create' | 'update' | 'import' | 'delete'; before?: Record<string, unknown> | null; rule?: FormRuleDraft } = {},
) {
  return call<{ passed: boolean; errors: FormRuleViolation[] }>('post', '/dry-run', scope, { values, ...options });
}

/** 接口错误转成一句话；配置校验失败时 errors 是「config.xxx → 原因」 */
export function formRulesErrorMessage(e: unknown, fallback = '操作失败'): string {
  const data = (e as { response?: { data?: { message?: string } } })?.response?.data;
  return data?.message || (e as Error)?.message || fallback;
}

export function isFormRulesDisabled(e: unknown): boolean {
  const res = (e as { response?: { status?: number; data?: { code?: string } } })?.response;
  return res?.status === 404 && res?.data?.code === 'FORM_RULES_DISABLED';
}

/**
 * 从实例提交失败里取规则错误：422 + code=FORM_RULE_VIOLATION 时返回 errors，否则 null。
 * 兼容 axios 错误、flat 请求层的 { error: { response } } 和直接给响应体三种形态。
 */
export function extractFormRuleViolations(e: unknown): FormRuleViolation[] | null {
  const candidates: unknown[] = [
    (e as { response?: { data?: unknown } })?.response?.data,
    (e as { error?: { response?: { data?: unknown } } })?.error?.response?.data,
    (e as { data?: unknown })?.data,
    e,
  ];
  for (const c of candidates) {
    const body = c as { code?: string; data?: { errors?: unknown } } | undefined;
    if (body && body.code === 'FORM_RULE_VIOLATION' && Array.isArray(body.data?.errors)) {
      return (body.data!.errors as FormRuleViolation[]).filter(x => x && typeof x.message === 'string');
    }
  }
  return null;
}
