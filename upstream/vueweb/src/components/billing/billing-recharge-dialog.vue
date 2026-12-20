<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElDialog, ElInputNumber, ElMessage } from 'element-plus';
import { createBillingRecharge, fetchBillingChannels } from '@/service/api/billing';
import BillingBankTransfer from './billing-bank-transfer.vue';
import BillingOnlinePay from './billing-online-pay.vue';
import BillingPayMethods from './billing-pay-methods.vue';
import { CHANNEL_NAMES, type ChannelOption, NO_CHANNEL_TEXT, billingErrorCode, billingErrorText, resolveChannels, yuanToCents } from './billing-format';

/**
 * 充值：选金额 → 选渠道 → 对公转账显示收款账户 + 上传回单。
 * 微信 / 支付宝（平台开通后才出现）显示收款码，付完自动到账。
 * 已有充值单（充值记录里点「上传回单」）直接传 recharge 进来，跳过前两步。
 */
defineOptions({ name: 'BillingRechargeDialog' });

const props = defineProps<{
  modelValue: boolean;
  /** 预填金额（分），比如收银台算出来的差额 */
  presetCents?: number | null;
  /** 已有的充值单：直接显示转账信息 */
  recharge?: Api.Billing.Recharge | null;
  channels?: Api.Billing.ChannelInfo[] | null;
}>();

const emit = defineEmits<{
  'update:modelValue': [v: boolean];
  changed: [];
}>();

const PRESETS = [1000, 5000, 10000, 50000];

const visible = computed({
  get: () => props.modelValue,
  set: (v: boolean) => emit('update:modelValue', v),
});

const amountYuan = ref<number | undefined>(1000);
const channel = ref<string>('BANK_TRANSFER');
const creating = ref(false);
const created = ref<Api.Billing.Recharge | null>(null);
const channelOptions = ref<ChannelOption[]>(resolveChannels(props.channels));
const channelsLoading = ref(false);

function useChannels(list?: Api.Billing.ChannelInfo[] | null) {
  channelOptions.value = resolveChannels(list);
  if (!channelOptions.value.some((c) => c.code === channel.value)) channel.value = channelOptions.value[0]?.code ?? '';
}

async function loadChannels() {
  channelsLoading.value = true;
  try {
    useChannels(await fetchBillingChannels());
  } catch {
    // 取不到：沿用页面带进来的
  } finally {
    channelsLoading.value = false;
  }
}

watch(
  () => props.modelValue,
  (v) => {
    if (!v) return;
    created.value = props.recharge ?? null;
    useChannels(props.channels);
    if (!created.value) loadChannels();
    amountYuan.value = props.presetCents && props.presetCents > 0 ? Math.ceil(props.presetCents) / 100 : 1000;
  },
  { immediate: true },
);

const amountCents = computed(() => yuanToCents(amountYuan.value));

async function submit() {
  if (amountCents.value < 100) {
    ElMessage.warning('充值金额至少 1 元');
    return;
  }
  creating.value = true;
  try {
    created.value = await createBillingRecharge(amountCents.value, channel.value as Api.Billing.PayChannel);
    emit('changed');
  } catch (e) {
    if (billingErrorCode(e) === 'CHANNEL_NOT_ENABLED') {
      channelOptions.value = channelOptions.value.filter((c) => c.code !== channel.value);
      channel.value = channelOptions.value[0]?.code ?? '';
    }
    ElMessage.error(billingErrorText(e, '充值单创建失败，请稍后重试'));
  } finally {
    creating.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="visible" :title="created ? (CHANNEL_NAMES[created.channel] ?? '对公转账') : '充值'" width="520px" align-center destroy-on-close>
    <template v-if="!created">
      <div class="rc-label">充值金额</div>
      <div class="rc-presets">
        <button
          v-for="p in PRESETS"
          :key="p"
          type="button"
          class="rc-preset"
          :class="{ 'is-active': amountYuan === p }"
          @click="amountYuan = p"
        >
          ¥{{ p.toLocaleString('zh-CN') }}
        </button>
      </div>
      <div class="rc-custom">
        <span>自定义</span>
        <ElInputNumber v-model="amountYuan" :min="1" :max="10000000" :precision="2" :step="100" controls-position="right" />
        <span>元</span>
      </div>

      <div class="rc-label">支付方式</div>
      <BillingPayMethods v-if="channelOptions.length" v-model="channel" :options="channelOptions" />
      <p v-else class="rc-tip">{{ channelsLoading ? '正在读取可用的付款方式…' : NO_CHANNEL_TEXT }}</p>
      <p class="rc-tip">充值进入现金余额，可用于购买套餐、资源包，以及开启「余额续用」后的超额扣费。现金余额可申请退款，赠送金不退。</p>
    </template>

    <BillingBankTransfer v-else-if="created.channel === 'BANK_TRANSFER' || !created.channel" :recharge="created" @uploaded="emit('changed')" />
    <BillingOnlinePay v-else :recharge="created" @paid="emit('changed')" />

    <template #footer>
      <ElButton v-if="!created" @click="visible = false">取消</ElButton>
      <ElButton v-if="!created" type="primary" :loading="creating" :disabled="!channel" @click="submit">
        {{ channel === 'BANK_TRANSFER' || !channel ? '生成转账单' : '去扫码付款' }}
      </ElButton>
      <ElButton v-else type="primary" @click="visible = false">完成</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.rc-label {
  margin: 4px 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);

  & ~ .rc-label {
    margin-top: 20px;
  }
}

.rc-presets {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 10px;
}

.rc-preset {
  height: 44px;
  border: 1px solid var(--el-border-color);
  border-radius: 10px;
  background: var(--el-bg-color);
  color: var(--el-text-color-primary);
  font-size: 15px;
  font-weight: 600;
  cursor: pointer;
  transition:
    border-color 0.15s,
    background 0.15s;

  &:hover {
    border-color: var(--el-color-primary-light-5);
  }

  &.is-active {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
  }
}

.rc-custom {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 12px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.rc-tip {
  margin: 14px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}
</style>
