import { buildSelectDataSubformDisplayColumns } from './select-data-display-utils';

export type SubformWidthPreset = 'half' | 'standard' | 'double';

const SUBFORM_COL_WIDTH_PX: Record<SubformWidthPreset, number> = {
  half: 74,
  standard: 148,
  double: 296,
};

export function normalizeSubformWidthPreset(value: unknown): SubformWidthPreset {
  const raw = String(value ?? '')
    .trim()
    .toLowerCase();
  if (raw === 'half' || raw === '1/2') return 'half';
  if (raw === 'double' || raw === '2x' || raw === '2倍') return 'double';
  return 'standard';
}

export function subformColumnWidthPx(value: unknown): number {
  return SUBFORM_COL_WIDTH_PX[normalizeSubformWidthPreset(value)];
}

/** 选择数据展开成多列时，承载「选择数据」按钮的首列额外宽度 */
export const SUBFORM_SELECT_DATA_TRIGGER_WIDTH_PX = 44;

type SubformColumnLike = {
  id: string;
  type: string;
  subformWidth?: unknown;
  specialSettings?: Record<string, unknown>;
};

function resolveSelectDataDisplayColumnCount(field: SubformColumnLike): number {
  if (field.type !== 'select_data') return 0;
  return buildSelectDataSubformDisplayColumns(field.id, field.specialSettings).length;
}

/** 子表内选择数据的单个展示字段列宽；首列额外留出按钮宽度 */
export function subformSelectDataDisplayColumnWidthPx(
  field: SubformColumnLike,
  leading: boolean,
): number {
  const preset = subformColumnWidthPx(field.subformWidth);
  return leading ? preset + SUBFORM_SELECT_DATA_TRIGGER_WIDTH_PX : preset;
}

/** 子表整列宽度：选择数据展开成多列后取各展示列之和，其余沿用预设宽度 */
export function subformColumnWidthPxForField(field: SubformColumnLike): number {
  const preset = subformColumnWidthPx(field.subformWidth);
  const count = resolveSelectDataDisplayColumnCount(field);
  if (count <= 0) return preset;
  return preset * count + SUBFORM_SELECT_DATA_TRIGGER_WIDTH_PX;
}
