/**
 * 企业到期、冻结状态的纯函数（契约 product/67 §7、§12；文字按 66 附图 3、4）。不引 vue，node 里可单测。
 * 原则：天数和日期都用接口给的，不拿浏览器时间算；接口失败、字段不认识 = 不知道（null），页面照现在的样子，绝不显示成已到期或已冻结。
 */
export type ReleaseStage = 'UPCOMING' | 'BUFFER' | 'KEPT' | 'PURGING' | 'PURGED';

export interface StayFreeOver {
  key: string;
  label: string;
  limit: number | null;
  used: number | null;
}

export interface ReleaseMe {
  stage: ReleaseStage;
  level: 'warn' | 'danger';
  grace: boolean;
  paused: boolean;
  held: boolean;
  hold_text: string[];
  expired_on: string | null;
  buffer_days: number | null;
  next_on: string | null;
  last_usable_on: string | null;
  days_left: number | null;
  approvals_paused: number | null;
  export_unlimited: boolean;
  stay_free: { ok: boolean; unknown: boolean; over: StayFreeOver[] } | null;
  can: { renew: boolean; stay_free: boolean };
}

const STAGES: ReleaseStage[] = ['UPCOMING', 'BUFFER', 'KEPT', 'PURGING', 'PURGED'];
type Rec = Record<string, unknown>;
const rec = (v: unknown): Rec => (v && typeof v === 'object' && !Array.isArray(v) ? (v as Rec) : {});
const num = (v: unknown): number | null => (typeof v === 'number' && Number.isFinite(v) ? v : null);
const day = (v: unknown): string | null => (typeof v === 'string' && /^\d{4}-\d{2}-\d{2}/.test(v) ? v.slice(0, 10) : null);

export function normalizeOver(raw: unknown): StayFreeOver[] {
  if (!Array.isArray(raw)) return [];
  return raw.map(rec).filter((o) => o.label || o.key).map((o) => ({ key: String(o.key ?? ''), label: String(o.label ?? o.key), limit: num(o.limit), used: num(o.used) }));
}

/** null = 照现在的样子：开关没开（active=false）、返回不完整、阶段不认识 */
export function normalizeMe(raw: unknown): ReleaseMe | null {
  const r = rec(raw);
  if (r.active !== true || !STAGES.includes(r.stage as ReleaseStage)) return null;
  const can = rec(r.can);
  const sf = rec(r.stay_free);
  const free = sf.allowed === true && sf.reason !== 'STAY_FREE_DISABLED';
  return {
    stage: r.stage as ReleaseStage,
    level: r.level === 'danger' ? 'danger' : 'warn',
    grace: r.grace === true,
    paused: r.paused === true,
    held: r.held === true,
    hold_text: Array.isArray(r.hold_text) ? r.hold_text.filter((t): t is string => typeof t === 'string' && t !== '') : [],
    expired_on: day(r.expired_on),
    buffer_days: num(r.buffer_days),
    next_on: day(r.next_on),
    last_usable_on: day(r.last_usable_on),
    days_left: num(r.days_left),
    approvals_paused: num(r.approvals_paused),
    export_unlimited: r.export_unlimited === true,
    stay_free: free ? { ok: sf.ok === true, unknown: sf.reason === 'STAY_FREE_UNKNOWN', over: normalizeOver(sf.over) } : null,
    can: { renew: can.renew === true, stay_free: can.stay_free === true && free },
  };
}

export const isBlocked = (me: ReleaseMe | null): boolean => me !== null && ['KEPT', 'PURGING', 'PURGED'].includes(me.stage);

/** 冻结后仍能打开的页面：续费、改密码（首次登录强制改密时不能把人挡在外面） */
export const FREEZE_OPEN_ROUTES = ['plan-center', 'user-center_change-password'];

export interface BannerView {
  tone: 'yellow' | 'orange' | 'red';
  text: string;
  closable: boolean;
  renew: boolean;
  stayFree: boolean;
}

/** 到期前、缓冲期的横幅；冻结后只在费用中心页上显示（其余页面是整页说明） */
export function bannerView(me: ReleaseMe | null): BannerView | null {
  if (!me) return null;
  const red = me.level === 'danger';
  const ask = me.can.renew ? '' : '请联系贵公司管理员续费。';
  const base = { renew: me.can.renew, stayFree: me.can.stay_free };
  if (me.stage === 'UPCOMING') {
    const when = me.days_left === null ? '套餐快到期了' : me.days_left <= 0 ? '套餐今天到期' : `套餐还有 ${me.days_left} 天到期`;
    const after = me.buffer_days === null ? '到期后一直不续费，系统将停用。' : `到期后 ${me.buffer_days} 天内未续费，系统将停用。`;
    return { ...base, stayFree: false, tone: 'yellow', closable: true, text: `${when}${me.next_on ? `（${me.next_on}）` : ''}。${after}${ask}` };
  }
  if (me.stage === 'BUFFER') {
    const head = me.grace ? '套餐已到期，宽限期内功能不变' : '套餐已到期，现在按免费版使用';
    const last = me.last_usable_on ? `（最后一天是 ${me.last_usable_on}）` : '';
    const exportTip = me.export_unlimited ? '这段时间表单导出不限行数，请及时导出留存。' : '';
    let when: string;
    if (me.paused) when = '平台已暂停停用处理，具体时间另行通知';
    else if (me.held) when = `${me.hold_text.length ? me.hold_text.join('、') : '还有事项没办完'}，办完之前先不停用`;
    else if (me.days_left === null) when = '一直不续费系统将停用';
    else if (me.days_left <= 0) when = '系统即将停用';
    else when = `还有 ${me.days_left} 天停用${last}`;
    const redTip = red && !me.paused && !me.held ? '停用后所有人都不能使用。' : '';
    return { ...base, tone: red ? 'red' : 'orange', closable: !red, text: `${head}，${when}。${redTip}${ask || '续费后立即恢复。'}${exportTip}` };
  }
  if (me.stage === 'KEPT') return { ...base, tone: 'red', closable: false, text: `服务已停用，数据还在。${me.can.renew ? '续费后恢复。' : ask}` };
  if (me.stage === 'PURGING') return { tone: 'red', closable: false, renew: false, stayFree: false, text: '服务已停用，数据正在清除，不能恢复。现在付款也找不回数据，请先联系平台。' };
  return { tone: 'red', closable: false, renew: false, stayFree: false, text: '数据已按约定清除，不能恢复。如需继续使用，请联系平台重新开通。' };
}

export interface FreezeView {
  title: string;
  big: string;
  lines: string[];
  renew: boolean;
  stayFree: boolean;
}

export function freezeView(me: ReleaseMe): FreezeView {
  if (me.stage === 'PURGED') return { title: '数据已清除', big: '', lines: ['数据已按约定清除，不能恢复。如需继续使用，请联系平台重新开通。'], renew: false, stayFree: false };
  if (!me.can.renew && me.stage === 'KEPT') return { title: '服务已停用', big: '', lines: ['请联系贵公司管理员。'], renew: false, stayFree: false };
  if (me.stage === 'PURGING') return { title: '服务已停用，数据正在清除', big: '', lines: ['清除已经开始，不能恢复。现在付款也找不回数据，请先联系平台。'], renew: false, stayFree: false };
  let big = '';
  if (me.paused) big = '平台已暂停清除，数据先保留';
  else if (me.held) big = '还有事项没办完，数据先保留';
  else if (me.days_left !== null && me.days_left > 0) big = `${me.days_left} 天后${me.next_on ? `（${me.next_on}）` : ''}数据将被彻底清除，无法恢复`;
  else if (me.days_left !== null) big = '保留期已到，数据随时可能被彻底清除，无法恢复';
  const lines: string[] = [];
  if (me.held && me.hold_text.length) lines.push(`没办完的事项：${me.hold_text.join('、')}。`);
  if (me.approvals_paused) lines.push(`在办审批 ${me.approvals_paused} 条已暂停，恢复后继续，暂停的时间不计入限时。`);
  lines.push('续费后约 1 分钟恢复，所有人重新打开页面就能用。');
  return { title: '服务已停用，数据还在', big, lines, renew: me.can.renew, stayFree: me.can.stay_free };
}

const n = (v: number) => v.toLocaleString('zh-CN');

/** 改用免费版差多少；查不到的写「没查到」，不写成 0 */
export function overText(o: StayFreeOver): string {
  if (o.used === null || o.limit === null) return `${o.label}：没查到用量，暂时不能改`;
  return `${o.label}：免费版最多 ${n(o.limit)}，现在 ${n(o.used)}，要先减少 ${n(Math.max(0, o.used - o.limit))}`;
}
