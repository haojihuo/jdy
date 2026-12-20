<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import type { RemoteColumn } from '../../../api/connections';

const props = defineProps<{
  columns: RemoteColumn[];
  selectedKeys: string[];
  loading?: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:selectedKeys', keys: string[]): void;
  (e: 'toggle', column: RemoteColumn, checked: boolean): void;
  (e: 'select-all', checked: boolean): void;
}>();

const keyword = ref('');

const filtered = computed(() => {
  const kw = keyword.value.trim().toLowerCase();
  if (!kw) return props.columns;
  return props.columns.filter(
    (c) =>
      c.column_name.toLowerCase().includes(kw) ||
      (c.column_comment || '').toLowerCase().includes(kw),
  );
});

const allChecked = computed(() => {
  if (filtered.value.length === 0) return false;
  return filtered.value.every((c) => props.selectedKeys.includes(c.column_name));
});

const indeterminate = computed(() => {
  if (filtered.value.length === 0) return false;
  const n = filtered.value.filter((c) => props.selectedKeys.includes(c.column_name)).length;
  return n > 0 && n < filtered.value.length;
});

function onToggle(col: RemoteColumn, ev: Event): void {
  const checked = (ev.target as HTMLInputElement).checked;
  emit('toggle', col, checked);
}

function onSelectAll(ev: Event): void {
  emit('select-all', (ev.target as HTMLInputElement).checked);
}

watch(
  () => props.columns,
  () => {
    keyword.value = '';
  },
);
</script>

<template>
  <div class="field-selector">
    <div class="field-selector__toolbar">
      <input v-model="keyword" type="search" class="search" placeholder="搜索字段名或注释..." />
      <label class="check-all">
        <input
          type="checkbox"
          :checked="allChecked"
          :indeterminate="indeterminate"
          @change="onSelectAll"
        />
        全选
      </label>
    </div>
    <p v-if="loading" class="hint">字段加载中...</p>
    <ul v-else class="field-list">
      <li v-for="col in filtered" :key="col.column_name" class="field-item">
        <label>
          <input
            type="checkbox"
            :checked="selectedKeys.includes(col.column_name)"
            @change="onToggle(col, $event)"
          />
          <span class="field-item__name">{{ col.column_name }}</span>
          <span class="field-item__type">{{ col.field_type }}</span>
          <span v-if="col.column_comment" class="field-item__comment">
            {{ col.column_comment }}
          </span>
        </label>
      </li>
    </ul>
    <p v-if="!loading && filtered.length === 0" class="hint">无匹配字段</p>
  </div>
</template>

<style scoped>
.field-selector__toolbar {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 10px;
}
.search {
  flex: 1;
  height: 34px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  padding: 0 10px;
}
.check-all {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: #475569;
  white-space: nowrap;
}
.field-selector {
  min-width: 0;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  height: 100%;
}
.field-list {
  list-style: none;
  margin: 0;
  padding: 0;
  flex: 1;
  min-height: 120px;
  overflow-y: auto;
  overflow-x: hidden;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  scrollbar-width: none;
  -ms-overflow-style: none;
}
.field-list::-webkit-scrollbar {
  display: none;
}
.field-item {
  border-bottom: 1px solid #f1f5f9;
}
.field-item:last-child {
  border-bottom: none;
}
.field-item label {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  cursor: pointer;
  font-size: 13px;
}
.field-item__name {
  font-weight: 500;
  color: #0f172a;
  min-width: 120px;
}
.field-item__type {
  font-size: 11px;
  padding: 2px 6px;
  background: #f1f5f9;
  border-radius: 4px;
  color: #64748b;
}
.field-item__comment {
  color: #94a3b8;
  font-size: 12px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.hint {
  margin: 0;
  font-size: 13px;
  color: #64748b;
}
</style>
