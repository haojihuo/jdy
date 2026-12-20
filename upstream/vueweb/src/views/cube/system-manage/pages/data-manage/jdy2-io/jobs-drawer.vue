<script setup lang="ts">
/** 导入导出记录（低代码第四波 Z1）：能导入或能导出的人可看本表单的记录。 */
import { ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { type FormsIoJob, type FormsIoScope, fetchFormsIoJobs } from '@/service/api/jdy2-forms-io';

const props = defineProps<{ scope: FormsIoScope }>();
const visible = defineModel<boolean>({ required: true });

const items = ref<FormsIoJob[]>([]);
const total = ref(0);
const pageNo = ref(1);
const loading = ref(false);

async function load() {
  loading.value = true;
  try {
    const res = await fetchFormsIoJobs(props.scope, pageNo.value, 20);
    items.value = res.items;
    total.value = res.total;
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载失败');
  } finally {
    loading.value = false;
  }
}

watch(visible, (v) => {
  if (v) {
    pageNo.value = 1;
    load();
  }
});

function statusText(s: string): string {
  return ({ running: '进行中', done: '完成', aborted: '已中断' } as Record<string, string>)[s] ?? s;
}

function resultText(j: FormsIoJob): string {
  if (j.type === 'export') return `导出 ${j.total_rows} 条${j.filter_summary ? `（${j.filter_summary}）` : ''}`;
  return `共 ${j.total_rows} 行：新增 ${j.created_count}，更新 ${j.updated_count}，跳过 ${j.skipped_count}，失败 ${j.failed_count}`;
}
</script>

<template>
  <ElDrawer v-model="visible" title="导入导出记录" size="720px" append-to-body>
    <ElTable v-loading="loading" :data="items" size="small" border>
      <ElTableColumn label="类型" width="70">
        <template #default="{ row }">{{ row.type === 'import' ? '导入' : '导出' }}</template>
      </ElTableColumn>
      <ElTableColumn prop="file_name" label="文件" min-width="140" show-overflow-tooltip />
      <ElTableColumn label="结果" min-width="220" show-overflow-tooltip>
        <template #default="{ row }">{{ resultText(row) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="80">
        <template #default="{ row }">{{ statusText(row.status) }}</template>
      </ElTableColumn>
      <ElTableColumn label="操作人" width="100" show-overflow-tooltip>
        <template #default="{ row }">{{ row.operator_name || `#${row.operator_id}` }}</template>
      </ElTableColumn>
      <ElTableColumn prop="created_at" label="时间" width="160" />
    </ElTable>
    <ElPagination
      v-if="total > 20"
      v-model:current-page="pageNo"
      class="jdy2-io-pager"
      layout="prev, pager, next"
      :page-size="20"
      :total="total"
      @current-change="load"
    />
  </ElDrawer>
</template>

<style scoped>
.jdy2-io-pager {
  margin-top: 12px;
  justify-content: flex-end;
}
</style>
