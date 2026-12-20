/**
 * 伙伴团队角色 → 能做什么（M2 §1.3）。商品管理、定价助手两页共用。
 * 角色来自 fetchPartnerMarketOverview().team_roles（MB 由 seller-context 给出）；后端没给时（接口未就绪）按「可编辑」显示，
 * 真正的权限由后端 STAFF_FORBIDDEN 兜底——前端只负责不把明显做不了的按钮摆出来。
 */
export interface SellerAbility {
  /** 新建 / 编辑 / 定价 / 上下架 / 促销 / 组合草稿 */
  edit: boolean;
  /** 同意联合组合、申诉（须管理员） */
  admin: boolean;
  /** 回复评价问答（含销售、工程师） */
  reply: boolean;
  /** 只能看评价问答（销售） */
  feedbackOnly: boolean;
  roles: string[];
}

const EDIT = ['SUPER_ADMIN', 'OWNER', 'PARTNER_ADMIN', 'PRODUCT_OPS'];
const ADMIN = ['SUPER_ADMIN', 'OWNER', 'PARTNER_ADMIN'];
const REPLY = [...EDIT, 'SALES', 'ENGINEER'];

export function sellerAbility(roles?: string[] | null): SellerAbility {
  const rs = (roles ?? []).map((r) => String(r).toUpperCase());
  if (!rs.length) return { edit: true, admin: true, reply: true, feedbackOnly: false, roles: rs };
  const edit = rs.some((r) => EDIT.includes(r));
  return {
    edit,
    admin: rs.some((r) => ADMIN.includes(r)),
    reply: rs.some((r) => REPLY.includes(r)),
    feedbackOnly: !edit && rs.includes('SALES'),
    roles: rs,
  };
}

/** 防抖（定价实时校验 300ms，M2 §4.4） */
export function debounce<T extends (...args: any[]) => void>(fn: T, ms = 300) {
  let timer: ReturnType<typeof setTimeout> | null = null;
  const run = (...args: Parameters<T>) => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => {
      timer = null;
      fn(...args);
    }, ms);
  };
  run.cancel = () => {
    if (timer) clearTimeout(timer);
    timer = null;
  };
  return run;
}

/** 剩余时间人话：「还剩 3 天」「还剩 5 小时」「已超时」 */
export function leftText(v: string | null | undefined): string {
  if (!v) return '';
  const ts = Date.parse(String(v).replace(' ', 'T'));
  if (!Number.isFinite(ts)) return '';
  const ms = ts - Date.now();
  if (ms <= 0) return '已超时';
  const h = Math.floor(ms / 3_600_000);
  if (h >= 48) return `还剩 ${Math.ceil(ms / 86_400_000)} 天`;
  if (h >= 1) return `还剩 ${h} 小时`;
  return `还剩 ${Math.max(1, Math.floor(ms / 60_000))} 分钟`;
}

export function pctText(v: number | null | undefined, digits = 1): string {
  if (v === null || v === undefined || !Number.isFinite(Number(v))) return '—';
  const n = Number(v);
  // 后端可能给 0~1 的比率或 0~100 的百分数
  const p = n <= 1 ? n * 100 : n;
  return `${p.toFixed(digits)}%`;
}
