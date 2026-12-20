<script setup lang="ts">
import { computed } from 'vue';
import type {
  AggregateColorRule,
  AggregateColumnRef,
  AggregateTableAlign,
  AggregateTableDensity,
} from '../types/schema';
import { createCellColorResolver } from '../utils/color-rules';

/**
 * 聚合页表格（编辑器画布与运行态共用）。
 * 行数据的 key 是业务列名，与输出表接口返回的 columns[].name 对齐。
 * 数据范围卡只影响单元格背景色，不会隐藏任何行。
 */
defineOptions({ name: 'AggregateTable' });

const props = withDefaults(
  defineProps<{
    columns: AggregateColumnRef[];
    rows: Array<Record<string, unknown>>;
    colorRules?: AggregateColorRule[];
    density?: AggregateTableDensity;
    align?: AggregateTableAlign;
    loading?: boolean;
    emptyText?: string;
  }>(),
  {
    colorRules: () => [],
    density: 'standard',
    align: 'left',
    loading: false,
    emptyText: '暂无数据',
  },
);

const densityClass = computed(() => `aggregate-table--${props.density}`);

/** 条件按字段类型求值，字段类型来自列定义，所以列或卡片变了要重建 */
const resolveCellColor = computed(() => createCellColorResolver(props.columns, props.colorRules));

function cellStyle({
  row,
  column,
}: {
  row: Record<string, unknown>;
  column: { property?: string };
}) {
  const field = column.property ?? '';
  if (!field) return {};
  const color = resolveCellColor.value(row, field);
  return color ? { backgroundColor: color } : {};
}
</script>

<template>
  <div class="aggregate-table-surface list-table-surface">
    <ElTable
      v-loading="loading"
      :data="rows"
      :cell-style="cellStyle"
      :empty-text="emptyText"
      border
      height="100%"
      class="list-table"
      :class="densityClass"
      header-row-class-name="list-table__header"
    >
      <ElTableColumn
        v-for="column in columns"
        :key="column.code || column.name"
        :prop="column.name"
        :label="column.name"
        :align="align"
        :header-align="align"
        min-width="140"
        show-overflow-tooltip
      />
    </ElTable>
  </div>
</template>

<style scoped>
.aggregate-table-surface {
  height: 100%;
}

/* 表格密度：覆盖通用列表样式里的固定行高与内边距 */
.list-table.aggregate-table--compact :deep(.list-table__header th.el-table__cell) {
  height: 34px;
}

.list-table.aggregate-table--compact :deep(.el-table__body-wrapper td.el-table__cell) {
  padding: 6px 12px;
}

.list-table.aggregate-table--loose :deep(.list-table__header th.el-table__cell) {
  height: 52px;
}

.list-table.aggregate-table--loose :deep(.el-table__body-wrapper td.el-table__cell) {
  padding: 16px 12px;
}
</style>
