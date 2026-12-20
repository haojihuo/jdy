/**
 * 委托（F 包）前端字典：状态、类型、操作、角色的中文名与颜色。三个委托页面共用。
 */
type TagType = 'primary' | 'success' | 'warning' | 'danger' | 'info';

export interface DictMeta {
  label: string;
  type: TagType;
  desc?: string;
}

export const DELEGATION_STATUS: Record<string, DictMeta> = {
  DRAFT: { label: '草稿', type: 'info' },
  PENDING_ACCEPT: { label: '待服务商接受', type: 'warning', desc: '超过接受时限未处理会自动过期' },
  DECLINED: { label: '服务商已拒绝', type: 'info' },
  EXPIRED: { label: '已过期', type: 'info', desc: '服务商在接受时限内没有处理' },
  CANCELLED: { label: '已撤回', type: 'info' },
  PREPARING: { label: '准备中', type: 'primary', desc: '正在创建沙箱 / 同步委托身份' },
  PREPARE_FAILED: { label: '准备失败', type: 'danger', desc: '沙箱创建失败，平台会处理，可重试' },
  READY: { label: '待首次进入', type: 'primary' },
  IN_PROGRESS: { label: '进行中', type: 'primary' },
  PAUSED: { label: '已暂停', type: 'warning', desc: '委托身份已全部吊销，恢复后服务商重新进入' },
  SUBMITTED: { label: '待审核', type: 'warning' },
  REJECTED: { label: '已驳回', type: 'danger' },
  APPROVED: { label: '审核通过', type: 'success' },
  PUBLISHING: { label: '发布中', type: 'primary' },
  PUBLISHED: { label: '已发布（灰度）', type: 'success' },
  PUBLISH_FAILED: { label: '发布失败', type: 'danger', desc: '关键步骤失败，已自动回滚' },
  ACCEPTANCE: { label: '验收中', type: 'warning' },
  ROLLED_BACK: { label: '已回滚', type: 'danger' },
  COMPLETED: { label: '已完成', type: 'success' },
  CLOSED: { label: '已关闭', type: 'info' },
  TERMINATED: { label: '已终止', type: 'info' },
};

export function statusMeta(status: string | null | undefined): DictMeta {
  return (status && DELEGATION_STATUS[status]) || { label: status || '—', type: 'info' };
}

export const DELEGATION_FLAGS: Record<string, DictMeta> = {
  late_start: { label: '首次进入超时', type: 'warning' },
  overdue: { label: '交付逾期', type: 'danger' },
  conflict_risk: { label: '有冲突风险', type: 'warning', desc: '设计锁曾被强制解除' },
  terminate_after_publish: { label: '发布结束后终止', type: 'warning', desc: '服务商身份或合作已结束，正在发布，发布一结束系统自动终止' },
  publish_abandoned: { label: '发布已放弃', type: 'danger', desc: '发布任务长时间未结束，平台双人复核后终止；生产上可能有发布了一半的内容' },
};

/** 平台监管页「需要关注」的几类（W4） */
export const ATTENTION_META: Record<Api.PartnerDelegation.AttentionKind, DictMeta> = {
  publishing_stuck: { label: '卡在发布中', type: 'danger', desc: '发布超过时限仍未结束，可发起双人终止' },
  pending_review: { label: '待复核终止', type: 'warning', desc: '已有平台管理员发起终止，等另一位复核' },
  terminate_deferred: { label: '发布后待终止', type: 'warning', desc: '发布一结束系统会自动终止' },
  sync_error: { label: '授权同步失败', type: 'danger', desc: '委托身份没能推到下游，系统每分钟重试；网关每 30 秒复核兜底' },
  publish_abandoned: { label: '发布已放弃', type: 'info', desc: '需要核对生产上是否有发布了一半的内容' },
};

export const TERMINATED_BY_LABEL: Record<string, string> = { CUSTOMER: '企业', PARTNER: '服务商', PLATFORM: '平台', SYSTEM: '系统' };

export const PUBLISH_STATUS: Record<string, DictMeta> = {
  PUBLISHING: { label: '发布中', type: 'primary' },
  PUBLISHED: { label: '已发布', type: 'success' },
  FAILED: { label: '失败', type: 'danger' },
  ABANDONED: { label: '已放弃', type: 'info' },
};

export function flagMeta(flag: string): DictMeta {
  return DELEGATION_FLAGS[flag] || { label: flag, type: 'info' };
}

export const KIND_LABEL: Record<string, string> = {
  build_new: '新建系统',
  modify: '修改已有系统',
  data: '数据维护',
};

export const OP_LABEL: Record<string, string> = {
  view: '查看',
  create: '新增',
  update: '修改',
  delete: '删除',
};

export const DATA_OPS: Api.PartnerDelegation.DataOp[] = ['view', 'create', 'update', 'delete'];

export const SYSTEM_MODE_LABEL: Record<string, string> = {
  new: '新建',
  modify: '修改',
  data: '数据维护',
  reference_only: '仅引用（只读）',
};

export const STAFF_ROLE_LABEL: Record<string, string> = {
  lead: '负责人（可提交）',
  builder: '搭建',
  data_operator: '数据维护',
  viewer: '只读',
  reviewer: '审核人',
};

export const PARTNER_STAFF_ROLES: Api.PartnerDelegation.StaffRole[] = ['lead', 'builder', 'data_operator', 'viewer'];

export const AI_PAYER_LABEL: Record<string, string> = {
  PARTNER: '服务商承担',
  CUSTOMER: '本企业承担',
};

export const TARGET_LABEL: Record<string, string> = {
  sandbox: '沙箱',
  production: '生产（数据维护）',
};

export function kindsText(kinds: string[]): string {
  return kinds.map((k) => KIND_LABEL[k] || k).join(' + ') || '—';
}

export function fmtTime(v: string | null | undefined): string {
  if (!v) return '—';
  const d = new Date(v);
  if (Number.isNaN(d.getTime())) return v;
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** 剩余时间（倒计时用），过期返回「已超时」 */
export function countdown(v: string | null | undefined, now = Date.now()): { text: string; overdue: boolean } | null {
  if (!v) return null;
  const t = Date.parse(v);
  if (!Number.isFinite(t)) return null;
  const ms = t - now;
  if (ms <= 0) return { text: '已超时', overdue: true };
  const min = Math.floor(ms / 60000);
  const d = Math.floor(min / 1440);
  const h = Math.floor((min % 1440) / 60);
  const m = min % 60;
  const text = d > 0 ? `${d} 天 ${h} 小时` : h > 0 ? `${h} 小时 ${m} 分` : `${m} 分钟`;
  return { text, overdue: false };
}

/** 后端回了 allowed_actions 就按它；没回（老版本）时按状态兜底 */
export function can(d: Pick<Api.PartnerDelegation.Delegation, 'allowed_actions' | 'status'>, action: string, fallback: string[]): boolean {
  if (d.allowed_actions.length) return d.allowed_actions.includes(action);
  return fallback.includes(d.status);
}

/**
 * reentry（W4）：刷新后怎么重新进入（委托单 id、进哪一侧、从工作台还是审核人试填），都不是密钥；
 * 委托标签页刷新时 delegate-boot 用它和伙伴本人登录态重新取一次性进入码。
 */
export function delegateEnterUrl(
  code: string,
  reentry?: { via: 'workbench' | 'preview'; delegation_id: number; target: 'sandbox' | 'production' } | null,
): string {
  const base = (import.meta.env.VITE_BASE_URL as string | undefined) || '/';
  const extra = reentry ? `&d=${reentry.delegation_id}&t=${reentry.target}&via=${reentry.via}` : '';
  return `${base.endsWith('/') ? base : `${base}/`}delegate-enter?code=${encodeURIComponent(code)}${extra}`;
}

/**
 * 在点击事件里同步先开一个空白标签页（之后再异步取进入码），避免拿码的请求耗时让浏览器把弹窗当成非用户触发而拦截。
 * 打开后立刻断开 opener：新页面拿不到本页的 window，本页的登录态也不会被它改到。被拦截时返回 null。
 */
export function preopenDelegateWindow(): Window | null {
  const w = window.open('about:blank', '_blank');
  if (w) {
    try {
      w.opener = null;
    } catch {
      // 个别浏览器不允许改，忽略
    }
  }
  return w;
}
