<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElMessage, ElTable, ElTableColumn, ElTag } from 'element-plus';
import type { ECOption } from '@/hooks/common/echarts';
import type { CostOverview } from '@/service/api/cost-accounting';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import CostChart from './cost-chart.vue';
import { STATUS_LABEL, num, pct, times, yuan } from './format';

defineOptions({ name: 'CostOverviewTab' });

const props = defineProps<{ month: string }>();
const emit = defineEmits<{ go: [tab: 'actions' | 'companies' | 'alerts' | 'sources'] }>();

const loading = ref(false);
const data = ref<CostOverview | null>(null);

async function load() {
  loading.value = true;
  try {
    data.value = await costApi.overview({ month: props.month });
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载总览失败'));
  } finally {
    loading.value = false;
  }
}

watch(() => props.month, load);
onMounted(load);

const c = computed(() => data.value?.cards);
const target = computed(() => data.value?.settings.target_multiple ?? 3);
const modeText = computed(() => {
  const d = data.value;
  if (!d || d.points_mode === 'estimate') return '按价目表估算（统一点数有了扣点流水后自动改用实扣）';
  if (d.points_mode === 'ledger') return '来自统一点数的扣点流水（实扣）';
  return `${d.ledger_since} 以前按价目表估，之后按统一点数实扣`;
});

const trendOption = computed<ECOption>(() => {
  const t = data.value?.trend ?? [];
  return {
    tooltip: { trigger: 'axis' },
    legend: { data: ['点数收入', '真实成本', '毛利率'], top: 0 },
    grid: { left: 56, right: 56, top: 36, bottom: 28 },
    xAxis: { type: 'category', data: t.map((r) => r.month) },
    yAxis: [
      { type: 'value', name: '元' },
      { type: 'value', name: '毛利率', axisLabel: { formatter: '{value}%' } },
    ],
    series: [
      { name: '点数收入', type: 'bar', data: t.map((r) => r.revenue_yuan), barMaxWidth: 22 },
      { name: '真实成本', type: 'bar', data: t.map((r) => r.cost_yuan), barMaxWidth: 22 },
      { name: '毛利率', type: 'line', yAxisIndex: 1, smooth: true, data: t.map((r) => (r.margin_rate === null ? null : Math.round(r.margin_rate * 1000) / 10)) },
    ],
  };
});

const dailyOption = computed<ECOption>(() => {
  const d = data.value?.daily ?? [];
  return {
    tooltip: { trigger: 'axis' },
    legend: { data: ['真实成本', '点数折合'], top: 0 },
    grid: { left: 56, right: 16, top: 36, bottom: 28 },
    xAxis: { type: 'category', data: d.map((r) => r.day.slice(5)) },
    yAxis: { type: 'value', name: '元' },
    series: [
      { name: '真实成本', type: 'line', smooth: true, areaStyle: { opacity: 0.15 }, data: d.map((r) => r.cost_yuan) },
      { name: '点数折合', type: 'line', smooth: true, data: d.map((r) => r.points_yuan) },
    ],
  };
});
</script>

<template>
  <div v-loading="loading">
    <template v-if="data && c">
      <ElAlert
        v-if="data.last_sync && data.last_sync.ai_ok === false"
        type="error"
        show-icon
        :closable="false"
        class="mb-12px"
        title="AI 模型账本读不到，模型成本没更新。到「成本来源」看原因。"
      />
      <p class="tip">
        {{ data.month }} · 点数{{ modeText }}
        · 每 1 点按 {{ data.settings.point_yuan }} 元算收入 · 目标：收入 ≥ 成本 × {{ target }}
        <span v-if="data.last_sync"> · 最近同步 {{ data.last_sync.at }}</span>
      </p>

      <div class="cards">
        <div class="card">
          <div class="label">本月点数收入</div>
          <div class="value">{{ yuan(c.revenue_yuan) }}</div>
          <div class="sub">收费企业扣了 {{ num(c.points, 2) }} 点</div>
        </div>
        <div class="card">
          <div class="label">本月真实成本（收费企业）</div>
          <div class="value">{{ yuan(c.charging_cost_yuan, 4) }}</div>
          <div class="sub">模型 + 第三方接口，用一次花一次的钱</div>
        </div>
        <div class="card">
          <div class="label">毛利</div>
          <div class="value" :class="c.margin_yuan >= 0 ? 'good' : 'bad'">{{ yuan(c.margin_yuan, 4) }}</div>
          <div class="sub">点数收入 − 真实成本</div>
        </div>
        <div class="card">
          <div class="label">毛利率</div>
          <div class="value" :class="c.multiple === null || c.multiple >= target ? 'good' : c.multiple >= 1 ? 'warn' : 'bad'">{{ pct(c.margin_rate) }}</div>
          <div class="sub">收入是成本的 {{ times(c.multiple) }}</div>
        </div>
        <div class="card">
          <div class="label">内部企业用掉</div>
          <div class="value">{{ yuan(c.internal_cost_yuan, 4) }}</div>
          <div class="sub">平台自己、内部无限版、沙箱，不收费</div>
        </div>
        <div class="card">
          <div class="label">存储 + 固定成本</div>
          <div class="value">{{ yuan(c.storage_cost_yuan + c.fixed_cost_yuan) }}</div>
          <div class="sub">存储 {{ yuan(c.storage_cost_yuan, 4) }} · 服务器等 {{ yuan(c.fixed_cost_yuan) }}（本月按已过天数）</div>
        </div>
        <div class="card">
          <div class="label">订单实收</div>
          <div class="value">{{ yuan(c.cash_yuan) }}</div>
          <div class="sub">套餐、点数包等到账</div>
        </div>
        <div class="card">
          <div class="label">全口径利润</div>
          <div class="value" :class="c.all_in_profit_yuan >= 0 ? 'good' : 'bad'">{{ yuan(c.all_in_profit_yuan) }}</div>
          <div class="sub">实收 − 全部成本（含服务器）</div>
        </div>
      </div>

      <div class="grid2">
        <div>
          <div class="section-title">最近 6 个月：收入、成本、毛利率</div>
          <CostChart :option="trendOption" />
        </div>
        <div>
          <div class="section-title">本月每天：真实成本（全部企业）和点数折合</div>
          <CostChart :option="dailyOption" />
        </div>
      </div>

      <div class="grid2">
        <div>
          <div class="section-title">
            毛利不够的动作
            <ElButton link type="primary" @click="emit('go', 'actions')">看全部动作</ElButton>
          </div>
          <ElEmpty v-if="!data.low_actions.length" description="本月没有毛利低于目标的动作" :image-size="60" />
          <ElTable v-else :data="data.low_actions" size="small" border>
            <ElTableColumn prop="name" label="动作" min-width="160" />
            <ElTableColumn label="倍数" width="90">
              <template #default="{ row }">
                <ElTag :type="STATUS_LABEL[row.status as keyof typeof STATUS_LABEL].type" size="small">{{ times(row.multiple) }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="现价 → 建议" width="120">
              <template #default="{ row }">{{ row.current_points }} → {{ row.suggested_points ?? '—' }} 点</template>
            </ElTableColumn>
          </ElTable>
        </div>
        <div>
          <div class="section-title">
            最费钱的收费企业
            <ElButton link type="primary" @click="emit('go', 'companies')">看全部企业</ElButton>
          </div>
          <ElEmpty v-if="!data.top_companies.length" description="本月收费企业还没有用量" :image-size="60" />
          <ElTable v-else :data="data.top_companies" size="small" border>
            <ElTableColumn prop="name" label="企业" min-width="140" show-overflow-tooltip />
            <ElTableColumn prop="edition_name" label="套餐" width="100" />
            <ElTableColumn label="真实成本" width="110">
              <template #default="{ row }">{{ yuan(row.variable_cost_yuan, 4) }}</template>
            </ElTableColumn>
            <ElTableColumn label="点数收入" width="100">
              <template #default="{ row }">{{ yuan(row.revenue_yuan) }}</template>
            </ElTableColumn>
            <ElTableColumn label="倍数" width="80">
              <template #default="{ row }">{{ times(row.multiple) }}</template>
            </ElTableColumn>
          </ElTable>
          <div class="section-title">不收费企业（平台自己、内部无限版、沙箱）：成本由平台承担，不算亏本</div>
          <ElEmpty v-if="!data.top_internal.length" description="本月没有" :image-size="60" />
          <ElTable v-else :data="data.top_internal" size="small" border>
            <ElTableColumn prop="name" label="企业" min-width="140" show-overflow-tooltip />
            <ElTableColumn prop="edition_name" label="套餐" width="100" />
            <ElTableColumn label="真实成本" width="110">
              <template #default="{ row }">{{ yuan(row.variable_cost_yuan, 4) }}</template>
            </ElTableColumn>
            <ElTableColumn label="动作次数" width="100">
              <template #default="{ row }">{{ num(row.runs) }}</template>
            </ElTableColumn>
          </ElTable>
        </div>
      </div>

      <p v-if="data.open_alerts > 0" class="tip mt-12px">
        还有 {{ data.open_alerts }} 条预警没处理。
        <ElButton link type="primary" @click="emit('go', 'alerts')">去看</ElButton>
      </p>
    </template>
    <ElEmpty v-else-if="!loading" description="还没有数据，点右上角「立即同步」" />
  </div>
</template>

<style scoped src="./shared.css"></style>
