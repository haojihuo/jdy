import type { FieldSchema } from '@/views/form-designer/types/schema';

export const RUNTIME_GRID_TRACKS = 12;

const SPAN_TO_TRACKS: Record<string, number> = {
  '1/4': 3,
  '1/3': 4,
  '1/2': 6,
  '2/3': 8,
  '3/4': 9,
  full: 12,
};

const DEFAULT_SPAN_BY_LAYOUT_COLS: Record<number, FieldSchema['span']> = {
  1: 'full',
  2: '1/2',
  3: '1/3',
  4: '1/4',
};

/** Aligns with form-designer/index.vue layoutCols computed. */
export function resolveLayoutCols(layoutMode?: string): number {
  const mode = String(layoutMode ?? '');
  if (mode === 'single') return 1;
  if (mode === 'double') return 2;
  if (mode === 'quad' || mode === 'four' || mode === '4') return 4;
  return 3;
}

/** 根级组件新增或表单布局切换时，只有未手动设置宽度的字段跟随布局。 */
export function applyRootFieldLayout(field: FieldSchema, layoutMode?: string): void {
  if (field.type === 'subform' || field.type === 'tabs' || field.type === 'divider') {
    field.span = 'full';
    field.spanCustomized = false;
  } else if (field.spanCustomized !== true) {
    field.span = DEFAULT_SPAN_BY_LAYOUT_COLS[resolveLayoutCols(layoutMode)] ?? '1/3';
    field.spanCustomized = false;
  }
}

/** 设计画布与运行态共用：组件手动宽度优先，容器的整行限制单独处理。 */
export function resolveGridColumnSpan(
  field: FieldSchema,
  parentKind: 'root' | 'tabs' | 'subform',
  layoutCols: number,
): number {
  if (field.type === 'divider') return RUNTIME_GRID_TRACKS;
  if (parentKind === 'root' && (field.type === 'subform' || field.type === 'tabs')) {
    return RUNTIME_GRID_TRACKS;
  }

  const base = Math.max(1, Math.min(RUNTIME_GRID_TRACKS, SPAN_TO_TRACKS[field.span] ?? 4));
  if (parentKind !== 'root') return base;
  if (field.span === 'full') return RUNTIME_GRID_TRACKS;

  const cols = Number.isFinite(layoutCols) ? Math.max(1, Math.min(4, Math.floor(layoutCols))) : 3;
  const trackPerCol = RUNTIME_GRID_TRACKS / cols;
  const layoutDefaultSpan = DEFAULT_SPAN_BY_LAYOUT_COLS[cols] ?? '1/3';

  if (field.spanCustomized !== true) {
    if (field.span === layoutDefaultSpan) {
      return Math.max(1, Math.min(RUNTIME_GRID_TRACKS, trackPerCol));
    }
    return base;
  }
  // 手动设置过的字段宽度不再受表单布局控制。
  return base;
}

export function gridColumnSpanStyle(span: number): Record<string, string> {
  return { gridColumn: `span ${span}` };
}
