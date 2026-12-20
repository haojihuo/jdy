<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElButton, ElEmpty, ElInput, ElOption, ElPagination, ElSelect, ElTable, ElTableColumn } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { ORDER_STATUS, SellerFeatureOff, SellerStatusTag, featureName, handleSellerError, isFeatureOff, optionsOf } from '@/components/market-seller';
import { fetchPartnerSale, fetchPartnerSales } from '@/service/api/market-partner';

/**
 * 销售订单（MA /market/partner/sales，按订单行）。买家脱敏：只显示行业、规模、地区，不显示企业名与成员（05 §6.4）。
 * 展开行再取 /sales/{no} 看同一订单里属于本伙伴的全部行。
 */
defineOptions({ name: 'MarketSalesOrders' });

const query = reactive({ q: '', status: '' });
const page = ref(1);
const perPage = 20;
const loading = ref(false);
const rows = ref<Api.MarketPartner.SaleLine[]>([]);
const total = ref(0);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const details = reactive<Record<string, Api.MarketPartner.SaleLine[] | 'loading'>>({});

async function load() {
  loading.value = true;
  try {
    const d = await fetchPartnerSales({ page: page.value, per_page: perPage, order_no: query.q || undefined, status: query.status || undefined });
    rows.value = d.items;
    total.value = d.total;
    off.value = { off: false };
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '销售订单加载失败');
  } finally {
    loading.value = false;
  }
}

async function onExpand(row: Api.MarketPartner.SaleLine) {
  if (details[row.order_no]) return;
  details[row.order_no] = 'loading';
  try {
    details[row.order_no] = (await fetchPartnerSale(row.order_no)).lines ?? [];
  } catch (e) {
    delete details[row.order_no];
    handleSellerError(e, '订单明细加载失败');
  }
}

function buyer(row: Api.MarketPartner.SaleLine) {
  return [row.buyer_industry, row.buyer_scale, row.buyer_region].filter(Boolean).join(' · ') || (row.buyer_ref ? `买家 ${row.buyer_ref}` : '—');
}

const FULFILL_TYPE: Record<string, string> = { INSTALL: '安装', ENTITLE: '开通授权', SERVICE: '服务', SITE_ITEM: '官网素材' };
/** 一张订单可能有多行，行号一起才唯一 */
const rowKey = (row: Api.MarketPartner.SaleLine) => `${row.order_no}#${row.line_no}`;

function search() {
  page.value = 1;
  load();
}

onMounted(load);
</script>

<template>
  <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '销售订单'" :not-ready="off.notReady" @retry="load" />
  <div v-else>
    <div class="ms-toolbar">
      <ElInput v-model="query.q" placeholder="市场订单号" clearable :prefix-icon="Search" @keyup.enter="search" @clear="search" />
      <ElSelect v-model="query.status" placeholder="全部状态" clearable @change="search">
        <ElOption v-for="o in optionsOf(ORDER_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElButton type="primary" @click="search">查询</ElButton>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" :row-key="rowKey" @expand-change="onExpand">
      <ElTableColumn type="expand">
        <template #default="{ row }">
          <div class="so-detail">
            <span v-if="details[row.order_no] === 'loading'" class="ms-sub">加载中…</span>
            <ElTable v-else :data="(details[row.order_no] as any[]) || []" size="small" border>
              <ElTableColumn label="行" prop="line_no" width="60" />
              <ElTableColumn label="商品" prop="product_title" min-width="160" />
              <ElTableColumn label="规格" prop="sku_name" min-width="120" />
              <ElTableColumn label="数量" prop="qty" width="70" />
              <ElTableColumn label="分摊金额" width="120">
                <template #default="{ row: l }">{{ formatCents(l.amount_cents ?? l.alloc_cents) }}</template>
              </ElTableColumn>
              <ElTableColumn label="履约" width="100">
                <template #default="{ row: l }">{{ FULFILL_TYPE[String(l.fulfill_type)] ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="110">
                <template #default="{ row: l }"><SellerStatusTag :map="ORDER_STATUS" :value="l.status" /></template>
              </ElTableColumn>
            </ElTable>
          </div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="市场订单号" min-width="170">
        <template #default="{ row }"><span class="ms-mono">{{ row.order_no }}</span> <span class="ms-sub">#{{ row.line_no }}</span></template>
      </ElTableColumn>
      <ElTableColumn label="商品" min-width="180">
        <template #default="{ row }">
          {{ row.product_title || `商品 ${row.product_id}` }}
          <div v-if="row.sku_name" class="ms-sub">{{ row.sku_name }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="买家（脱敏）" min-width="160">
        <template #default="{ row }">{{ buyer(row) }}</template>
      </ElTableColumn>
      <ElTableColumn label="金额" width="120" align="right">
        <template #default="{ row }"><span class="pp-money">{{ formatCents(row.amount_cents ?? row.alloc_cents) }}</span></template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="110">
        <template #default="{ row }"><SellerStatusTag :map="ORDER_STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="付款 / 交付" min-width="150">
        <template #default="{ row }">
          <div>{{ formatDateTime(row.paid_at) }}</div>
          <div class="ms-sub">{{ row.delivered_at ? `交付 ${formatDateTime(row.delivered_at)}` : '' }}</div>
        </template>
      </ElTableColumn>
      <template #empty><ElEmpty description="还没有销售订单" :image-size="64" /></template>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="page" :page-size="perPage" :total="total" layout="total, prev, pager, next" @current-change="load" />
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.so-detail {
  padding: 4px 16px 8px 48px;
}
</style>
