<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import {
  type ApprovalRuntimeTask,
  extractApprovalRuntimeError,
  fetchMyApprovalTasks,
  fetchMyResubmitTasks,
  getApprovalSystemId,
} from '@/service/api/approval-runtime';
import { formatPlatformUserName, loadPlatformUserNameMap } from '@/service/api/org-user-names';
import AppShell from '../components/app-shell.vue';
import RecordList, { type ApprovalListItem } from '../components/record-list.vue';
import {
  formatApprovalFlowVersion,
  formatApprovalSystemName,
  loadApprovalColumnNames,
  loadApprovalSystemNames,
  resolveApprovalListHeading,
  schemaCacheKey,
} from '../utils/form-display';
import { formatApprovalDateTime } from '../utils/datetime';
import { approvalRecordKey, findApprovalRecord } from '../utils/record-key';
import { TODO_TABS, type TodoTabKey, todoSourceLabel, todoTabOf } from '../utils/todo-tabs';
import { todoNodeLabel as jdy2TodoNodeLabel } from '@/jdy2/approval/node-kind'; // jdy2-r4: todo label import

defineOptions({ name: 'ApprovalAppTodo' });

const router = useRouter();
const loading = ref(false);
const keyword = ref('');
const tab = ref<TodoTabKey>('all');
const tasks = ref<ApprovalRuntimeTask[]>([]);
const headingByTaskId = ref<Record<string, { title: string; nodeName: string }>>({});
const userNameMap = ref<Map<number, string>>(new Map());
const systemNameMap = ref<Map<number, string>>(new Map());

const searched = computed<ApprovalRuntimeTask[]>(() => {
  const kw = keyword.value.trim().toLowerCase();
  if (!kw) return tasks.value;

  return tasks.value.filter((t) => {
    const heading = headingByTaskId.value[approvalRecordKey(t.system_id, t.id)];
    const systemName = formatApprovalSystemName(systemNameMap.value, t.system_id);
    const title =
      `${heading?.title || ''} ${heading?.nodeName || t.node_name || ''} ${systemName}`.toLowerCase();

    return title.includes(kw);
  });
});

// 计数落在搜索之后：数字要等于点进去能看到的条数，否则搜完了数字还停在原处
const counts = computed<Record<TodoTabKey, number>>(() => {
  const acc: Record<TodoTabKey, number> = {
    all: searched.value.length,
    approve: 0,
    rollback: 0,
    addsign: 0,
  };
  for (const t of searched.value) acc[todoTabOf(t)] += 1;

  return acc;
});

const filtered = computed<ApprovalListItem[]>(() =>
  searched.value
    .filter((t) => tab.value === 'all' || todoTabOf(t) === tab.value)
    .map((t) => {
      const heading =
        headingByTaskId.value[approvalRecordKey(t.system_id, t.id)] ||
        resolveApprovalListHeading({
          nodeName: t.node_name || t.node_id,
          fallbackTitle: t.form_instance_id || `审批 #${t.instance_id}`,
        });
      const source = todoSourceLabel(t);
      return {
        id: approvalRecordKey(t.system_id, t.id),
        title: heading.title,
        nodeName: jdy2TodoNodeLabel(t, heading.nodeName), // jdy2-r4: todo label
        version: formatApprovalFlowVersion(t.flow_version),
        time: formatApprovalDateTime(t.created_at),
        // 重提任务对应的实例状态就是 returned，直接透出，列表上一眼能看出这是被退回的
        status: t.instance_status || 'running',
        lines: [
          {
            label: '发起人',
            value: formatPlatformUserName(userNameMap.value, t.initiator_id),
          },
          {
            label: '来自',
            value: formatApprovalSystemName(systemNameMap.value, t.system_id),
          },
          ...(source ? [{ label: '来源', value: source }] : []),
        ],
      };
    }),
);

async function resolveHeadings(list: ApprovalRuntimeTask[]): Promise<void> {
  const pairs = list.map((t) => ({
    systemId: Number(t.system_id || 0),
    columnId: Number(t.column_id || 0),
  }));
  const names = await loadApprovalColumnNames(pairs);
  const next: Record<string, { title: string; nodeName: string }> = {};
  for (const t of list) {
    const key = schemaCacheKey(Number(t.system_id || 0), Number(t.column_id || 0));
    next[approvalRecordKey(t.system_id, t.id)] = resolveApprovalListHeading({
      columnName: names.get(key),
      nodeName: t.node_name || t.node_id,
      fallbackTitle: t.form_instance_id || `审批 #${t.instance_id}`,
    });
  }
  headingByTaskId.value = next;
}

async function load(): Promise<void> {
  loading.value = true;
  try {
    // 被退回的单子也要落到发起人待办里，否则只在「我发起的」标个状态，他不会主动去看
    const [list, resubmits, names, systems] = await Promise.all([
      fetchMyApprovalTasks({ status: 'pending' }),
      fetchMyResubmitTasks(),
      loadPlatformUserNameMap(),
      loadApprovalSystemNames(),
    ]);
    tasks.value = [...resubmits, ...list];
    userNameMap.value = names;
    systemNameMap.value = systems;
    await resolveHeadings(tasks.value);
  } catch (e) {
    ElMessage.error(extractApprovalRuntimeError(e));
    tasks.value = [];
    headingByTaskId.value = {};
  } finally {
    loading.value = false;
  }
}

function openDetail(item: ApprovalListItem): void {
  const task = findApprovalRecord(tasks.value, item.id);
  if (!task) return;

  // 重提任务没有审批动作可做，去发起详情：那里能看退回意见，也能直接改完重新提交
  if (task.task_type === 'resubmit') {
    router.push({
      path: '/approval-app/initiated-detail',
      query: {
        id: String(task.instance_id),
        systemId: String(task.system_id || getApprovalSystemId() || ''),
      },
    });
    return;
  }

  router.push({
    path: '/approval-app/todo-detail',
    query: {
      id: String(task.instance_id),
      taskId: String(task.id),
      systemId: String(task.system_id || getApprovalSystemId() || ''),
    },
  });
}

onMounted(load);
</script>

<template>
  <AppShell title="我的待办">
    <template #actions>
      <ElInput
        v-model="keyword"
        clearable
        class="max-w-full w-280px"
        placeholder="搜索标题或节点"
      />
    </template>

    <div class="filters mb-12px">
      <ElCheckTag
        v-for="item in TODO_TABS"
        :key="item.key"
        :checked="tab === item.key"
        @change="tab = item.key"
      >
        {{ item.label }} ({{ counts[item.key] }})
      </ElCheckTag>
    </div>

    <RecordList :items="filtered" :loading="loading" empty-text="暂无待办" @select="openDetail" />
  </AppShell>
</template>

<style scoped lang="scss">
.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
</style>
