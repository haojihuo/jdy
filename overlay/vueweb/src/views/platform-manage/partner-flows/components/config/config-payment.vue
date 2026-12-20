<script setup lang="ts">
import { computed, inject } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElCheckboxGroup, ElForm, ElFormItem, ElInput, ElInputNumber, ElOption, ElRadioButton, ElRadioGroup, ElSelect, ElSwitch } from 'element-plus';
import { Delete, Plus } from '@element-plus/icons-vue';
import { DEFAULT_WALLET_TYPES, DESIGNER_KEY, variablesFor } from '../model';

/**
 * 「缴费」节点配置（P2 §3.3 payment、§4.4、§4.11；契约 Z2：伙伴套餐价格存 partner-service）。
 * 金额来源：固定值 / 取档位价格 / 取变量（如审核人核定金额）；保证金、预存款必须选入账钱包类型（V8）。
 * 节点只下单不碰钱：进入节点时 partner-service 调 billing 建 PARTNER_FEE 订单，企业用收银台支付。
 */
defineOptions({ name: 'PartnerConfigPayment' });

const props = defineProps<{ node: Api.PartnerFlow.GraphNode }>();
const ctx = inject(DESIGNER_KEY)!;
const ro = computed(() => ctx.readonly.value);
const c = computed(() => props.node.config);

const walletTypes = computed(() => (ctx.options.walletTypes.length ? ctx.options.walletTypes : DEFAULT_WALLET_TYPES));
/** 引擎的费用项是数组 items[]（一笔订单多行）；面板逐项编辑 */
if (!Array.isArray(c.value.items) || !c.value.items.length) c.value.items = [newItem()];
if (!c.value.fee_source) c.value.fee_source = 'auto';
// B 的支付方式码是 TRANSFER（PaymentService）；旧草稿存的 BANK_TRANSFER 读入时改过来（R3 P2）
if (Array.isArray(c.value.pay_channels) && c.value.pay_channels.includes('BANK_TRANSFER')) {
  c.value.pay_channels = [...new Set(c.value.pay_channels.map((x: string) => (x === 'BANK_TRANSFER' ? 'TRANSFER' : x)))];
}
function newItem(kind = 'annual_fee') {
  return { fee_kind: kind, name: '', amount: { source: 'plan', cents: 0, var: '', unit: kind }, wallet_type: null };
}
function addItem() {
  c.value.items = [...c.value.items, newItem('deposit')];
}
const needWallet = (it: { fee_kind: string }) => it.fee_kind === 'deposit' || it.fee_kind === 'prepay';
const amountVars = computed(() => variablesFor(ctx.graph, props.node.id).filter((v) => v.value_type === 'int' || v.value_type === 'decimal'));
/** 预存款「只存不出」：不能配「退回企业余额」（V8） */
const walletNoRefund = computed(() =>
  (c.value.items ?? []).some((it: { wallet_type?: string | null }) => {
    const w = walletTypes.value.find((x) => String(x.id) === String(it.wallet_type));
    return Boolean(w?.extra && (w.extra as Record<string, unknown>).withdrawable === false);
  }),
);
</script>

<template>
  <ElForm label-position="top" size="small" :disabled="ro">
    <ElFormItem label="收费来源">
      <ElRadioGroup v-model="c.fee_source">
        <ElRadioButton value="auto">身份订单（默认）</ElRadioButton>
        <ElRadioButton value="custom">按下面的费用项自建</ElRadioButton>
      </ElRadioGroup>
    </ElFormItem>
    <ElAlert
      v-if="(c.fee_source ?? 'auto') !== 'custom'"
      type="info"
      :closable="false"
      show-icon
      class="mb-8px"
      title="入驻 / 加身份 / 续费 / 升级用合作伙伴中心建的身份订单（按套餐定价），驳回或撤回时原单退款；其他用途或无身份时按下面的费用项自建订单。"
    />
    <div v-for="(it, i) in c.items" :key="i" class="pcp-card">
      <div class="pcp-head">
        <ElSelect v-model="it.fee_kind" class="flex-1">
          <ElOption value="annual_fee" label="年费（平台收入）" />
          <ElOption value="deposit" label="保证金（进伙伴保证金钱包）" />
          <ElOption value="prepay" label="预存款（进伙伴预存款钱包）" />
          <ElOption value="onboarding_fee" label="入驻费（平台收入）" />
          <ElOption value="other" label="其他" />
        </ElSelect>
        <ElButton v-if="!ro && c.items.length > 1" link type="danger" :icon="Delete" @click="c.items.splice(i, 1)" />
      </div>
      <ElFormItem label="企业端显示名称（可空）">
        <ElInput v-model="it.name" placeholder="如：认证服务商年费" />
      </ElFormItem>
      <ElFormItem label="金额来源">
        <ElRadioGroup v-model="it.amount.source">
          <ElRadioButton value="plan">取档位价格</ElRadioButton>
          <ElRadioButton value="fixed">固定金额</ElRadioButton>
          <ElRadioButton value="var">取变量</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem v-if="it.amount.source === 'plan'" label="取档位的哪一项">
        <ElSelect v-model="it.amount.unit">
          <ElOption value="annual_fee" label="年费" />
          <ElOption value="deposit" label="保证金" />
          <ElOption value="prepay" label="预存款" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem v-else-if="it.amount.source === 'fixed'" label="金额（元）">
        <ElInputNumber
          :model-value="(Number(it.amount.cents) || 0) / 100"
          :min="0"
          :precision="2"
          :step="100"
          controls-position="right"
          class="w-200px"
          @update:model-value="(v: number | undefined) => (it.amount.cents = Math.round((v ?? 0) * 100))"
        />
      </ElFormItem>
      <ElFormItem v-else label="金额变量（单位：分）">
        <ElSelect v-model="it.amount.var" filterable placeholder="如审核人核定金额">
          <ElOption v-for="v in amountVars" :key="v.key" :value="v.key" :label="`${v.group ?? ''} ${v.name}`" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem v-if="needWallet(it)" label="入账钱包类型" required>
        <ElSelect v-model="it.wallet_type" placeholder="保证金 / 预存款">
          <ElOption v-for="w in walletTypes" :key="w.id" :value="w.id" :label="w.name" />
        </ElSelect>
      </ElFormItem>
    </div>
    <ElButton v-if="!ro" :icon="Plus" class="mb-12px w-full" @click="addItem">添加费用项（同一笔订单分行入账）</ElButton>
    <ElFormItem label="允许的支付方式">
      <ElCheckboxGroup v-model="c.pay_channels">
        <ElCheckbox value="BALANCE">余额</ElCheckbox>
        <ElCheckbox value="TRANSFER">对公转账</ElCheckbox>
      </ElCheckboxGroup>
    </ElFormItem>
    <ElFormItem label="允许使用赠送金">
      <ElSwitch v-model="c.allow_gift" />
    </ElFormItem>
    <ElFormItem label="支付期限（小时，超时关闭订单并走「超时未付」出口；对公转账审核中不超时）">
      <ElInputNumber v-model="c.expire_hours" :min="1" :max="720" controls-position="right" />
    </ElFormItem>
    <ElFormItem label="流程失败 / 撤回 / 终止时的退款策略">
      <ElSelect v-model="c.refund_policy">
        <ElOption value="to_cash" label="自动退回（一律退到企业余额，契约 Z4）" :disabled="walletNoRefund" />
        <ElOption value="manual" label="进入人工退款审核" />
        <ElOption value="none" label="不退" />
      </ElSelect>
    </ElFormItem>
    <ElAlert type="info" :closable="false" show-icon title="退回后再次进入本节点：已付够不重复收，不够只收差额，多付的差额在流程结束时按退款策略处理。" />
  </ElForm>
</template>

<style scoped>
.pcp-card {
  padding: 8px;
  margin-bottom: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.pcp-head {
  display: flex;
  gap: 6px;
  align-items: center;
  margin-bottom: 8px;
}
</style>
