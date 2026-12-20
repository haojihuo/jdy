<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import QRCode from 'qrcode';
import { ElButton, ElIcon } from 'element-plus';
import { CircleCheckFilled } from '@element-plus/icons-vue';
import { fetchBillingRecharge } from '@/service/api/billing';
import { CHANNEL_NAMES, billingErrorText, formatCents, formatDateTime } from './billing-format';

/**
 * 微信支付 / 支付宝扫码付款（product/32 C1）：显示收款码，每 3 秒查一次到账。
 * 到账只认后端返回的 SUCCESS；关掉页面也不影响，后端会自己核对入账。
 */
defineOptions({ name: 'BillingOnlinePay' });

const props = defineProps<{ recharge: Api.Billing.Recharge }>();
const emit = defineEmits<{ paid: [recharge: Api.Billing.Recharge] }>();

const current = ref<Api.Billing.Recharge>(props.recharge);
const qr = ref('');
const error = ref('');
const checking = ref(false);
let timer: number | undefined;
let alive = true;

const name = computed(() => CHANNEL_NAMES[String(current.value.channel)] ?? '在线付款');
const app = computed(() => (current.value.channel === 'ALIPAY' ? '支付宝' : current.value.channel === 'HUIFU' ? '微信、支付宝或云闪付' : '微信'));
/** H4 汇付扫码支付：收款码里是汇付收银台的 https 链接，在手机上打开付款单时可以直接点开付款 */
const openUrl = computed(() => {
  const t = current.value.pay?.qr_text ?? '';
  return current.value.channel === 'HUIFU' && /^https:\/\/[^\s"'<>]+$/.test(t) ? t : '';
});
const status = computed(() => String(current.value.status).toUpperCase());

async function draw() {
  const text = current.value.pay?.qr_text;
  if (!text) {
    qr.value = '';
    return;
  }
  try {
    qr.value = await QRCode.toDataURL(text, { width: 220, margin: 1, errorCorrectionLevel: 'M' });
  } catch {
    error.value = '收款码显示失败，请关闭后重新发起';
  }
}

function stop() {
  window.clearTimeout(timer);
  timer = undefined;
}

function schedule() {
  stop();
  if (alive && status.value === 'PENDING') timer = window.setTimeout(() => check(false), 3000);
}

async function check(manual: boolean) {
  if (checking.value) return;
  checking.value = true;
  if (manual) error.value = '';
  try {
    const before = current.value.pay?.qr_text;
    const next = await fetchBillingRecharge(current.value.recharge_no);
    if (!alive) return;
    current.value = { ...current.value, ...next };
    if (status.value === 'SUCCESS') emit('paid', current.value);
    else if (current.value.pay?.qr_text !== before) await draw();
    else if (manual && status.value === 'PENDING') error.value = '还没有查到付款。刚付完的话请等几秒再查，不要重复付款。';
  } catch (e) {
    if (manual) error.value = billingErrorText(e, '暂时查不到结果，请稍后再试');
  } finally {
    checking.value = false;
    schedule();
  }
}

watch(
  () => props.recharge,
  (r) => {
    current.value = r;
    draw();
    // 从充值记录里打开的单先查一次，拿到收款码和最新状态
    if (status.value === 'PENDING' && !r.pay?.qr_text) check(false);
    else schedule();
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  alive = false;
  stop();
});
</script>

<template>
  <div class="op" data-test="online-pay">
    <template v-if="status === 'SUCCESS'">
      <ElIcon class="op__ok"><CircleCheckFilled /></ElIcon>
      <h3>付款成功，已到账</h3>
      <p>{{ formatCents(current.amount_cents) }} 已充进企业钱包。</p>
    </template>
    <template v-else-if="status !== 'PENDING'">
      <h3>这张付款单已关闭</h3>
      <p>没有付款的话，请关闭后重新发起。如果已经付过钱，系统会自动核对入账，不用重复付款。</p>
    </template>
    <template v-else>
      <div class="op__amount">{{ formatCents(current.amount_cents) }}</div>
      <img v-if="qr" :src="qr" width="220" height="220" :alt="`${name}收款码`" class="op__qr" />
      <div v-else class="op__qr is-empty">{{ checking ? '正在取收款码…' : '收款码已失效，请关闭后重新发起' }}</div>
      <p>请用{{ app }}扫一扫付款，付完这里会自动更新。</p>
      <a v-if="openUrl" :href="openUrl" target="_blank" rel="noopener noreferrer" class="op__link" data-test="online-pay-open">用这台设备付款：打开付款页</a>
      <p v-if="current.pay?.expires_at" class="op__muted">请在 {{ formatDateTime(current.pay.expires_at) }} 前付款</p>
      <ElButton :loading="checking" @click="check(true)">我已付款，查一下</ElButton>
    </template>
    <p v-if="error" class="op__err">{{ error }}</p>
    <p class="op__muted">单号 {{ current.recharge_no }}</p>
  </div>
</template>

<style scoped lang="scss">
.op {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  padding: 8px 0;
  text-align: center;

  h3,
  p {
    margin: 0;
  }
}

.op__amount {
  font-size: 26px;
  font-weight: 700;
}

.op__ok {
  font-size: 44px;
  color: var(--el-color-success);
}

.op__qr {
  width: 220px;
  height: 220px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;

  &.is-empty {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    color: var(--el-text-color-secondary);
  }
}

.op__muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.op__err {
  color: var(--el-color-danger);
}

.op__link {
  font-size: 13px;
  color: var(--el-color-primary);
}
</style>
