<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { ElRadioButton, ElRadioGroup, ElTooltip } from 'element-plus';
import { fetchHealthTrend } from '@/service/api/customer-center';
import { DASH, PART_LABELS, TREND_DAYS, healthLevel, labelOf, LEVEL3 } from '../customer-center-utils';

/**
 * 健康分趋势（X3：cs_health_daily 日快照，每天一个点；规则版本变了的那天标出来）。
 * 默认用概况里带的近 30 天（initial），切换天数时再取 /customers/{id}/health-trend?days=。
 */
defineOptions({ name: 'CustomerCenterHealthTrend' });

const props = defineProps<{ companyId: number; initial: Api.CustomerCenter.HealthTrendPoint[] | null }>();

const days = ref<number>(30);
const items = shallowRef<Api.CustomerCenter.HealthTrendPoint[]>(props.initial ?? []);
const reason = ref<string | null>(null);
const loading = ref(false);

watch(
  () => props.initial,
  (v) => {
    if (days.value === 30 && v) items.value = v;
  },
);

watch(days, async (d) => {
  loading.value = true;
  const r = await fetchHealthTrend(props.companyId, d);
  loading.value = false;
  items.value = r.data?.items ?? [];
  reason.value = r.available ? null : (r.reason ?? '暂不可用');
});

const COLORS = { green: '#3fae63', yellow: '#e6a23c', red: '#f56c6c', gray: '#c0c4cc' } as const;

const bars = computed(() =>
  items.value.map((p, i) => {
    const prev = i > 0 ? items.value[i - 1] : null;
    const parts = PART_LABELS.map((x) => `${x.label} ${p.parts?.[x.key] ?? DASH}`).join(' · ');
    return {
      key: p.date,
      height: Math.max(2, Math.min(100, Number(p.health_score ?? 0))),
      color: COLORS[healthLevel(p.health_score, p.health_color)],
      versionChanged: prev !== null && prev.rules_version !== p.rules_version,
      tip: `${p.date}：健康分 ${p.health_score ?? DASH}（规则 v${p.rules_version}），风险 ${labelOf(LEVEL3, p.risk).text}；${parts}`,
    };
  }),
);

const latest = computed(() => (items.value.length ? items.value[items.value.length - 1] : null));
</script>

<template>
  <div class="cc-htrend">
    <div class="cc-htrend__bar">
      <span class="cc-muted">
        每天一个点（夜间快照 / 手动刷新）；竖线 = 当天换了评分规则版本
        <template v-if="latest">· 最新 {{ latest.date }}：{{ latest.health_score ?? DASH }} 分（v{{ latest.rules_version }}）</template>
      </span>
      <ElRadioGroup v-model="days" size="small">
        <ElRadioButton v-for="d in TREND_DAYS" :key="d" :value="d">{{ d }} 天</ElRadioButton>
      </ElRadioGroup>
    </div>
    <div v-if="reason" class="cc-muted">{{ reason }}</div>
    <div v-else-if="bars.length" v-loading="loading" class="cc-htrend__chart">
      <ElTooltip v-for="b in bars" :key="b.key" :content="b.tip" placement="top">
        <div class="cc-htrend__col" :class="{ 'is-version': b.versionChanged }">
          <div class="cc-htrend__fill" :style="{ height: `${b.height}%`, background: b.color }" />
        </div>
      </ElTooltip>
    </div>
    <div v-else class="cc-muted">还没有日快照（夜间快照跑过一次后出现）</div>
  </div>
</template>

<style scoped lang="scss">
.cc-htrend__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 8px;
}

.cc-htrend__chart {
  display: flex;
  align-items: flex-end;
  gap: 2px;
  height: 100px;
  padding: 6px 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.cc-htrend__col {
  display: flex;
  flex: 1;
  align-items: flex-end;
  min-width: 2px;
  height: 100%;
}

.cc-htrend__col.is-version {
  border-left: 1px dashed var(--el-color-primary);
}

.cc-htrend__fill {
  width: 100%;
  border-radius: 2px 2px 0 0;
}
</style>
