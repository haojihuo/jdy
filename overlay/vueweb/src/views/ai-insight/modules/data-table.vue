<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElIcon, ElTable, ElTableColumn, ElTooltip } from 'element-plus';
import { Download } from '@element-plus/icons-vue';
import { TABLE_COLLAPSE_ROWS } from '../utils/markdown';
import { type CellFormat, cellNumber, formatCell, inferFormats } from '../utils/format';

/**
 * 回答里的 jdy:table 块：服务端已经用工具的真实结果把 columns / rows / total 填好。
 * 这里做展示：排序、数字右对齐与千分位、合计行、超过 10 行折叠、导出 Excel、口径说明。
 * 流式期间拿到的是模型自己写的块（没有 formats / source / verified），一样能画，只是不标「已核对」。
 */
export interface TableBlock {
  title?: string;
  step?: number;
  columns?: string[];
  formats?: CellFormat[];
  rows?: unknown[][];
  total?: unknown[] | null;
  verified?: boolean;
  truncated?: boolean;
  total_rows?: number;
  source?: { tool?: string; form?: string; time?: string; scope?: string; filters?: string[]; group_by?: string[] };
}

const props = defineProps<{
  block: TableBlock;
  /** 允许点行「看明细」（本轮已完成且没有别的问题在跑） */
  canAsk?: boolean;
}>();
const emit = defineEmits<{ ask: [question: string] }>();

const expanded = ref(false);

/** 分组统计表才有「看明细」：点某一行 → 用这一行的分组值去拉 query_rows */
const detailable = computed(
  () =>
    Boolean(props.canAsk) &&
    props.block.source?.tool === 'aggregate' &&
    Array.isArray(props.block.source?.group_by) &&
    props.block.source.group_by.length > 0 &&
    Boolean(props.block.source?.form),
);

function detailQuestion(group: unknown): string {
  const s = props.block.source!;
  const dims = (s.group_by ?? []).join(' / ');
  const time = s.time && s.time !== '全部时间' ? `，时间范围 ${s.time}` : '';
  const filters = (s.filters ?? []).length ? `，并且 ${(s.filters ?? []).join('、')}` : '';
  return `列出「${s.form}」里${dims}为「${String(group ?? '')}」的明细记录${time}${filters}`;
}

function askDetail(row: RowRecord) {
  emit('ask', detailQuestion(row.c0));
}

const columns = computed(() => (props.block.columns ?? []).map((c) => String(c)));
const rows = computed(() => (props.block.rows ?? []).filter((r): r is unknown[] => Array.isArray(r)));
const formats = computed<CellFormat[]>(() => {
  const given = props.block.formats;
  if (given && given.length === columns.value.length) return given;
  return inferFormats(columns.value, rows.value);
});

const collapsible = computed(() => rows.value.length > TABLE_COLLAPSE_ROWS);

interface RowRecord {
  [key: string]: unknown;
}

const records = computed<RowRecord[]>(() =>
  rows.value.map((r) => Object.fromEntries(columns.value.map((_, i) => [`c${i}`, r[i] ?? null]))),
);
const visible = computed(() =>
  collapsible.value && !expanded.value ? records.value.slice(0, TABLE_COLLAPSE_ROWS) : records.value,
);

const hasTotal = computed(() => Array.isArray(props.block.total) && props.block.total.length > 0);

function summary() {
  const total = props.block.total ?? [];
  return columns.value.map((_, i) => formatCell(total[i], i === 0 ? 'text' : formats.value[i]));
}

function sorter(i: number) {
  return (a: RowRecord, b: RowRecord) =>
    (cellNumber(a[`c${i}`]) ?? Number.NEGATIVE_INFINITY) - (cellNumber(b[`c${i}`]) ?? Number.NEGATIVE_INFINITY);
}

const caption = computed(() => {
  const s = props.block.source;
  if (!s) return '';
  const parts = [s.form, s.time, s.scope && s.scope !== '全部数据' ? `范围：${s.scope}` : '', ...(s.filters ?? [])].filter(
    Boolean,
  );
  if (props.block.truncated && props.block.total_rows) parts.push(`共 ${props.block.total_rows} 组，只显示前 ${rows.value.length} 组`);
  return parts.join(' · ');
});

async function exportXlsx() {
  const XLSX = await import('xlsx');
  const aoa: unknown[][] = [columns.value, ...rows.value];
  if (hasTotal.value) aoa.push(props.block.total as unknown[]);
  const ws = XLSX.utils.aoa_to_sheet(aoa);
  const wb = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(wb, ws, '数据');
  XLSX.writeFile(wb, `${(props.block.title || '问数结果').replace(/[\\/:*?"<>|]/g, '_')}.xlsx`);
}
</script>

<template>
  <div class="ai-dt">
    <div class="ai-dt__head">
      <div class="ai-dt__title">
        <span>{{ block.title || '数据' }}</span>
        <ElTooltip v-if="block.verified" content="表中数字已与查询结果逐格核对" placement="top">
          <span class="ai-dt__verified">已核对</span>
        </ElTooltip>
      </div>
      <ElTooltip content="导出 Excel" placement="top">
        <ElButton text size="small" class="ai-dt__export" @click="exportXlsx">
          <ElIcon><Download /></ElIcon>
        </ElButton>
      </ElTooltip>
    </div>

    <ElTable
      :data="visible"
      size="small"
      :show-summary="hasTotal"
      :summary-method="summary"
      class="ai-dt__table"
      :header-cell-style="{ background: 'var(--el-fill-color-light)', color: '#303133', fontWeight: 600 }"
    >
      <ElTableColumn
        v-for="(col, i) in columns"
        :key="i"
        :prop="`c${i}`"
        :label="col"
        :align="formats[i] === 'text' ? 'left' : 'right'"
        :min-width="i === 0 ? 120 : 90"
        :sortable="formats[i] !== 'text'"
        :sort-method="formats[i] === 'text' ? undefined : sorter(i)"
        show-overflow-tooltip
      >
        <template #default="{ row }">
          <span :class="{ 'is-num': formats[i] !== 'text' }">{{ formatCell(row[`c${i}`], formats[i]) }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="detailable" label="" width="64" align="center" class-name="ai-dt__op">
        <template #default="{ row }">
          <ElTooltip :content="`看「${row.c0}」有哪些记录`" placement="top">
            <ElButton text size="small" type="primary" class="ai-dt__detail" @click="askDetail(row)">明细</ElButton>
          </ElTooltip>
        </template>
      </ElTableColumn>
    </ElTable>

    <button v-if="collapsible" type="button" class="ai-dt__more" @click="expanded = !expanded">
      {{ expanded ? '收起' : `展开全部 ${rows.length} 行` }}
    </button>

    <div v-if="caption" class="ai-dt__caption">{{ caption }}</div>
  </div>
</template>

<style scoped lang="scss">
.ai-dt {
  margin: 10px 0 12px;
  padding: 10px 12px 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
}

.ai-dt__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
}

.ai-dt__title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13.5px;
  font-weight: 600;
  color: #1f2a44;
}

.ai-dt__verified {
  padding: 1px 6px;
  border-radius: 999px;
  background: #e6f7f0;
  color: #0f9d75;
  font-size: 11px;
  font-weight: 500;
}

.ai-dt__export {
  color: var(--el-text-color-secondary);
}

.ai-dt__table {
  width: 100%;
  font-size: 13px;

  :deep(.is-num) {
    font-variant-numeric: tabular-nums;
  }

  :deep(.el-table__footer-wrapper td) {
    font-weight: 600;
    background: var(--el-fill-color-lighter);
  }

  :deep(.el-table__footer-wrapper .cell) {
    font-variant-numeric: tabular-nums;
  }

  /* 「明细」按钮：行悬停才显出来，别抢数字的注意力 */
  :deep(.ai-dt__op .ai-dt__detail) {
    padding: 0 4px;
    height: 22px;
    font-size: 12px;
    opacity: 0;
    transition: opacity 0.15s;
  }

  :deep(.el-table__row:hover .ai-dt__op .ai-dt__detail) {
    opacity: 1;
  }
}

.ai-dt__more {
  display: block;
  width: 100%;
  margin-top: 4px;
  padding: 6px 0;
  border: 0;
  border-top: 1px dashed var(--el-border-color-lighter);
  background: transparent;
  color: var(--el-color-primary);
  font-size: 12.5px;
  cursor: pointer;

  &:hover {
    background: var(--el-fill-color-lighter);
  }
}

.ai-dt__caption {
  margin-top: 6px;
  color: var(--el-text-color-placeholder);
  font-size: 11.5px;
  line-height: 1.5;
}
</style>
