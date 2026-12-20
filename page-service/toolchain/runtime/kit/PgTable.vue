<template>
  <div class="pg-table" :class="{ 'pg-table--loading': loading }">
    <div class="pg-table__scroll" :style="height ? { maxHeight: `${parseInt(height, 10)}px` } : null">
      <table>
        <colgroup>
          <col v-for="col in cols" :key="col.key" :style="col.width ? { width: `${parseInt(col.width, 10)}px` } : null" />
        </colgroup>
        <thead>
          <tr>
            <th v-for="col in cols" :key="col.key" :class="`pg-al-${col.align}`">{{ col.label }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, index) in list" :key="keyOf(row, index)" :class="{ 'pg-table__row--click': clickable }" @click="emit('row-click', row, index)">
            <td v-for="col in cols" :key="col.key" :class="`pg-al-${col.align}`">
              <slot :name="`cell-${col.key}`" :row="row" :value="row[col.key]" :index="index">{{ show(row, col) }}</slot>
            </td>
          </tr>
        </tbody>
      </table>
      <div v-if="!list.length" class="pg-table__empty">{{ loading ? '正在取数…' : empty }}</div>
    </div>
    <div v-if="pages > 1" class="pg-pager">
      <span class="pg-pager__total">共 {{ total }} 条</span>
      <button type="button" class="pg-btn pg-btn--small" :disabled="page <= 1" @click="go(page - 1)">上一页</button>
      <span class="pg-pager__now">{{ page }} / {{ pages }}</span>
      <button type="button" class="pg-btn pg-btn--small" :disabled="page >= pages" @click="go(page + 1)">下一页</button>
    </div>
  </div>
</template>

<script setup>
import { computed, getCurrentInstance } from 'vue';
import { sdk } from '../sdk.js';

const props = defineProps({
  // [{ key, label, width, align: left|center|right, type: text|number|date|datetime }]
  columns: { type: Array, default: () => [] },
  rows: { type: Array, default: () => [] },
  rowKey: { type: String, default: '_id' },
  loading: { type: Boolean, default: false },
  empty: { type: String, default: '没有数据' },
  height: { type: [Number, String], default: 0 },
  // 翻页：给了 total 和 pageSize 才显示；页号用 v-model:page
  total: { type: Number, default: 0 },
  page: { type: Number, default: 1 },
  pageSize: { type: Number, default: 0 },
});
const emit = defineEmits(['row-click', 'update:page']);

const instance = getCurrentInstance();
const clickable = computed(() => !!(instance && instance.vnode.props && instance.vnode.props.onRowClick));
const list = computed(() => (Array.isArray(props.rows) ? props.rows : []));
const cols = computed(() =>
  (Array.isArray(props.columns) ? props.columns : [])
    .filter((c) => c && typeof c.key === 'string')
    .map((c) => ({
      key: c.key,
      label: c.label == null ? c.key : String(c.label),
      width: c.width || 0,
      type: c.type || 'text',
      align: ['left', 'center', 'right'].includes(c.align) ? c.align : c.type === 'number' ? 'right' : 'left',
    })),
);
const pages = computed(() => (props.pageSize > 0 ? Math.ceil(props.total / props.pageSize) : 0));

function keyOf(row, index) {
  const k = row && row[props.rowKey];
  return k === undefined || k === null || k === '' ? index : k;
}

function show(row, col) {
  const value = row ? row[col.key] : null;
  if (value === null || value === undefined || value === '') return '';
  if (col.type === 'date') return sdk.date(value, 'YYYY-MM-DD');
  if (col.type === 'datetime') return sdk.date(value, 'YYYY-MM-DD HH:mm');
  if (col.type === 'number') {
    const n = typeof value === 'number' ? value : parseFloat(value);
    return Number.isFinite(n) ? n.toLocaleString('zh-CN', { maximumFractionDigits: 2 }) : sdk.text(value);
  }
  return sdk.text(value);
}

function go(n) {
  if (n >= 1 && n <= pages.value && n !== props.page) emit('update:page', n);
}
</script>
