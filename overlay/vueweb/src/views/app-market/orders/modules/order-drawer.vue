<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElDialog, ElDivider, ElDrawer, ElMessage, ElMessageBox, ElSkeleton, ElTag, ElTimeline, ElTimelineItem } from 'element-plus';
import BillingCheckout from '@/components/billing/billing-checkout.vue';
import { cancelMarketOrder, fetchMarketOrder, payMarketOrder, retryMarketInstall } from '@/service/api/market';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { lineStatusMeta, orderStatusMeta, productTypeMeta } from '@/components/market/market-dict';
import { formatCents, formatDateTime, priceText } from '@/components/market/market-utils';
import { handleMarketError } from '@/components/market/use-market-error';
import TaskProgress from '../../modules/task-progress.vue';

/**
 * 订单详情抽屉：状态、逐行履约（安装中可看进度；安装失败行显示原因、自动重试 / 自动退款时间，可以直接重试）、金额（财务）、日志；
 * 动作：去付款（billing 收银台）、取消、申请售后、去安装 / 查看授权。
 */
defineOptions({ name: 'MarketOrderDrawer' });

const props = defineProps<{ orderNo: string | null }>();
const emit = defineEmits<{ close: []; changed: [] }>();

const router = useRouter();
const loading = ref(false);
const order = ref<Api.Market.Order | null>(null);
const cashierNo = ref<string | null>(null);
const cashierOpen = ref(false);
const paying = ref(false);
const taskId = ref('');
const retrying = ref(0);

const open = computed({
  get: () => props.orderNo !== null,
  set: (v) => {
    if (!v) emit('close');
  },
});

async function load(no: string) {
  loading.value = true;
  try {
    order.value = await fetchMarketOrder(no);
  } catch (e) {
    order.value = null;
    handleMarketError(e, '订单加载失败');
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.orderNo,
  (no) => {
    if (no) load(no);
  },
  { immediate: true },
);

const lines = computed(() => order.value?.lines ?? []);
const finance = computed(() => order.value?.pay_cents !== undefined);
const canPay = computed(() => order.value?.status === 'PENDING_PAY');
const canAfterSale = computed(() => ['PAID', 'FULFILLING', 'PARTIAL', 'DELIVERED', 'COMPLETED'].includes(order.value?.status ?? ''));
const failedLines = computed(() => lines.value.filter((l) => l.status === 'INSTALL_FAILED'));

async function pay() {
  if (!order.value) return;
  paying.value = true;
  try {
    const c = await payMarketOrder(order.value.order_no);
    cashierNo.value = c.billing_order_no;
    cashierOpen.value = true;
  } catch (e) {
    handleMarketError(e, '拉起收银台失败');
  } finally {
    paying.value = false;
  }
}

/** 选了对公转账：期限变了，刷新 */
function onOrdered() {
  if (order.value) load(order.value.order_no);
  emit('changed');
}

async function retryInstall(l: Api.Market.OrderLine) {
  if (!order.value) return;
  retrying.value = l.line_no;
  try {
    const res = await retryMarketInstall(order.value.order_no, l.line_no);
    if (res.status === 'INSTALL_FAILED') ElMessage.warning('这次还是没有成功，原因见下面的说明');
    else ElMessage.success(l.install?.stage === 'open' ? '已开通' : '已重新开始安装');
  } catch (e) {
    handleMarketError(e, '重试失败');
  } finally {
    retrying.value = 0;
    await load(order.value.order_no);
    emit('changed');
  }
}

async function onPaid() {
  cashierOpen.value = false;
  ElMessage.success('付款成功，正在开通');
  if (order.value) await load(order.value.order_no);
  emit('changed');
}

async function cancel() {
  if (!order.value) return;
  const ok = await ElMessageBox.confirm('取消后订单关闭，用了的优惠券会退回。', '取消订单', { type: 'warning', confirmButtonText: '取消订单', cancelButtonText: '再想想' })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  try {
    await cancelMarketOrder(order.value.order_no);
    ElMessage.success('订单已取消');
    await load(order.value.order_no);
    emit('changed');
  } catch (e) {
    handleMarketError(e, '取消失败');
    // 没取消成：可能刚付款、或支付那边还不让关，刷新成实际状态
    if (order.value) load(order.value.order_no);
  }
}

function afterSale(lineNo?: number) {
  if (!order.value) return;
  router.push({ name: 'app-market_after-sales' as never, query: { order: order.value.order_no, ...(lineNo ? { line: String(lineNo) } : {}) } });
}

function toLicense(id: number) {
  router.push({ name: 'app-market_my-apps' as never, query: { license: String(id) } });
}

function toInstall(id: number) {
  router.push({ name: 'app-market_install' as never, query: { license: String(id) } });
}
</script>

<template>
  <ElDrawer v-model="open" :title="order?.title ?? '订单详情'" size="620px" append-to-body>
    <ElSkeleton v-if="loading" :rows="8" animated />
    <template v-else-if="order">
      <div class="mkod__status">
        <MarketStatusTag :meta="orderStatusMeta(order.status)" size="default" />
        <span class="mk-muted">{{ order.order_no }} · {{ formatDateTime(order.created_at) }}</span>
      </div>
      <ElAlert v-if="canPay && order.pay_deadline_at" type="warning" :closable="false" show-icon :title="order.pay_channel === 'TRANSFER' ? `已选对公转账：请在 ${formatDateTime(order.pay_deadline_at)} 前转账并上传回单，超时自动关闭；到账后自动开通` : `请在 ${formatDateTime(order.pay_deadline_at)} 前付款，超时自动关闭`" class="mb-12px" />
      <ElAlert v-if="order.status === 'TRANSFER_REVIEW'" type="info" :closable="false" show-icon title="对公转账核对中，到账确认后自动开通" class="mb-12px" />
      <ElAlert v-if="order.status === 'CLOSED' && order.close_reason" type="info" :closable="false" :title="`已关闭：${order.close_reason}`" class="mb-12px" />
      <ElAlert v-if="failedLines.length" type="error" :closable="false" show-icon class="mb-12px">
        <template #title>
          {{ failedLines.length }} 项没有开通或安装成功，原因见下面的商品；其他商品不受影响。可以点「重试」，或到「我的应用」调整后重装；如果是应用本身的问题，可以申请「安装失败」全额退款，平台审核后退到企业余额。
        </template>
      </ElAlert>

      <div class="mkod__actions">
        <ElButton v-if="canPay && finance" type="primary" :loading="paying" @click="pay">去付款</ElButton>
        <ElButton v-if="canPay" @click="cancel">取消订单</ElButton>
        <ElButton v-if="canAfterSale" @click="afterSale()">申请售后</ElButton>
      </div>

      <ElDivider content-position="left">商品</ElDivider>
      <div v-for="l in lines" :key="l.line_no" class="mkod__line" :class="{ 'is-child': l.bundle_product_id && !l.is_core }">
        <div class="mkod__line-main">
          <ElTag size="small" :type="productTypeMeta(l.product_type).tone" effect="light">{{ productTypeMeta(l.product_type).label }}</ElTag>
          <b>{{ l.title }}</b>
          <small v-if="l.qty > 1" class="mk-muted">× {{ l.qty }}</small>
          <span class="mkod__spacer" />
          <MarketStatusTag :meta="l.install?.stage === 'open' ? { ...lineStatusMeta(l.status), label: '开通失败' } : lineStatusMeta(l.status)" />
        </div>
        <div class="mkod__line-sub">
          <span v-if="l.pay_cents !== undefined" class="mk-muted">实付 {{ priceText(l.pay_cents) }}</span>
          <span v-if="l.refunded_cents" class="mk-muted">已退 {{ formatCents(l.refunded_cents) }}</span>
          <ElTag v-if="l.aftersale_open" size="small" type="warning" effect="plain">售后中</ElTag>
          <span class="mkod__spacer" />
          <ElButton v-if="l.task_id && ['INSTALLING', 'INSTALL_FAILED'].includes(l.status)" link size="small" @click="taskId = l.task_id ?? ''">看进度</ElButton>
          <ElButton v-if="l.license_id && l.status === 'TO_INSTALL' && !l.aftersale_open" link type="primary" size="small" @click="toInstall(l.license_id)">去安装</ElButton>
          <ElButton v-if="l.license_id" link size="small" @click="toLicense(l.license_id)">查看授权</ElButton>
          <ElButton v-if="canAfterSale && !l.aftersale_open && !['REFUNDED', 'CLOSED'].includes(l.status)" link size="small" @click="afterSale(l.line_no)">
            售后
          </ElButton>
        </div>
        <div v-if="l.install" class="mkod__fail">
          <p>
            {{ l.install.reason }}
            <template v-if="l.install.next_retry_at">系统会在 {{ formatDateTime(l.install.next_retry_at) }} 自动重试。</template>
            <template v-else-if="l.install.auto_refund_at">{{ formatDateTime(l.install.auto_refund_at) }} 前没成功，会自动申请退款。</template>
          </p>
          <ElButton v-if="l.install.can_retry" type="primary" plain size="small" :loading="retrying === l.line_no" @click="retryInstall(l)">{{ l.install.stage === 'open' ? '重试开通' : '重试安装' }}</ElButton>
        </div>
      </div>

      <template v-if="finance">
        <ElDivider content-position="left">金额</ElDivider>
        <dl class="mk-kv">
          <dt>商品总价</dt>
          <dd>{{ formatCents(order.list_cents ?? 0) }}</dd>
          <dt>优惠</dt>
          <dd>-{{ formatCents((order.discount_cents ?? 0) + (order.owned_deduct_cents ?? 0) + (order.coupon_cents ?? 0)) }}</dd>
          <dt>应付</dt>
          <dd><b>{{ priceText(order.pay_cents ?? 0) }}</b></dd>
          <template v-if="order.paid_cents">
            <dt>已付</dt>
            <dd>{{ formatCents(order.paid_cents) }}{{ order.paid_at ? `（${formatDateTime(order.paid_at)}）` : '' }}</dd>
          </template>
          <template v-if="order.refunded_cents">
            <dt>已退款</dt>
            <dd>{{ formatCents(order.refunded_cents) }}</dd>
          </template>
        </dl>
      </template>

      <template v-if="order.logs?.length">
        <ElDivider content-position="left">记录</ElDivider>
        <ElTimeline>
          <ElTimelineItem v-for="(g, i) in order.logs" :key="i" :timestamp="formatDateTime(g.created_at)">
            <template v-if="g.line_no">第 {{ g.line_no }} 项：</template>
            {{ g.line_no ? lineStatusMeta(g.to).label : orderStatusMeta(g.to).label }}
            <span v-if="g.reason" class="mk-muted">（{{ g.reason }}）</span>
          </ElTimelineItem>
        </ElTimeline>
      </template>
    </template>

    <BillingCheckout v-if="cashierNo" v-model="cashierOpen" :order-no="cashierNo" @paid="onPaid" @ordered="onOrdered" />
    <ElDialog :model-value="Boolean(taskId)" title="安装进度" width="560px" append-to-body destroy-on-close @close="taskId = ''">
      <TaskProgress v-if="taskId" :task-id="taskId" @done="order && load(order.order_no)" />
    </ElDialog>
  </ElDrawer>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkod {
  &__status {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 12px;
  }

  &__actions {
    display: flex;
    gap: 8px;
  }

  &__line {
    padding: 10px 0;
    border-bottom: 1px solid var(--el-border-color-extra-light);

    &.is-child {
      padding-left: 18px;
    }
  }

  &__line-main,
  &__line-sub {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }

  &__line-sub {
    margin-top: 4px;
    font-size: 12px;
  }

  &__fail {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-top: 6px;
    padding: 8px 10px;
    border-radius: 6px;
    background: var(--el-color-danger-light-9);
    font-size: 12px;
    line-height: 1.6;

    p {
      margin: 0;
    }
  }

  &__spacer {
    flex: 1;
  }
}
</style>
