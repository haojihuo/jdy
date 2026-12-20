<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDatePicker,
  ElInput,
  ElMessage,
  ElOption,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import type { AdminLine, AdminRankRow, AdminSummary } from '@/service/api/distribution';
import { ORDER_STATUS, distributionApi, distributionErrorText, fmtTime, yuan } from '@/service/api/distribution';

/**
 * Q5 · 平台「分销报表」（只读；契约 product/29 J6、§1 Q5）。数据来自 market-service（Q4）：
 * 汇总（订单数、成交额、预估分销佣金、退款）、分销人 / 商品排行、订单行明细（下单时的比例快照）。
 * 资金一律以 billing 佣金明细为准（类型 DISTRIBUTION，平台「推广佣金」页可查）；这里不提供任何改动入口。
 */
defineOptions({ name: 'PlatformDistributionReport' });

function monthStart(): string {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`;
}
function today(): string {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

const range = ref<[string, string]>([monthStart(), today()]);
const summary = ref<AdminSummary | null>(null);
const rankBy = ref<'distributor' | 'product'>('distributor');
const rank = ref<AdminRankRow[]>([]);
const lines = ref<AdminLine[]>([]);
const total = ref(0);
const q = reactive({ q: '', status: '', page: 1, per_page: 20 });
const loading = ref(false);
const demo = ref(false);

const span = computed(() => ({ from: range.value?.[0], to: range.value?.[1] }));

async function loadSummary(): Promise<void> {
  const api = await distributionApi();
  const [s, r] = await Promise.all([api.adminSummary(span.value), api.adminRank({ by: rankBy.value, ...span.value })]);
  summary.value = s;
  rank.value = r.items;
  demo.value = Boolean(s.demo || r.demo);
}

async function loadLines(): Promise<void> {
  const r = await (await distributionApi()).adminLines({ ...span.value, ...q });
  lines.value = r.items;
  total.value = r.total;
  demo.value = demo.value || Boolean(r.demo);
}

async function loadAll(): Promise<void> {
  loading.value = true;
  try {
    await Promise.all([loadSummary(), loadLines()]);
  } catch (e) {
    ElMessage.error(distributionErrorText(e, '报表加载失败'));
  } finally {
    loading.value = false;
  }
}

async function reloadRank(): Promise<void> {
  try {
    rank.value = (await (await distributionApi()).adminRank({ by: rankBy.value, ...span.value })).items;
  } catch (e) {
    ElMessage.error(distributionErrorText(e, '排行加载失败'));
  }
}

function search(): void {
  q.page = 1;
  loadLines().catch((e) => ElMessage.error(distributionErrorText(e, '明细加载失败')));
}

const cards = computed(() => {
  const s = summary.value;
  if (!s) return [];
  return [
    { label: '分销订单', value: String(s.orders) },
    { label: '成交额', value: yuan(s.gmv_cents) },
    { label: '预估分销佣金', value: yuan(s.commission_cents) },
    { label: '退款金额', value: yuan(s.void_cents) },
    { label: '活跃分销人', value: String(s.distributors) },
    { label: '涉及商品', value: String(s.sellers) },
  ];
});

onMounted(loadAll);
</script>

<template>
  <div class="dr-page">
    <div class="head">
      <div>
        <h2>分销报表</h2>
        <p class="sub">服务商商品分销（主题 / 区块 / 官网建设服务）的成交与佣金，只读。资金以「推广佣金」里类型为「商品分销」的明细为准。</p>
      </div>
      <div class="actions">
        <ElDatePicker v-model="range" type="daterange" value-format="YYYY-MM-DD" range-separator="至" :clearable="false" @change="loadAll" />
        <ElButton :icon="Refresh" @click="loadAll">刷新</ElButton>
      </div>
    </div>
    <ElAlert v-if="demo" class="mb" type="info" :closable="false" show-icon title="分销接口还在上线中，下面是演示数据" />

    <div v-loading="loading" class="cards">
      <ElCard v-for="c in cards" :key="c.label" shadow="never" class="card">
        <div class="label">{{ c.label }}</div>
        <div class="value">{{ c.value }}</div>
      </ElCard>
    </div>

    <div class="grid">
      <ElCard shadow="never" class="rank">
        <template #header>
          <div class="card-head">
            <span>排行</span>
            <ElRadioGroup v-model="rankBy" size="small" @change="reloadRank">
              <ElRadioButton value="distributor">分销人</ElRadioButton>
              <ElRadioButton value="product">商品</ElRadioButton>
            </ElRadioGroup>
          </div>
        </template>
        <ElTable :data="rank" size="small" empty-text="暂无数据">
          <ElTableColumn type="index" width="44" />
          <ElTableColumn label="名称" prop="name" min-width="120" />
          <ElTableColumn label="订单" prop="orders" width="70" />
          <ElTableColumn label="佣金" width="100">
            <template #default="{ row }">{{ yuan(row.commission_cents) }}</template>
          </ElTableColumn>
        </ElTable>
      </ElCard>

      <ElCard shadow="never" class="lines">
        <template #header>
          <div class="card-head">
            <span>订单行明细</span>
          </div>
        </template>
        <ElTable :data="lines" size="small" empty-text="暂无分销订单">
          <ElTableColumn label="订单号" prop="order_no" width="160" />
          <ElTableColumn label="商品" prop="product_title" min-width="140" />
          <ElTableColumn label="卖家" prop="seller_name" min-width="110" />
          <ElTableColumn label="分销人" prop="distributor_name" min-width="110" />
          <ElTableColumn label="实付" width="100">
            <template #default="{ row }">{{ yuan(row.amount_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="比例" width="70">
            <template #default="{ row }">{{ row.rate_percent }}%</template>
          </ElTableColumn>
          <ElTableColumn label="佣金" width="100">
            <template #default="{ row }">{{ yuan(row.commission_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="100">
            <template #default="{ row }">
              <ElTag size="small" :type="ORDER_STATUS[row.status as keyof typeof ORDER_STATUS].type">{{ ORDER_STATUS[row.status as keyof typeof ORDER_STATUS].text }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="时间" width="140">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="total > q.per_page"
          v-model:current-page="q.page"
          class="pager"
          layout="prev, pager, next, total"
          :page-size="q.per_page"
          :total="total"
          @current-change="loadLines"
        />
      </ElCard>
    </div>
  </div>
</template>

<style scoped>
.dr-page {
  padding: 16px;
}
.head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.head h2 {
  margin: 0;
  font-size: 18px;
}
.sub {
  margin: 4px 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.actions {
  display: flex;
  gap: 8px;
}
.mb {
  margin-bottom: 12px;
}
.cards {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
  gap: 12px;
  margin-bottom: 16px;
}
.card .label {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.card .value {
  font-size: 22px;
  font-weight: 600;
  margin-top: 4px;
}
.grid {
  display: grid;
  grid-template-columns: 340px 1fr;
  gap: 12px;
}
.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.filters {
  display: flex;
  gap: 6px;
}
.pager {
  margin-top: 12px;
  justify-content: flex-end;
}
@media (max-width: 1100px) {
  .grid {
    grid-template-columns: 1fr;
  }
}
</style>
