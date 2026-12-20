<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import {
  ElButton,
  ElCard,
  ElCol,
  ElDatePicker,
  ElEmpty,
  ElOption,
  ElProgress,
  ElRow,
  ElSelect,
  ElStatistic,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents } from '@/components/billing/billing-format';
import { handleSellerError } from '@/components/market-seller';
import { fetchReportFunnel, fetchReportOverview, fetchReportRanking } from '@/service/api/market-admin';

/**
 * 平台 · 市场报表（MA Reports）。
 * 后端按天汇总（mkr_* 表），默认最近 30 天；漏斗来自埋点事件，排行直接按订单行聚合。
 * 不引新图表库：卡片 + ElProgress 条形 + 表格足够看趋势，细分析导出到 BI。
 */
defineOptions({ name: 'PlatformManageMarketReports' });

function ymd(d: Date) {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}
const today = new Date();
const range = ref<[string, string]>([ymd(new Date(today.getTime() - 29 * 86400000)), ymd(today)]);

const loading = ref(false);
const overview = ref<Record<string, any> | null>(null);
const stages = ref<{ stage: string; count: number }[]>([]);

const STAGE_NAMES: Record<string, string> = {
  EXPOSE: '曝光',
  DETAIL: '详情',
  ORDER: '下单',
  PAY: '支付',
  INSTALLED: '安装成功',
  ACTIVE7: '7 日活跃',
};

// bp = 万分比
function bp(v: unknown) {
  return v === null || v === undefined ? '—' : `${(Number(v) / 100).toFixed(2)}%`;
}

const cards = computed(() => {
  const m = overview.value?.metrics ?? {};
  return [
    { label: 'GMV', value: formatCents(m.gmv_cents) },
    { label: '支付订单', value: String(m.orders_paid ?? 0), sub: `下单 ${m.orders_created ?? 0}` },
    { label: '客单价', value: formatCents(m.avg_order_cents) },
    { label: '退款', value: formatCents(m.refund_cents), sub: `退款率 ${bp(m.refund_rate_bp)}` },
    { label: '安装成功率', value: bp(m.install_success_bp), sub: `成功 ${m.install_succeeded ?? 0} / 失败 ${m.install_failed ?? 0}` },
    { label: '组合占比', value: bp(m.bundle_share_bp), sub: `组合 GMV ${formatCents(m.bundle_cents)}` },
  ];
});

// 漏斗：每级宽度相对第一级，旁边标相对上一级的转化率
const funnel = computed(() => {
  const top = stages.value[0]?.count || 0;
  return stages.value.map((s, i) => {
    const prev = i > 0 ? stages.value[i - 1].count : 0;
    return {
      name: STAGE_NAMES[s.stage] ?? s.stage,
      count: s.count,
      pct: top ? Math.round((s.count / top) * 1000) / 10 : 0,
      conv: i > 0 && prev ? `${((s.count / prev) * 100).toFixed(1)}%` : '',
    };
  });
});

// 日维度：daily 是 [{day, metric, value}]，按天汇总 GMV / 支付单做简易条形
const daily = computed(() => {
  const by: Record<string, { day: string; gmv: number; orders: number }> = {};
  for (const r of (overview.value?.daily ?? []) as { day: string; metric: string; value: number }[]) {
    const d = (by[r.day] ??= { day: r.day, gmv: 0, orders: 0 });
    if (r.metric === 'gmv_cents') d.gmv += Number(r.value);
    if (r.metric === 'orders_paid') d.orders += Number(r.value);
  }
  const rows = Object.values(by).sort((a, b) => a.day.localeCompare(b.day));
  const max = Math.max(1, ...rows.map((r) => r.gmv));
  return rows.map((r) => ({ ...r, pct: Math.round((r.gmv / max) * 100) }));
});

const rk = reactive({ dim: 'product', metric: 'gmv', loading: false, rows: [] as { key: number; value: number }[] });
const DIMS: Record<string, string> = { product: '商品', partner: '服务商', category: '后台类目' };
const METRICS: Record<string, string> = { gmv: 'GMV', orders: '订单数', refunds: '退款额' };
const rkMax = computed(() => Math.max(1, ...rk.rows.map((r) => Number(r.value))));

function params() {
  return { from: range.value?.[0], to: range.value?.[1] };
}

async function loadRanking() {
  rk.loading = true;
  try {
    rk.rows = (await fetchReportRanking({ ...params(), dim: rk.dim, metric: rk.metric, limit: 20 })) as { key: number; value: number }[];
  } catch (e) {
    handleSellerError(e, '加载排行失败');
  } finally {
    rk.loading = false;
  }
}

async function load() {
  loading.value = true;
  try {
    const [o, f] = await Promise.all([fetchReportOverview(params()), fetchReportFunnel(params())]);
    overview.value = o;
    stages.value = (f?.stages ?? []) as { stage: string; count: number }[];
  } catch (e) {
    handleSellerError(e, '加载报表失败');
  } finally {
    loading.value = false;
  }
  loadRanking();
}

function fmtValue(v: number) {
  return rk.metric === 'orders' ? String(v) : formatCents(v);
}

load();
</script>

<template>
  <div class="pp-page">
    <ElCard shadow="never" class="mb-12px">
      <div class="ms-toolbar">
        <ElDatePicker
          v-model="range"
          type="daterange"
          value-format="YYYY-MM-DD"
          range-separator="至"
          start-placeholder="开始"
          end-placeholder="结束"
          :clearable="false"
          @change="load"
        />
        <span class="ms-sub">数据按天汇总，当天数据可能有延迟</span>
        <span class="ms-toolbar__grow" />
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>
      <ElRow v-loading="loading" :gutter="12">
        <ElCol v-for="c in cards" :key="c.label" :xs="12" :sm="8" :lg="4">
          <div class="rp-card">
            <ElStatistic :title="c.label" :value="0">
              <template #formatter>{{ c.value }}</template>
            </ElStatistic>
            <div v-if="c.sub" class="ms-sub">{{ c.sub }}</div>
          </div>
        </ElCol>
      </ElRow>
    </ElCard>

    <ElRow :gutter="12">
      <ElCol :xs="24" :lg="12">
        <ElCard shadow="never" header="转化漏斗" class="mb-12px">
          <ElEmpty v-if="!funnel.length" description="暂无埋点数据" :image-size="60" />
          <div v-for="s in funnel" :key="s.name" class="rp-bar">
            <span class="rp-bar__name">{{ s.name }}</span>
            <ElProgress class="rp-bar__track" :percentage="s.pct" :stroke-width="16" :show-text="false" />
            <span class="rp-bar__val">{{ s.count }}</span>
            <span class="rp-bar__conv ms-sub">{{ s.conv }}</span>
          </div>
        </ElCard>
        <ElCard shadow="never" header="每日 GMV" class="mb-12px">
          <ElEmpty v-if="!daily.length" description="暂无数据" :image-size="60" />
          <div class="rp-daily">
            <div v-for="d in daily" :key="d.day" class="rp-bar">
              <span class="rp-bar__name">{{ d.day.slice(5) }}</span>
              <ElProgress class="rp-bar__track" :percentage="d.pct" :stroke-width="10" :show-text="false" status="success" />
              <span class="rp-bar__val">{{ formatCents(d.gmv) }}</span>
              <span class="rp-bar__conv ms-sub">{{ d.orders }} 单</span>
            </div>
          </div>
        </ElCard>
      </ElCol>
      <ElCol :xs="24" :lg="12">
        <ElCard shadow="never" class="mb-12px">
          <template #header>
            <div class="ms-toolbar" style="margin: 0">
              <span>排行 Top 20</span>
              <span class="ms-toolbar__grow" />
              <ElSelect v-model="rk.dim" size="small" style="width: 110px" @change="loadRanking">
                <ElOption v-for="(n, k) in DIMS" :key="k" :value="k" :label="n" />
              </ElSelect>
              <ElSelect v-model="rk.metric" size="small" style="width: 100px" @change="loadRanking">
                <ElOption v-for="(n, k) in METRICS" :key="k" :value="k" :label="n" />
              </ElSelect>
            </div>
          </template>
          <ElTable v-loading="rk.loading" :data="rk.rows" size="small">
            <template #empty><ElEmpty description="暂无数据" :image-size="60" /></template>
            <ElTableColumn type="index" label="#" width="50" />
            <ElTableColumn :label="DIMS[rk.dim]" min-width="160" show-overflow-tooltip>
              <template #default="{ row }">{{ row.label || `#${row.key}` }}<span class="ms-sub"> · {{ row.key }}</span></template>
            </ElTableColumn>
            <ElTableColumn :label="METRICS[rk.metric]" min-width="200">
              <template #default="{ row }">
                <div class="rp-bar" style="margin: 0">
                  <ElProgress class="rp-bar__track" :percentage="Math.round((Number(row.value) / rkMax) * 100)" :stroke-width="10" :show-text="false" />
                  <span class="rp-bar__val">{{ fmtValue(Number(row.value)) }}</span>
                </div>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElCard>
      </ElCol>
    </ElRow>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.rp-card {
  padding: 12px;
  margin-bottom: 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.rp-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;

  &__name {
    width: 64px;
    flex-shrink: 0;
    color: var(--el-text-color-regular);
  }

  &__track {
    flex: 1;
  }

  &__val {
    width: 96px;
    flex-shrink: 0;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }

  &__conv {
    width: 52px;
    flex-shrink: 0;
  }
}

.rp-daily {
  max-height: 360px;
  overflow-y: auto;
}
</style>
