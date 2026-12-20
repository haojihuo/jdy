<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { ElButton, ElDrawer, ElMessage, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { type LogExportJob, type LogScope, downloadLogExport, fetchLogExports } from '@/service/api/log-center';
import { EXPORT_STATUS_LABEL, fmtAt, fmtBytes, label } from './log-center-dict';

/** 我的导出：只列自己建的任务；有在生成的就每 3 秒刷新一次（最多 5 分钟）。下载会记审计。 */
defineOptions({ name: 'LogExportDrawer' });

const props = defineProps<{ modelValue: boolean; scope: LogScope; kindLabels?: Record<string, string> }>();
const emit = defineEmits<{ 'update:modelValue': [v: boolean] }>();

const jobs = ref<LogExportJob[]>([]);
const loading = ref(false);
const downloading = ref('');
let timer: number | undefined;
let polls = 0;

function stop() {
  if (timer !== undefined) window.clearTimeout(timer);
  timer = undefined;
}

async function load(quiet = false) {
  if (!quiet) loading.value = true;
  try {
    jobs.value = await fetchLogExports(props.scope);
  } catch (e) {
    if (!quiet) ElMessage.error((e as Error).message || '加载失败');
  } finally {
    loading.value = false;
  }
  stop();
  if (props.modelValue && polls < 100 && jobs.value.some((j) => j.status === 'pending' || j.status === 'running')) {
    polls += 1;
    timer = window.setTimeout(() => load(true), 3000);
  }
}

watch(
  () => props.modelValue,
  (v) => {
    polls = 0;
    if (v) load();
    else stop();
  },
  { immediate: true },
);
onBeforeUnmount(stop);

defineExpose({ reload: () => load() });

function statusType(s: string) {
  if (s === 'done') return 'success';
  if (s === 'failed') return 'danger';
  if (s === 'expired') return 'info';
  return 'warning';
}

async function download(job: LogExportJob) {
  downloading.value = job.id;
  try {
    await downloadLogExport(props.scope, job);
  } catch (e) {
    ElMessage.error((e as Error).message || '下载失败');
  } finally {
    downloading.value = '';
  }
}
</script>

<template>
  <ElDrawer :model-value="modelValue" title="我的导出" size="720px" @update:model-value="(v: boolean) => emit('update:modelValue', v)">
    <div class="mb-8px flex items-center justify-between text-12px text-[var(--el-text-color-secondary)]">
      <span>只显示你自己建的导出任务；文件生成后保留 24 小时。</span>
      <ElButton size="small" :loading="loading" @click="load()">刷新</ElButton>
    </div>
    <ElTable v-loading="loading" :data="jobs" size="small" border empty-text="还没有导出任务">
      <ElTableColumn label="创建时间" width="150">
        <template #default="{ row }">{{ fmtAt(row.created_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="内容" width="110">
        <template #default="{ row }">{{ kindLabels?.[row.kind] ?? row.kind }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="90">
        <template #default="{ row }">
          <ElTag size="small" :type="statusType(row.status)">{{ label(EXPORT_STATUS_LABEL, row.status) }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="行数" width="110">
        <template #default="{ row }">
          {{ row.rows }}<span v-if="row.truncated" class="text-#e6a23c">（已截断）</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="大小" width="80">
        <template #default="{ row }">{{ fmtBytes(row.size) }}</template>
      </ElTableColumn>
      <ElTableColumn label="原因" prop="reason" min-width="120" show-overflow-tooltip />
      <ElTableColumn label="" width="80" fixed="right">
        <template #default="{ row }">
          <ElButton v-if="row.status === 'done'" link type="primary" :loading="downloading === row.id" @click="download(row)">下载</ElButton>
          <span v-else-if="row.status === 'failed'" class="text-12px text-#f56c6c" :title="row.error || ''">失败</span>
        </template>
      </ElTableColumn>
    </ElTable>
  </ElDrawer>
</template>
