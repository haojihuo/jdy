<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  extractDataFactoryErrorMessage,
  getFlowRunLogDetail,
  listFlowRunLogs,
  rerunFlowLog,
} from '../../api/flow';
import { formatRunDateTime } from '../../utils/formatRunDateTime';
import { formatRunTriggerSource } from '../../utils/flowRunTriggerDisplay';
import FlowRunLogDetailDialog from './FlowRunLogDetailDialog.vue';
import FlowRunStatusTag from './FlowRunStatusTag.vue';

const props = defineProps<{
  flowId: number;
  appId: number;
}>();

const loading = ref(false);
const rows = ref<Array<Record<string, unknown>>>([]);
const page = ref(1);
const perPage = ref(10);
const total = ref(0);
const status = ref('');

const detailOpen = ref(false);
const detailPayload = ref<{ run: Record<string, unknown>; lines: unknown[] } | null>(null);

async function fetchList(): Promise<void> {
  loading.value = true;
  try {
    const { data } = await listFlowRunLogs(props.flowId, props.appId, {
      page: page.value,
      per_page: perPage.value,
      status: status.value || undefined,
    });
    rows.value = Array.isArray(data?.data) ? (data.data as Array<Record<string, unknown>>) : [];
    const p = data?.pagination;
    total.value = typeof p?.total === 'number' ? p.total : 0;
  } catch {
    ElMessage.error('加载运行日志失败');
    rows.value = [];
  } finally {
    loading.value = false;
  }
}

async function openDetail(logId: number): Promise<void> {
  try {
    const { data } = await getFlowRunLogDetail(props.flowId, logId, props.appId);
    detailPayload.value =
      (data?.data as { run: Record<string, unknown>; lines: unknown[] }) ?? null;
    detailOpen.value = true;
  } catch {
    ElMessage.error('加载详情失败');
  }
}

async function onRerun(row: Record<string, unknown>): Promise<void> {
  const id = Number(row.id);
  if (!Number.isInteger(id) || id < 1) return;
  try {
    await ElMessageBox.confirm('确定根据该次记录重新执行物化？', '重新执行', {
      confirmButtonText: '确定',
      cancelButtonText: '取消',
      type: 'warning',
    });
  } catch {
    return;
  }
  try {
    await rerunFlowLog(props.flowId, id, props.appId);
    ElMessage.success('已触发重新执行');
    await fetchList();
  } catch (e: unknown) {
    ElMessage.error(extractDataFactoryErrorMessage(e, '重新执行失败'));
  }
}

watch(
  () => [props.flowId, props.appId, page.value, perPage.value, status.value] as const,
  () => {
    void fetchList();
  },
  { immediate: true },
);

defineExpose({ refresh: fetchList });

function asRunRow(row: unknown): Record<string, unknown> {
  return row !== null && typeof row === 'object' ? (row as Record<string, unknown>) : {};
}
</script>

<template>
  <div class="frlt">
    <div class="frlt__toolbar">
      <ElSelect
        v-model="status"
        class="frlt__status"
        clearable
        placeholder="状态筛选"
        @change="page = 1"
      >
        <ElOption label="全部" value="" />
        <ElOption label="成功" value="success" />
        <ElOption label="失败" value="failed" />
        <ElOption label="运行中" value="running" />
        <ElOption label="待执行" value="pending" />
        <ElOption label="已取消" value="cancelled" />
      </ElSelect>
      <ElButton text type="primary" @click="fetchList">刷新</ElButton>
    </div>
    <ElTable v-loading="loading" :data="rows" stripe class="frlt__table" empty-text="暂无运行记录">
      <ElTableColumn label="状态" width="104">
        <template #default="{ row }">
          <FlowRunStatusTag :status="asRunRow(row).status" />
        </template>
      </ElTableColumn>
      <ElTableColumn label="触发" width="110">
        <template #default="{ row }">
          {{ formatRunTriggerSource(asRunRow(row).trigger_source) }}
        </template>
      </ElTableColumn>
      <ElTableColumn label="开始" width="168">
        <template #default="{ row }">
          <span class="frlt__time">{{ formatRunDateTime(asRunRow(row).start_time) }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="结束" width="168">
        <template #default="{ row }">
          <span class="frlt__time">{{ formatRunDateTime(asRunRow(row).end_time) }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="耗时(ms)" width="110">
        <template #default="{ row }">
          {{ row.duration_ms ?? row.duration ?? '-' }}
        </template>
      </ElTableColumn>
      <ElTableColumn prop="output_row_count" label="输出行" width="90" />
      <ElTableColumn
        prop="output_table_name"
        label="输出表"
        min-width="140"
        show-overflow-tooltip
      />
      <ElTableColumn label="操作" width="160" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" @click="openDetail(Number(row.id))">详情</ElButton>
          <ElButton link type="warning" @click="onRerun(asRunRow(row))">重跑</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="frlt__pager">
      <ElPagination
        v-model:current-page="page"
        v-model:page-size="perPage"
        layout="total, prev, pager, next"
        :total="total"
        @current-change="fetchList"
        @size-change="fetchList"
      />
    </div>
    <FlowRunLogDetailDialog v-model:open="detailOpen" :payload="detailPayload" />
  </div>
</template>

<style scoped>
.frlt__toolbar {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 12px;
}
.frlt__status {
  width: 140px;
}
.frlt__table {
  width: 100%;
}
.frlt__time {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
  font-size: 13px;
}
.frlt__pager {
  margin-top: 12px;
  display: flex;
  justify-content: flex-end;
}
</style>
