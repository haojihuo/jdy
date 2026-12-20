<script setup lang="ts">
import { computed, ref, watch } from 'vue';

const props = withDefaults(
  defineProps<{
    /** 列 key（与 rows 对象键一致） */
    columns: string[];
    /** 表头展示名；缺省与 columns 相同 */
    columnLabels?: string[];
    rows: Array<Record<string, unknown>>;
    /** 每页条数，默认 100 */
    pageSize?: number;
    emptyText?: string;
  }>(),
  {
    columnLabels: undefined,
    pageSize: 100,
    emptyText: '暂无数据',
  },
);

const page = ref(1);

watch(
  () => [props.rows.length, props.columns.length] as const,
  () => {
    page.value = 1;
  },
);

const labels = computed(() =>
  props.columns.map((col, i) => props.columnLabels?.[i]?.trim() || col),
);

const totalPages = computed(() =>
  Math.max(1, Math.ceil(props.rows.length / Math.max(1, props.pageSize))),
);

const pagedRows = computed(() => {
  const size = Math.max(1, props.pageSize);
  const start = (page.value - 1) * size;
  return props.rows.slice(start, start + size);
});

function formatCell(value: unknown): string {
  if (value === null || value === undefined) return '';
  return String(value);
}

function goPrev(): void {
  if (page.value > 1) page.value -= 1;
}

function goNext(): void {
  if (page.value < totalPages.value) page.value += 1;
}
</script>

<template>
  <div class="flat-preview">
    <div class="flat-preview__toolbar">
      <span class="flat-preview__meta">共 {{ rows.length }} 行</span>
      <div v-if="totalPages > 1" class="flat-preview__pager">
        <button type="button" class="flat-preview__pager-btn" :disabled="page <= 1" @click="goPrev">
          上一页
        </button>
        <span class="flat-preview__pager-info">{{ page }} / {{ totalPages }}</span>
        <button
          type="button"
          class="flat-preview__pager-btn"
          :disabled="page >= totalPages"
          @click="goNext"
        >
          下一页
        </button>
      </div>
    </div>
    <div class="flat-preview__scroll">
      <table class="flat-preview__table">
        <thead>
          <tr>
            <th v-for="(label, i) in labels" :key="columns[i] ?? i">{{ label }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="pagedRows.length === 0">
            <td :colspan="Math.max(1, columns.length)" class="flat-preview__empty">
              {{ emptyText }}
            </td>
          </tr>
          <tr v-for="(row, idx) in pagedRows" :key="idx">
            <td v-for="col in columns" :key="col">{{ formatCell(row[col]) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped>
.flat-preview {
  display: flex;
  flex-direction: column;
  min-height: 0;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  background: #fff;
}

.flat-preview__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 6px 10px;
  border-bottom: 1px solid #eef1f5;
  font-size: 12px;
  color: #64748b;
}

.flat-preview__pager {
  display: flex;
  align-items: center;
  gap: 6px;
}

.flat-preview__pager-btn {
  height: 26px;
  padding: 0 8px;
  border: 1px solid #dbe2ea;
  border-radius: 6px;
  background: #fff;
  font-size: 12px;
  cursor: pointer;
}

.flat-preview__pager-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.flat-preview__scroll {
  overflow: auto;
  max-height: 360px;
}

.flat-preview__table {
  width: max-content;
  min-width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}

.flat-preview__table th,
.flat-preview__table td {
  border-bottom: 1px solid #eef1f5;
  padding: 6px 10px;
  text-align: left;
  white-space: nowrap;
}

.flat-preview__table thead th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: #f8fafc;
  font-weight: 600;
  color: #334155;
}

.flat-preview__empty {
  text-align: center;
  color: #94a3b8;
  padding: 16px;
}
</style>
