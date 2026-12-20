<script setup lang="ts">
import { openDepartmentPicker } from '@/features/department-picker/composables/use-department-picker';
import type { ConditionValueRef } from '../types';

const props = defineProps<{
  modelValue: ConditionValueRef[];
  placeholder?: string;
  /** 等于 / 不等于时为 false */
  multiple?: boolean;
  showUnfilled?: boolean;
  showIncludeSubDepts?: boolean;
  includeEmpty?: boolean;
  includeSubDepts?: boolean;
}>();
const emit = defineEmits<{
  'update:modelValue': [ConditionValueRef[]];
  'update:includeEmpty': [boolean];
  'update:includeSubDepts': [boolean];
}>();

async function pick(): Promise<void> {
  try {
    const multiple = props.multiple !== false;
    const seeds = multiple ? props.modelValue : props.modelValue.slice(0, 1);
    const res = await openDepartmentPicker({
      title: '选择部门',
      multiple,
      conditionMode: true,
      showUnfilled: props.showUnfilled === true,
      showIncludeSubDepts: props.showIncludeSubDepts === true,
      includeEmpty: props.showUnfilled === true && props.includeEmpty === true,
      includeSubDepts: props.showIncludeSubDepts === true && props.includeSubDepts === true,
      selectedIds: seeds.map((item) => item.id),
      selectedDepartments: seeds.map((item) => ({
        id: item.id,
        name: item.name,
      })),
    });
    const next = res.departments.map((item) => ({ id: item.id, name: item.name }));
    emit('update:modelValue', multiple ? next : next.slice(0, 1));
    emit('update:includeEmpty', props.showUnfilled === true && Boolean(res.includeEmpty));
    emit(
      'update:includeSubDepts',
      props.showIncludeSubDepts === true && Boolean(res.includeSubDepts),
    );
  } catch {
    // 取消选择
  }
}

function remove(id: string): void {
  emit(
    'update:modelValue',
    props.modelValue.filter((item) => item.id !== id),
  );
}
</script>

<template>
  <div class="cond-pick">
    <ElButton size="small" @click="pick">选择部门</ElButton>
    <div class="cond-pick__tags">
      <ElTag v-for="item in modelValue" :key="item.id" closable @close="remove(item.id)">
        {{
          includeSubDepts && showIncludeSubDepts
            ? `${item.name || item.id}及下级部门`
            : item.name || item.id
        }}
      </ElTag>
      <ElTag
        v-if="showUnfilled && includeEmpty"
        closable
        @close="emit('update:includeEmpty', false)"
      >
        未填写
      </ElTag>
      <ElTag
        v-if="showIncludeSubDepts && includeSubDepts"
        closable
        @close="emit('update:includeSubDepts', false)"
      >
        含下级
      </ElTag>
      <span v-if="!modelValue.length && !(showUnfilled && includeEmpty)" class="cond-pick__empty">
        {{ placeholder || '未选择部门' }}
      </span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.cond-pick {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;

  &__tags {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }

  &__empty {
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
}
</style>
