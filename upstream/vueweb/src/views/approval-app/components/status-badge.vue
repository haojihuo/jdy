<script setup lang="ts">
defineOptions({ name: 'ApprovalStatusBadge' });

const props = withDefaults(
  defineProps<{
    status?: string;
  }>(),
  { status: '' },
);

const labelMap: Record<string, string> = {
  running: '审批中',
  pending: '审批中',
  approved: '已完成',
  done: '已完成',
  rejected: '已拒绝',
  revoked: '已撤回',
  cancelled: '已取消',
  paused: '已暂停',
  returned: '已退回',
};

const typeMap: Record<string, 'warning' | 'success' | 'danger' | 'info'> = {
  running: 'warning',
  pending: 'warning',
  approved: 'success',
  done: 'success',
  rejected: 'danger',
  // 撤回是发起人自己收回，不是被否掉，别用拒绝的红色
  revoked: 'info',
  cancelled: 'info',
  paused: 'info',
  // 退回不是终态，还等着发起人处理，用与审批中一致的警示色
  returned: 'warning',
};
</script>

<template>
  <ElTag size="small" effect="light" round :type="typeMap[props.status] || 'info'">
    {{ labelMap[props.status] || props.status || '-' }}
  </ElTag>
</template>
