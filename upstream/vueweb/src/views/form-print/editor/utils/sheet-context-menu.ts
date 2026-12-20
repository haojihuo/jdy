import type { SubformRegionV2 } from '../types';

export type CtxMenuItem = {
  key: string;
  label: string;
  divided?: boolean;
  children?: CtxMenuItem[];
};

export function buildSheetContextMenuItems(input: {
  overlayMode: boolean;
  activeSubformRegion: SubformRegionV2 | null;
  hasMerge: boolean;
  isRepeatRow: boolean;
  isMultiCell: boolean;
}): CtxMenuItem[] {
  const asr = input.activeSubformRegion;

  if (input.overlayMode || asr) {
    const lbl = asr?.tables.map((t) => t.subformLabel).join('、') ?? '子表单';
    const items: CtxMenuItem[] = [{ key: 'clearContent', label: '清除内容' }];
    if (!input.overlayMode) {
      items.push({ key: 'removeSubformFieldCol', label: '删除此字段列' });
    }
    items.push(
      { key: 'removeSubform', label: `删除「${lbl}」明细表` },
      { key: 'sepSize', label: '', divided: true },
      { key: 'fitSelectionToPaper', label: '铺满纸宽' },
      { key: 'colWidth', label: '设置列宽…' },
    );
    return items;
  }

  const items: CtxMenuItem[] = [
    { key: 'clearContent', label: '清除内容' },
    { key: 'clearFormat', label: '清除格式' },
    { key: 'sepEdit', label: '', divided: true },
    { key: 'merge', label: input.hasMerge ? '取消合并单元格' : '合并单元格' },
    { key: 'sepCell', label: '', divided: true },
    {
      key: 'insertGroup',
      label: '插入',
      children: [
        { key: 'insertCellShiftRight', label: '插入单元格，右移' },
        { key: 'insertCellShiftDown', label: '插入单元格，下移' },
        { key: 'insertCellShiftLeft', label: '插入单元格，左移' },
        { key: 'insertCellShiftUp', label: '插入单元格，上移' },
        { key: 'sepInsertRowCol', label: '', divided: true },
        { key: 'insertRowAbove', label: '向上插入行' },
        { key: 'insertRowBelow', label: '向下插入行' },
        { key: 'insertColLeft', label: '向左插入列' },
        { key: 'insertColRight', label: '向右插入列' },
      ],
    },
    {
      key: 'deleteGroup',
      label: '删除',
      children: [
        { key: 'deleteCellShiftLeft', label: '删除单元格，左移' },
        { key: 'deleteCellShiftUp', label: '删除单元格，上移' },
        { key: 'deleteCellShiftRight', label: '删除单元格，右移' },
        { key: 'deleteCellShiftDown', label: '删除单元格，下移' },
        { key: 'sepDeleteRowCol', label: '', divided: true },
        { key: 'deleteRow', label: '删除行' },
        { key: 'deleteCol', label: '删除列' },
      ],
    },
    { key: 'sepRowCol', label: '', divided: true },
    { key: 'rowHeight', label: '设置行高…' },
    { key: 'colWidth', label: '设置列宽…' },
    { key: 'fitSelectionToPaper', label: '铺满纸宽' },
    {
      key: 'toggleRepeatRow',
      label: input.isRepeatRow ? '取消跨页重复此行' : '跨页重复此行',
    },
  ];

  if (input.isMultiCell) {
    items.push(
      { key: 'sepAi', label: '', divided: true },
      { key: 'aiOptimize', label: 'AI 优化选区样式' },
    );
  }

  return items;
}
