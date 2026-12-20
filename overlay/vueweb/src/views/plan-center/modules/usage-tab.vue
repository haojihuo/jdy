<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ElDatePicker, ElOption, ElRadioButton, ElRadioGroup, ElSelect, ElSkeleton } from 'element-plus';
import { fetchBillingUsage } from '@/service/api/billing';
import { fetchPointsOverview } from '@/service/api/points';
import { METER_GROUPS, billingErrorText, formatNum, meterMeta, unitText } from '@/components/billing/billing-format';
import MeterBar from './meter-bar.vue';
import { usePlanCenter } from './context';

/**
 * 用量：上半部分是全部计量项的当前用量（按组），下半部分是某个按月计量项的明细（按天 / 按成员 / 按服务）。
 * 全员可见，不含金额（D8）。
 */
defineOptions({ name: 'PlanCenterUsageTab' });

const route = useRoute();
const { overview, revision } = usePlanCenter();

/** 统一点数启用后，折成点数的老计量项（AI 算力点、识别、短信……）不再单独显示，看「点数」标签 */
const hidden = ref<string[]>([]);

const groups = computed(() => {
  const meters = Object.fromEntries(Object.entries(overview.value?.meters ?? {}).filter(([k]) => !hidden.value.includes(k)));
  return METER_GROUPS.map((g) => ({ ...g, rows: g.keys.filter((k) => meters[k]).map((k) => ({ key: k, usage: meters[k] })) })).filter(
    (g) => g.rows.length,
  );
});

/** 明细只对按月计量（FLOW）有意义 */
const flowMeters = computed(() =>
  Object.entries(overview.value?.meters ?? {})
    .filter(([k, m]) => meterMeta(k, m).type === 'FLOW' && k !== 'api_calls' && !hidden.value.includes(k))
    .map(([k, m]) => ({ key: k, name: k === 'points' ? '点数' : meterMeta(k, m).name })),
);

function thisMonth() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

const meter = ref(String(route.query.meter ?? '') || 'ai_points');
const month = ref(thisMonth());
const groupBy = ref<'day' | 'user' | 'service'>('day');
const loading = ref(false);
const error = ref('');
const result = ref<Api.Billing.UsageResult | null>(null);

const rows = computed(() => result.value?.rows ?? result.value?.items ?? []);
const total = computed(() => result.value?.total ?? rows.value.reduce((s, r) => s + Number(r.qty || 0), 0));
const max = computed(() => Math.max(1, ...rows.value.map((r) => Number(r.qty || 0))));
const unit = computed(() => unitText(meter.value, result.value?.unit || meterMeta(meter.value).unit));
const sorted = computed(() => (groupBy.value === 'day' ? rows.value : [...rows.value].sort((a, b) => Number(b.qty) - Number(a.qty))));

async function load() {
  if (!meter.value) return;
  loading.value = true;
  error.value = '';
  try {
    result.value = await fetchBillingUsage({ meter: meter.value, month: month.value, group_by: groupBy.value });
  } catch (e) {
    result.value = null;
    error.value = billingErrorText(e, '用量明细加载失败');
  } finally {
    loading.value = false;
  }
}

function dayLabel(key: string) {
  return key.match(/-(\d{2})$/)?.[1]?.replace(/^0/, '') ?? key;
}

watch([meter, month, groupBy], load);
watch(revision, load);
watch(
  () => route.query.meter,
  (m) => {
    if (m) meter.value = String(m);
  },
);
onMounted(async () => {
  try {
    const p = await fetchPointsOverview();
    if (p.mode) hidden.value = p.legacy_hidden ?? [];
  } catch {
    hidden.value = [];
  }
  if (!flowMeters.value.some((m) => m.key === meter.value) && flowMeters.value.length) meter.value = flowMeters.value[0].key;
  load();
});

function disabledMonth(d: Date) {
  return d.getTime() > Date.now();
}
</script>

<template>
  <div class="us">
    <div class="us-groups">
      <section v-for="g in groups" :key="g.title" class="us-card">
        <div class="us-card__head">
          <h3>{{ g.title }}</h3>
          <p>{{ g.desc }}</p>
        </div>
        <MeterBar v-for="r in g.rows" :key="r.key" :meter-key="r.key" :usage="r.usage" />
      </section>
    </div>

    <section class="us-card us-detail">
      <div class="us-card__head">
        <h3>用量明细</h3>
        <div class="us-filters">
          <ElSelect v-model="meter" style="width: 170px" placeholder="计量项">
            <ElOption v-for="m in flowMeters" :key="m.key" :label="m.name" :value="m.key" />
          </ElSelect>
          <ElDatePicker
            v-model="month"
            type="month"
            value-format="YYYY-MM"
            :clearable="false"
            :disabled-date="disabledMonth"
            style="width: 130px"
          />
          <ElRadioGroup v-model="groupBy">
            <ElRadioButton value="day">按天</ElRadioButton>
            <ElRadioButton value="user">按成员</ElRadioButton>
            <ElRadioButton value="service">按功能</ElRadioButton>
          </ElRadioGroup>
        </div>
      </div>

      <ElSkeleton v-if="loading && !result" :rows="4" animated />
      <div v-else-if="error" class="us-empty">{{ error }}</div>
      <template v-else>
        <div class="us-total">
          合计 <strong>{{ formatNum(total) }}</strong> {{ unit }}
        </div>
        <div v-if="!rows.length" class="us-empty">这个月还没有用量</div>
        <div v-else-if="groupBy === 'day'" class="us-days">
          <div v-for="r in sorted" :key="r.key" class="us-day" :title="`${r.label || r.key}：${formatNum(r.qty)} ${unit}`">
            <div class="us-day__bar"><i :style="{ height: `${Math.max(2, (Number(r.qty) / max) * 100)}%` }" /></div>
            <span>{{ dayLabel(r.key) }}</span>
          </div>
        </div>
        <ul v-else class="us-rank">
          <li v-for="r in sorted" :key="r.key">
            <span class="us-rank__name">{{ r.label || r.key }}</span>
            <span class="us-rank__bar"><i :style="{ width: `${Math.max(2, (Number(r.qty) / max) * 100)}%` }" /></span>
            <b>{{ formatNum(r.qty) }}</b>
          </li>
        </ul>
      </template>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.us {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.us-groups {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 16px;
}

.us-card {
  @include pc-card;

  padding: 18px 22px;

  &__head {
    @include pc-section-head;

    flex-wrap: wrap;
  }
}

.us-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}

.us-total {
  margin-bottom: 14px;
  font-size: 13px;
  color: var(--el-text-color-secondary);

  strong {
    font-size: 22px;
    color: var(--el-text-color-primary);
  }
}

.us-empty {
  @include pc-empty;
}

.us-days {
  display: flex;
  align-items: flex-end;
  gap: 4px;
  height: 180px;
  padding-bottom: 4px;
  overflow-x: auto;
}

.us-day {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  flex: 1;
  min-width: 16px;
  height: 100%;

  &__bar {
    display: flex;
    align-items: flex-end;
    width: 100%;
    flex: 1;

    i {
      display: block;
      width: 100%;
      border-radius: 4px 4px 0 0;
      background: linear-gradient(180deg, var(--el-color-primary), var(--el-color-primary-light-5));
    }
  }

  span {
    font-size: 11px;
    color: var(--el-text-color-secondary);
  }
}

.us-rank {
  margin: 0;
  padding: 0;
  list-style: none;

  li {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 6px 0;
    font-size: 13px;
  }

  &__name {
    width: 140px;
    flex-shrink: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    color: var(--el-text-color-regular);
  }

  &__bar {
    flex: 1;
    height: 8px;
    border-radius: 99px;
    background: var(--el-fill-color);

    i {
      display: block;
      height: 100%;
      border-radius: inherit;
      background: var(--el-color-primary);
    }
  }

  b {
    width: 80px;
    text-align: right;
    font-weight: 600;
  }
}
</style>
