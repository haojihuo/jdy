import type { AiActionCells, AiActionColumn, AiPendingAction } from '@/service/api/ai-actions';

/** 确认执行卡上的字怎么写、前后对比怎么摆。纯函数。 */

export type ActionView = 'pending' | 'executing' | 'done' | 'failed' | 'rejected' | 'expired';

/** 服务端还写着待确认，但时间已经过了：按过期算 */
export function actionState(action: AiPendingAction, now = Date.now()): ActionView {
  if (action.status !== 'pending') return action.status;
  const until = action.expires_at ? Date.parse(action.expires_at) : Number.NaN;
  return !Number.isNaN(until) && until <= now ? 'expired' : 'pending';
}

export function isDeleting(action: Pick<AiPendingAction, 'kind' | 'risk'>): boolean {
  return action.risk === 'danger' || /_(delete|clear)$/.test(action.kind);
}

const UNITS: Record<string, string> = { rule: '条规则', demo: '条演示数据', record: '条数据', memory: '条记忆' };

export function impactText(action: Pick<AiPendingAction, 'kind' | 'preview'>): string {
  const total = action.preview?.total ?? 0;
  if (total <= 0) return '';
  const unit = UNITS[action.kind.split('_')[0]] ?? '条';
  return `影响 ${total} ${unit}`;
}

/** 二次确认那句话：说清楚删什么、删几条 */
export function dangerText(action: Pick<AiPendingAction, 'kind' | 'preview'>): string {
  const total = action.preview?.total ?? 0;
  const unit = UNITS[action.kind.split('_')[0]] ?? '条';
  const what = total > 0 ? `这 ${total} ${unit}` : '这些内容';
  return action.kind === 'demo_clear' ? `确定清除${what}吗？` : `确定要删除${what}吗？`;
}

function resultText(action: AiPendingAction): string {
  const r = action.result;
  const pick = r?.message ?? r?.summary ?? r?.error;
  return typeof pick === 'string' ? pick.trim() : '';
}

/** 处理完以后收成的那一行 */
export function settledText(action: AiPendingAction, state: ActionView): string {
  const detail = resultText(action);
  if (state === 'done') return detail || `已执行：${action.title}`;
  if (state === 'failed' && Number(action.result?.success) > 0) {
    return `只执行了一部分：${detail || '其余的没有成功，可以再说一遍'}`;
  }
  if (state === 'failed') return `没有执行成功：${detail || '系统没有给出原因，可以再说一遍让我重新准备'}`;
  if (state === 'rejected') return `已取消：${action.title}`;
  if (state === 'expired') return `已过期，没有执行：${action.title}`;
  return action.title;
}

export function cellText(value: unknown): string {
  if (value === null || value === undefined || value === '') return '（空）';
  if (typeof value === 'boolean') return value ? '是' : '否';
  if (Array.isArray(value)) return value.length ? value.map(cellText).join('、') : '（空）';
  if (typeof value === 'object') {
    const o = value as Record<string, unknown>;
    const named = o.label ?? o.name ?? o.text ?? o.value;
    return named === undefined ? '（内容较多）' : cellText(named);
  }
  return String(value);
}

export interface DiffCell {
  label: string;
  before: string;
  after: string;
  changed: boolean;
}

export interface DiffRow {
  kind: 'add' | 'update' | 'remove';
  /** 拿来认出是哪一条的：第一个没变的列 */
  title: string;
  cells: DiffCell[];
}

export function columnsOf(action: AiPendingAction): AiActionColumn[] {
  return (action.preview?.columns ?? []).map((c, i) =>
    typeof c === 'string' ? { key: c, label: c } : { key: c.key ?? String(i), label: c.label ?? c.key },
  );
}

function valueAt(cells: AiActionCells | null | undefined, column: AiActionColumn, index: number) {
  if (!cells) return undefined;
  if (Array.isArray(cells)) return cells[index];
  return column.key in cells ? cells[column.key] : cells[column.label];
}

export function diffRows(action: AiPendingAction): DiffRow[] {
  const columns = columnsOf(action);

  return (action.preview?.rows ?? []).map((row) => {
    const kind = !row.before ? 'add' : !row.after ? 'remove' : 'update';
    const cells = columns.map((column, i) => {
      const raw = { b: valueAt(row.before, column, i), a: valueAt(row.after, column, i) };
      const before = cellText(raw.b);
      // 修改时没提到的列就是不动
      const after = kind === 'update' && raw.a === undefined ? before : cellText(raw.a);
      return { label: column.label, before, after, changed: kind === 'update' && before !== after };
    });
    const same = cells.find((c) => !c.changed && c.before !== '（空）');
    return { kind, title: kind === 'update' ? (same?.before ?? '') : '', cells };
  });
}
