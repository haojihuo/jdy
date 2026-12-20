<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDatePicker,
  ElEmpty,
  ElMessage,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import type { ECOption } from '@/hooks/common/echarts';
import type {
  BillingCostRow,
  BillingMeter,
  BillingReconcileResult,
  BillingRevenueReport,
  BillingUsageRankRow,
} from '@/service/api/billing-admin';
import {
  centsToYuan,
  fetchCostReport,
  fetchMeters,
  fetchReconcile,
  fetchRevenueReport,
  fetchUsageReport,
  formatCents,
  formatTime,
} from '@/service/api/billing-admin';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import ReportChart from './components/report-chart.vue';

/**
 * 平台管理 → 报表与对账（契约 §5.4 /admin/reports/*、/admin/reconcile；§6 对账规则）。
 *
 * 收入：按天 / 按月的收入、充值、退款；用量排行：某月某计量项用得最多的企业；
 * 成本毛利：成本 = 用量 × 计量项配置的单位成本（在「计量项」页改）；
 * 对账：billing:reconcile 每天 01:30 跑，不平的写告警并冻结该企业自动扣费，这里只读展示。
 * 图表用项目已有的 useEcharts（hooks/common/echarts），不额外引包。
 */
defineOptions({ name: 'PlatformManageBillingReports' });

type Tab = 'revenue' | 'usage' | 'cost' | 'reconcile';
const activeTab = ref<Tab>('revenue');
const loading = ref(false);
const meters = ref<BillingMeter[]>([]);
const meterName = (key: string) => meters.value.find((m) => m.key === key)?.name ?? key;
const meterUnit = (key: string) => meters.value.find((m) => m.key === key)?.unit ?? '';

function ymd(d: Date) {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}
function thisMonth() {
  return ymd(new Date()).slice(0, 7);
}

// ---------------- 收入 ----------------

const range = ref<[string, string]>([ymd(new Date(Date.now() - 29 * 86_400_000)), ymd(new Date())]);
const groupBy = ref<'day' | 'month'>('day');
const revenue = ref<BillingRevenueReport | null>(null);

const revenueOption = computed<ECOption>(() => {
  const series = revenue.value?.series ?? [];
  return {
    tooltip: { trigger: 'axis' },
    legend: { data: ['收入', '充值', '退款'], top: 0 },
    grid: { left: 56, right: 16, top: 36, bottom: 28 },
    xAxis: { type: 'category', data: series.map((s) => s.date) },
    yAxis: { type: 'value', name: '元' },
    series: [
      { name: '收入', type: 'bar', data: series.map((s) => centsToYuan(s.revenue_cents)), barMaxWidth: 24 },
      { name: '充值', type: 'line', smooth: true, data: series.map((s) => centsToYuan(s.recharge_cents ?? 0)) },
      { name: '退款', type: 'line', smooth: true, data: series.map((s) => centsToYuan(s.refund_cents ?? 0)) },
    ],
  };
});

async function loadRevenue() {
  revenue.value = await fetchRevenueReport({ from: range.value[0], to: range.value[1], group_by: groupBy.value });
}

// ---------------- 用量排行 ----------------

const usageMonth = ref(thisMonth());
const usageMeter = ref('ai_points');
const usageRows = ref<BillingUsageRankRow[]>([]);
const flowMeters = computed(() => meters.value.filter((m) => m.type === 'FLOW' || m.type === 'STOCK'));

const usageOption = computed<ECOption>(() => {
  const top = usageRows.value.slice(0, 15).reverse();
  return {
    tooltip: { trigger: 'axis', axisPointer: { type: 'shadow' } },
    grid: { left: 140, right: 24, top: 12, bottom: 24 },
    xAxis: { type: 'value' },
    yAxis: { type: 'category', data: top.map((r) => r.company_name || `企业 ${r.company_id}`), axisLabel: { width: 120, overflow: 'truncate' } },
    series: [{ type: 'bar', data: top.map((r) => r.qty), barMaxWidth: 18, name: meterName(usageMeter.value) }],
  };
});

async function loadUsage() {
  usageRows.value = await fetchUsageReport({ month: usageMonth.value, meter: usageMeter.value || undefined, limit: 50 });
}

// ---------------- 成本毛利 ----------------

const costMonth = ref(thisMonth());
const costRows = ref<BillingCostRow[]>([]);
const costTotals = computed(() => {
  const revenueCents = costRows.value.reduce((s, r) => s + Number(r.revenue_cents || 0), 0);
  const costCents = costRows.value.reduce((s, r) => s + Number(r.cost_cents || 0), 0);
  return { revenueCents, costCents, marginCents: revenueCents - costCents, rate: revenueCents > 0 ? (revenueCents - costCents) / revenueCents : null };
});

function rowMargin(r: BillingCostRow) {
  return r.margin_cents ?? Number(r.revenue_cents || 0) - Number(r.cost_cents || 0);
}

function marginRate(r: BillingCostRow) {
  return r.revenue_cents > 0 ? `${((rowMargin(r) / r.revenue_cents) * 100).toFixed(1)}%` : '-';
}

async function loadCost() {
  costRows.value = await fetchCostReport({ month: costMonth.value });
}

// ---------------- 对账 ----------------

const reconcileStatus = ref<string>('OPEN');
const reconcile = ref<BillingReconcileResult | null>(null);

const CHECK_LABELS: Record<string, string> = {
  WALLET_BALANCE: '钱包流水 ≠ 余额',
  ORDER_REVENUE: '已完成订单 ≠ 平台收入',
  USAGE_SETTLEMENT: '按量应付 ≠ 已扣 + 待扣',
};

async function loadReconcile() {
  reconcile.value = await fetchReconcile({ status: reconcileStatus.value || undefined });
}

// ---------------- 加载调度 ----------------

async function loadActive() {
  loading.value = true;
  try {
    if (activeTab.value === 'revenue') await loadRevenue();
    else if (activeTab.value === 'usage') await loadUsage();
    else if (activeTab.value === 'cost') await loadCost();
    else await loadReconcile();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '加载报表失败'));
  } finally {
    loading.value = false;
  }
}

watch(activeTab, () => void loadActive());

onMounted(async () => {
  try {
    meters.value = await fetchMeters();
  } catch {
    // 只影响名称显示
  }
  await loadActive();
});
</script>

<template>
  <div class="billing-admin-page">
    <ElCard class="card-wrapper" shadow="never">
      <div class="page-head">
        <div>
          <h1 class="page-title">报表与对账</h1>
          <p class="page-subtitle">收入、用量排行、成本毛利与每日对账结果。金额单位为元。</p>
        </div>
        <ElButton :icon="Refresh" :loading="loading" @click="loadActive">刷新</ElButton>
      </div>

      <ElTabs v-model="activeTab">
        <ElTabPane label="收入" name="revenue">
          <div class="toolbar">
            <ElDatePicker
              v-model="range"
              type="daterange"
              value-format="YYYY-MM-DD"
              range-separator="至"
              :clearable="false"
              @change="loadActive"
            />
            <ElRadioGroup v-model="groupBy" @change="loadActive">
              <ElRadioButton value="day">按天</ElRadioButton>
              <ElRadioButton value="month">按月</ElRadioButton>
            </ElRadioGroup>
          </div>
          <div class="stats">
            <div class="stat-card">
              <div class="stat-label">收入</div>
              <div class="stat-value">{{ formatCents(revenue?.total_cents) }}</div>
            </div>
            <div class="stat-card">
              <div class="stat-label">充值</div>
              <div class="stat-value">{{ formatCents(revenue?.recharge_cents) }}</div>
            </div>
            <div class="stat-card">
              <div class="stat-label">退款</div>
              <div class="stat-value">{{ formatCents(revenue?.refund_cents) }}</div>
            </div>
            <div class="stat-card">
              <div class="stat-label">订单数</div>
              <div class="stat-value">{{ revenue?.orders ?? '-' }}</div>
            </div>
          </div>
          <div v-loading="loading" class="chart-box">
            <ReportChart v-if="revenue?.series?.length" :option="revenueOption" height="300px" />
            <ElEmpty v-else description="所选时间段没有数据" :image-size="70" />
          </div>
          <ElTable v-if="revenue?.by_type?.length" :data="revenue.by_type" size="small" border class="mt-12px">
            <ElTableColumn prop="type" label="收入类型" />
            <ElTableColumn label="金额" align="right">
              <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="用量排行" name="usage">
          <div class="toolbar">
            <ElDatePicker v-model="usageMonth" type="month" value-format="YYYY-MM" :clearable="false" @change="loadActive" />
            <ElSelect v-model="usageMeter" filterable class="w-220px" @change="loadActive">
              <ElOption v-for="m in flowMeters" :key="m.key" :label="m.name" :value="m.key" />
            </ElSelect>
          </div>
          <div v-loading="loading" class="chart-box">
            <ReportChart v-if="usageRows.length" :option="usageOption" :height="`${Math.max(200, Math.min(15, usageRows.length) * 28 + 40)}px`" />
            <ElEmpty v-else description="本月没有用量" :image-size="70" />
          </div>
          <ElTable :data="usageRows" size="small" border stripe class="mt-12px" max-height="420">
            <ElTableColumn type="index" label="#" width="56" />
            <ElTableColumn label="企业" min-width="200">
              <template #default="{ row }">{{ row.company_name || '-' }} <span class="muted">ID {{ row.company_id }}</span></template>
            </ElTableColumn>
            <ElTableColumn label="用量" width="160" align="right">
              <template #default="{ row }">{{ Number(row.qty).toLocaleString('zh-CN') }} {{ meterUnit(row.meter) }}</template>
            </ElTableColumn>
            <ElTableColumn label="超额应付" width="140" align="right">
              <template #default="{ row }">{{ formatCents(row.overage_cents) }}</template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="成本毛利" name="cost">
          <div class="toolbar">
            <ElDatePicker v-model="costMonth" type="month" value-format="YYYY-MM" :clearable="false" @change="loadActive" />
            <span class="muted">成本 = 用量 × 计量项的单位成本；收入含套餐分摊与超额按量</span>
          </div>
          <div class="stats">
            <div class="stat-card">
              <div class="stat-label">收入</div>
              <div class="stat-value">{{ formatCents(costTotals.revenueCents) }}</div>
            </div>
            <div class="stat-card">
              <div class="stat-label">成本</div>
              <div class="stat-value">{{ formatCents(costTotals.costCents) }}</div>
            </div>
            <div class="stat-card">
              <div class="stat-label">毛利</div>
              <div class="stat-value" :class="{ negative: costTotals.marginCents < 0 }">{{ formatCents(costTotals.marginCents) }}</div>
            </div>
            <div class="stat-card">
              <div class="stat-label">毛利率</div>
              <div class="stat-value">{{ costTotals.rate === null ? '-' : `${(costTotals.rate * 100).toFixed(1)}%` }}</div>
            </div>
          </div>
          <ElTable v-loading="loading" :data="costRows" border stripe empty-text="本月没有数据">
            <ElTableColumn label="计量项" min-width="160">
              <template #default="{ row }">{{ row.name || meterName(row.meter) }}</template>
            </ElTableColumn>
            <ElTableColumn label="用量" width="150" align="right">
              <template #default="{ row }">{{ Number(row.qty).toLocaleString('zh-CN') }} {{ row.unit || meterUnit(row.meter) }}</template>
            </ElTableColumn>
            <ElTableColumn label="收入" width="130" align="right">
              <template #default="{ row }">{{ formatCents(row.revenue_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="成本" width="130" align="right">
              <template #default="{ row }">{{ formatCents(row.cost_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="毛利" width="130" align="right">
              <template #default="{ row }">
                <span :class="{ negative: rowMargin(row) < 0 }">{{ formatCents(rowMargin(row)) }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="毛利率" width="90" align="right">
              <template #default="{ row }">{{ marginRate(row) }}</template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="对账告警" name="reconcile">
          <div class="toolbar">
            <ElRadioGroup v-model="reconcileStatus" @change="loadActive">
              <ElRadioButton value="OPEN">未处理</ElRadioButton>
              <ElRadioButton value="RESOLVED">已处理</ElRadioButton>
              <ElRadioButton value="">全部</ElRadioButton>
            </ElRadioGroup>
            <span class="muted">最近一次对账：{{ formatTime(reconcile?.last_run_at) }}</span>
          </div>
          <ElAlert v-if="reconcile?.ok === true" type="success" show-icon :closable="false" class="mb-12px">
            <template #title>最近一次对账全部平衡。</template>
          </ElAlert>
          <ElAlert v-else-if="reconcile?.ok === false" type="error" show-icon :closable="false" class="mb-12px">
            <template #title>最近一次对账发现不平，相关企业的自动扣费已冻结，请核查。</template>
          </ElAlert>
          <ElTable v-loading="loading" :data="reconcile?.items ?? []" border stripe empty-text="没有告警">
            <ElTableColumn label="时间" width="160">
              <template #default="{ row }">{{ formatTime(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="企业" min-width="160">
              <template #default="{ row }">
                <template v-if="row.company_id">{{ row.company_name || '-' }} <span class="muted">ID {{ row.company_id }}</span></template>
                <span v-else class="muted">平台整体</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="检查项" min-width="170">
              <template #default="{ row }">{{ CHECK_LABELS[row.check] ?? row.check }}</template>
            </ElTableColumn>
            <ElTableColumn label="应为 / 实际 / 差额（分）" min-width="200" align="right">
              <template #default="{ row }">
                {{ row.expected ?? '-' }} / {{ row.actual ?? '-' }} /
                <span class="negative">{{ row.diff ?? '-' }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="说明" min-width="180" show-overflow-tooltip>
              <template #default="{ row }">{{ row.message || '-' }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="90" align="center">
              <template #default="{ row }">
                <ElTag size="small" :type="row.status === 'RESOLVED' ? 'success' : 'danger'">
                  {{ row.status === 'RESOLVED' ? '已处理' : '未处理' }}
                </ElTag>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>
      </ElTabs>
    </ElCard>
  </div>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.page-subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
  margin-bottom: 12px;
}

.stats {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 12px;
}

.stat-card {
  padding: 12px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}

.stat-label {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.stat-value {
  margin-top: 4px;
  font-size: 20px;
  font-weight: 700;
  color: var(--el-text-color-primary);
  font-variant-numeric: tabular-nums;
}

.chart-box {
  min-height: 200px;
  padding: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.negative {
  color: var(--el-color-danger);
}
</style>
