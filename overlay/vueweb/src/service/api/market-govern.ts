import { mkGet, mkSend, toMkList, toMkPaged } from './market-partner';

/**
 * 应用市场管理的新接口（契约 product/61 §4，后端 market-service app/Modules/Govern）。
 * 平台端 /api/v1/market/admin/**，伙伴端 /api/v1/market/partner/**。旧接口仍在 market-admin.ts。
 */
const MA = '/market/admin';
const MP = '/market/partner';

type Paged<T> = Api.MarketPartner.Paged<T>;
type Q = Record<string, any>;

export interface ProductAction {
  key: 'list' | 'off_shelf' | 'pause' | 'delete' | 'restore' | 'submit' | 'edit' | 'emergency_pause' | 'recall' | 'notify_partner' | string;
  enabled: boolean;
  /** direct 确认后直接生效；request 提交后等另一位平台人员批准 */
  mode: 'direct' | 'request';
  why?: string | null;
}

export interface ProductHold {
  id?: number;
  kind: string;
  reason_code?: string | null;
  reason?: string | null;
  until_at?: string | null;
  appeal_due_at?: string | null;
  delete_due_at?: string | null;
  /** 伙伴端：这条限制现在能不能申诉、是否已经有申诉在处理 */
  can_appeal?: boolean;
  can_rectify?: boolean;
  appeal?: { id: number; status: string; kind?: string; reply?: string | null } | null;
  [k: string]: any;
}

export interface BoardRow {
  id: number;
  code: string;
  title: string;
  icon?: string | null;
  product_type: string;
  owner: { id: number; name: string; is_platform: boolean };
  status: string;
  status_text?: string;
  deleted_at?: string | null;
  price_cents: number | null;
  pricing_modes?: string[];
  version?: string | null;
  installs: number | null;
  orders: number | null;
  gmv_cents?: number | null;
  rating?: number | null;
  rating_count?: number;
  flags?: string[];
  hold?: ProductHold | null;
  pending?: { review_id: number; action: string; requested_by_name?: string; expires_at?: string } | null;
  updated_at?: string;
  first_listed_at?: string | null;
  actions?: ProductAction[];
}

export type BoardFacets = Partial<Record<'all' | 'on_sale' | 'draft' | 'platform' | 'partner' | 'reviewing' | 'pending' | 'material' | 'after_sale', number>>;

/** 多选参数后端认逗号分隔；空的不传 */
function clean(q: Q): Q {
  return Object.fromEntries(
    Object.entries(q)
      .map(([k, v]) => [k, Array.isArray(v) ? v.join(',') : v])
      .filter(([, v]) => v !== '' && v !== null && v !== undefined),
  );
}

export async function fetchProductBoard(q: Q): Promise<Paged<BoardRow>> {
  return toMkPaged<BoardRow>(await mkGet(`${MA}/product-board`, clean(q)));
}
export const fetchBoardFacets = () => mkGet<BoardFacets>(`${MA}/product-board/facets`);
export async function fetchBoardOwners(q: string): Promise<{ id: number; name: string }[]> {
  return toMkList(await mkGet(`${MA}/product-board/owners`, clean({ q })));
}
/** 后端把列表那一行放在 row 里，资料、版本等在外层；合成一份，列表和详情用同样的字段 */
export async function fetchBoardProduct(id: number): Promise<Q> {
  const { row, ...rest } = await mkGet<Q>(`${MA}/product-board/${id}`);
  return { ...rest, ...(row ?? {}) };
}
export const notifyPartner = (id: number, content: string) => mkSend<{ already?: boolean }>('post', `${MA}/product-board/${id}/notify-partner`, { content });

/** 查不到的数后端写 'unknown' */
export interface DeleteImpact {
  installs: number | 'unknown';
  orders: number | 'unknown';
  subscriptions: number | 'unknown';
  bundles: any[] | 'unknown';
  slots: any[] | 'unknown';
  promos: any[] | 'unknown';
  /** 付了钱还没装的客户 */
  stranded?: Q | 'unknown' | null;
  need_title: boolean;
}
export const fetchDeleteImpact = (id: number) => mkGet<DeleteImpact>(`${MA}/product-board/${id}/delete-impact`);
export const deleteBoardProduct = (id: number, body: { reason: string; confirm_title?: string }) =>
  mkSend<{ already?: boolean }>('post', `${MA}/product-board/${id}/delete`, body);
export const restoreBoardProduct = (id: number, reason: string) =>
  mkSend<{ already?: boolean }>('post', `${MA}/product-board/${id}/restore`, { reason });
export const emergencyPause = (id: number, body: { reason_code: string; reason: string; follow_action: string; level?: string; evidence?: Evidence[] }) =>
  mkSend<Q>('post', `${MA}/product-board/${id}/emergency-pause`, body);

// ---------------- 处理单 ----------------

export interface Evidence {
  file_id: number;
  url: string;
  name: string;
  size: number;
}

export interface RequestBody {
  product_id: number;
  action: string;
  reason_code: string;
  reason: string;
  internal_note?: string;
  level?: string;
  evidence?: Evidence[];
  urgent?: boolean;
  version_id?: number;
  stop_sale?: boolean;
  /** 召回、强制删除时发给客户看的说明；原因是内部的，不发给客户 */
  public_reason?: string;
  /** 付了钱还没装的客户怎么安排，最多 300 字；预览说 need_plan 时必填 */
  stranded_plan?: string;
}

export interface ProductRequest {
  stranded_plan?: string | null;
  id: number;
  action: string;
  status: string;
  product_id?: number;
  title?: string;
  owner_name?: string | null;
  installs?: number | string | null;
  reason_code?: string | null;
  reason?: string | null;
  internal_note?: string | null;
  level?: string | null;
  evidence?: Evidence[];
  urgent?: boolean;
  snapshot?: Q | null;
  current?: Q | null;
  diff?: unknown;
  can_approve?: boolean;
  why_not?: string | null;
  mine?: boolean;
  requested_by?: number;
  requested_by_name?: string | null;
  reviewed_by_name?: string | null;
  note?: string | null;
  error?: string | null;
  created_at?: string;
  expires_at?: string | null;
  finished_at?: string | null;
  delete_due_at?: string | null;
  /** 强制删除到期后，能不能由我来执行 */
  due_delete?: { delete_due_at?: string | null; can_execute?: boolean; why_not?: string | null } | null;
  [k: string]: any;
}

/** 商品名、伙伴名、在用企业：行上没有就从快照、现值里找，页面只读一处 */
export function normalizeRequest(r: Q): ProductRequest {
  const snap = r.snapshot ?? r.payload?.snapshot ?? {};
  const now = r.current ?? r.now ?? {};
  const product = r.product ?? {};
  return {
    ...r,
    id: Number(r.id ?? r.review_id),
    action: String(r.action ?? ''),
    status: String(r.status ?? 'PENDING'),
    product_id: Number(r.product_id ?? product.id ?? r.target_id) || undefined,
    title: r.title ?? r.product_title ?? product.title ?? now.title ?? snap.title ?? '',
    owner_name: r.owner_name ?? r.owner?.name ?? product.owner?.name ?? null,
    installs: r.installs ?? now.installs ?? snap.installs ?? null,
    evidence: Array.isArray(r.evidence) ? r.evidence : [],
    snapshot: snap,
    current: now,
    finished_at: r.finished_at ?? r.reviewed_at ?? r.executed_at ?? null,
    mine: r.mine ?? r.is_mine,
    note: r.note ?? r.review_note ?? null,
    error: r.error ?? r.result?.error ?? null,
  } as ProductRequest;
}

export type RequestTab = 'todo' | 'mine' | 'done' | 'all' | 'due_delete';
export async function fetchProductRequests(tab: RequestTab, page = 1, perPage = 20): Promise<Paged<ProductRequest>> {
  const p = toMkPaged<Q>(await mkGet(`${MA}/product-requests`, { tab, page, per_page: perPage }));
  return { ...p, items: p.items.map(normalizeRequest) };
}
export const createProductRequest = (body: RequestBody) => mkSend<{ review_id: number; expires_at?: string }>('post', `${MA}/product-requests`, body);
export const previewProductRequest = (body: RequestBody) => mkSend<Q>('post', `${MA}/product-requests/preview`, body);
export const approveProductRequest = (id: number, body: { note?: string; ack_changes?: boolean }) =>
  mkSend<Q>('post', `${MA}/product-requests/${id}/approve`, body);
export const rejectProductRequest = (id: number, note: string) => mkSend<Q>('post', `${MA}/product-requests/${id}/reject`, { note });
export const withdrawProductRequest = (id: number) => mkSend<Q>('post', `${MA}/product-requests/${id}/withdraw`);
export const executeProductDelete = (id: number) => mkSend<Q>('post', `${MA}/product-requests/${id}/execute-delete`);

export interface TodoSummary {
  product_requests?: number;
  appeals?: number;
  reviews?: number;
  other_dual?: number;
  after_sales?: number;
  due_deletes?: number;
}
export const fetchTodoSummary = () => mkGet<TodoSummary>(`${MA}/todo-summary`);

// ---------------- 申诉 ----------------

export interface ProductAppeal {
  id: number;
  status: string;
  kind: string;
  content: string;
  evidence?: Evidence[];
  product_id?: number;
  title?: string;
  owner_name?: string | null;
  hold?: ProductHold | null;
  reply?: string | null;
  handled_by_name?: string | null;
  short_handed?: boolean | number;
  short_handed_reason?: string | null;
  can_handle?: boolean;
  why_not?: string | null;
  /** 我是原来的批准人：只有写明人手不够才能处理 */
  need_short_handed?: boolean;
  created_at?: string;
  handled_at?: string | null;
  [k: string]: any;
}

export function normalizeAppeal(r: Q): ProductAppeal {
  return {
    ...r,
    id: Number(r.id),
    status: String(r.status ?? 'OPEN'),
    kind: String(r.kind ?? 'APPEAL'),
    content: String(r.content ?? ''),
    title: r.title ?? r.product_title ?? r.product?.title ?? '',
    owner_name: r.owner_name ?? r.owner?.name ?? r.product?.owner?.name ?? null,
    evidence: Array.isArray(r.evidence) ? r.evidence : [],
    // 我是原批准人：不能直接处理，写明人手不够才行
    need_short_handed: Boolean(r.need_short_handed ?? r.can_short_handed),
  } as ProductAppeal;
}

export async function fetchProductAppeals(status: string, page = 1, perPage = 20): Promise<Paged<ProductAppeal>> {
  const p = toMkPaged<Q>(await mkGet(`${MA}/product-appeals`, clean({ status, page, per_page: perPage })));
  return { ...p, items: p.items.map(normalizeAppeal) };
}
export const decideProductAppeal = (
  id: number,
  act: 'accept' | 'reject',
  body: { reply: string; short_handed?: boolean; short_handed_reason?: string },
) => mkSend<Q>('post', `${MA}/product-appeals/${id}/${act}`, body);

// ---------------- 伙伴端 ----------------

export const createAppeal = (holdId: number, body: { kind: 'APPEAL' | 'RECTIFY'; content: string; evidence?: Evidence[] }) =>
  mkSend<Q>('post', `${MP}/holds/${holdId}/appeals`, body);
export const withdrawAppeal = (id: number) => mkSend<Q>('post', `${MP}/appeals/${id}/withdraw`);
export const unpublishProduct = (id: number, reason: string) =>
  mkSend<Api.MarketPartner.Product>('post', `${MP}/products/${id}/unpublish`, { reason });
