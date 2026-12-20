<!-- 筛选节点（row_filter）配置：AND/OR + 多条件；字段列表由父组件传入（来自上游预览 Schema）。 -->
<script setup lang="ts">
import { computed } from 'vue';
import type { RowFilterCondition, RowFilterConfig } from '../../../utils/rowFilterPreview';
import FilterConditionRow, { type RowFilterFieldOption } from './FilterConditionRow.vue';

const props = defineProps<{
  modelValue: RowFilterConfig;
  upstreamFields: RowFilterFieldOption[];
}>();

const emit = defineEmits<{
  'update:modelValue': [v: RowFilterConfig];
}>();

const logic = computed({
  get: () => props.modelValue.logic,
  set: (v: 'AND' | 'OR') => emit('update:modelValue', { ...props.modelValue, logic: v }),
});

const conditions = computed({
  get: () => props.modelValue.conditions,
  set: (v: RowFilterCondition[]) =>
    emit('update:modelValue', { ...props.modelValue, conditions: v }),
});

function newCondition(): RowFilterCondition {
  const first = props.upstreamFields[0];
  return {
    fieldCode: first?.code ?? '',
    fieldName: first?.name ?? '',
    fieldType: first?.type ?? 'string',
    operator: '=',
    value: '',
  };
}

function addCondition(): void {
  conditions.value = [...conditions.value, newCondition()];
}

function updateRow(index: number, row: RowFilterCondition): void {
  const next = [...conditions.value];
  next[index] = row;
  conditions.value = next;
}

function removeRow(index: number): void {
  conditions.value = conditions.value.filter((_, i) => i !== index);
}
</script>

<template>
  <div class="df-filter-panel">
    <p class="df-filter-panel__logic-sentence">
      <span>筛选出符合以下</span>
      <ElRadioGroup v-model="logic" size="small" class="df-filter-panel__logic-toggle">
        <ElRadioButton value="AND">所有</ElRadioButton>
        <ElRadioButton value="OR">任一</ElRadioButton>
      </ElRadioGroup>
      <span>条件的数据</span>
    </p>
    <p class="df-filter-panel__intro">
      根据设置的条件过滤数据，只保留符合条件的数据。字段列表来自上游节点输出列，请勿手填列名。
    </p>
    <div class="df-filter-panel__head">
      <span>字段</span>
      <span>运算符</span>
      <span>值</span>
      <span class="df-filter-panel__head-actions">操作</span>
    </div>
    <FilterConditionRow
      v-for="(row, idx) in modelValue.conditions"
      :key="idx"
      :model-value="row"
      :fields="upstreamFields"
      @update:model-value="updateRow(idx, $event)"
      @remove="removeRow(idx)"
    />
    <ElButton type="primary" plain size="small" class="df-filter-panel__add" @click="addCondition">
      + 添加条件
    </ElButton>
  </div>
</template>

<style scoped>
.df-filter-panel {
  padding: 4px 0 12px;
}
.df-filter-panel__logic-sentence {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin: 0 0 12px;
  font-size: 14px;
  color: #334155;
  line-height: 1.5;
}

.df-filter-panel__logic-toggle {
  flex-shrink: 0;
}

.df-filter-panel__intro {
  font-size: 13px;
  color: #64748b;
  line-height: 1.5;
  margin: 0 0 14px;
}

.df-filter-panel__head {
  display: grid;
  grid-template-columns: minmax(140px, 1fr) 130px minmax(120px, 1fr) auto;
  gap: 8px;
  font-size: 12px;
  color: #94a3b8;
  margin-bottom: 6px;
  padding-left: 2px;
}
.df-filter-panel__head-actions {
  width: 48px;
  text-align: right;
}
.df-filter-panel__add {
  margin-top: 6px;
}
</style>
