<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElInput, ElInputNumber, ElMessage, ElMessageBox, ElRadioButton, ElRadioGroup, ElTable, ElTableColumn } from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { REFUND_STATUS, SellerStatusTag, handleSellerError } from '@/components/market-seller';
import { approveMarketRefund, fetchMarketRefunds, rejectMarketRefund } from '@/service/api/market-settlement';
import { aftersaleText } from '@/components/market/market-dict';

/**
 * 市场退款审批（MH3 market_refunds）。
 * 售后单人退款（无理由、伙伴同意、超时视同同意、平台仲裁）和安装失败 48h 自动退款都停在这里待平台另一人审核（总控已定，不放行）；
 * 先行赔付已在 market 双人审过，billing 直接执行，不会出现在待审里。
 * 退款按支付构成原路退：现金回现金、钱包回原钱包、赠送金回赠送金；审批人 ≠ 发起人（409 DUAL_REVIEW_REQUIRED）；驳回必须写原因。
 */
defineOptions({ name: 'SettlementRefundsTab' });

const loading = ref(false);
const rows = ref<Api.MarketSettlement.MarketRefund[]>([]);
const q = reactive({ status: 'PENDING', order_no: '', company_id: undefined as number | undefined });

const REASON_KINDS: Record<string, string> = { AFTERSALE: '售后', COMPENSATION: '先行赔付', AUTO: '安装失败自动退' };

async function load() {
  loading.value = true;
  try {
    rows.value = await fetchMarketRefunds({
      status: q.status || undefined,
      order_no: q.order_no.trim() || undefined,
      company_id: q.company_id || undefined,
    });
  } catch (e) {
    handleSellerError(e, '加载退款失败');
  } finally {
    loading.value = false;
  }
}

async function approve(r: Api.MarketSettlement.MarketRefund) {
  try {
    const { value } = await ElMessageBox.prompt(
      `批准退款 ${formatCents(r.amount_cents)}（现金 ${formatCents(r.to.cash_cents)} / 赠送金 ${formatCents(r.to.gift_cents)} / 钱包 ${formatCents(r.to.typed_cents)}）？批准后立即按付款时的组成退回企业账户：现金回现金余额、赠送金回赠送金、钱包回原钱包，不会退到银行卡、微信或支付宝。`,
      '批准退款',
      { inputPlaceholder: '审批意见（可选）', confirmButtonText: '批准退款' },
    );
    await approveMarketRefund(r.refund_no, value || undefined);
    ElMessage.success('已批准退款');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '批准失败');
  }
}

async function reject(r: Api.MarketSettlement.MarketRefund) {
  try {
    const { value } = await ElMessageBox.prompt('驳回原因（会回到市场售后单，买家与服务商可见）', '驳回退款', {
      inputValidator: (v) => (v && v.trim() ? true : '必须写原因'),
      confirmButtonText: '驳回',
      type: 'warning',
    });
    await rejectMarketRefund(r.refund_no, value.trim());
    ElMessage.success('已驳回');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '驳回失败');
  }
}

onMounted(load);
defineExpose({ load });
</script>

<template>
  <div>
    <ElAlert
      type="warning"
      :closable="false"
      show-icon
      class="mb-12px"
      title="售后退款、安装失败自动退款要在这里由另一位平台管理员审核一次才执行；自己发起的不能自己批。"
    />
    <div class="ms-toolbar">
      <ElRadioGroup v-model="q.status" size="small" @change="load">
        <ElRadioButton value="PENDING">待审批</ElRadioButton>
        <ElRadioButton value="REFUNDED">已退款</ElRadioButton>
        <ElRadioButton value="REJECTED">已驳回</ElRadioButton>
        <ElRadioButton value="">全部</ElRadioButton>
      </ElRadioGroup>
      <ElInput v-model="q.order_no" placeholder="订单号 / 市场单号" clearable @keyup.enter="load" />
      <ElInputNumber v-model="q.company_id" :min="1" :controls="false" placeholder="企业 id" />
      <ElButton type="primary" :icon="Search" @click="load">查询</ElButton>
      <span class="ms-toolbar__grow" />
      <ElButton :icon="Refresh" :loading="loading" @click="load" />
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有退款" :image-size="60" /></template>
      <ElTableColumn label="退款单号" prop="refund_no" min-width="150" />
      <ElTableColumn label="订单" min-width="160">
        <template #default="{ row }">
          {{ row.market_order_no ?? row.order_no }}
          <div class="ms-sub">billing {{ row.order_no }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="企业" prop="company_id" width="70" />
      <ElTableColumn label="来源" width="120">
        <template #default="{ row }">
          {{ REASON_KINDS[row.reason_kind ?? ''] ?? row.reason_kind ?? '—' }}
          <div v-if="row.after_sale_no" class="ms-sub">{{ row.after_sale_no }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="金额" width="110" align="right">
        <template #default="{ row }"><b class="pp-money">{{ formatCents(row.amount_cents) }}</b></template>
      </ElTableColumn>
      <ElTableColumn label="原路构成" min-width="170">
        <template #default="{ row }">
          <span class="ms-sub">
            现金 {{ formatCents(row.to.cash_cents) }} · 赠送 {{ formatCents(row.to.gift_cents) }}
            <template v-if="row.to.typed_cents"> · {{ row.to.wallet_code ?? '钱包' }} {{ formatCents(row.to.typed_cents) }}</template>
          </span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="行" min-width="120">
        <template #default="{ row }">
          <span class="ms-sub">{{ (row.lines ?? []).map((l: any) => `行${l.line_no}:${formatCents(l.amount_cents)}`).join('，') || '—' }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="订单已退 / 实付" width="150">
        <template #default="{ row }">
          <span class="ms-sub">{{ formatCents(row.refunded_cents) }} / {{ formatCents(row.order_amount_cents) }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="原因" min-width="140" show-overflow-tooltip>
        <template #default="{ row }">{{ aftersaleText(row.reason) || '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="发起" width="150">
        <template #default="{ row }">
          {{ Number(row.initiator_id) > 0 ? row.initiator_id : '系统自动发起' }}
          <div class="ms-sub">{{ formatDateTime(row.created_at) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="90">
        <template #default="{ row }"><SellerStatusTag :map="REFUND_STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="审批" width="130" fixed="right">
        <template #default="{ row }">
          <template v-if="row.status === 'PENDING'">
            <ElButton link type="primary" @click="approve(row)">批准</ElButton>
            <ElButton link type="danger" @click="reject(row)">驳回</ElButton>
          </template>
          <span v-else class="ms-sub">{{ row.review_note || (row.approver_id ? `审批人 ${row.approver_id}` : '—') }}</span>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.ms-toolbar .el-input-number {
  width: 120px;
}
</style>
