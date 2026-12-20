<!-- 筛选节点单行条件：字段 / 运算符 / 值（与画布预览行键一致，fieldCode 存上游列名）。 -->
<script setup lang="ts">
import { computed } from 'vue';
import type { RowFilterCondition } from '../../../utils/rowFilterPreview';
import { FILTER_OPERATORS, type FilterOperatorValue } from './filterOperators';

export interface RowFilterFieldOption {
  /** 与预览行对象键一致，一般为上游列名（field_name） */
  code: string;
  name: string;
  type: string;
}

const props = defineProps<{
  modelValue: RowFilterCondition;
  fields: RowFilterFieldOption[];
}>();

const emit = defineEmits<{
  'update:modelValue': [v: RowFilterCondition];
  remove: [];
}>();

const showValue = computed(() => {
  const op = props.modelValue.operator as FilterOperatorValue;
  const m = FILTER_OPERATORS.find((x) => x.value === op);
  return m ? m.valueType !== 'none' : true;
});

const valuePlaceholder = computed(() => {
  const op = props.modelValue.operator as FilterOperatorValue;
  const m = FILTER_OPERATORS.find((x) => x.value === op);
  const t = m?.valueType;
  if (t === 'list') return '多个值用逗号分隔，如：甲,乙,丙';
  if (t === 'number') return '输入数值';
  return '输入比较值';
});

function patch(p: Partial<RowFilterCondition>): void {
  emit('update:modelValue', { ...props.modelValue, ...p });
}

function onFieldChange(code: string): void {
  const hit = props.fields.find((f) => f.code === code);
  patch({
    fieldCode: code,
    fieldName: hit?.name ?? code,
    fieldType: hit?.type ?? 'string',
  });
}

function onOperatorChange(op: string): void {
  const next: Partial<RowFilterCondition> = { operator: op };
  if (op === 'IS NULL' || op === 'IS NOT NULL') {
    next.value = null;
  }
  patch(next);
}
</script>

<template>
  <div class="df-filter-row">
    <ElSelect
      class="df-filter-row__field"
      :model-value="modelValue.fieldCode"
      filterable
      placeholder="选择字段"
      @update:model-value="onFieldChange(String($event ?? ''))"
    >
      <ElOption v-for="f in fields" :key="f.code" :label="f.name" :value="f.code" />
    </ElSelect>
    <ElSelect
      class="df-filter-row__op"
      :model-value="modelValue.operator"
      placeholder="运算符"
      @update:model-value="onOperatorChange(String($event ?? '='))"
    >
      <ElOption v-for="o in FILTER_OPERATORS" :key="o.value" :label="o.label" :value="o.value" />
    </ElSelect>
    <ElInput
      v-if="showValue"
      class="df-filter-row__val"
      :model-value="
        modelValue.value === null || modelValue.value === undefined ? '' : String(modelValue.value)
      "
      :placeholder="valuePlaceholder"
      clearable
      @update:model-value="patch({ value: $event })"
    />
    <span v-else class="df-filter-row__val df-filter-row__val--muted">—</span>
    <ElButton type="danger" link class="df-filter-row__del" @click="emit('remove')">删除</ElButton>
  </div>
</template>

<style scoped>
.df-filter-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
}
.df-filter-row__field {
  flex: 1 1 160px;
  min-width: 140px;
}
.df-filter-row__op {
  flex: 0 0 130px;
  width: 130px;
}
.df-filter-row__val {
  flex: 1 1 140px;
  min-width: 120px;
}
.df-filter-row__val--muted {
  color: #94a3b8;
  font-size: 13px;
  padding: 0 4px;
}
.df-filter-row__del {
  flex-shrink: 0;
}
</style>
