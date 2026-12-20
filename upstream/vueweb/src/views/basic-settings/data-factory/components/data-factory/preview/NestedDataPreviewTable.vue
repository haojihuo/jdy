<script setup lang="ts">
import { computed } from 'vue';
import type {
  FileImportPreviewLayout,
  PreviewHeaderMerge,
} from '../../../types/fileImportPreviewLayout';
import { normalizePreviewLayout } from '../../../types/fileImportPreviewLayout';
import {
  effectivePreviewHeaderRows,
  repairPreviewLayoutDisplay,
  stripDuplicateHeaderRowsFromPreview,
} from '../../../utils/fileImportParse';
import { buildRowSpanMatrix, inferFallbackRowspanColumns } from '../../../utils/previewRowSpan';

const props = defineProps<{
  columns: string[];
  rows: Array<Record<string, unknown>>;
  layout?: FileImportPreviewLayout | null | unknown;
  /** 与 columns 对齐的展示列名 */
  columnLabels?: string[];
}>();

const normalizedLayout = computed(() => {
  const raw = normalizePreviewLayout(props.layout);
  if (!raw || raw.header_rows.length < 2) return raw;
  return repairPreviewLayoutDisplay(raw);
});

/** 列 key → 在 layout.column_keys 中的索引 */
const columnIndexMap = computed(() => {
  const layout = normalizedLayout.value;
  const keys = layout?.column_keys?.length ? layout.column_keys : props.columns;
  const map = new Map<string, number>();
  keys.forEach((k, i) => map.set(k, i));
  return { keys, map };
});

const visibleIndices = computed(() =>
  props.columns
    .map((col) => columnIndexMap.value.map.get(col))
    .filter((idx): idx is number => idx !== undefined),
);

function filterHeaderRows(headerRows: string[][]): string[][] {
  const indices = visibleIndices.value;
  return headerRows.map((row) => indices.map((i) => row[i] ?? ''));
}

function filterHeaderMerges(merges: PreviewHeaderMerge[]): PreviewHeaderMerge[] {
  const indices = visibleIndices.value;
  const indexToVisible = new Map<number, number>();
  indices.forEach((orig, vis) => indexToVisible.set(orig, vis));

  const out: PreviewHeaderMerge[] = [];
  for (const m of merges) {
    const visCol = indexToVisible.get(m.col);
    if (visCol === undefined) continue;
    let visColspan = 0;
    for (let c = m.col; c < m.col + m.colspan; c++) {
      if (indexToVisible.has(c)) visColspan++;
    }
    if (visColspan === 0) continue;
    out.push({
      row: m.row,
      col: visCol,
      rowspan: m.rowspan,
      colspan: visColspan,
    });
  }

  return out;
}

/** 实际渲染的表头行数（双层误判为样例数据时折叠为 1 行） */
const effectiveHeaderRowCount = computed(() => {
  const layout = normalizedLayout.value;
  if (!layout) return 1;
  return effectivePreviewHeaderRows(layout).length || 1;
});

const displayHeaderRows = computed(() => {
  const layout = normalizedLayout.value;
  if (!layout?.header_rows?.length) {
    return [props.columns.map(displayLabel)];
  }
  const sourceRows = effectivePreviewHeaderRows(layout);
  const filtered = filterHeaderRows(sourceRows);
  return filtered.map((row, rowIdx) =>
    row.map((cell, i) => {
      if (cell) return cell;
      const col = props.columns[i];
      // 仅子表头行在空单元格时用展示名补全；一级标题合并区域须保持空白
      if (rowIdx > 0 && col) return displayLabel(col);
      return '';
    }),
  );
});

const displayHeaderMerges = computed(() => {
  const layout = normalizedLayout.value;
  if (!layout?.header_merges?.length) return [];
  const rowCap = effectiveHeaderRowCount.value;
  const filtered = filterHeaderMerges(layout.header_merges).filter((m) => m.row < rowCap);
  if (rowCap === 1) {
    return filtered
      .filter((m) => m.row === 0)
      .map((m) => ({ ...m, rowspan: Math.min(m.rowspan, 1) }));
  }
  return filtered;
});

function displayLabel(col: string): string {
  const layout = normalizedLayout.value;
  const fromLayout = layout?.column_display_names?.[col];
  if (fromLayout && fromLayout.trim()) {
    return fromLayout.trim();
  }
  const idx = props.columns.indexOf(col);
  if (props.columnLabels && idx >= 0 && props.columnLabels[idx]) {
    return props.columnLabels[idx];
  }
  return col;
}

/** 表头单元格：被 merge 覆盖的非锚点格不渲染 */
function headerCellVisible(row: number, col: number): boolean {
  const merges = displayHeaderMerges.value;
  for (const m of merges) {
    const inRow = row >= m.row && row < m.row + m.rowspan;
    const inCol = col >= m.col && col < m.col + m.colspan;
    if (inRow && inCol && !(row === m.row && col === m.col)) return false;
  }
  return true;
}

function headerCellMerge(row: number, col: number): { rowspan: number; colspan: number } {
  const hit = displayHeaderMerges.value.find((m) => m.row === row && m.col === col);
  if (hit) return { rowspan: hit.rowspan, colspan: hit.colspan };
  return { rowspan: 1, colspan: 1 };
}

const displayRows = computed(() =>
  stripDuplicateHeaderRowsFromPreview(props.rows, normalizedLayout.value, props.columns),
);

const rowspanColumns = computed(() => {
  const layout = normalizedLayout.value;
  if (layout?.rowspan_columns?.length) {
    return layout.rowspan_columns.filter((c) => props.columns.includes(c));
  }
  return inferFallbackRowspanColumns(displayRows.value, props.columns);
});

const rowSpanMatrix = computed(() =>
  buildRowSpanMatrix(displayRows.value, props.columns, rowspanColumns.value),
);

function bodyCellSpan(col: string, rowIdx: number): number | null {
  const spans = rowSpanMatrix.value[col];
  if (!spans) return 1;
  return spans[rowIdx] ?? null;
}
</script>

<template>
  <table class="nested-preview-table">
    <thead>
      <tr v-for="(hRow, hIdx) in displayHeaderRows" :key="'h-' + hIdx">
        <template v-for="(label, cIdx) in hRow" :key="'hc-' + hIdx + '-' + cIdx">
          <th
            v-if="headerCellVisible(hIdx, cIdx)"
            :data-preview-col="columns[cIdx]"
            :rowspan="headerCellMerge(hIdx, cIdx).rowspan"
            :colspan="headerCellMerge(hIdx, cIdx).colspan"
          >
            {{ label || displayLabel(columns[cIdx]) }}
          </th>
        </template>
      </tr>
    </thead>
    <tbody>
      <tr v-for="(row, rowIdx) in displayRows" :key="rowIdx">
        <template v-for="col in columns" :key="col">
          <td v-if="bodyCellSpan(col, rowIdx) !== null" :rowspan="bodyCellSpan(col, rowIdx) ?? 1">
            {{ row[col] }}
          </td>
        </template>
      </tr>
    </tbody>
  </table>
</template>

<style scoped>
.nested-preview-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}

.nested-preview-table th,
.nested-preview-table td {
  border: 1px solid #eef1f5;
  padding: 6px 8px;
  text-align: left;
  white-space: nowrap;
  vertical-align: middle;
}

.nested-preview-table thead th {
  position: sticky;
  top: 0;
  background: #f8fafc;
  font-weight: 600;
  color: #334155;
  z-index: 1;
}
</style>
