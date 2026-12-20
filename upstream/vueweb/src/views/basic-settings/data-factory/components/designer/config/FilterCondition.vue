<script setup lang="ts">
import { computed } from 'vue';
import type { FilterConditionNode } from '../../../types/cleanNode';
import { CLEAN_FILTER_OPERATORS } from '../../../types/cleanNode';
import { filterOperatorNeedsValue } from '../../../utils/filterTree';

export type FilterFieldOption = { value: string; label: string };

const props = defineProps<{
  modelValue: FilterConditionNode;
  fieldOptions: FilterFieldOption[];
}>();

const emit = defineEmits<{
  'update:modelValue': [v: FilterConditionNode];
  remove: [];
}>();

/** 运算符下拉展示文案 */
const OP_LABELS: Record<string, string> = {
  '=': '等于 (=)',
  '!=': '不等于 (<>)',
  '>': '大于 (>)',
  '>=': '大于等于 (>=)',
  '<': '小于 (<)',
  '<=': '小于等于 (<=)',
  LIKE: '匹配 (LIKE)',
  LEFT_LIKE: '左匹配 (left like)',
  RIGHT_LIKE: '右匹配 (right like)',
  IN: '包含 (IN)',
  'NOT IN': '不包含 (NOT IN)',
  'IS NULL': '为空 (IS NULL)',
  'IS NOT NULL': '不为空 (IS NOT NULL)',
  'NOT LIKE': '不匹配 (NOT LIKE)',
};

const valueInvalid = computed(() => {
  if (!filterOperatorNeedsValue(props.modelValue.operator)) return false;
  const f = props.modelValue.field.trim();
  const op = props.modelValue.operator.trim();
  if (f === '' || op === '') return false;
  return String(props.modelValue.value ?? '').trim() === '';
});

function patch(p: Partial<FilterConditionNode>): void {
  emit('update:modelValue', { ...props.modelValue, ...p });
}

function opLabel(op: string): string {
  return OP_LABELS[op] ?? op;
}
</script>

<template>
  <div class="filter-cond" :class="{ 'filter-cond--invalid': valueInvalid }">
    <div class="filter-cond__grid">
      <select
        class="filter-ctl filter-ctl--field"
        :value="modelValue.field"
        @change="patch({ field: ($event.target as HTMLSelectElement).value })"
      >
        <option value="">选择字段</option>
        <option v-for="o in fieldOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
      </select>
      <select
        class="filter-ctl filter-ctl--op"
        :value="modelValue.operator"
        @change="patch({ operator: ($event.target as HTMLSelectElement).value })"
      >
        <option v-for="op in CLEAN_FILTER_OPERATORS" :key="op" :value="op">
          {{ opLabel(op) }}
        </option>
      </select>
      <input
        v-if="filterOperatorNeedsValue(modelValue.operator)"
        class="filter-ctl filter-ctl--val"
        :class="{ 'filter-ctl--warn': valueInvalid }"
        type="text"
        :value="modelValue.value"
        placeholder="填写比较值"
        @input="patch({ value: ($event.target as HTMLInputElement).value })"
      />
      <span v-else class="filter-cond__na">—</span>
      <div class="filter-cond__actions">
        <button
          type="button"
          class="filter-cond__icon-btn"
          title="删除条件"
          @click="emit('remove')"
        >
          <svg class="filter-cond__svg" viewBox="0 0 24 24" aria-hidden="true">
            <path
              fill="currentColor"
              d="M9 3h6a1 1 0 0 1 1 1v1h5v2H3V5h5V4a1 1 0 0 1 1-1zm-1 6h2v9H8V9zm4 0h2v9h-2V9zm4 0h2v9h-2V9zM7 8h10l-1 12H8L7 8z"
            />
          </svg>
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.filter-cond {
  flex: 1;
  min-width: 0;
  margin-bottom: 0;
}
.filter-cond--invalid {
  border-radius: 10px;
  outline: 1px solid rgba(248, 113, 113, 0.35);
  outline-offset: 1px;
}
.filter-cond__grid {
  display: grid;
  grid-template-columns: minmax(120px, 1.1fr) minmax(130px, 1.1fr) minmax(140px, 1.2fr) auto;
  gap: 10px 12px;
  align-items: center;
  padding: 10px 12px;
  background: #fff;
  border: 1px solid #e8edf3;
  border-radius: 10px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  transition:
    border-color 0.15s,
    box-shadow 0.15s;
}
.filter-cond:hover .filter-cond__grid {
  border-color: #dce3ed;
}
.filter-ctl {
  box-sizing: border-box;
  width: 100%;
  padding: 8px 10px;
  border-radius: 8px;
  border: 1px solid #d8dee9;
  font-size: 13px;
  background: #fff;
  color: #1e293b;
  transition:
    border-color 0.15s,
    box-shadow 0.15s;
}
.filter-ctl:focus {
  outline: none;
  border-color: #3b82f6;
  box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.15);
}
.filter-ctl--warn {
  border-color: #f87171;
  box-shadow: 0 0 0 1px rgba(248, 113, 113, 0.25);
}
.filter-cond__na {
  color: #94a3b8;
  font-size: 13px;
  padding-left: 2px;
}
.filter-cond__actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
}
.filter-cond__icon-btn {
  width: 34px;
  height: 34px;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: #94a3b8;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  transition:
    background 0.15s,
    color 0.15s;
}
.filter-cond__icon-btn:hover {
  color: #dc2626;
  background: #fef2f2;
}
.filter-cond__svg {
  width: 17px;
  height: 17px;
  display: block;
}

@media (max-width: 640px) {
  .filter-cond__grid {
    grid-template-columns: 1fr;
  }
}
</style>
