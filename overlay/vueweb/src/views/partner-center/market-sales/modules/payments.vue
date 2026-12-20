<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElEmpty, ElPagination, ElTable, ElTableColumn } from 'element-plus';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { STATEMENT_KINDS, handleSellerError, labelOf, sellerErrorText } from '@/components/market-seller';
import { fetchStatements } from '@/service/api/market-settlement';

/**
 * 付款记录：已付款的结算单（平台线下对公转账，录了银行流水号）。抵销部分（转预存款 / 补保证金）单独列出，不是现金付款。
 */
defineOptions({ name: 'MarketPayments' });

const page = ref(1);
const pageSize = 20;
const loading = ref(false);
const rows = ref<Api.MarketSettlement.Statement[]>([]);
const total = ref(0);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const d = await fetchStatements({ status: 'PAID', page: page.value, page_size: pageSize });
    rows.value = d.items;
    total.value = d.total;
  } catch (e) {
    error.value = sellerErrorText(e, '付款记录加载失败');
    handleSellerError(e, '付款记录加载失败', { silent: true });
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div>
    <ElTable v-loading="loading" :data="rows" size="small">
      <ElTableColumn label="结算单" min-width="160">
        <template #default="{ row }">
          <span class="ms-mono">{{ row.statement_no }}</span>
          <div class="ms-sub">{{ row.cycle_code }} · {{ labelOf(STATEMENT_KINDS, row.statement_kind) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="应付" width="120" align="right">
        <template #default="{ row }">{{ formatCents(row.payable_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="抵销（转预存款 / 保证金）" width="170" align="right">
        <template #default="{ row }">{{ formatCents(row.wallet_offset_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="付款金额" width="120" align="right">
        <template #default="{ row }"><b class="pp-money">{{ formatCents(row.paid_cents) }}</b></template>
      </ElTableColumn>
      <ElTableColumn label="付款时间" width="150">
        <template #default="{ row }">{{ formatDateTime(row.paid_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="银行流水号" min-width="160">
        <template #default="{ row }"><span class="ms-mono">{{ row.bank_serial_no || '—' }}</span></template>
      </ElTableColumn>
      <template #empty><ElEmpty :description="error || '还没有付款记录'" :image-size="64" /></template>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="page" :page-size="pageSize" :total="total" layout="total, prev, pager, next" @current-change="load" />
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;
</style>
