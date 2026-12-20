/**
 * 选区样式方案（固定套装，不猜字段类型）
 * 只改有内容/字段绑定的格子；不挪格、不改 value/binding/merge
 */

import type { CellBinding, CellStyle } from '../types';

export type StylePresetId = 'table' | 'minimal' | 'formal';

export interface StylePresetMeta {
  id: StylePresetId;
  name: string;
  desc: string;
  /** 下拉预览用：表头/数据格示意 */
  preview: 'table' | 'minimal' | 'formal';
}

export const STYLE_PRESET_LIST: StylePresetMeta[] = [
  { id: 'table', name: '表格型', desc: '居中、全框线，首行灰底', preview: 'table' },
  { id: 'minimal', name: '简约型', desc: '左对齐，仅底边线', preview: 'minimal' },
  { id: 'formal', name: '正式型', desc: '标题加大，正文居中带框', preview: 'formal' },
];

export interface CellSnapshot {
  value: string;
  style: CellStyle;
  binding: CellBinding | null;
}

export type RegionCells = (CellSnapshot | null)[][];

/** 有文案或字段绑定才算「有内容」 */
export function cellHasContent(
  cell: { value?: string; binding?: CellBinding | null } | null | undefined,
): boolean {
  if (!cell) return false;
  if (cell.binding) return true;
  return Boolean(cell.value && String(cell.value).trim());
}

const BASE_FONT: Partial<CellStyle> = {
  fontFamily: 'Microsoft YaHei',
  fontSize: 10.5,
  vAlign: 'middle',
};

function fullBorder(width = 1): Partial<CellStyle> {
  return {
    border: { top: true, right: true, bottom: true, left: true },
    borderWidth: width,
  };
}

function bottomOnly(): Partial<CellStyle> {
  return {
    border: { top: false, right: false, bottom: true, left: false },
    borderWidth: 1,
  };
}

function clearBorder(): Partial<CellStyle> {
  return {
    border: {},
    borderWidth: undefined,
    fill: undefined,
  };
}

/**
 * 生成与选区同尺寸的样式补丁；无内容格为 null（跳过）
 */
export function buildPresetStyles(
  preset: StylePresetId,
  cells: RegionCells,
): (Partial<CellStyle> | null)[][] {
  const rows = cells.length;
  const cols = cells[0]?.length ?? 0;
  const out: (Partial<CellStyle> | null)[][] = [];

  for (let r = 0; r < rows; r += 1) {
    const row: (Partial<CellStyle> | null)[] = [];
    const isFirst = r === 0;
    for (let c = 0; c < cols; c += 1) {
      const cell = cells[r]?.[c] ?? null;
      if (!cellHasContent(cell)) {
        row.push(null);
        continue;
      }

      if (preset === 'table') {
        row.push({
          ...BASE_FONT,
          align: 'center',
          bold: isFirst,
          fill: isFirst ? '#F2F3F5' : '',
          ...fullBorder(1),
        });
      } else if (preset === 'minimal') {
        row.push({
          ...BASE_FONT,
          align: 'left',
          bold: false,
          fill: '',
          ...clearBorder(),
          ...bottomOnly(),
        });
      } else if (isFirst) {
        // formal
        row.push({
          ...BASE_FONT,
          fontSize: 14,
          align: 'center',
          bold: true,
          fill: '',
          ...clearBorder(),
        });
      } else {
        row.push({
          ...BASE_FONT,
          align: 'center',
          bold: false,
          fill: '',
          ...fullBorder(1),
        });
      }
    }
    out.push(row);
  }
  return out;
}
