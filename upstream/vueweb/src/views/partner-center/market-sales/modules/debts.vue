<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElEmpty, ElTable, ElTableColumn } from 'element-plus';
import { formatCents, formatDate } from '@/components/billing/billing-format';
import { DEBT_STAGE, STATEMENT_STATUS, SellerStatusTag, handleSellerError, sellerErrorText } from '@/components/market-seller';
import { fetchPartnerDebts, fetchStatements } from '@/service/api/market-settlement';

/**
 * 应付平台款（M2 §5.5）：退款冲回形成的欠款。追偿顺序：抵后续结算单（最长 2 期）→ 扣保证金（平台双人）→
 * 出「应付平台款」反向结算单，伙伴对公付款（宽限 15 天）→ 逾期打欠费标记（停新上架、组合暂停、名录下架），可转违约账单。
 * 这是「货款返还」，不是罚款；违约账单在「伙伴钱包」页（P1）。
 */
defineOptions({ name: 'MarketDebts' });

const router = useRouter();
const loading = ref(false);
const debts = ref<Api.MarketSettlement.Debt[]>([]);
const receivables = ref<Api.MarketSettlement.Statement[]>([]);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [d, r] = await Promise.all([fetchPartnerDebts(), fetchStatements({ status: 'RECEIVABLE_ISSUED', page_size: 50 })]);
    debts.value = d;
    receivables.value = r.items;
  } catch (e) {
    error.value = sellerErrorText(e, '应付平台款加载失败');
    handleSellerError(e, '应付平台款加载失败', { silent: true });
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div v-loading="loading" class="debts">
    <ElAlert
      type="info"
      :closable="false"
      show-icon
      title="应付平台款来自售后退款冲回：先自动抵后续结算单；仍不足才扣保证金或出「应付平台款」单，逾期会限制上架。违约账单请到「伙伴钱包」查看。"
    >
      <ElButton link type="primary" @click="router.push('/partner-center/wallets')">去伙伴钱包</ElButton>
    </ElAlert>

    <template v-if="receivables.length">
      <div class="ms-section-title">待付的应付平台款单</div>
      <ElTable :data="receivables" size="small" border>
        <ElTableColumn label="单号" prop="statement_no" min-width="160" />
        <ElTableColumn label="金额" width="130" align="right">
          <template #default="{ row }"><b class="pp-money">{{ formatCents(Math.abs(row.payable_cents)) }}</b></template>
        </ElTableColumn>
        <ElTableColumn label="付款截止" width="120">
          <template #default="{ row }">{{ formatDate(row.due_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="140">
          <template #default="{ row }"><SellerStatusTag :map="STATEMENT_STATUS" :value="row.status" /></template>
        </ElTableColumn>
        <ElTableColumn label="说明" min-width="200">
          <template #default>
            <span class="ms-sub">请按单号对公转账到平台收款账户，平台确认收款后结清。</span>
          </template>
        </ElTableColumn>
      </ElTable>
    </template>

    <div class="ms-section-title">欠款明细</div>
    <ElTable :data="debts" size="small">
      <ElTableColumn label="欠款号" prop="debt_no" min-width="150" />
      <ElTableColumn label="来源" width="100">
        <template #default="{ row }">{{ row.source === 'REFUND' ? '退款冲回' : row.source === 'PENALTY' ? '处罚' : row.source }}</template>
      </ElTableColumn>
      <ElTableColumn label="金额" width="110" align="right">
        <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="已追回" width="110" align="right">
        <template #default="{ row }">{{ formatCents(row.recovered_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="剩余" width="110" align="right">
        <template #default="{ row }"><b class="pp-money" :class="{ 'debts__bad': row.stage === 'OVERDUE' }">{{ formatCents(row.remaining_cents) }}</b></template>
      </ElTableColumn>
      <ElTableColumn label="阶段" width="140">
        <template #default="{ row }">
          <SellerStatusTag :map="DEBT_STAGE" :value="row.stage" />
          <div class="ms-sub">已抵 {{ row.netting_cycles }} 期</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="截止 / 逾期" width="140">
        <template #default="{ row }">
          <div>{{ formatDate(row.due_at) }}</div>
          <div v-if="row.overdue_at" class="debts__bad">逾期 {{ formatDate(row.overdue_at) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="产生时间" width="110">
        <template #default="{ row }">{{ formatDate(row.created_at) }}</template>
      </ElTableColumn>
      <template #empty><ElEmpty :description="error || '没有应付平台款'" :image-size="64" /></template>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.debts__bad {
  color: var(--el-color-danger);
}
</style>
