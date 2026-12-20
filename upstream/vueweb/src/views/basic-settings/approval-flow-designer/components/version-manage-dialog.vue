<script setup lang="ts">
import { computed } from 'vue';
import type { ApprovalFlowStatus, ApprovalFlowVersion } from '@/service/api/approval-flow';
import { confirmDelete } from '@/hooks/common/confirm-delete';

const props = defineProps<{
  modelValue: boolean;
  versions: ApprovalFlowVersion[];
  /** 当前正在编辑的版本 id */
  currentId: number | null;
  loading?: boolean;
}>();

const emit = defineEmits<{
  'update:modelValue': [boolean];
  edit: [number];
  enable: [number];
  remove: [number];
}>();

const visible = computed({
  get: () => props.modelValue,
  set: (v: boolean) => emit('update:modelValue', v),
});

const STATUS_LABEL: Record<ApprovalFlowStatus, string> = {
  active: '启用中',
  draft: '设计中',
  history: '历史',
};

function statusTagType(s: ApprovalFlowStatus): 'success' | 'warning' | 'info' {
  if (s === 'active') return 'success';
  if (s === 'draft') return 'warning';
  return 'info';
}

function onEdit(id: number): void {
  emit('edit', id);
  visible.value = false;
}

function onEnable(id: number): void {
  emit('enable', id);
}

/** 未完结实例仍按该版本快照流转，删版本会让这些审批失去流程定义参照 */
function deleteBlockedReason(v: ApprovalFlowVersion): string {
  const running = v.running_instance_count ?? 0;
  if (running > 0) return `该版本下还有 ${running} 条审批未完结，需等审批结束后才能删除`;
  return '';
}

async function onRemove(v: ApprovalFlowVersion): Promise<void> {
  if (deleteBlockedReason(v)) return;
  const accepted = await confirmDelete({
    title: '删除版本',
    message: `删除后不可恢复，确认删除「流程版本(V${v.version})」吗？`,
  });
  if (!accepted) return;
  emit('remove', v.id);
}
</script>

<template>
  <ElDialog v-model="visible" title="管理已有版本" width="620px" append-to-body>
    <div v-loading="!!loading" class="ver-manage">
      <div
        v-for="v in versions"
        :key="v.id"
        class="ver-row"
        :class="{ 'is-current': v.id === currentId }"
      >
        <span class="ver-row__name">流程版本(V{{ v.version }})</span>
        <ElTag :type="statusTagType(v.status)" size="small" effect="light">
          {{ STATUS_LABEL[v.status] }}
        </ElTag>
        <ElTag v-if="v.running_instance_count" type="warning" size="small" effect="plain">
          {{ v.running_instance_count }} 条审批未完结
        </ElTag>
        <span class="ver-row__spacer" />

        <div class="ver-row__actions">
          <!-- 启用中的版本：已生效且只读，不提供启用与删除，编辑改为查看 -->
          <ElLink
            v-if="v.status !== 'active'"
            type="primary"
            :underline="false"
            @click="onEnable(v.id)"
          >
            启用流程
          </ElLink>
          <ElLink type="primary" :underline="false" @click="onEdit(v.id)">
            {{ v.status === 'draft' ? '编辑' : '查看' }}
          </ElLink>
          <ElTooltip
            v-if="v.status !== 'active'"
            :disabled="!deleteBlockedReason(v)"
            :content="deleteBlockedReason(v)"
            placement="top"
          >
            <span>
              <ElLink
                type="danger"
                :underline="false"
                :disabled="!!deleteBlockedReason(v)"
                @click="onRemove(v)"
              >
                删除
              </ElLink>
            </span>
          </ElTooltip>
        </div>
      </div>

      <ElEmpty v-if="!versions.length" description="暂无版本" :image-size="80" />
    </div>
  </ElDialog>
</template>

<style scoped lang="scss">
.ver-manage {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 120px;
}

.ver-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 14px 16px;
  border-radius: 8px;
  background: var(--el-fill-color-light);

  &.is-current {
    outline: 1px solid var(--el-color-primary-light-5);
  }

  &__name {
    font-size: 14px;
    color: var(--el-text-color-primary);
  }

  &__spacer {
    flex: 1;
  }

  &__actions {
    display: flex;
    align-items: center;
    gap: 12px;
  }
}
</style>
