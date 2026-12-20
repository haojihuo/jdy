<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElButton,
  ElEmpty,
  ElOption,
  ElPagination,
  ElSelect,
  ElSkeleton,
  ElTabPane,
  ElTabs,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { fetchMarketOrders, fetchMyCoupons } from '@/service/api/market';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { ORDER_STATUS, orderStatusMeta } from '@/components/market/market-dict';
import { formatCents, formatDate, formatDateTime, priceText, couponThresholdText, couponValueText } from '@/components/market/market-utils';
import { useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';
import OrderDrawer from './modules/order-drawer.vue';

/**
 * 市场订单（M1 §6.12）：列表 + 详情抽屉（?no= 直接打开；billing 回跳 market_path=/app-market/orders?no= 也落在这里）。
 * 金额只有财务能看到（后端按角色裁剪）；「我的优惠券」作为一个页签（优惠券没有独立菜单）。
 */
defineOptions({ name: 'AppMarketOrders' });

const route = useRoute();
const router = useRouter();
const features = useMarketFeatures();

const tab = ref<'orders' | 'coupons'>(route.query.tab === 'coupons' ? 'coupons' : 'orders');
const status = ref('');
const page = ref(1);
const loading = ref(false);
const orders = ref<Api.Market.Order[]>([]);
const total = ref(0);

const coupons = ref<Api.Market.Coupon[]>([]);
const couponStatus = ref('UNUSED');
const couponLoading = ref(false);

async function load() {
  loading.value = true;
  try {
    const p = await fetchMarketOrders({ status: status.value || undefined, page: page.value, per_page: 20 });
    orders.value = p.items;
    total.value = p.total;
  } catch (e) {
    handleMarketError(e, '订单加载失败');
  } finally {
    loading.value = false;
  }
}

async function loadCoupons() {
  couponLoading.value = true;
  try {
    coupons.value = (await fetchMyCoupons({ status: couponStatus.value || undefined, per_page: 100 })).items;
  } catch (e) {
    handleMarketError(e, '优惠券加载失败');
  } finally {
    couponLoading.value = false;
  }
}

onMounted(() => {
  features.load();
  load();
  if (tab.value === 'coupons') loadCoupons();
});

watch(tab, (t) => {
  if (t === 'coupons' && !coupons.value.length) loadCoupons();
});

const drawerNo = ref<string | null>(null);
watch(
  () => route.query.no,
  (v) => {
    drawerNo.value = typeof v === 'string' && v ? v : null;
  },
  { immediate: true },
);

function openOrder(o: Api.Market.Order) {
  router.replace({ query: { ...route.query, no: o.order_no } }).catch(() => undefined);
}

function closeDrawer() {
  const q = { ...route.query };
  delete q.no;
  router.replace({ query: q }).catch(() => undefined);
}

function onPage(p: number) {
  page.value = p;
  load();
}

const STATUS_OPTIONS = Object.entries(ORDER_STATUS).map(([value, m]) => ({ value, label: m.label }));
const COUPON_STATUS: Record<string, string> = { UNUSED: '未使用', USED: '已使用', EXPIRED: '已过期', LOCKED: '下单中' };
</script>

<template>
  <div class="mk-page">
    <div class="mk-head">
      <div>
        <h2>市场订单</h2>
        <p>付款、安装进度、售后都从订单进；订单金额只有财务能看到。</p>
      </div>
      <div class="mk-head__actions">
        <ElButton @click="router.push({ name: 'app-market_after-sales' as never })">我的售后</ElButton>
      </div>
    </div>

    <section class="mk-card">
      <ElTabs v-model="tab">
        <ElTabPane name="orders" label="订单">
          <div class="mk-toolbar">
            <ElSelect v-model="status" clearable placeholder="全部状态" class="w-160px" @change="onPage(1)">
              <ElOption v-for="o in STATUS_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
            </ElSelect>
          </div>
          <ElSkeleton v-if="loading && !orders.length" :rows="6" animated />
          <ElEmpty v-else-if="!orders.length" description="还没有订单" />
          <ElTable v-else :data="orders" row-key="order_no" size="small" class="cursor-pointer" @row-click="openOrder">
            <ElTableColumn label="订单" min-width="260">
              <template #default="{ row }">
                <b>{{ row.title }}</b>
                <div class="mk-muted">{{ row.order_no }} · {{ formatDateTime(row.created_at) }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="110">
              <template #default="{ row }"><MarketStatusTag :meta="orderStatusMeta(row.status)" /></template>
            </ElTableColumn>
            <ElTableColumn label="应付" width="120" align="right">
              <template #default="{ row }">
                <span v-if="row.pay_cents !== undefined">{{ priceText(row.pay_cents) }}</span>
                <span v-else class="mk-muted">—</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="" width="160" align="right">
              <template #default="{ row }">
                <ElTag v-if="row.status === 'PENDING_PAY' && row.pay_deadline_at" size="small" type="warning" effect="plain">
                  {{ formatDateTime(row.pay_deadline_at) }} 前{{ row.pay_channel === 'TRANSFER' ? '转账' : '付款' }}
                </ElTag>
                <ElTag v-if="row.failed_lines" size="small" type="danger" effect="plain">{{ row.failed_lines }} 项未成功</ElTag>
                <ElTag v-if="row.refunded_cents" size="small" type="info" effect="plain">已退 {{ formatCents(row.refunded_cents) }}</ElTag>
              </template>
            </ElTableColumn>
          </ElTable>
          <div v-if="total > 20" class="mk-pager">
            <ElPagination layout="total, prev, pager, next" :total="total" :page-size="20" :current-page="page" @current-change="onPage" />
          </div>
        </ElTabPane>

        <ElTabPane v-if="features.on('coupon') || coupons.length" name="coupons" label="我的优惠券">
          <div class="mk-toolbar">
            <ElSelect v-model="couponStatus" clearable placeholder="全部" class="w-140px" @change="loadCoupons">
              <ElOption v-for="(label, k) in COUPON_STATUS" :key="k" :value="k" :label="label" />
            </ElSelect>
            <ElButton link type="primary" @click="router.push({ name: 'app-market_home' as never })">去领券</ElButton>
          </div>
          <ElSkeleton v-if="couponLoading" :rows="4" animated />
          <ElEmpty v-else-if="!coupons.length" description="没有优惠券" />
          <div v-else class="mko__coupons">
            <div v-for="c in coupons" :key="c.coupon_no" class="mko__coupon" :class="{ off: c.status !== 'UNUSED' }">
              <b>{{ c.status === 'USED' && c.off_cents ? `减 ${formatCents(c.off_cents)}` : couponValueText(c.rules) }}</b>
              <div>
                <span>{{ c.name }}</span>
                <small>{{ couponThresholdText(c.rules) }} · {{ c.valid_to ? `${formatDate(c.valid_to)} 到期` : '长期有效' }} · {{ COUPON_STATUS[c.status] ?? c.status }}</small>
              </div>
            </div>
          </div>
        </ElTabPane>
      </ElTabs>
    </section>

    <OrderDrawer :order-no="drawerNo" @close="closeDrawer" @changed="load" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mko {
  &__coupons {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
    gap: 10px;
  }

  &__coupon {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 12px 16px;
    border-radius: 10px;
    border: 1px dashed var(--el-color-danger-light-5);
    background: var(--el-color-danger-light-9);

    b {
      font-size: 16px;
      color: var(--el-color-danger);
    }

    div {
      display: flex;
      flex-direction: column;
      font-size: 13px;
    }

    small {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }

    &.off {
      filter: grayscale(1);
      opacity: 0.6;
    }
  }
}
</style>
