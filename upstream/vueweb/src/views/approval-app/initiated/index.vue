<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import {
  type ApprovalRuntimeInstance,
  extractApprovalRuntimeError,
  fetchMyInitiatedInstances,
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
import {
  INITIATED_TABS,
  type InitiatedTabKey,
  initiatedActionHint,
  initiatedEndedNodeName,
  initiatedTabOf,
} from '../utils/initiated-tabs';

defineOptions({ name: 'ApprovalAppInitiated' });

const router = useRouter();
const loading = ref(false);
const tab = ref<InitiatedTabKey>('all');
const items = ref<ApprovalRuntimeInstance[]>([]);
const headingById = ref<Record<string, { title: string; nodeName: string }>>({});
const userNameMap = ref<Map<number, string>>(new Map());
const systemNameMap = ref<Map<number, string>>(new Map());

function resolveInitiatedNodeName(it: ApprovalRuntimeInstance): string {
  if (it.current_node_name) return it.current_node_name;
  if (it.current_node_id) return it.current_node_id;
  return initiatedEndedNodeName(it.status);
}

/** 数字标在标签上，卡在自己这儿的有几条不用点进去数 */
const counts = computed<Record<InitiatedTabKey, number>>(() => {
  const acc: Record<InitiatedTabKey, number> = {
    all: items.value.length,
    mine: 0,
    running: 0,
    done: 0,
  };
  for (const it of items.value) acc[initiatedTabOf(it.status)] += 1;

  return acc;
});

const filtered = computed<ApprovalListItem[]>(() =>
  items.value
    .filter((it) => tab.value === 'all' || initiatedTabOf(it.status) === tab.value)
    .map((it) => {
      const nodeName = resolveInitiatedNodeName(it);
      const heading =
        headingById.value[approvalRecordKey(it.system_id, it.id)] ||
        resolveApprovalListHeading({
          nodeName,
          fallbackTitle: it.form_instance_id || `审批 #${it.id}`,
        });
      const hint = initiatedActionHint(it.status);
      return {
        id: approvalRecordKey(it.system_id, it.id),
        title: heading.title,
        nodeName: heading.nodeName,
        version: formatApprovalFlowVersion(it.flow_version),
        time: formatApprovalDateTime(it.started_at || it.created_at),
        status: it.status,
        lines: [
          {
            label: '当前处理人',
            value:
              it.pending_assignee_ids && it.pending_assignee_ids.length > 0
                ? it.pending_assignee_ids
                    .map((id) => formatPlatformUserName(userNameMap.value, id))
                    .join('、')
                : '-',
          },
          {
            label: '来自',
            value: formatApprovalSystemName(systemNameMap.value, it.system_id),
          },
          ...(hint ? [{ label: '需处理', value: hint }] : []),
        ],
      };
    }),
);

async function resolveHeadings(list: ApprovalRuntimeInstance[]): Promise<void> {
  const names = await loadApprovalColumnNames(
    list.map((it) => ({
      systemId: Number(it.system_id || 0),
      columnId: Number(it.column_id || 0),
    })),
  );
  const next: Record<string, { title: string; nodeName: string }> = {};
  for (const it of list) {
    const key = schemaCacheKey(Number(it.system_id || 0), Number(it.column_id || 0));
    next[approvalRecordKey(it.system_id, it.id)] = resolveApprovalListHeading({
      columnName: names.get(key),
      nodeName: resolveInitiatedNodeName(it),
      fallbackTitle: it.form_instance_id || `审批 #${it.id}`,
    });
  }
  headingById.value = next;
}

async function load(): Promise<void> {
  loading.value = true;
  try {
    const [list, names, systems] = await Promise.all([
      fetchMyInitiatedInstances({ status: 'all' }),
      loadPlatformUserNameMap(),
      loadApprovalSystemNames(),
    ]);
    items.value = list;
    userNameMap.value = names;
    systemNameMap.value = systems;
    await resolveHeadings(items.value);
  } catch (e) {
    ElMessage.error(extractApprovalRuntimeError(e));
    items.value = [];
    headingById.value = {};
  } finally {
    loading.value = false;
  }
}

function openDetail(item: ApprovalListItem): void {
  const row = findApprovalRecord(items.value, item.id);
  if (!row) return;
  router.push({
    path: '/approval-app/initiated-detail',
    query: {
      id: String(row.id),
      systemId: String(row.system_id || ''),
    },
  });
}

onMounted(load);
</script>

<template>
  <AppShell title="我发起的">
    <div class="filters mb-12px">
      <ElCheckTag
        v-for="item in INITIATED_TABS"
        :key="item.key"
        :checked="tab === item.key"
        @change="tab = item.key"
      >
        {{ item.label }} ({{ counts[item.key] }})
      </ElCheckTag>
    </div>
    <RecordList
      :items="filtered"
      :loading="loading"
      empty-text="暂无发起记录"
      @select="openDetail"
    />
  </AppShell>
</template>

<style scoped lang="scss">
.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
</style>
