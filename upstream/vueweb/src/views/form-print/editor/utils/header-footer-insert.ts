import type { Cell, CellBinding } from '../types';

export function headerFooterCellText(cell: Cell): string {
  if (cell.binding?.type === 'system') return `{{${cell.binding.label}}}`;
  if (cell.binding?.type === 'field') return `{{${cell.binding.fieldLabel}}}`;
  return cell.value;
}

/** 将字段放入当前光标/选区；没有光标信息时追加到末尾。 */
export function insertHeaderFooterField(
  cell: Cell,
  binding: Extract<CellBinding, { type: 'system' | 'field' }>,
  selection?: { start: number; end: number } | null,
): { value: string; binding: CellBinding | null; caret: number } {
  const current = headerFooterCellText(cell);
  const label = binding.type === 'system' ? binding.label : binding.fieldLabel;
  const token = `{{${label}}}`;
  const start = Math.max(0, Math.min(selection?.start ?? current.length, current.length));
  const end = Math.max(start, Math.min(selection?.end ?? start, current.length));
  const value = `${current.slice(0, start)}${token}${current.slice(end)}`;
  return { value, binding: value === token ? binding : null, caret: start + token.length };
}
