<script setup lang="ts">
/** 审批流设置 · 走不动的单子（P4 审批兜底）：没有就不显示，有就给管理员两条出路 */
import { onMounted, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { formatPlatformUserName } from '@/service/api/org-user-names';
import { formatApprovalDateTime } from '@/views/approval-app/utils/datetime';
import { type StuckInstance, fetchStuckInstances, resolveStuckInstance } from './stuck';

const props = defineProps<{ systemId: number; columnId: number; userNames: Map<number, string> }>();

const items = ref<StuckInstance[]>([]);
const visible = ref(false);
const busy = ref(0);

function reasonText(item: StuckInstance): string {
  if (item.reason === 'no_branch') return `不符合「${item.node_name ?? '条件分支'}」里的任何一种情况`;
  if (item.reason === 'no_approver') return '找不到审批人';
  return '流程停住了，没有人的待办';
}

async function load(): Promise<void> {
  try {
    items.value = await fetchStuckInstances(props.systemId, props.columnId);
  } catch {
    // 没有权限或接口不可用：不显示这一块，不影响看配置
    items.value = [];
  }
}

async function resolve(item: StuckInstance, branch?: { id: string; name: string }): Promise<void> {
  const ask = branch
    ? `让这张单子走「${branch.name}」，继续往下审批？`
    : '退回给发起人？他修改后可以重新提交。重新提交仍按提交时的那版流程走。';
  const ok = await ElMessageBox.confirm(ask, '处理走不动的单子', {
    confirmButtonText: '确定',
    cancelButtonText: '取消',
    type: 'warning',
  }).catch(() => null);
  if (!ok) return;

  busy.value = item.instance_id;
  try {
    const status = await resolveStuckInstance({
      systemId: props.systemId,
      instanceId: item.instance_id,
      action: branch ? 'branch' : 'return',
      branchId: branch?.id,
    });
    if (status === 'paused') ElMessage.warning('已处理，但往下走又停住了，请再看一下原因');
    else ElMessage.success(branch ? '已继续往下走' : '已退回给发起人');
  } catch (error) {
    const err = error as { response?: { data?: { message?: string } } };
    ElMessage.error(err.response?.data?.message || '处理失败，请稍后重试');
  } finally {
    busy.value = 0;
    await load();
    if (!items.value.length) visible.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div v-if="items.length" class="mb-12px">
    <ElAlert type="warning" :closable="false" show-icon :title="`有 ${items.length} 张单子走不动了，等您处理`">
      <ElButton size="small" type="warning" data-ai-human="approval.stuck" @click="visible = true">
        去处理
      </ElButton>
    </ElAlert>

    <ElDialog v-model="visible" title="走不动的单子" width="860px" append-to-body>
      <ElTable :data="items" max-height="420">
        <ElTableColumn label="审批编号" prop="instance_id" width="90" />
        <ElTableColumn label="发起人" width="130">
          <template #default="{ row }">
            {{ formatPlatformUserName(userNames, row.initiator_id) }}
          </template>
        </ElTableColumn>
        <ElTableColumn label="提交时间" width="170">
          <template #default="{ row }">{{ formatApprovalDateTime(row.started_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="为什么停住">
          <template #default="{ row }">{{ reasonText(row as StuckInstance) }}</template>
        </ElTableColumn>
        <ElTableColumn label="怎么处理" width="210">
          <template #default="{ row }">
            <div class="flex items-center gap-8px">
              <ElDropdown
                v-if="row.branches.length"
                trigger="click"
                :disabled="busy > 0"
                @command="(b: { id: string; name: string }) => resolve(row as StuckInstance, b)"
              >
                <ElButton size="small" type="primary" :loading="busy === row.instance_id">
                  选一条路
                </ElButton>
                <template #dropdown>
                  <ElDropdownMenu>
                    <ElDropdownItem v-for="b in row.branches" :key="b.id" :command="b">
                      {{ b.name || '未命名分支' }}
                    </ElDropdownItem>
                  </ElDropdownMenu>
                </template>
              </ElDropdown>
              <ElButton size="small" :disabled="busy > 0" @click="resolve(row as StuckInstance)">
                退回发起人
              </ElButton>
            </div>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElDialog>
  </div>
</template>
