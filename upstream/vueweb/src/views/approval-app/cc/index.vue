<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import {
  type ApprovalRuntimeTask,
  extractApprovalRuntimeError,
  fetchMyCcTasks,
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

defineOptions({ name: 'ApprovalAppCc' });

/**
 * 抄送更像收件箱而不是任务列表：知会不影响流程，读不读都不改变任何进度，
 * 所以这里分「看没看过」而不是「流程走到哪」。单子的进度每行的徽标还在说。
 */
const CC_TABS = [
  { key: 'all', label: '全部' },
  { key: 'unread', label: '未读' },
  { key: 'read', label: '已读' },
] as const;

type CcTabKey = (typeof CC_TABS)[number]['key'];

const router = useRouter();
const loading = ref(false);
const tab = ref<CcTabKey>('all');
const tasks = ref<ApprovalRuntimeTask[]>([]);
const headingByTaskId = ref<Record<string, { title: string; nodeName: string }>>({});
const userNameMap = ref<Map<number, string>>(new Map());
const systemNameMap = ref<Map<number, string>>(new Map());

const counts = computed<Record<CcTabKey, number>>(() => {
  const read = tasks.value.filter((t) => Boolean(t.read_at)).length;

  return { all: tasks.value.length, unread: tasks.value.length - read, read };
});

const filtered = computed<ApprovalListItem[]>(() =>
  tasks.value
    .filter((t) => tab.value === 'all' || (tab.value === 'read') === Boolean(t.read_at))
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
        time: formatApprovalDateTime(t.created_at),
        status: t.instance_status || 'running',
        // 只给未读挂点，已读什么都不挂：看过是常态，给常态也发个标签，
        // 满屏标记之下真正没看过的那几条反而不显眼了
        dot: t.read_at ? undefined : '未读',
        lines: [
          {
            label: '发起人',
            value: formatPlatformUserName(userNameMap.value, t.initiator_id),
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
    const [list, names, systems] = await Promise.all([
      fetchMyCcTasks(),
      loadPlatformUserNameMap(),
      loadApprovalSystemNames(),
    ]);
    tasks.value = list;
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
  router.push({
    path: '/approval-app/cc-detail',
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
  <AppShell title="抄送我的">
    <div class="filters mb-12px">
      <ElCheckTag
        v-for="item in CC_TABS"
        :key="item.key"
        :checked="tab === item.key"
        @change="tab = item.key"
      >
        {{ item.label }} ({{ counts[item.key] }})
      </ElCheckTag>
    </div>
    <RecordList :items="filtered" :loading="loading" empty-text="暂无抄送" @select="openDetail" />
  </AppShell>
</template>

<style scoped lang="scss">
.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
</style>
