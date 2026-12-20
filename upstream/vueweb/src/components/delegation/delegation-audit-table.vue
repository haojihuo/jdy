<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue';
import { ElButton, ElDatePicker, ElPagination, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { downloadDelegationAuditCsv, fetchDelegationAuditLogs } from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import { TARGET_LABEL, fmtTime } from './delegation-dict';

/**
 * 委托操作日志（网关对委托 token 的每个请求都记，含读）。企业可导出自己的日志 CSV（P5 §7 允许）；平台只看。
 */
defineOptions({ name: 'DelegationAuditTable' });

const props = defineProps<{ id: number; side: 'customer' | 'admin' }>();
const { handlePartnerError } = usePartnerError();

const rows = ref<Api.PartnerDelegation.AuditLog[]>([]);
const total = ref(0);
const loading = ref(false);
const exporting = ref(false);
const q = reactive({ page: 1, page_size: 20, range: null as [string, string] | null });

async function load() {
  loading.value = true;
  try {
    const r = await fetchDelegationAuditLogs(
      props.id,
      { page: q.page, page_size: q.page_size, from: q.range?.[0], to: q.range?.[1] },
      props.side,
    );
    rows.value = r.items;
    total.value = r.total;
  } catch (e) {
    handlePartnerError(e, '操作日志加载失败');
  } finally {
    loading.value = false;
  }
}

async function exportCsv() {
  exporting.value = true;
  try {
    const blob = await downloadDelegationAuditCsv(props.id);
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `delegation-${props.id}-audit.csv`;
    a.click();
    window.setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  } catch (e) {
    handlePartnerError(e, '导出失败');
  } finally {
    exporting.value = false;
  }
}

function methodType(m: string) {
  const u = m.toUpperCase();
  if (u === 'GET') return 'info';
  if (u === 'DELETE') return 'danger';
  return 'warning';
}

watch(() => props.id, () => {
  q.page = 1;
  load();
});
onMounted(load);
</script>

<template>
  <div>
    <div class="mb-10px flex flex-wrap items-center gap-8px">
      <ElDatePicker
        v-model="q.range"
        type="datetimerange"
        value-format="YYYY-MM-DDTHH:mm:ss"
        start-placeholder="开始时间"
        end-placeholder="结束时间"
        size="small"
        @change="() => { q.page = 1; load(); }"
      />
      <ElButton size="small" @click="load">刷新</ElButton>
      <ElButton v-if="side === 'customer'" size="small" :loading="exporting" @click="exportCsv">导出 CSV</ElButton>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" stripe border max-height="460">
      <ElTableColumn label="时间" width="150">
        <template #default="{ row }">{{ fmtTime(row.at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="人员" width="120">
        <template #default="{ row }">{{ row.user_name || `#${row.real_user_id}` }}</template>
      </ElTableColumn>
      <ElTableColumn label="环境" width="90">
        <template #default="{ row }">
          <ElTag size="small" :type="row.mode === 'production' ? 'danger' : 'warning'" effect="plain">{{ TARGET_LABEL[row.mode] || row.mode }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作" min-width="260">
        <template #default="{ row }">
          <ElTag size="small" :type="methodType(row.method)" class="mr-6px">{{ row.method }}</ElTag>
          <span class="font-mono text-12px">{{ row.path }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="对象" width="150">
        <template #default="{ row }">{{ row.object_type ? `${row.object_type}${row.object_id ? ` #${row.object_id}` : ''}` : '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="结果" width="70">
        <template #default="{ row }">
          <span :class="row.status >= 400 ? 'text-#f56c6c' : 'text-#67c23a'">{{ row.status }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="IP" prop="ip" width="120" />
    </ElTable>
    <ElPagination
      v-model:current-page="q.page"
      class="mt-10px justify-end"
      :page-size="q.page_size"
      :total="total"
      layout="total, prev, pager, next"
      size="small"
      @current-change="load"
    />
  </div>
</template>
