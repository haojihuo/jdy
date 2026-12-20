<script setup lang="ts">
import { computed } from 'vue';
import type { AggregateColumnRef } from '../../types/schema';

/**
 * 字段选择。
 *
 * 数据工厂输出表暂未提供字段语义类型（物化登记统一为 text），
 * 这里只列字段名，待输出字段类型完善后再补类型标记。
 */
defineOptions({ name: 'AggregateFieldPicker' });

const props = defineProps<{
  columns: AggregateColumnRef[];
  modelValue: string[];
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: string[]): void;
}>();

const allChecked = computed(
  () => props.columns.length > 0 && props.modelValue.length === props.columns.length,
);

const indeterminate = computed(
  () => props.modelValue.length > 0 && props.modelValue.length < props.columns.length,
);

/** 勾选结果按 columns 顺序输出，保证表格列序与输出表一致 */
function emitByColumnOrder(names: string[]): void {
  const picked = new Set(names);
  emit(
    'update:modelValue',
    props.columns.map((column) => column.name).filter((name) => picked.has(name)),
  );
}

function onToggleAll(checked: boolean): void {
  emitByColumnOrder(checked ? props.columns.map((column) => column.name) : []);
}

function onToggleField(name: string, checked: boolean): void {
  const next = new Set(props.modelValue);
  if (checked) {
    next.add(name);
  } else {
    next.delete(name);
  }
  emitByColumnOrder([...next]);
}
</script>

<template>
  <div class="flex flex-col gap-10px">
    <p class="m-0 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
      选择需要在画布中展示的数据工厂字段。
    </p>

    <template v-if="columns.length">
      <ElCheckbox
        :model-value="allChecked"
        :indeterminate="indeterminate"
        @change="onToggleAll(Boolean($event))"
      >
        全选
      </ElCheckbox>

      <div class="flex flex-col gap-6px">
        <label
          v-for="column in columns"
          :key="column.code || column.name"
          class="aggregate-field-item"
        >
          <ElCheckbox
            :model-value="modelValue.includes(column.name)"
            @change="onToggleField(column.name, Boolean($event))"
          >
            <span class="truncate">{{ column.name }}</span>
          </ElCheckbox>
        </label>
      </div>
    </template>

    <ElEmpty v-else description="请先选择数据源" :image-size="60" />
  </div>
</template>

<style scoped lang="scss">
.aggregate-field-item {
  display: flex;
  align-items: center;
  min-height: 34px;
  padding: 0 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-bg-color);
  cursor: pointer;

  :deep(.el-checkbox) {
    width: 100%;
    margin-right: 0;
  }

  :deep(.el-checkbox__label) {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}
</style>
