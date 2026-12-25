/**
 * 「继续入驻申请」入口的判断（纯函数，头像下拉、首页卡片、申请页共用；测试见 partner-pending.test.ts）。
 * 谁能办、谁只能看，与后端 FlowController 的 WRITE_ROLES / READ_ROLES 一致；这里只决定显示什么，真正的权限由后端判。
 */

type Me = Pick<Api.PartnerCore.Me, 'memberships' | 'staff_roles'>;

const PENDING_STATUSES = ['APPLYING', 'ONBOARDING'];
const ENDED_STATUSES = ['EXITED', 'REJECTED', 'WITHDRAWN'];
const HANDLE_ROLES = ['SUPER_ADMIN', 'PARTNER_ADMIN'];
const VIEW_ROLES = [...HANDLE_ROLES, 'FINANCE'];

export interface PartnerPendingEntry {
  /** 申请号；流程还没生成时为 null */
  no: string | null;
  /** true = 能填写、提交；false = 只能看进度 */
  canHandle: boolean;
  label: '继续入驻申请' | '查看入驻进度';
}

function hasRole(me: Me | null | undefined, roles: string[]): boolean {
  return (me?.staff_roles ?? []).some((r) => roles.includes(r));
}

/** 能办理申请：企业超管、伙伴事务管理员 */
export function canHandleApplication(me: Me | null | undefined): boolean {
  return hasRole(me, HANDLE_ROLES);
}

/** 能打开申请详情：再加财务 */
export function canViewApplication(me: Me | null | undefined): boolean {
  return hasRole(me, VIEW_ROLES);
}

/** 已有生效身份（又在加新身份）时仍走合作伙伴中心，不算「入驻中」 */
export function pendingEntryOf(me: Me | null | undefined): PartnerPendingEntry | null {
  if (!me || !canViewApplication(me)) return null;
  const open = me.memberships.filter((m) => !ENDED_STATUSES.includes(m.status));
  if (!open.length || open.some((m) => !PENDING_STATUSES.includes(m.status))) return null;
  const canHandle = canHandleApplication(me);
  const target = open.find((m) => m.current_flow_instance_no) ?? open[0];
  return { no: target.current_flow_instance_no ?? null, canHandle, label: canHandle ? '继续入驻申请' : '查看入驻进度' };
}

export interface PartnerRejectionEntry {
  no: string;
  reason: string;
  /** 还在不能申请的期限内 */
  cooling: boolean;
  /** 1月24日 00:04；没有期限时为空 */
  until: string;
}

/** 2027-01-24 00:04:24 → 1月24日 00:04；不是今年的带上年份 */
export function reapplyText(t: string | null | undefined, thisYear = new Date().getFullYear()): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}:\d{2})/.exec(t ?? '');
  if (!m) return '';
  return `${Number(m[1]) === thisYear ? '' : `${m[1]}年`}${Number(m[2])}月${Number(m[3])}日 ${m[4]}`;
}

/** 上一次入驻申请被驳回、现在也没有在办或生效的身份；能不能看到由后端按团队角色决定 */
export function rejectionEntryOf(me: (Me & Pick<Api.PartnerCore.Me, 'last_rejection'>) | null | undefined): PartnerRejectionEntry | null {
  const r = me?.last_rejection;
  if (!r || !canViewApplication(me) || me!.memberships.some((m) => !ENDED_STATUSES.includes(m.status))) return null;
  return { no: r.instance_no, reason: r.reason || '平台没有写明原因', cooling: r.cooling, until: r.cooling ? reapplyText(r.reapply_at) : '' };
}

/** 身份状态 + 团队角色的摘要，用来判断「变了没有」 */
export function membershipSignature(me: Me): string {
  const ms = me.memberships.map((m) => `${m.id}:${m.status}`).sort();
  return `${ms.join(',')}|${[...(me.staff_roles ?? [])].sort().join(',')}`;
}
