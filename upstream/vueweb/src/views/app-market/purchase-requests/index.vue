<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton, ElEmpty, ElMessage, ElMessageBox, ElPagination, ElSkeleton, ElTabPane, ElTabs, ElTable, ElTableColumn } from 'element-plus';
import { actPurchaseRequest, fetchPurchaseRequests } from '@/service/api/market';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { prStatusMeta } from '@/components/market/market-dict';
import { formatDateTime, stashCheckout } from '@/components/market/market-utils';
import { useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 采购申请（M1 §3.1）：成员发起 → 财务（超管 / 财务管理员）一键进确认订单代付或驳回；7 天未处理自动失效。
 *   「待我处理」只有财务看得到（后端：非财务只能看自己的）；
 *   「去下单」= POST purchase-requests/{id}/checkout 拿确认单，走同一个确认订单页。
 */
defineOptions({ name: 'AppMarketPurchaseRequests' });

const route = useRoute();
const router = useRouter();
const features = useMarketFeatures();

const isFinance = computed(() => features.finance.value !== false);
const tab = ref<'todo' | 'mine'>(route.query.tab === 'mine' ? 'mine' : 'todo');
const loading = ref(false);
const list = ref<Api.Market.PurchaseRequest[]>([]);
const total = ref(0);
const page = ref(1);

async function load() {
  loading.value = true;
  try {
    const p = await fetchPurchaseRequests({ scope: tab.value === 'mine' ? 'mine' : undefined, page: page.value, per_page: 20 });
    list.value = p.items;
    total.value = p.total;
  } catch (e) {
    handleMarketError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(async () => {
  await features.load();
  if (!isFinance.value) tab.value = 'mine';
  load();
});

watch(tab, () => {
  page.value = 1;
  load();
});

function itemsText(pr: Api.Market.PurchaseRequest) {
  return pr.items
    .map((i) => (i.title ? `${i.title}${i.qty && i.qty > 1 ? ` × ${i.qty}` : ''}` : `规格 #${i.sku_id}`))
    .slice(0, 3)
    .join('、');
}

function checkout(pr: Api.Market.PurchaseRequest) {
  const k = stashCheckout({ from: 'pr', id: pr.id });
  router.push({ name: 'app-market_checkout' as never, query: { k } });
}

async function reject(pr: Api.Market.PurchaseRequest) {
  const r = await ElMessageBox.prompt('说明一下原因，申请人会收到通知：', '驳回采购申请', { inputType: 'textarea' }).catch(() => null);
  if (!r) return;
  try {
    await actPurchaseRequest(pr.id, 'reject', { note: r.value?.trim() || undefined });
    ElMessage.success('已驳回');
    load();
  } catch (e) {
    handleMarketError(e, '操作失败');
  }
}

async function cancel(pr: Api.Market.PurchaseRequest) {
  const ok = await ElMessageBox.confirm('撤销这条采购申请？', '撤销', { type: 'warning' })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  try {
    await actPurchaseRequest(pr.id, 'cancel');
    ElMessage.success('已撤销');
    load();
  } catch (e) {
    handleMarketError(e, '操作失败');
  }
}

function onPage(p: number) {
  page.value = p;
  load();
}
</script>

<template>
  <div class="mk-page">
    <div class="mk-head">
      <div>
        <h2>采购申请</h2>
        <p>没有财务权限的成员在详情页提交申请，财务确认后代为下单；7 天没处理自动失效。</p>
      </div>
    </div>

    <section class="mk-card">
      <ElTabs v-model="tab">
        <ElTabPane v-if="isFinance" name="todo" label="待我处理" />
        <ElTabPane name="mine" label="我发起的" />
      </ElTabs>
      <ElSkeleton v-if="loading && !list.length" :rows="5" animated />
      <ElEmpty v-else-if="!list.length" :description="tab === 'todo' ? '没有待处理的采购申请' : '你还没有发起过采购申请'" />
      <ElTable v-else :data="list" row-key="id" size="small">
        <ElTableColumn label="申请" min-width="260">
          <template #default="{ row }">
            <b>{{ itemsText(row) }}</b>
            <div class="mk-muted">{{ row.pr_no }} · {{ formatDateTime(row.created_at) }}</div>
            <div v-if="row.purpose" class="mkpr__purpose">用途：{{ row.purpose }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn v-if="tab === 'todo'" label="申请人" width="120">
          <template #default="{ row }">{{ row.user_name ?? `用户 ${row.user_id}` }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="110">
          <template #default="{ row }"><MarketStatusTag :meta="prStatusMeta(row.status)" /></template>
        </ElTableColumn>
        <ElTableColumn label="说明" min-width="160">
          <template #default="{ row }">
            <span v-if="row.handle_note">{{ row.handle_note }}</span>
            <a v-else-if="row.order_no" class="text-primary cursor-pointer" @click="router.push({ name: 'app-market_orders' as never, query: { no: row.order_no } })">
              订单 {{ row.order_no }}
            </a>
            <span v-else-if="row.status === 'PENDING' && row.expires_at" class="mk-muted">{{ formatDateTime(row.expires_at) }} 失效</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="160" fixed="right">
          <template #default="{ row }">
            <div class="mk-actions">
              <template v-if="tab === 'todo' && ['PENDING', 'APPROVED'].includes(row.status)">
                <ElButton link type="primary" size="small" @click="checkout(row)">去下单</ElButton>
                <ElButton link size="small" @click="reject(row)">驳回</ElButton>
              </template>
              <ElButton v-if="tab === 'mine' && row.status === 'PENDING'" link size="small" @click="cancel(row)">撤销</ElButton>
            </div>
          </template>
        </ElTableColumn>
      </ElTable>
      <div v-if="total > 20" class="mk-pager">
        <ElPagination layout="total, prev, pager, next" :total="total" :page-size="20" :current-page="page" @current-change="onPage" />
      </div>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkpr__purpose {
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-text-color-regular);
}
</style>
