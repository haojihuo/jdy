/**
 * 客户中心「运维」页签的纯函数与类型（Y2；契约 product/24 Y2，交接单 product/admin-handoff/Y2.md）。不依赖 vue / axios，node 里可单测。
 *
 * 动作 = custops OpsActions::DEFS（权限点、级别以 Y1-权限点.md 为准）；后端 GET ops-requests/customers/{id}/context 下发 actions，
 * 这里只放表单字段定义、参数整理与校验（后端会再校验一遍）。
 */

export type OpsActionKey =
  | 'suspend'
  | 'resume'
  | 'freeze'
  | 'unfreeze'
  | 'extend'
  | 'gift'
  | 'change-edition'
  | 'revoke-partner'
  | 'reset-admin';

export const OPS_ACTION_KEYS: readonly OpsActionKey[] = [
  'suspend',
  'resume',
  'freeze',
  'unfreeze',
  'extend',
  'gift',
  'change-edition',
  'revoke-partner',
  'reset-admin',
] as const;

export interface OpsActionDef {
  action: OpsActionKey;
  label: string;
  perm: string;
  level: string;
  needs_2fa: boolean;
  needs_reason: boolean;
  needs_review: boolean;
  notify_customer: boolean;
  effect: string;
}

export interface OpsPart<T> {
  status: 'ok' | 'not_configured' | 'error';
  data: T | null;
  message?: string;
}

export interface OpsBillingState {
  edition_code?: string | null;
  edition_name?: string | null;
  status?: string | null;
  expires_at?: string | null;
  auto_deduct_frozen?: boolean;
  overage_suspended?: boolean;
  exempt?: boolean;
}

export interface OpsBillingCatalog {
  editions: { code: string; name: string }[];
  packs: { code: string; name: string; meter_key: string; amount: number; validity: string }[];
  meters: { key: string; name: string; type: string; unit: string }[];
}

export interface OpsDelegation {
  id: number;
  no: string;
  status: string;
  partner_name: string | null;
  terminable?: boolean;
}

export interface OpsContext {
  enabled: boolean;
  company: { id: number; name: string; company_status: string | null; edition_code: string | null; expires_at: string | null; sub_status: string | null };
  actions: OpsActionDef[];
  me: { user_id: number; staff_id: number | null; identity_source: string; rbac: string; require_2fa: boolean; two_fa_available: boolean };
  billing_state: OpsPart<OpsBillingState>;
  billing_catalog: OpsPart<OpsBillingCatalog>;
  delegations: OpsPart<{ items: OpsDelegation[] }>;
  notify_configured: boolean;
  pending_count: number;
}

/** 表单里的参数（各动作用到其中一部分） */
export interface OpsForm {
  reason_type: 'violation' | 'overdue' | 'other';
  scope: 'auto_deduct' | 'overage' | 'all';
  days: number | null;
  kind: 'points' | 'pack' | 'days';
  meter: string;
  qty: number | null;
  pack_code: string;
  valid_days: number | null;
  edition_code: string;
  expires_at: string;
  cycle: '' | 'MONTH' | 'YEAR';
  delegation_id: number | null;
}

export function emptyOpsForm(): OpsForm {
  return {
    reason_type: 'other',
    scope: 'all',
    days: 30,
    kind: 'points',
    meter: 'ai_points',
    qty: 1000,
    pack_code: '',
    valid_days: 365,
    edition_code: '',
    expires_at: '',
    cycle: '',
    delegation_id: null,
  };
}

export const REASON_TYPE_LABEL: Record<OpsForm['reason_type'], string> = { violation: '违反平台规则', overdue: '欠费', other: '其他' };
export const SCOPE_LABEL: Record<OpsForm['scope'], string> = { auto_deduct: '钱包自动扣费', overage: '超额续用', all: '两者都' };
export const GIFT_KIND_LABEL: Record<OpsForm['kind'], string> = { points: '点数 / 额度', pack: '资源包', days: '订阅天数' };

/** 动作需要哪些字段（页面按它显示表单项） */
export function opsFields(action: OpsActionKey, kind: OpsForm['kind'] = 'points'): (keyof OpsForm)[] {
  switch (action) {
    case 'suspend':
      return ['reason_type'];
    case 'freeze':
    case 'unfreeze':
      return ['scope'];
    case 'extend':
      return ['days'];
    case 'gift':
      if (kind === 'pack') return ['kind', 'pack_code', 'valid_days'];
      if (kind === 'days') return ['kind', 'days'];
      return ['kind', 'meter', 'qty', 'valid_days'];
    case 'change-edition':
      return ['edition_code', 'expires_at', 'cycle'];
    case 'revoke-partner':
      return ['delegation_id'];
    default:
      return [];
  }
}

const posInt = (v: unknown, max: number): v is number => typeof v === 'number' && Number.isInteger(v) && v >= 1 && v <= max;

/**
 * 表单 → 请求 params（只带这个动作需要的键）。不合法返回 { error }。
 * today：'YYYY-MM-DD'（测试可注入），改版本的到期日必须晚于它。
 */
export function buildOpsParams(action: OpsActionKey, f: OpsForm, today: string): { params: Record<string, unknown> } | { error: string } {
  switch (action) {
    case 'suspend':
      return { params: { reason_type: f.reason_type } };
    case 'freeze':
    case 'unfreeze':
      return { params: { scope: f.scope } };
    case 'extend':
      return posInt(f.days, 366) ? { params: { days: f.days } } : { error: '延期天数 1–366' };
    case 'gift':
      if (f.kind === 'days') return posInt(f.days, 366) ? { params: { kind: 'days', days: f.days } } : { error: '赠送天数 1–366' };
      if (f.kind === 'pack') {
        if (!/^[A-Za-z0-9_-]{1,48}$/.test(f.pack_code)) return { error: '请选择资源包' };
        const p: Record<string, unknown> = { kind: 'pack', pack_code: f.pack_code };
        if (f.valid_days !== null && f.valid_days !== undefined) {
          if (!posInt(f.valid_days, 3650)) return { error: '有效天数 1–3650' };
          p.valid_days = f.valid_days;
        }
        return { params: p };
      }
      if (!/^[a-z0-9_]{1,48}$/.test(f.meter)) return { error: '请选择计量项' };
      if (!posInt(f.qty, 100000000)) return { error: '赠送数量须为正整数' };
      if (!posInt(f.valid_days, 3650)) return { error: '有效天数 1–3650' };
      return { params: { kind: 'points', meter: f.meter, qty: f.qty, valid_days: f.valid_days } };
    case 'change-edition': {
      if (!/^[A-Za-z0-9_]{1,32}$/.test(f.edition_code)) return { error: '请选择版本' };
      const p: Record<string, unknown> = { edition_code: f.edition_code };
      // billing 指派到期日为空 = 永不过期：只有免费版可以不填
      if (!f.expires_at && f.edition_code.toUpperCase() !== 'FREE') return { error: '改为付费版本必须填写到期日' };
      if (f.expires_at) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(f.expires_at) || f.expires_at <= today) return { error: '到期日必须晚于今天' };
        p.expires_at = f.expires_at;
      }
      if (f.cycle) p.cycle = f.cycle;
      return { params: p };
    }
    case 'revoke-partner':
      return posInt(f.delegation_id, Number.MAX_SAFE_INTEGER) ? { params: { delegation_id: f.delegation_id } } : { error: '请选择委托单' };
    default:
      return { params: {} };
  }
}

/** 原因：4–500 字（后端同规则） */
export function validateReason(reason: string): string | null {
  const t = reason.trim();
  if (t.length < 4) return '请写明原因（至少 4 个字），复核人据此判断';
  if (t.length > 500) return '原因不超过 500 字';
  return null;
}

/** 按钮颜色：会让客户不能用的动作标红 */
export function opsButtonType(action: OpsActionKey): 'danger' | 'warning' | 'primary' | 'default' {
  if (action === 'suspend' || action === 'freeze' || action === 'revoke-partner') return 'danger';
  if (action === 'reset-admin' || action === 'change-edition') return 'warning';
  if (action === 'gift' || action === 'extend') return 'primary';
  return 'default';
}

/** 当前状态下该动作是否「看起来没必要」（只提示，不拦；后端按状态幂等） */
export function opsActionHint(action: OpsActionKey, ctx: Pick<OpsContext, 'company' | 'billing_state' | 'delegations'>): string | null {
  const st = ctx.company.company_status;
  const bs = ctx.billing_state.status === 'ok' ? ctx.billing_state.data : null;
  if (action === 'suspend' && st === 'suspended') return '企业已是暂停状态';
  if (action === 'resume' && st !== 'suspended') return '企业不是暂停状态';
  if (action === 'unfreeze' && bs && !bs.auto_deduct_frozen && !bs.overage_suspended) return '当前没有冻结';
  if (action === 'revoke-partner' && ctx.delegations.status === 'ok' && (ctx.delegations.data?.items ?? []).length === 0) return '没有进行中的服务商委托';
  if ((action === 'freeze' || action === 'unfreeze' || action === 'extend' || action === 'gift' || action === 'change-edition') && bs?.exempt) {
    return '平台 / 身份桥企业全面免计费，计费类动作会被拒绝';
  }
  return null;
}

/** 运维单执行结果的一行文字（meta.exec_status 之外的补充） */
export function opsResultText(meta: Record<string, unknown> | undefined): string {
  if (!meta) return '';
  const raw = String(meta.raw_status ?? '');
  if (raw === 'succeeded') return meta.notify_status === 'failed' || meta.notify_status === 'failed_final' ? '已执行；通知客户失败（自动重试中）' : '已执行';
  if (raw === 'failed') return meta.outcome_unknown ? '结果未知，可重试执行' : `执行失败${meta.error_code ? `（${String(meta.error_code)}）` : ''}`;
  if (raw === 'executing') return '执行中';
  if (raw === 'expired') return '已过期作废';
  return '';
}
