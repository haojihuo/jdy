<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElOption, ElPagination, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { fetchNotices } from '@/service/api/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type NoticeRow, type Page, channelText, companyText, noticeKindText, noticeStatus, timeText } from '../data-release-model';

const data = ref<Page<NoticeRow> | null>(null);
const error = ref('');
const loading = ref(false);
const page = ref(1);
const status = ref('');

let seq = 0;
async function load() {
  const mine = ++seq;
  loading.value = true;
  try {
    const r = await fetchNotices({ page: page.value, ...(status.value ? { status: status.value } : {}) });
    if (mine !== seq) return;
    data.value = r;
    error.value = '';
  } catch (e) {
    if (mine !== seq) return;
    data.value = null;
    error.value = jdy2ErrorMessage(e, '通知记录没有加载出来');
  } finally {
    if (mine === seq) loading.value = false;
  }
}
function onStatus() {
  page.value = 1;
  void load();
}
onMounted(load);
defineExpose({ reload: load });
</script>

<template>
  <div>
    <ElSelect v-model="status" class="mb-12px w-160px!" clearable value-on-clear="" placeholder="全部结果" aria-label="通知结果" @change="onStatus">
      <ElOption value="DELIVERED" label="已联系上" />
      <ElOption value="SENT" label="已发出" />
      <ElOption value="FAILED" label="失败" />
    </ElSelect>
    <ElAlert v-if="error" class="mb-12px" type="error" :closable="false" :title="error"><ElButton size="small" @click="load">重新加载</ElButton></ElAlert>
    <ElTable v-loading="loading" :data="data?.items ?? []" :empty-text="error ? '没有加载出来' : data ? '没有通知记录' : ' '">
      <ElTableColumn label="时间" width="150"><template #default="{ row }">{{ timeText(row.at) }}</template></ElTableColumn>
      <ElTableColumn label="企业" min-width="170"><template #default="{ row }">{{ companyText(row) }}</template></ElTableColumn>
      <ElTableColumn label="内容" min-width="200">
        <template #default="{ row }">{{ noticeKindText(row.kind) }}{{ row.day_mark === null ? '' : `（还剩 ${row.day_mark} 天时）` }}<div class="text-12px text-[var(--el-text-color-secondary)]">{{ row.content }}</div></template>
      </ElTableColumn>
      <ElTableColumn label="方式" width="90"><template #default="{ row }">{{ channelText(row.channel) }}</template></ElTableColumn>
      <ElTableColumn label="结果" width="190">
        <template #default="{ row }"><ElTag size="small" :type="noticeStatus(row.status).type">{{ noticeStatus(row.status).text }}</ElTag> {{ row.error }}</template>
      </ElTableColumn>
    </ElTable>
    <ElPagination v-if="(data?.total ?? 0) > 20" v-model:current-page="page" class="mt-12px justify-end" :page-size="20" :total="data?.total ?? 0" :pager-count="5" layout="total, prev, pager, next" @current-change="load" />
  </div>
</template>
