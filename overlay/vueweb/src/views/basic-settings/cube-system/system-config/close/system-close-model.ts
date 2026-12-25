/**
 * 系统关闭 / 恢复 / 删除（契约 product/60 §3.1、§3.3）的类型与纯函数。不引 vue / axios，node 里可单测。
 * 查不到的一律写「暂时查不到」，不当成 0。
 */
export type SystemStateFilter = 'active' | 'closed' | 'all';
export type SystemCloseAction = 'close' | 'reopen' | 'delete';
export type SystemShutKind = 'closed' | 'deleted';

export const STATE_OPTIONS: { value: SystemStateFilter; label: string }[] = [
  { value: 'active', label: '使用中' },
  { value: 'closed', label: '已关闭' },
  { value: 'all', label: '全部' },
];

export const CONFIRM_TEXT = '我已确认删除，知悉无法恢复的后果';

export const SHUT_TEXT: Record<SystemShutKind, string> = {
  closed: '该应用已关闭，请联系管理员',
  deleted: '该应用已删除',
};

export interface ImpactRow {
  key: string;
  label: string;
  /** null = 没查到 */
  count: number | null;
  items: string[];
}

export interface ImpactSummary {
  closed: boolean | null;
  columnCount: number | null;
  formCount: number | null;
  recordCount: number | null;
  keepMonths: number | null;
}

export interface CloseImpact {
  summary: ImpactSummary | null;
  canDestroy: boolean;
  auto: ImpactRow[];
  yours: ImpactRow[];
}

/** 和后端同一规则：去掉首尾空格，英文逗号当中文逗号，其余必须一样。最后仍由后端判断 */
export function confirmTextMatches(text: string): boolean {
  return text.trim().replace(/,/g, '，') === CONFIRM_TEXT;
}

type Raw = Record<string, unknown>;

function toRaw(value: unknown): Raw | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Raw) : null;
}

function toCount(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : null;
}

function toRows(value: unknown): ImpactRow[] {
  if (!Array.isArray(value)) throw new Error('影响清单的格式不对');
  return value.flatMap((one) => {
    const row = toRaw(one);
    if (!row) return [];
    return [
      {
        key: String(row.key ?? ''),
        label: String(row.label ?? row.key ?? ''),
        count: row.unknown === true ? null : toCount(row.count),
        items: Array.isArray(row.items) ? row.items.map(String) : [],
      },
    ];
  });
}

export function normalizeImpact(data: unknown): CloseImpact {
  const raw = toRaw(data);
  if (!raw) throw new Error('影响清单的格式不对');
  const s = toRaw(raw.summary);
  return {
    summary: s && {
      closed: typeof s.closed === 'boolean' ? s.closed : null,
      columnCount: toCount(s.column_count),
      formCount: toCount(s.form_count),
      recordCount: toCount(s.record_count),
      keepMonths: toCount(s.keep_months),
    },
    canDestroy: raw.can_destroy === true,
    auto: toRows(raw.auto),
    yours: toRows(raw.yours),
  };
}

/** 有内容的和没查到的才列出来，数量为 0 的不占地方 */
export function visibleRows(rows: ImpactRow[]): ImpactRow[] {
  return rows.filter((row) => row.count !== 0);
}

function countText(count: number | null, unit: string, noun: string): string {
  return count === null ? `${noun}数量暂时查不到` : `${count.toLocaleString('en-US')} ${unit}${noun}`;
}

/** 删除第一次弹窗：会删掉多少东西 */
export function contentText(summary: ImpactSummary | null): string {
  if (!summary) return '里面有多少栏目、表单和数据，暂时查不到';
  return [
    countText(summary.columnCount, '个', '栏目'),
    countText(summary.formCount, '张', '表单'),
    countText(summary.recordCount, '条', '数据'),
  ].join('，');
}

export function keepText(summary: ImpactSummary | null): string {
  return summary?.keepMonths
    ? `删除后您无法自行恢复，数据留底 ${summary.keepMonths} 个月，到期后彻底清除。`
    : '删除后您无法自行恢复，数据留底一段时间后彻底清除。';
}

interface HttpError {
  response?: { status?: number; data?: { code?: unknown } | null };
}

function httpOf(error: unknown): { status: number; code: string } {
  const res = (error as HttpError | null)?.response;
  return { status: res?.status ?? 0, code: String(res?.data?.code ?? '') };
}

/** 只认 code：409 别的业务也在用 */
export function shutKindOf(error: unknown): SystemShutKind | null {
  const { code } = httpOf(error);
  if (code === 'SYSTEM_CLOSED') return 'closed';
  return code === 'SYSTEM_DELETED' ? 'deleted' : null;
}

/** 没收到结果：可能已经生效，不能说成失败 */
export function isOutcomeUnknown(error: unknown): boolean {
  const { status, code } = httpOf(error);
  return status === 0 || status === 502 || status === 504 || code === 'SYSTEM_CLOSE_UNKNOWN';
}

/** 状态已经变了（别人先动过、已经不在了）：提示后要刷新列表 */
export function isStateChanged(error: unknown): boolean {
  const { status, code } = httpOf(error);
  return status === 404 || code === 'SYSTEM_NOT_CLOSED' || shutKindOf(error) !== null;
}

export function pickByState<T extends { closedAt?: string }>(items: T[], state: SystemStateFilter): T[] {
  if (state === 'all') return items;
  return items.filter((item) => Boolean(item.closedAt) === (state === 'closed'));
}

/** 后端时间带时区，统一显示北京时间，到分钟 */
export function beijingTime(value: string | null | undefined): string {
  const at = value ? new Date(value) : null;
  if (!at || Number.isNaN(at.getTime())) return '';
  return new Date(at.getTime() + 8 * 3600_000).toISOString().slice(0, 16).replace('T', ' ');
}

export function closedNote(item: { closedAt?: string; closedByName?: string }): string {
  const at = beijingTime(item.closedAt);
  return [item.closedByName, at && `${at} 关闭`].filter(Boolean).join(' · ');
}
