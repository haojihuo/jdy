<script setup lang="ts">
import { ElMessage } from 'element-plus';
import { openMemberPicker } from '@/features/member-picker/composables/use-member-picker';
import type { PickerMember } from '@/features/member-picker/types';
import type { MemberRef } from '../types';

const props = defineProps<{ modelValue: MemberRef[]; placeholder?: string }>();
const emit = defineEmits<{ 'update:modelValue': [MemberRef[]] }>();

/** 选人弹框以 iam_user_id 为候选键；已存平台 id 时必须回传 iam 才能正确回显 */
function toPickerSeed(m: MemberRef): PickerMember {
  const iamId = m.iam_user_id && m.iam_user_id > 0 ? String(m.iam_user_id) : m.id;
  const platformId = m.user_id && m.user_id > 0 ? m.user_id : undefined;

  return {
    id: iamId,
    name: m.name,
    jobNo: '',
    department: '',
    orgId: '',
    permissionRole: 'employee',
    status: 'normal',
    platformUserId: platformId,
  };
}

async function pick(): Promise<void> {
  try {
    const seeds = props.modelValue.map(toPickerSeed);
    const res = await openMemberPicker({
      selectedIds: seeds.map((m) => m.id),
      selectedMembers: seeds,
    });

    const next: MemberRef[] = [];
    const skipped: string[] = [];
    for (const m of res.members) {
      const platformId = m.platformUserId && m.platformUserId > 0 ? m.platformUserId : 0;
      const iamId = Number(m.id);
      if (platformId <= 0) {
        skipped.push(m.name);
      } else {
        next.push({
          id: String(platformId),
          name: m.name,
          user_id: platformId,
          iam_user_id: Number.isFinite(iamId) && iamId > 0 ? iamId : undefined,
        });
      }
    }

    if (skipped.length) {
      ElMessage.warning(`以下成员缺少平台用户ID，已跳过：${skipped.join('、')}`);
    }
    if (!next.length && res.members.length) {
      ElMessage.error('所选成员均缺少平台用户ID，无法作为审批人');
      return;
    }

    emit('update:modelValue', next);
  } catch {
    // 取消选择：忽略
  }
}

function remove(id: string): void {
  emit(
    'update:modelValue',
    props.modelValue.filter((m) => m.id !== id),
  );
}
</script>

<template>
  <div class="member-select">
    <ElButton type="primary" data-ai="approval.members" @click="pick">添加/修改成员</ElButton>
    <div class="member-select__tags">
      <ElTag v-for="m in modelValue" :key="m.id" closable @close="remove(m.id)">{{ m.name }}</ElTag>
      <span v-if="!modelValue.length" class="member-select__empty">
        {{ placeholder || '未选择成员' }}
      </span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.member-select {
  display: flex;
  flex-direction: column;
  gap: 8px;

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
