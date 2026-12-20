import type { Cell, LooseSideLabelEntry, MergeRegion, SubformRegionV2 } from '../types';
import { SIDE_LABEL_DEFAULT_WIDTH } from './row-band-layout';

export type SideLabelInsertResult = {
  labelCol: number;
  looseContentCol?: number;
};

/** 写入侧栏合并格样式（整表 / 散字段共用） */
export function paintSideLabelCells(
  cellAt: (r: number, c: number) => Cell | null,
  merges: MergeRegion[],
  r1: number,
  r2: number,
  labelCol: number,
  text: string,
): MergeRegion[] {
  const nextMerges = merges.filter(
    (m) => !(m.c1 <= labelCol && m.c2 >= labelCol && m.r2 >= r1 && m.r1 <= r2),
  );

  for (let r = r1; r <= r2; r += 1) {
    const cell = cellAt(r, labelCol);
    if (!cell) continue;
    cell.binding = null;
    cell.value = r === r1 ? text : '';
    cell.style = {
      bold: true,
      align: 'center',
      vAlign: 'middle',
      writingMode: 'vertical-rl',
      wrap: true,
      border: { top: true, right: true, bottom: true, left: true },
    };
    cell.merge = null;
  }

  nextMerges.push({ r1, c1: labelCol, r2, c2: labelCol });
  const parentKey = `${r1},${labelCol}`;
  for (let r = r1; r <= r2; r += 1) {
    const cell = cellAt(r, labelCol);
    if (!cell) continue;
    cell.merge = r === r1 ? { rows: r2 - r1 + 1, cols: 1 } : { parent: parentKey };
  }

  return nextMerges;
}

export function applyRegionSideLabelMeta(
  region: SubformRegionV2,
  text: string,
  labelCol: number,
  r1: number,
  r2: number,
): void {
  region.sideLabel = {
    text,
    colOffset: region.anchorCol - labelCol,
    writingMode: 'vertical-rl',
    includeHeader: true,
    width: SIDE_LABEL_DEFAULT_WIDTH,
    bandR1: r1,
    bandR2: r2,
  };
}

export function applyLooseSideLabelMeta(
  looseSideLabels: LooseSideLabelEntry[],
  entry: Omit<LooseSideLabelEntry, 'id'>,
  id: string,
): void {
  looseSideLabels.push({ ...entry, id });
}
