<script setup lang="ts">
/**
 * jdy2 overlay 新增文件（需求 4 流转设置）：告知确认 / 下发办理节点的「谁确认了、谁还没有」。
 * 挂在审批详情（我发起的 / 已办 / 抄送）和待办详情的侧栏；流程里没有这两种节点时不显示。
 * 发起人在流转中可以点「提醒未处理的人」。
 */
import { computed, ref } from 'vue';
import { ElMessage } from 'element-plus';
import type { ApprovalRuntimeInstance, ApprovalRuntimeTask } from '@/service/api/approval-runtime';
import { formatPlatformUserName } from '@/service/api/org-user-names';
import { formatApprovalDateTime } from '@/views/approval-app/utils/datetime';
import { type FlowNodeKind, readNodeKind, remindApprovalInstance } from './node-kind';

const props = defineProps<{
  instance: ApprovalRuntimeInstance | null;
  userNameMap: Map<number, string>;
  /** 我发起的详情里为 true：发起人可以提醒 */
  canRemind?: boolean;
  systemId?: number;
}>();
const emit = defineEmits<{ reminded: [] }>();

interface Row {
  id: number;
  name: string;
  state: string;
  tone: 'ok' | 'wait' | 'off';
  time: string;
  comment: string;
}

interface Group {
  nodeId: string;
  nodeName: string;
  kind: FlowNodeKind;
  rows: Row[];
  done: number;
  total: number;
}

function rowOf(t: ApprovalRuntimeTask, kind: FlowNodeKind): Row {
  const verb = kind === 'notify' ? '确认' : '办完';
  let state = '未' + verb;
  let tone: Row['tone'] = 'wait';
  if (t.status === 'done') {
    tone = 'ok';
    if (t.action === 'auto_approve') state = '超时自动' + verb;
    else if (t.action === 'rollback') state = '已退回给发起人';
    else if (t.action === 'transfer') state = '已转交';
    else if (t.action === 'reject') state = '已拒绝';
    else state = '已' + verb;
  } else if (t.status === 'cancelled') {
    tone = 'off';
    state = t.comment && t.comment.includes('升级') ? '超时已升级' : '已取消';
  } else if (String(t.source) === 'escalate') {
    state = `未${verb}（超时升级）`;
  }
  return {
    id: t.id,
    name: formatPlatformUserName(props.userNameMap, t.assignee_id),
    state,
    tone,
    time: t.status === 'done' ? formatApprovalDateTime(t.completed_at) : '',
    comment: t.status === 'done' && t.action !== 'auto_approve' ? t.comment || '' : '',
  };
}

const groups = computed<Group[]>(() => {
  const inst = props.instance;
  if (!inst?.tasks?.length) return [];
  const byNode = new Map<string, Group>();
  for (const t of inst.tasks) {
    if (t.task_type && t.task_type !== 'approve') continue;
    const kind = readNodeKind(inst.flow_snapshot, t.node_id);
    if (kind === 'approve') continue;
    let g = byNode.get(t.node_id);
    if (!g) {
      g = { nodeId: t.node_id, nodeName: t.node_name || t.node_id, kind, rows: [], done: 0, total: 0 };
      byNode.set(t.node_id, g);
    }
    const row = rowOf(t, kind);
    g.rows.push(row);
    if (row.tone !== 'off') {
      g.total += 1;
      if (row.tone === 'ok') g.done += 1;
    }
  }
  return [...byNode.values()];
});

const pendingCount = computed(
  () => props.instance?.tasks?.filter((t) => t.task_type !== 'cc' && t.status === 'pending').length ?? 0,
);
const showRemind = computed(
  () => props.canRemind === true && props.instance?.status === 'running' && pendingCount.value > 0,
);

const reminding = ref(false);
async function onRemind(): Promise<void> {
  const inst = props.instance;
  if (!inst) return;
  reminding.value = true;
  try {
    const res = await remindApprovalInstance({
      instanceId: inst.id,
      systemId: props.systemId && props.systemId > 0 ? props.systemId : inst.system_id,
    });
    ElMessage.success(`已提醒 ${res.reminded.length} 人，他们的待办里会标「已催办」`);
    emit('reminded');
  } catch (e) {
    const err = e as { response?: { data?: { message?: string } }; message?: string };
    ElMessage.error(err.response?.data?.message || err.message || '提醒失败');
  } finally {
    reminding.value = false;
  }
}
</script>

<template>
  <div v-if="groups.length || showRemind" class="side-block notify-progress">
    <div v-for="g in groups" :key="g.nodeId" class="notify-progress__group">
      <div class="side-block__title">
        {{ g.nodeName }} · {{ g.kind === 'notify' ? '确认情况' : '办理情况' }}（{{ g.done }}/{{ g.total }}）
      </div>
      <div v-for="r in g.rows" :key="r.id" class="notify-progress__row">
        <span class="notify-progress__name">{{ r.name }}</span>
        <span class="notify-progress__state" :class="`is-${r.tone}`">{{ r.state }}</span>
        <span v-if="r.time" class="notify-progress__time">{{ r.time }}</span>
        <div v-if="r.comment" class="notify-progress__comment">「{{ r.comment }}」</div>
      </div>
    </div>
    <ElButton v-if="showRemind" size="small" :loading="reminding" @click="onRemind">
      提醒未处理的人（{{ pendingCount }}）
    </ElButton>
  </div>
</template>

<style scoped lang="scss">
.notify-progress {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.side-block__title {
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.notify-progress__group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.notify-progress__row {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 8px;
  font-size: 13px;
}

.notify-progress__name {
  min-width: 56px;
  color: var(--el-text-color-primary);
}

.notify-progress__state {
  &.is-ok {
    color: var(--el-color-success);
  }

  &.is-wait {
    color: var(--el-color-warning);
  }

  &.is-off {
    color: var(--el-text-color-secondary);
  }
}

.notify-progress__time {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.notify-progress__comment {
  width: 100%;
  padding-left: 64px;
  font-size: 12px;
  color: var(--el-text-color-regular);
}
</style>
