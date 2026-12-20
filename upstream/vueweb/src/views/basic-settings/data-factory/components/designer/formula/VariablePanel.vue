<script setup lang="ts">
import { computed, ref } from 'vue';
import type { FieldSchema } from '../../../types/fieldSchema';

const props = defineProps<{
  fields: FieldSchema[];
}>();

const emit = defineEmits<{
  pick: [field: FieldSchema];
}>();

const q = ref('');

const list = computed(() => {
  const s = q.value.trim().toLowerCase();
  if (!s) return props.fields;
  return props.fields.filter(
    (f) =>
      f.name.toLowerCase().includes(s) ||
      (f.label ?? '').toLowerCase().includes(s) ||
      f.field_code.toLowerCase().includes(s) ||
      f.type.toLowerCase().includes(s),
  );
});

/** 将内部类型映射为简短中文标签（用于角标） */
function typeBadge(t: string): string {
  const x = t.toLowerCase();
  if (x === 'integer' || x === 'int' || x === 'bigint') return '数字';
  if (x === 'decimal' || x === 'float' || x === 'double' || x === 'number') return '数字';
  if (x === 'boolean' || x === 'bool') return '布尔';
  if (x === 'date') return '日期';
  if (x === 'datetime' || x === 'timestamp') return '时间';
  return '文本';
}

function onPick(f: FieldSchema): void {
  emit('pick', f);
}
</script>

<template>
  <div class="vp">
    <div class="vp__head">变量（上游输出）</div>
    <input
      v-model="q"
      type="search"
      class="vp__search"
      placeholder="搜索字段…"
      autocomplete="off"
    />
    <ul class="vp__list">
      <li v-if="list.length === 0" class="vp__empty">暂无字段，请确认上游已连接且预览已加载</li>
      <li v-for="f in list" :key="f.field_code + '_' + f.name" class="vp__item">
        <button
          type="button"
          class="vp__btn"
          :title="'插入 [' + (f.label || f.name) + ']'"
          @mousedown.prevent
          @click="onPick(f)"
        >
          <span class="vp__name">{{ f.label || f.name }}</span>
          <span class="vp__badge">{{ typeBadge(f.type) }}</span>
        </button>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.vp {
  display: flex;
  flex-direction: column;
  min-height: 0;
  height: 100%;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  overflow: hidden;
}
.vp__head {
  padding: 11px 14px;
  font-size: 12px;
  font-weight: 600;
  color: #334155;
  letter-spacing: 0.02em;
  border-bottom: 1px solid #eef2f7;
  flex-shrink: 0;
  background: linear-gradient(180deg, #fafbfc, #fff);
}
.vp__search {
  margin: 10px 12px 8px;
  padding: 8px 11px;
  border-radius: 9px;
  border: 1px solid #d1dae4;
  font-size: 13px;
  flex-shrink: 0;
  transition:
    border-color 0.15s,
    box-shadow 0.15s;
}
.vp__search:focus {
  outline: none;
  border-color: #3b82f6;
  box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.14);
}
.vp__list {
  list-style: none;
  margin: 0;
  padding: 4px 8px 10px;
  overflow-y: auto;
  flex: 1;
  min-height: 0;
}
.vp__item {
  margin-bottom: 4px;
}
.vp__btn {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 10px;
  border: none;
  border-radius: 8px;
  background: #f8fafc;
  cursor: pointer;
  text-align: left;
  font-size: 13px;
  color: #1e293b;
  transition: background 0.12s;
}
.vp__btn:hover {
  background: #eff6ff;
  color: #1d4ed8;
}
.vp__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.vp__badge {
  flex-shrink: 0;
  font-size: 10px;
  padding: 2px 6px;
  border-radius: 4px;
  background: #e2e8f0;
  color: #475569;
  font-weight: 600;
}
.vp__empty {
  padding: 16px 10px;
  font-size: 12px;
  color: #94a3b8;
  text-align: center;
}
</style>
