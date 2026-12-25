import {
  buildSelectDataSubformDisplayColumns,
  formatSelectDataSubformCellText,
  resolveSelectDataEmptyText,
} from '../../../utils/select-data-display-utils';
import {
  subformColumnWidthPx,
  subformSelectDataDisplayColumnWidthPx,
} from '../../../utils/subform-column-width';
import type { RuntimeNode } from '../types/runtime-node';

/**
 * 子表列描述：普通字段占一列；选择数据按「显示在表单中」的字段展开成多列，
 * 表头即展示字段名，首列额外承载选择数据触发按钮。
 */
export type SubformColumnDescriptor = {
  kind: 'field' | 'selectDataDisplay';
  key: string;
  label: string;
  width: number;
  node: RuntimeNode;
  /** 展示字段列对应的 display_path，普通字段列为空 */
  path: string;
  /** 是否渲染字段控件本身（普通字段列恒为 true，展示字段列仅首列） */
  leading: boolean;
};

export function buildSubformColumnDescriptors(
  childNodes: RuntimeNode[],
): SubformColumnDescriptor[] {
  const columns: SubformColumnDescriptor[] = [];

  for (const childNode of childNodes) {
    const field = childNode.field;
    const displayColumns =
      field.type === 'select_data'
        ? buildSelectDataSubformDisplayColumns(field.id, field.specialSettings)
        : [];

    if (displayColumns.length) {
      displayColumns.forEach((displayColumn, index) => {
        columns.push({
          kind: 'selectDataDisplay',
          key: displayColumn.key,
          label: displayColumn.label,
          width: subformSelectDataDisplayColumnWidthPx(field, index === 0),
          node: childNode,
          path: displayColumn.path,
          leading: index === 0,
        });
      });
    } else {
      columns.push({
        kind: 'field',
        key: field.id,
        label: field.label,
        width: subformColumnWidthPx(field.subformWidth),
        node: childNode,
        path: '',
        leading: true,
      });
    }
  }

  return columns;
}

/** 配置列宽作为最小宽度；富余空间按比例分配，累计取整避免末尾空隙。 */
export function fitSubformColumnsToViewport(
  columns: SubformColumnDescriptor[],
  availableWidth: number,
): SubformColumnDescriptor[] {
  const baseWidth = columns.reduce((sum, column) => sum + column.width, 0);
  if (!baseWidth || availableWidth <= baseWidth) return columns;
  let cumulativeWidth = 0;
  let assignedWidth = 0;
  const targetWidth = Math.floor(availableWidth);
  return columns.map((column) => {
    cumulativeWidth += column.width;
    const end = Math.round((cumulativeWidth / baseWidth) * targetWidth);
    const width = end - assignedWidth;
    assignedWidth = end;
    return { ...column, width };
  });
}

export function resolveSubformSelectDataCellText(
  column: SubformColumnDescriptor,
  row: Record<string, unknown>,
): string {
  return formatSelectDataSubformCellText(
    row[column.node.field.id],
    column.path,
    resolveSelectDataEmptyText(column.node.field.specialSettings),
  );
}
