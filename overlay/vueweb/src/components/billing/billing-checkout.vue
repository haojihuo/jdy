<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElDialog, ElMessage, ElSkeleton, ElSwitch } from 'element-plus';
import {
  createBillingOrder,
  createBillingQuote,
  createBillingRecharge,
  fetchBillingChannels,
  fetchBillingOrder,
  fetchBillingWallet,
  payBillingOrder,
  startMarketOrderTransfer,
} from '@/service/api/billing';
import BillingBankTransfer from './billing-bank-transfer.vue';
import { quoteServiceExpiry } from './billing-quote';
import BillingOnlinePay from './billing-online-pay.vue';
import BillingPayMethods from './billing-pay-methods.vue';
import {
  CHANNEL_NAMES,
  CYCLE_NAMES,
  NO_CHANNEL_TEXT,
  ORDER_TYPE,
  type PayMethodOption,
  billingErrorCode,
  billingErrorData,
  billingErrorText,
  centsNumber,
  formatCents,
  formatDate,
  formatDateTime,
  resolveChannels,
} from './billing-format';

/**
 * 收银台：报价确认 → 下单 → 支付。
 *
 * - 传 quoteRequest：先 POST /quote 显示金额明细（升级会列出折算抵扣），用户点「提交订单」才 POST /orders；
 * - 传 orderNo：订单列表里「去支付」，直接到支付步骤。
 *
 * 支付方式（契约 §5.3 订单只能余额支付，D9 渠道）：
 *   余额支付 —— 可选是否先用赠送金（默认用），够了直接付；不够就提示差额，引导对公转账充值；
 *   对公转账 —— 按差额（余额够时按订单金额）生成充值单，显示收款账户、上传回单；平台入账后回到订单用余额完成支付；
 *     应用市场订单例外：转账单按订单全额关联到这张订单，订单保留期延长到对公转账的期限，入账后自动付掉；
 *   微信 / 支付宝 —— 平台开通后才出现：扫码把差额充进钱包，到账后回到本页用余额完成支付。
 * 没开通的付款方式不显示（每次打开都向后端重新取一遍）。
 * 金额全部以服务端返回为准，前端只做展示。
 */
defineOptions({ name: 'BillingCheckout' });

const props = defineProps<{
  modelValue: boolean;
  quoteRequest?: Api.Billing.QuoteRequest | null;
  orderNo?: string | null;
  channels?: Api.Billing.ChannelInfo[] | null;
}>();

const emit = defineEmits<{
  'update:modelValue': [v: boolean];
  paid: [order: Api.Billing.Order];
  /** 订单已创建（还没付），列表需要刷新 */
  ordered: [order: Api.Billing.Order];
}>();

const visible = computed({
  get: () => props.modelValue,
  set: (v: boolean) => emit('update:modelValue', v),
});

const loading = ref(false);
const loadError = ref('');
const quote = ref<Api.Billing.Quote | null>(null);
const order = ref<Api.Billing.Order | null>(null);
const wallet = ref<Api.Billing.WalletBalance | null>(null);
const step = ref<'confirm' | 'pay' | 'transfer' | 'done'>('confirm');
const method = ref<string>('BALANCE');
const useGift = ref(true);
const submitting = ref(false);
const transfer = ref<Api.Billing.Recharge | null>(null);
const payError = ref('');
const channelList = ref<Api.Billing.ChannelInfo[] | null>(props.channels ?? null);

watch(
  () => props.modelValue,
  (v) => {
    if (v) init();
  },
  { immediate: true },
);

async function init() {
  quote.value = null;
  order.value = null;
  transfer.value = null;
  payError.value = '';
  loadError.value = '';
  method.value = 'BALANCE';
  useGift.value = true;
  loading.value = true;
  fetchBillingChannels()
    .then((list) => {
      channelList.value = list;
    })
    .catch(() => undefined);
  try {
    if (props.orderNo) {
      const [o, w] = await Promise.all([fetchBillingOrder(props.orderNo), fetchBillingWallet()]);
      order.value = o;
      wallet.value = w;
      step.value = 'pay';
    } else if (props.quoteRequest) {
      quote.value = await createBillingQuote(props.quoteRequest);
      step.value = 'confirm';
      fetchBillingWallet()
        .then((w) => {
          wallet.value = w;
        })
        .catch(() => undefined);
    }
  } catch (e) {
    loadError.value = billingErrorText(e, '报价获取失败，请稍后重试');
  } finally {
    loading.value = false;
  }
}

const amount = computed(() => order.value?.amount_cents ?? quote.value?.amount_cents ?? 0);
const lines = computed(() => order.value?.lines ?? quote.value?.lines ?? []);
/** 订阅 / 资源包到期日：在 breakdown 里（E06 P1-1）；顶层 expires_at 是报价本身的有效期，不能拿来显示 */
const serviceExpiry = computed(() => quoteServiceExpiry(quote.value));
const title = computed(() => {
  const src = order.value ?? quote.value;
  if (!src) return '';
  const t = src.title || `${ORDER_TYPE[String(src.type)] ?? ''} ${src.sku_code ?? ''}`.trim();
  return src.cycle ? `${t}（${CYCLE_NAMES[src.cycle] ?? src.cycle}）` : t;
});

const cash = computed(() => wallet.value?.cash_cents ?? 0);
const gift = computed(() => wallet.value?.gift_cents ?? 0);
const available = computed(() => cash.value + (useGift.value ? gift.value : 0));
const shortage = computed(() => Math.max(0, amount.value - available.value));
/** 应用市场的订单：对公转账和订单绑在一起（product/15 MH1） */
const marketOrder = computed(() => order.value?.category === 'MARKET');
const freeOrder = computed(() => amount.value <= 0);

const channelOptions = computed(() => resolveChannels(channelList.value));

const methodOptions = computed<PayMethodOption[]>(() => [
  {
    code: 'BALANCE',
    name: '余额支付',
    desc: '使用企业钱包余额，支付后立即生效',
    enabled: true,
    extra: wallet.value ? `可用 ${formatCents(available.value)}` : undefined,
  },
  ...channelOptions.value.map((c) =>
    c.code === 'BANK_TRANSFER' ? { ...c, desc: marketOrder.value ? '按订单金额转账并上传回单，平台审核入账后自动付款' : '先转账充值到钱包，平台审核入账后用余额完成支付' } : c,
  ),
]);

/** 余额不够时告诉客户下一步怎么办：只提真的能用的方式 */
const shortageHint = computed(() => {
  const names = channelOptions.value.map((c) => `「${c.name}」`);
  if (!names.length) return NO_CHANNEL_TEXT;
  if (names.length === 1 && channelOptions.value[0].code === 'BANK_TRANSFER') {
    return marketOrder.value ? '可选择「对公转账」，按订单金额转账，到账后自动付款。' : '可选择「对公转账」先充值，到账后回到「订单与账单」继续支付。';
  }
  return `可选择${names.join('、')}先充值，到账后用余额支付。`;
});

/** 扫码付款到账：刷新余额，回到支付步骤由客户确认付款 */
async function onRecharged() {
  wallet.value = await fetchBillingWallet().catch(() => wallet.value);
  method.value = 'BALANCE';
  step.value = 'pay';
  ElMessage.success('已到账，请确认支付');
}

/** 报价过期 / 订阅变了（billing 回这两个码）时自动重新报价一次（复核 P2-20） */
const QUOTE_RETRY_CODES = ['QUOTE_EXPIRED', 'QUOTE_STALE'];

function quoteExpired(q: Api.Billing.Quote): boolean {
  if (!q.expires_at) return false;
  const t = Date.parse(q.expires_at.trim().replace(' ', 'T'));
  // 留 5 秒余量：快到期的报价提交过去也会被拒
  return Number.isFinite(t) && t <= Date.now() + 5000;
}

/** 重新报价。金额变了回 true：不能拿新金额直接下单，要让用户再确认一次 */
async function requote(): Promise<boolean> {
  if (!props.quoteRequest) return false;
  const before = quote.value?.amount_cents;
  quote.value = await createBillingQuote(props.quoteRequest);
  if (before !== undefined && quote.value.amount_cents !== before) {
    ElMessage.warning('报价已过期，已重新报价，金额有变化，请确认后再提交订单');
    return true;
  }
  return false;
}

async function submitOrder() {
  if (!quote.value) return;
  submitting.value = true;
  try {
    // 停在确认页太久、报价已过期：先自动重新报价
    if (props.quoteRequest && quoteExpired(quote.value) && (await requote())) return;
    try {
      order.value = await createBillingOrder(quote.value.quote_id);
    } catch (e) {
      // 服务端说报价过期 / 已失效：自动重新报价一次再下单（只重试一次，不循环）
      if (!props.quoteRequest || !QUOTE_RETRY_CODES.includes(billingErrorCode(e))) throw e;
      if (await requote()) return;
      order.value = await createBillingOrder(quote.value.quote_id);
    }
    emit('ordered', order.value);
    step.value = 'pay';
  } catch (e) {
    ElMessage.error(billingErrorText(e, '下单失败，请稍后重试'));
  } finally {
    submitting.value = false;
  }
}

async function pay() {
  if (!order.value) return;
  payError.value = '';
  if (method.value === 'BALANCE') {
    if (shortage.value > 0 && !freeOrder.value) {
      payError.value = `余额不足，还差 ${formatCents(shortage.value)}`;
      return;
    }
    submitting.value = true;
    try {
      const paid = await payBillingOrder(order.value.order_no, useGift.value);
      order.value = paid ?? order.value;
      step.value = 'done';
      emit('paid', order.value);
    } catch (e) {
      if (billingErrorCode(e) === 'INSUFFICIENT_BALANCE') {
        const d = billingErrorData<{ need_cents?: number; balance_cents?: number }>(e);
        payError.value = `余额不足：需要 ${formatCents(d?.need_cents ?? amount.value)}，可用 ${formatCents(d?.balance_cents ?? available.value)}`;
        fetchBillingWallet()
          .then((w) => {
            wallet.value = w;
          })
          .catch(() => undefined);
      } else {
        payError.value = billingErrorText(e, '支付失败，请稍后重试');
      }
    } finally {
      submitting.value = false;
    }
    return;
  }
  // 对公转账 / 在线渠道：先充值到钱包
  submitting.value = true;
  try {
    if (marketOrder.value && method.value === 'BANK_TRANSFER') {
      transfer.value = await startMarketOrderTransfer(order.value.order_no);
      step.value = 'transfer';
      emit('ordered', order.value); // 付款期限变了，外面的列表 / 详情要刷新
      // 取回延长后的期限；取不到不影响转账
      order.value = await fetchBillingOrder(order.value.order_no).catch(() => order.value);
      return;
    }
    // 充值最少 1 元
    const need = Math.max(100, shortage.value > 0 ? shortage.value : amount.value);
    transfer.value = await createBillingRecharge(need, method.value as Api.Billing.PayChannel);
    step.value = 'transfer';
  } catch (e) {
    if (billingErrorCode(e) === 'CHANNEL_NOT_ENABLED') {
      channelList.value = (channelList.value ?? []).filter((c) => String(c.code).toUpperCase() !== method.value);
      method.value = 'BALANCE';
    }
    payError.value = billingErrorText(e, '付款单创建失败，请稍后重试');
  } finally {
    submitting.value = false;
  }
}

const dialogTitle = computed(() => {
  if (step.value === 'confirm') return '确认订单';
  if (step.value === 'transfer') return CHANNEL_NAMES[String(transfer.value?.channel ?? '')] ?? '对公转账';
  if (step.value === 'done') return '支付成功';
  return '收银台';
});
</script>

<template>
  <ElDialog v-model="visible" :title="dialogTitle" width="560px" align-center destroy-on-close :close-on-click-modal="false">
    <ElSkeleton v-if="loading" :rows="5" animated />
    <div v-else-if="loadError" class="co-error">
      <p>{{ loadError }}</p>
      <ElButton type="primary" @click="init">重试</ElButton>
    </div>

    <template v-else>
      <!-- 订单摘要（各步骤共用） -->
      <section v-if="step !== 'done'" class="co-summary">
        <div class="co-summary__title">
          <strong>{{ title }}</strong>
          <small v-if="order">订单号 {{ order.order_no }}</small>
        </div>
        <ul v-if="lines.length" class="co-lines">
          <li v-for="(l, i) in lines" :key="i">
            <span>{{ l.label }}<em v-if="l.note">{{ l.note }}</em></span>
            <b :class="{ 'is-minus': l.amount_cents < 0 }">{{ formatCents(l.amount_cents) }}</b>
          </li>
        </ul>
        <ul v-else-if="quote?.credit_cents" class="co-lines">
          <li><span>原价</span><b>{{ formatCents(quote.original_cents ?? amount + quote.credit_cents) }}</b></li>
          <li><span>剩余天数折算抵扣</span><b class="is-minus">{{ formatCents(-quote.credit_cents) }}</b></li>
        </ul>
        <div class="co-total">
          <span>应付金额</span>
          <strong><em>¥</em>{{ centsNumber(amount) }}</strong>
        </div>
        <p v-if="quote?.effective_at && step === 'confirm'" class="co-note">
          生效时间：{{ formatDate(quote.effective_at) }}{{ serviceExpiry ? `，到期日 ${formatDate(serviceExpiry)}` : '' }}
        </p>
        <p v-if="quote?.note && step === 'confirm'" class="co-note">{{ quote.note }}</p>
        <p v-if="order?.pay_expires_at && step === 'pay'" class="co-note">请在 {{ formatDateTime(order.pay_expires_at) }} 前完成支付，超时订单自动关闭。{{ marketOrder ? '选对公转账的，生成转账单后会延长期限。' : '' }}</p>
      </section>

      <!-- 支付 -->
      <section v-if="step === 'pay'" class="co-pay">
        <div class="co-label">支付方式</div>
        <BillingPayMethods v-model="method" :options="methodOptions" />
        <div v-if="method === 'BALANCE' && wallet" class="co-balance">
          <div>
            现金 <b>{{ formatCents(cash) }}</b>
            <span class="co-dot" />
            赠送金 <b>{{ formatCents(gift) }}</b>
          </div>
          <label class="co-gift">
            <ElSwitch v-model="useGift" size="small" :disabled="gift <= 0" />
            优先使用赠送金
          </label>
        </div>
        <p v-if="method === 'BALANCE' && shortage > 0 && !freeOrder" class="co-short">
          余额还差 {{ formatCents(shortage) }}，{{ shortageHint }}
        </p>
        <p v-if="payError" class="co-short">{{ payError }}</p>
      </section>

      <section v-else-if="step === 'transfer' && transfer">
        <BillingOnlinePay v-if="transfer.channel !== 'BANK_TRANSFER' && transfer.channel" :recharge="transfer" @paid="onRecharged" />
        <BillingBankTransfer v-else :recharge="transfer" />
        <p v-if="marketOrder && transfer.channel === 'BANK_TRANSFER'" class="co-note">
          订单 {{ order?.order_no }} 已保留{{ order?.pay_expires_at ? `到 ${formatDateTime(order.pay_expires_at)}` : '' }}，请在这之前转账并上传回单。平台审核入账后自动付款开通，不用再点支付。
        </p>
        <p v-else class="co-note">订单 {{ order?.order_no }} 已保留，充值到账后在「订单与账单」里点「去支付」，用余额完成支付即可。</p>
      </section>

      <section v-else-if="step === 'done'" class="co-done">
        <div class="co-done__icon">✓</div>
        <h3>支付成功，已生效</h3>
        <p>{{ title }} · {{ formatCents(order?.paid_cents ?? amount) }}</p>
      </section>
    </template>

    <template #footer>
      <template v-if="!loading && !loadError">
        <template v-if="step === 'confirm'">
          <ElButton @click="visible = false">再想想</ElButton>
          <ElButton type="primary" :loading="submitting" @click="submitOrder">提交订单</ElButton>
        </template>
        <template v-else-if="step === 'pay'">
          <ElButton @click="visible = false">稍后支付</ElButton>
          <ElButton type="primary" :loading="submitting" :disabled="method === 'BALANCE' && shortage > 0 && !freeOrder" @click="pay">
            {{ method === 'BALANCE' ? `确认支付 ${formatCents(amount)}` : method === 'BANK_TRANSFER' ? '生成转账单' : '去扫码付款' }}
          </ElButton>
        </template>
        <ElButton v-else type="primary" @click="visible = false">完成</ElButton>
      </template>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.co-error {
  padding: 24px 0;
  text-align: center;
  color: var(--el-text-color-secondary);
}

.co-summary {
  padding: 16px 18px;
  border-radius: 12px;
  background: var(--el-fill-color-lighter);

  &__title {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;

    strong {
      font-size: 15px;
      color: var(--el-text-color-primary);
    }

    small {
      color: var(--el-text-color-secondary);
      font-size: 12px;
    }
  }
}

.co-lines {
  margin: 12px 0 0;
  padding: 0;
  list-style: none;

  li {
    display: flex;
    justify-content: space-between;
    padding: 4px 0;
    font-size: 13px;
    color: var(--el-text-color-regular);

    em {
      margin-left: 6px;
      color: var(--el-text-color-secondary);
      font-style: normal;
      font-size: 12px;
    }

    b {
      font-weight: 500;
      font-variant-numeric: tabular-nums;
    }

    .is-minus {
      color: var(--el-color-success);
    }
  }
}

.co-total {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px dashed var(--el-border-color);
  font-size: 13px;
  color: var(--el-text-color-secondary);

  strong {
    color: var(--el-color-danger);
    font-size: 24px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;

    em {
      margin-right: 2px;
      font-size: 14px;
      font-style: normal;
    }
  }
}

.co-note {
  margin: 8px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.co-pay {
  margin-top: 18px;
}

.co-label {
  margin-bottom: 10px;
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.co-balance {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-top: 10px;
  padding: 8px 12px;
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
  font-size: 13px;
  color: var(--el-text-color-secondary);

  b {
    color: var(--el-text-color-primary);
    font-variant-numeric: tabular-nums;
  }
}

.co-dot {
  display: inline-block;
  width: 3px;
  height: 3px;
  margin: 0 8px;
  border-radius: 50%;
  background: var(--el-text-color-placeholder);
  vertical-align: middle;
}

.co-gift {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  cursor: pointer;
}

.co-short {
  margin: 10px 0 0;
  font-size: 13px;
  color: var(--el-color-danger);
}

.co-done {
  padding: 16px 0 8px;
  text-align: center;

  &__icon {
    display: grid;
    place-items: center;
    width: 56px;
    height: 56px;
    margin: 0 auto 12px;
    border-radius: 50%;
    background: var(--el-color-success-light-9);
    color: var(--el-color-success);
    font-size: 28px;
    font-weight: 700;
  }

  h3 {
    margin: 0 0 6px;
    font-size: 17px;
  }

  p {
    margin: 0;
    color: var(--el-text-color-secondary);
  }
}
</style>
