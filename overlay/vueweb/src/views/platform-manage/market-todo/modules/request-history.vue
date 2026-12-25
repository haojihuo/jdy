<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElButton, ElEmpty, ElPagination, ElResult, vLoading } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { REQUEST_STATUS, governErrorText, requestActionName } from '@/components/market-govern';
import { fetchProductRequests } from '@/service/api/market-govern';
import type { ProductRequest } from '@/service/api/market-govern';
import RequestBody from './request-body.vue';
import TodoCard from './todo-card.vue';

/** 我发起的 / 已处理：只看，不能操作；撤回在「待审批」里 */
defineOptions({ name: 'MarketTodoHistory' });
const props = withDefaults(defineProps<{ tab?: 'mine' | 'done' }>(), { tab: 'done' });

const rows = ref<ProductRequest[]>([]);
const total = ref(0);
const page = ref(1);
const loading = ref(true);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const r = await fetchProductRequests(props.tab, page.value);
    rows.value = r.items;
    total.value = r.total;
  } catch (e) {
    rows.value = [];
    error.value = governErrorText(e, '没读到，请再试一次');
  } finally {
    loading.value = false;
  }
}
onMounted(load);

const sub = (r: ProductRequest) =>
  [r.owner_name, `发起人：${r.mine || props.tab === 'mine' ? '您' : (r.requested_by_name ?? '—')}`, r.reviewed_by_name && `审批人：${r.reviewed_by_name}`, formatDateTime(r.finished_at ?? r.created_at)]
    .filter(Boolean)
    .join('，');
</script>

<template>
  <div v-loading="loading" class="tdh">
    <div class="tdh__bar"><ElButton :icon="Refresh" size="small" :loading="loading" @click="load">刷新</ElButton></div>
    <ElResult v-if="error" icon="warning" :title="error">
      <template #extra><ElButton :loading="loading" @click="load">再读一次</ElButton></template>
    </ElResult>
    <ElEmpty v-else-if="!loading && !rows.length" :description="tab === 'mine' ? '你还没有发起过' : '还没有处理过的'" />
    <TodoCard
      v-for="r in rows"
      :key="r.id"
      :title="`${requestActionName(r.action)}：${r.title}`"
      :sub="sub(r)"
      :tags="[REQUEST_STATUS[r.status] ?? { label: r.status }]"
    >
      <RequestBody :row="{ ...r, diff: null }" :show-left="r.status === 'PENDING'" />
      <p v-if="r.note">审批意见：{{ r.note }}</p>
      <p v-if="r.status === 'FAILED'" class="tdh__bad">没有执行成功：{{ r.error || '没有写明原因' }}。需要的话请重新发起。</p>
    </TodoCard>
    <div v-if="total > 20" class="tdh__pager">
      <ElPagination v-model:current-page="page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>
  </div>
</template>

<style scoped>
.tdh {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 160px;
}

.tdh__bar,
.tdh__pager {
  display: flex;
  justify-content: flex-end;
}

.tdh__bad {
  color: var(--el-color-danger);
}
</style>
