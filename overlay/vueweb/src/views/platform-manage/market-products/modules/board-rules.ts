import type { BoardFacets, BoardRow, ProductAction } from '@/service/api/market-govern';

/** 商品管理列表：筛选换成接口参数、一行该出哪些按钮（纯函数，node:test 直接跑） */

export type QuickKey = keyof Required<BoardFacets>;

/** always：原型图里固定的六个；其余三个打开「更多条件」才出现，平时不占地方 */
export const QUICK: { key: QuickKey; label: string; always?: boolean; to: Record<string, string> }[] = [
  { key: 'all', label: '全部', always: true, to: {} },
  { key: 'on_sale', label: '在售', always: true, to: { statuses: 'ON_SALE' } },
  { key: 'draft', label: '草稿', always: true, to: { statuses: 'DRAFT' } },
  { key: 'platform', label: '平台自营', always: true, to: { owner: 'platform' } },
  { key: 'partner', label: '合作伙伴', always: true, to: { owner: 'partner' } },
  { key: 'pending', label: '待审批', always: true, to: { pending: '1' } },
  { key: 'reviewing', label: '上架审核中', to: { review: 'reviewing' } },
  { key: 'material', label: '资料不全', to: { issues: 'material' } },
  { key: 'after_sale', label: '有售后', to: { issues: 'after_sale' } },
];

export function visibleQuick(f: BoardFacets | null, active: QuickKey, more = false) {
  return QUICK.filter((q) => q.always || q.key === active || (more && Number(f?.[q.key]) > 0));
}

export const blankFilter = () => ({
  q: '',
  owner: '',
  type: '',
  status: '',
  price: '' as '' | 'free' | 'paid',
  installs_min: 0,
  pending: false,
  // —— 更多条件 ——
  owner_ids: [] as number[],
  category_ids: [] as number[],
  tag_ids: [] as number[],
  pricing_modes: [] as string[],
  review: '',
  version: '',
  issues: [] as string[],
  price_min: null as number | null,
  price_max: null as number | null,
  orders_min: null as number | null,
  gmv_min: null as number | null,
  rating_min: null as number | null,
  listed: null as [string, string] | null,
  updated: null as [string, string] | null,
  deleted: false,
});
export type BoardFilter = ReturnType<typeof blankFilter>;

const MORE_KEYS = ['owner_ids', 'category_ids', 'tag_ids', 'pricing_modes', 'review', 'version', 'issues', 'price_min', 'price_max', 'orders_min', 'gmv_min', 'rating_min', 'listed', 'updated', 'deleted'] as const;
/** 「更多条件」里填了几项（收起来时提醒一下） */
export function moreCount(f: BoardFilter): number {
  return MORE_KEYS.filter((k) => {
    const v = f[k] as unknown;
    return Array.isArray(v) ? v.length > 0 : v !== '' && v !== null && v !== false;
  }).length;
}
export const hasFilter = (f: BoardFilter, quick: QuickKey) =>
  quick !== 'all' || moreCount(f) > 0 || Boolean(f.q.trim() || f.owner || f.type || f.status || f.price || f.installs_min || f.pending);

export function filterProblem(f: BoardFilter): string {
  return f.price_min !== null && f.price_max !== null && f.price_min > f.price_max ? '最低价不能比最高价还高' : '';
}

/**
 * 快捷筛选和高级筛选是「同时满足」。两边对同一项要求不同（例如快捷选「在售」、状态又选「草稿」）时不可能有结果，返回 null。
 */
export function boardParams(f: BoardFilter, quick: QuickKey): Record<string, any> | null {
  const p: Record<string, any> = {
    q: f.q.trim(),
    owner: f.owner,
    types: f.type,
    statuses: f.status,
    owner_ids: f.owner_ids,
    category_ids: f.category_ids,
    tag_ids: f.tag_ids,
    pricing_modes: f.pricing_modes,
    review: f.review,
    version: f.version,
    issues: [...f.issues],
    price_min: f.price_min === null ? null : Math.round(f.price_min * 100),
    price_max: f.price_max === null ? null : Math.round(f.price_max * 100),
    orders_min: f.orders_min,
    gmv_min: f.gmv_min === null ? null : Math.round(f.gmv_min * 100),
    rating_min: f.rating_min,
    listed_from: f.listed?.[0],
    listed_to: f.listed?.[1],
    updated_from: f.updated?.[0],
    updated_to: f.updated?.[1],
    ...(f.price ? { free: f.price === 'free' ? 1 : 0 } : {}),
    ...(f.installs_min ? { installs_min: f.installs_min } : {}),
    ...(f.pending ? { pending: 1 } : {}),
    ...(f.deleted ? { deleted: 1 } : {}),
  };
  for (const [k, v] of Object.entries(QUICK.find((x) => x.key === quick)?.to ?? {})) {
    if (k === 'issues') {
      if (!p.issues.includes(v)) p.issues.push(v);
    } else if (p[k] && String(p[k]) !== v) return null;
    else p[k] = v;
  }
  return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined && !(Array.isArray(v) && !v.length)));
}

// ---------------- 按钮 ----------------

const NAMES: Record<string, string> = {
  submit: '提交审核',
  list: '上架',
  off_shelf: '下架',
  delete: '删除',
  restore: '找回',
  pause: '暂停销售',
  emergency_pause: '紧急暂停',
  recall: '召回版本',
  edit: '编辑资料',
  notify_partner: '通知伙伴',
};
/** 直接摆在操作列的；其余收进「更多」 */
const MAIN = ['submit', 'off_shelf', 'list', 'delete'];
const MORE = ['restore', 'edit', 'pause', 'emergency_pause', 'recall', 'notify_partner'];

/** 不能做的理由一看就懂（没删除就不能找回、伙伴商品平台不能改），不占「更多」的地方 */
const SELF_EVIDENT = ['restore', 'edit', 'submit'];

export interface RowButton {
  key: string;
  label: string;
  mode: 'direct' | 'request';
  danger: boolean;
  enabled: boolean;
  why: string;
}

function button(a: ProductAction, partner: boolean): RowButton {
  // 召回不管谁的商品都要两个人（契约 §3）
  const mode = a.key === 'recall' ? 'request' : a.mode;
  const base = partner && a.key === 'delete' ? '强制删除' : NAMES[a.key];
  return {
    key: a.key,
    label: mode === 'request' && !['emergency_pause', 'submit', 'edit', 'notify_partner'].includes(a.key) ? `申请${base}` : base,
    mode,
    danger: ['delete', 'emergency_pause', 'recall'].includes(a.key),
    enabled: a.enabled,
    why: a.enabled ? '' : String(a.why ?? '现在不能做'),
  };
}

/**
 * 主按钮只摆能点的；「更多」里不能点的留着并写明原因。有待审批的单时，后端会把不能同时做的都关掉，这里只留标签。
 * 平台自己的商品还在卖（或暂停）时不给删除，先下架才能删（用户看过的原型图就是这样）。
 */
export function rowButtons(row: Pick<BoardRow, 'actions' | 'owner'> & Partial<Pick<BoardRow, 'pending' | 'status'>>): { main: RowButton[]; more: RowButton[] } {
  const partner = !row.owner?.is_platform;
  const pick = (keys: string[]) =>
    keys.flatMap((k) => {
      const a = row.actions?.find((x) => x.key === k);
      return a ? [button(a, partner)] : [];
    });
  const selling = !partner && ['ON_SALE', 'PAUSED'].includes(String(row.status));
  const all = pick(MAIN).filter((b) => !(selling && b.key === 'delete'));
  return {
    main: all.filter((b) => b.enabled),
    more: [...pick(MORE).filter((b) => b.enabled), ...(row.pending ? [] : [...pick(MORE), ...all].filter((b) => !b.enabled && !SELF_EVIDENT.includes(b.key)))],
  };
}

/** 价格：没有标价和 0 元是两回事 */
export function priceText(row: Pick<BoardRow, 'price_cents'>, money: (c: number) => string): string {
  if (row.price_cents === null || row.price_cents === undefined) return '未设置';
  return Number(row.price_cents) === 0 ? '免费' : money(Number(row.price_cents));
}
