<script setup lang="ts">
import { openMemberPicker } from '@/features/member-picker/composables/use-member-picker';
import type { PickerMember } from '@/features/member-picker/types';
import type { ConditionValueRef } from '../types';

const props = defineProps<{
  modelValue: ConditionValueRef[];
  placeholder?: string;
  /** 等于 / 不等于时为 false */
  multiple?: boolean;
  showUnfilled?: boolean;
  includeEmpty?: boolean;
}>();
const emit = defineEmits<{
  'update:modelValue': [ConditionValueRef[]];
  'update:includeEmpty': [boolean];
}>();

function toPickerSeed(item: ConditionValueRef): PickerMember {
  return {
    id: item.id,
    name: item.name,
    jobNo: '',
    department: '',
    orgId: '',
    permissionRole: 'employee',
    status: 'normal',
  };
}

async function pick(): Promise<void> {
  try {
    const multiple = props.multiple !== false;
    const seeds = (multiple ? props.modelValue : props.modelValue.slice(0, 1)).map(toPickerSeed);
    const res = await openMemberPicker({
      title: '选择成员',
      maxSelection: multiple ? undefined : 1,
      conditionMode: true,
      showUnfilled: props.showUnfilled === true,
      includeEmpty: props.showUnfilled === true && props.includeEmpty === true,
      selectedIds: seeds.map((item) => item.id),
      selectedMembers: seeds,
    });
    const next = res.members.map((item) => ({ id: item.id, name: item.name }));
    emit('update:modelValue', multiple ? next : next.slice(0, 1));
    emit('update:includeEmpty', props.showUnfilled === true && Boolean(res.includeEmpty));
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
    <ElButton size="small" @click="pick">选择成员</ElButton>
    <div class="cond-pick__tags">
      <ElTag v-for="item in modelValue" :key="item.id" closable @close="remove(item.id)">
        {{ item.name || item.id }}
      </ElTag>
      <ElTag
        v-if="showUnfilled && includeEmpty"
        closable
        @close="emit('update:includeEmpty', false)"
      >
        未填写
      </ElTag>
      <span v-if="!modelValue.length && !(showUnfilled && includeEmpty)" class="cond-pick__empty">
        {{ placeholder || '未选择成员' }}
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
