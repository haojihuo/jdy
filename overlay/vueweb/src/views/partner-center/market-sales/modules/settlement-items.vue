<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElButton, ElEmpty, ElInput, ElOption, ElPagination, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import { formatCents, formatDate } from '@/components/billing/billing-format';
import { SETTLE_ITEM_STATUS, SETTLE_ITEM_TYPES, SellerStatusTag, handleSellerError, isFeatureOff, labelOf, optionsOf, sellerErrorText } from '@/components/market-seller';
import { fetchSettlementItems } from '@/service/api/market-settlement';

/**
 * 结算明细 = 待结算货款的逐条来源（MH /billing/partner/settlement-items）。
 * 每条可追溯到市场订单行（order_no / line_no）与定价快照；基数 − 佣金 = 到手（amount_cents）。
 * 状态：售后期内 → 待出单 → 已出单 → 已结算；售后冻结 / 异议 / 作废见 SETTLE_ITEM_STATUS。
 */
defineOptions({ name: 'MarketSettlementItems' });

const query = reactive({ status: '', order_no: '' });
const page = ref(1);
const pageSize = 20;
const loading = ref(false);
const rows = ref<Api.MarketSettlement.Item[]>([]);
const total = ref(0);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const d = await fetchSettlementItems({ page: page.value, page_size: pageSize, status: query.status || undefined, order_no: query.order_no || undefined });
    rows.value = d.items;
    total.value = d.total;
  } catch (e) {
    rows.value = [];
    error.value = isFeatureOff(e).off ? '结算服务暂未开放' : sellerErrorText(e, '结算明细加载失败');
    if (!isFeatureOff(e).off) handleSellerError(e, '结算明细加载失败', { silent: true });
  } finally {
    loading.value = false;
  }
}

function search() {
  page.value = 1;
  load();
}

const pct = (bp: number) => `${(bp / 100).toFixed(bp % 100 ? 2 : 0)}%`;

onMounted(load);
</script>

<template>
  <div>
    <div class="ms-toolbar">
      <ElSelect v-model="query.status" placeholder="全部状态" clearable @change="search">
        <ElOption v-for="o in optionsOf(SETTLE_ITEM_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElInput v-model="query.order_no" placeholder="订单号" clearable :prefix-icon="Search" @keyup.enter="search" @clear="search" />
      <ElButton type="primary" @click="search">查询</ElButton>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small">
      <ElTableColumn label="明细号" min-width="150">
        <template #default="{ row }">
          <span class="ms-mono">{{ row.item_no }}</span>
          <div class="ms-sub">
            {{ labelOf(SETTLE_ITEM_TYPES, row.item_type) }}
            <ElTag v-if="row.retention_flag" size="small" type="warning">留存</ElTag>
            <span v-if="row.milestone_no">· 里程碑 {{ row.milestone_no }}</span>
          </div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="关联订单行" min-width="160">
        <template #default="{ row }">
          <span class="ms-mono">{{ row.market_order_no || row.order_no || '—' }}</span>
          <span v-if="row.line_no" class="ms-sub"> #{{ row.line_no }}</span>
          <div v-if="row.bundle_id" class="ms-sub">组合 {{ row.bundle_id }}{{ row.share_bp ? ` · 分成 ${pct(row.share_bp)}` : '' }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="结算基数" width="110" align="right">
        <template #default="{ row }"><span class="pp-money">{{ formatCents(row.basis_cents) }}</span></template>
      </ElTableColumn>
      <ElTableColumn label="佣金" width="130" align="right">
        <template #default="{ row }">
          <span class="pp-money">{{ formatCents(row.commission_cents) }}</span>
          <div class="ms-sub">{{ pct(row.commission_bp) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="到手" width="120" align="right">
        <template #default="{ row }"><b class="pp-money">{{ formatCents(row.amount_cents) }}</b></template>
      </ElTableColumn>
      <ElTableColumn label="可结算日" width="110">
        <template #default="{ row }">{{ formatDate(row.settle_due_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="120">
        <template #default="{ row }">
          <SellerStatusTag :map="SETTLE_ITEM_STATUS" :value="row.status" />
          <div v-if="row.dispute_reason" class="ms-sub">{{ row.dispute_reason }}</div>
        </template>
      </ElTableColumn>
      <template #empty><ElEmpty :description="error || '还没有结算明细：订单履约完成后生成'" :image-size="64" /></template>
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
