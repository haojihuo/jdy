<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import {
  type ApprovalRuntimeTask,
  extractApprovalRuntimeError,
  fetchMyApprovalTasks,
} from '@/service/api/approval-runtime';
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
import { approvalResultLabel } from '../utils/timeline';
import {
  STATUS_GROUP_TABS,
  type StatusGroupTabKey,
  approvalStatusGroupOf,
  matchesStatusGroupTab,
} from '../utils/status-groups';

defineOptions({ name: 'ApprovalAppDone' });

const router = useRouter();
const loading = ref(false);
const tab = ref<StatusGroupTabKey>('all');
const tasks = ref<ApprovalRuntimeTask[]>([]);
const headingByTaskId = ref<Record<string, { title: string; nodeName: string }>>({});
const systemNameMap = ref<Map<number, string>>(new Map());

const counts = computed<Record<StatusGroupTabKey, number>>(() => {
  const acc: Record<StatusGroupTabKey, number> = { all: tasks.value.length, running: 0, done: 0 };
  for (const t of tasks.value) acc[approvalStatusGroupOf(t.instance_status || '')] += 1;

  return acc;
});

const filtered = computed<ApprovalListItem[]>(() =>
  tasks.value
    .filter((t) => matchesStatusGroupTab(t.instance_status || '', tab.value))
    .map((t) => {
      const heading =
        headingByTaskId.value[approvalRecordKey(t.system_id, t.id)] ||
        resolveApprovalListHeading({
          nodeName: t.node_name || t.node_id,
          fallbackTitle: t.form_instance_id || `审批 #${t.instance_id}`,
        });
      return {
        id: approvalRecordKey(t.system_id, t.id),
        title: heading.title,
        nodeName: heading.nodeName,
        version: formatApprovalFlowVersion(t.flow_version),
        time: formatApprovalDateTime(t.completed_at || t.created_at),
        // 兜底只有拒绝算不通过：同意、自动通过、转交、重提都不该被归成已拒绝
        status: t.instance_status || (t.action === 'reject' ? 'rejected' : 'approved'),
        lines: [
          {
            label: '结果',
            value: approvalResultLabel(t.action),
          },
          {
            label: '来自',
            value: formatApprovalSystemName(systemNameMap.value, t.system_id),
          },
        ],
      };
    }),
);

async function resolveHeadings(list: ApprovalRuntimeTask[]): Promise<void> {
  const names = await loadApprovalColumnNames(
    list.map((t) => ({
      systemId: Number(t.system_id || 0),
      columnId: Number(t.column_id || 0),
    })),
  );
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
    const [list, systems] = await Promise.all([
      fetchMyApprovalTasks({ status: 'done' }),
      loadApprovalSystemNames(),
    ]);
    tasks.value = list;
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
  router.push({
    path: '/approval-app/done-detail',
    query: {
      id: String(task.instance_id),
      taskId: String(task.id),
      systemId: String(task.system_id || ''),
    },
  });
}

onMounted(load);
</script>

<template>
  <AppShell title="我的已办">
    <div class="filters mb-12px">
      <ElCheckTag
        v-for="item in STATUS_GROUP_TABS"
        :key="item.key"
        :checked="tab === item.key"
        @change="tab = item.key"
      >
        {{ item.label }} ({{ counts[item.key] }})
      </ElCheckTag>
    </div>
    <RecordList :items="filtered" :loading="loading" empty-text="暂无已办" @select="openDetail" />
  </AppShell>
</template>

<style scoped lang="scss">
.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
</style>
