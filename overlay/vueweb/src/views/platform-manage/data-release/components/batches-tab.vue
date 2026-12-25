<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElPagination, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { fetchBatches } from '@/service/api/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type BatchRow, type Page, batchKindText, batchStatusText, companyText, timeText } from '../data-release-model';

/** 释放记录：每一批停用、清除的名单和结果 */
defineProps<{ canEdit: boolean }>();
const emit = defineEmits<{ submit: [batch: BatchRow] }>();
const data = ref<Page<BatchRow> | null>(null);
const error = ref('');
const loading = ref(false);
const page = ref(1);

async function load() {
  loading.value = true;
  try {
    data.value = await fetchBatches({ page: page.value });
    error.value = '';
  } catch (e) {
    data.value = null;
    error.value = jdy2ErrorMessage(e, '释放记录没有加载出来');
  } finally {
    loading.value = false;
  }
}
onMounted(load);
defineExpose({ reload: load });
</script>

<template>
  <div>
    <ElAlert v-if="error" class="mb-12px" type="error" :closable="false" :title="error"><ElButton size="small" @click="load">重新加载</ElButton></ElAlert>
    <ElTable v-loading="loading" :data="data?.items ?? []" :empty-text="error ? '没有加载出来' : data ? '还没有生成过名单' : ' '">
      <ElTableColumn label="批次" width="150" prop="batch_no" />
      <ElTableColumn label="做什么" width="100"><template #default="{ row }">{{ batchKindText(row.kind) }}</template></ElTableColumn>
      <ElTableColumn label="状态" width="100"><template #default="{ row }"><ElTag size="small" type="info">{{ batchStatusText(row.status) }}</ElTag></template></ElTableColumn>
      <ElTableColumn label="企业" min-width="220">
        <template #default="{ row }">
          <div v-for="i in row.items.slice(0, 5)" :key="i.case_id ?? i.company_id">{{ companyText(i) }}</div>
          <div v-if="row.items.length > 5">还有 {{ row.items.length - 5 }} 家</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="时间" width="200">
        <template #default="{ row }">
          <div>生成 {{ timeText(row.created_at) }}</div>
          <div v-if="row.approved_at">批准 {{ timeText(row.approved_at) }}</div>
          <div v-if="row.expires_at">{{ timeText(row.expires_at) }} 前有效</div>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="canEdit" label="操作" width="120">
        <template #default="{ row }"><ElButton v-if="row.can.includes('approve') && row.items.length" link type="danger" @click="emit('submit', row)">核对并提交</ElButton></template>
      </ElTableColumn>
    </ElTable>
    <ElPagination v-if="(data?.total ?? 0) > 20" v-model:current-page="page" class="mt-12px justify-end" :page-size="20" :total="data?.total ?? 0" :pager-count="5" layout="total, prev, pager, next" @current-change="load" />
  </div>
</template>
