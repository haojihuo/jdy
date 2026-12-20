import type { AiField } from '@/service/api/ai-generator';

/**
 * 把一张表单的字段变成小卡上能「画」的草图块。
 *
 * 小卡不渲染真运行时：六张同时渲染 Element Plus 的表单太重，而且真控件没法
 * 一笔一笔被画出来。这里只保留用户一眼能认出的东西 —— 标签文字、控件的轮廓
 * 和它是哪一类（下拉有个小箭头、日期有个小方块、子表是几行格子）。
 */

export type SketchKind =
  | 'input'
  | 'textarea'
  | 'date'
  | 'select'
  | 'upload'
  | 'table'
  | 'divider'
  | 'heading';

export interface SketchBlock {
  id: string;
  label: string;
  kind: SketchKind;
  /** 栅格坐标：两列，x 是 0 / 1，w 是 1 / 2 */
  x: number;
  y: number;
  w: number;
  /** 高度，按行数算（普通控件 1 行，多行文本 / 子表更高） */
  h: number;
}

export interface Sketch {
  blocks: SketchBlock[];
  /** 总行数，决定 SVG 的高度 */
  rows: number;
  /** 画不下、没摆出来的字段数 */
  hidden: number;
  /** 字段总数（含没摆出来的） */
  total: number;
}

/** 小卡上最多画多少个字段，再多就写 +N */
export const SKETCH_MAX_BLOCKS = 16;

/** 控件类型 → 草图形状 */
const KIND_OF: Record<string, SketchKind> = {
  input_text: 'input',
  number: 'input',
  serial_number: 'input',
  select_data: 'select',
  query: 'input',
  textarea: 'textarea',
  rich_text: 'textarea',
  date_time: 'date',
  date_range: 'date',
  radio: 'select',
  checkbox: 'select',
  select: 'select',
  multi_select: 'select',
  member_picker: 'select',
  member_multi: 'select',
  department_picker: 'select',
  department_multi: 'select',
  attachment: 'upload',
  image_upload: 'upload',
  subform: 'table',
  divider: 'divider',
  tabs: 'heading',
};

/** 这几类天生占满一行 */
const FULL_WIDTH: ReadonlySet<SketchKind> = new Set(['textarea', 'table', 'divider', 'heading', 'upload']);

const ROW_HEIGHT: Record<SketchKind, number> = {
  input: 1,
  select: 1,
  date: 1,
  upload: 1,
  textarea: 2,
  table: 2,
  divider: 1,
  heading: 1,
};

function spanOf(field: AiField): number {
  const span = (field.effectiveSpan ?? field.layoutSpan ?? field.span) as string | undefined;
  if (span === 'full' || span === '2/3' || span === '3/4') return 2;
  return 1;
}

/**
 * 只画顶层字段：子表里的列在表格块里用几根线表示，页签里的字段挂到页签标题下面。
 */
export function sketchOf(fields: AiField[] | null | undefined): Sketch {
  const list = (fields ?? []).slice().sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
  const tabIds = new Set(list.filter((f) => f.type === 'tabs').map((f) => f.id));
  const topLevel = list.filter((f) => !f.parentId || tabIds.has(f.parentId));
  const visibleFields = topLevel.filter((f) => f.visible !== false);

  const blocks: SketchBlock[] = [];
  let x = 0;
  let y = 0;
  let rowHeight = 0;

  for (const field of visibleFields) {
    if (blocks.length >= SKETCH_MAX_BLOCKS) break;

    const kind = KIND_OF[field.type] ?? 'input';
    const w = FULL_WIDTH.has(kind) ? 2 : spanOf(field);
    const h = ROW_HEIGHT[kind];

    // 放不下就换行
    if (x + w > 2) {
      x = 0;
      y += rowHeight;
      rowHeight = 0;
    }

    blocks.push({ id: field.id, label: String(field.label ?? ''), kind, x, y, w, h });
    rowHeight = Math.max(rowHeight, h);
    x += w;
    if (x >= 2) {
      x = 0;
      y += rowHeight;
      rowHeight = 0;
    }
  }

  const rows = y + rowHeight;

  return {
    blocks,
    rows: Math.max(rows, 1),
    hidden: Math.max(visibleFields.length - blocks.length, 0),
    total: visibleFields.length,
  };
}

/** 一张表单画多久：字段越多每个越快，整张封顶 6 秒 */
export function drawIntervalMs(blockCount: number): number {
  if (blockCount <= 0) return 0;
  return Math.round(Math.min(220, Math.max(90, 2000 / blockCount)));
}
