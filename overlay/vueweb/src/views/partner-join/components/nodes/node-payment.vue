<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElDescriptions, ElDescriptionsItem, ElMessage, ElResult, ElSkeleton, ElTable, ElTableColumn, ElTag } from 'element-plus';
import BillingCheckout from '@/components/billing/billing-checkout.vue';
import { fetchNodePayment, formatCents, formatTime, partnerErrorText } from '@/service/api/partner-flow';

/**
 * 「缴费」节点的固定页面（P2 §3.3 payment、§4.11）。
 *
 * partner-service 进入节点时已经在 billing 建好 PARTNER_FEE 订单（金额由服务端按发布的配置算出，前端只展示）；
 * 这里只负责把订单号交给已上线的收银台组件（余额支付 / 对公转账），然后轮询状态。
 * 支付成功后 billing 回调 partner-service 推进流程，回调可能有几秒延迟，所以付完先显示「确认中」再刷新。
 * 退回后再次进入、且已缴金额够用时，后端返回 already_paid，页面显示「已缴，无需重复缴纳」。
 */
defineOptions({ name: 'PartnerNodePayment' });

const props = defineProps<{ no: string; page: Api.PartnerFlow.NodePage }>();
const emit = defineEmits<{ done: [] }>();

const info = ref<Api.PartnerFlow.PaymentInfo | null>(props.page.payment ?? null);
const loading = ref(false);
const error = ref('');
const checkoutOpen = ref(false);
const confirming = ref(false);
let poll: ReturnType<typeof setInterval> | null = null;

const status = computed(() => String(info.value?.status ?? '').toUpperCase());
const paid = computed(() => status.value === 'PAID' || info.value?.already_paid === true);
const reviewing = computed(() => status.value === 'PENDING_REVIEW');
const closed = computed(() => ['CLOSED', 'EXPIRED', 'CANCELLED'].includes(status.value));
const unpaid = computed(() => (info.value?.amount_cents ?? 0) - (info.value?.paid_cents ?? 0));

const STATUS_TEXT: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' | 'primary' }> = {
  PENDING: { label: '待支付', type: 'warning' },
  UNPAID: { label: '待支付', type: 'warning' },
  PENDING_REVIEW: { label: '对公转账审核中', type: 'primary' },
  PAID: { label: '已支付', type: 'success' },
  CLOSED: { label: '已关闭', type: 'info' },
  EXPIRED: { label: '已超时', type: 'danger' },
  CANCELLED: { label: '已取消', type: 'info' },
};

async function load(silent = false) {
  if (!silent) loading.value = true;
  try {
    info.value = await fetchNodePayment(props.no, props.page.run_id);
    error.value = '';
    if (paid.value && confirming.value) {
      stopPoll();
      emit('done');
    }
  } catch (e) {
    if (!silent) error.value = partnerErrorText(e, '读取缴费信息失败');
  } finally {
    loading.value = false;
  }
}

function startPoll() {
  stopPoll();
  poll = setInterval(() => load(true), 5000);
}

function stopPoll() {
  if (poll) clearInterval(poll);
  poll = null;
}

function pay() {
  if (!info.value?.order_no) {
    ElMessage.warning('订单还在生成中，请稍后刷新');
    return;
  }
  checkoutOpen.value = true;
}

function onPaid() {
  checkoutOpen.value = false;
  confirming.value = true;
  ElMessage.success('支付成功，正在确认到账');
  load(true);
  startPoll();
}

onMounted(() => {
  load();
  // 对公转账审核要等平台入账，停留在页面上时每 5 秒看一次
  startPoll();
});
onBeforeUnmount(stopPoll);
</script>

<template>
  <div class="pnp">
    <p v-if="page.description" class="pnp-desc">{{ page.description }}</p>
    <ElSkeleton v-if="loading && !info" :rows="4" animated />
    <ElAlert v-else-if="error" type="error" :title="error" :closable="false" show-icon>
      <ElButton size="small" class="mt-6px" @click="load()">重试</ElButton>
    </ElAlert>

    <template v-else-if="info">
      <ElResult v-if="info.already_paid" icon="success" title="已缴，无需重复缴纳" :sub-title="`本节点已缴 ${formatCents(info.paid_cents)}`" />
      <ElResult v-else-if="paid && confirming" icon="success" title="支付成功" sub-title="正在确认到账，流程会自动进入下一步" />

      <ElDescriptions :column="2" border size="small" class="mb-12px">
        <ElDescriptionsItem label="费用">{{ info.fee_name || '伙伴费用' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="状态">
          <ElTag size="small" :type="STATUS_TEXT[status]?.type ?? 'info'">{{ STATUS_TEXT[status]?.label ?? info.status }}</ElTag>
        </ElDescriptionsItem>
        <ElDescriptionsItem label="应付">
          <b class="pnp-money">{{ formatCents(info.amount_cents) }}</b>
        </ElDescriptionsItem>
        <ElDescriptionsItem label="已付">{{ formatCents(info.paid_cents ?? 0) }}</ElDescriptionsItem>
        <ElDescriptionsItem label="订单号">{{ info.order_no || '生成中' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="支付期限">{{ formatTime(info.expires_at) }}</ElDescriptionsItem>
      </ElDescriptions>

      <ElTable v-if="info.lines?.length" :data="info.lines" size="small" border class="mb-12px">
        <ElTableColumn prop="name" label="明细" />
        <ElTableColumn label="入账" width="160">
          <template #default="{ row }">{{ row.wallet_type ? `伙伴钱包 · ${row.wallet_type}` : '平台收入' }}</template>
        </ElTableColumn>
        <ElTableColumn label="金额" width="140" align="right">
          <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
        </ElTableColumn>
      </ElTable>

      <ElAlert v-if="reviewing" type="info" :closable="false" show-icon title="对公转账回单已提交，平台入账后会自动完成支付，无需重复付款。" class="mb-12px" />
      <ElAlert v-if="closed" type="warning" :closable="false" show-icon title="订单已关闭。如需继续，请联系平台或等待流程处理。" class="mb-12px" />
      <p class="pnp-muted">保证金 / 预存款进入伙伴钱包，年费为平台收入。支付需要企业的财务权限；余额不足时可先在收银台对公转账充值。</p>

      <div v-if="page.editable && !paid && !closed" class="pnp-actions">
        <ElButton @click="load()">刷新状态</ElButton>
        <ElButton type="primary" :disabled="reviewing" @click="pay">去支付 {{ formatCents(unpaid > 0 ? unpaid : info.amount_cents) }}</ElButton>
      </div>
    </template>

    <BillingCheckout v-model="checkoutOpen" :order-no="info?.order_no ?? null" @paid="onPaid" />
  </div>
</template>

<style scoped>
.pnp-desc {
  margin: 0 0 12px;
  font-size: 13px;
  line-height: 1.6;
  white-space: pre-wrap;
}

.pnp-money {
  color: var(--el-color-danger);
  font-variant-numeric: tabular-nums;
}

.pnp-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pnp-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}
</style>
