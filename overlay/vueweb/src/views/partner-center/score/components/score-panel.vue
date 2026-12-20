<script setup lang="ts">
import { computed } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElCol,
  ElEmpty,
  ElProgress,
  ElRow,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
} from 'element-plus';
import type { ECOption } from '@/hooks/common/echarts';
import type { ScoreEvent, ScoreView, Trend } from '@/service/api/partner-score';
import { BANDS, SCORE_EVENT_STATUS, VISIBILITY, formatDate, formatTime } from '@/service/api/partner-score';
import ScoreChart from './score-chart.vue';

/**
 * 评分拆解面板：伙伴端「我的评分」和平台端「伙伴分数 → 详情」共用（P4 §7.1）。
 * 只做展示；申诉按钮通过 appeal 事件交给外层（伙伴端才显示，平台端传 readonly）。
 */
defineOptions({ name: 'PartnerScorePanel' });

const props = defineProps<{
  score: ScoreView;
  trend?: Trend | null;
  events?: ScoreEvent[];
  readonly?: boolean;
}>();

const emit = defineEmits<{ (e: 'appeal', ev: ScoreEvent): void; (e: 'revoke', ev: ScoreEvent): void }>();

const band = computed(() => BANDS[props.score.band] ?? BANDS.B);

const radarOption = computed<ECOption>(() => {
  const dims = props.score.dims.filter((d) => d.applicable);
  return {
    tooltip: {},
    radar: {
      indicator: dims.map((d) => ({ name: d.name, max: 100 })),
      radius: '65%',
    },
    series: [
      {
        type: 'radar',
        areaStyle: { opacity: 0.2 },
        data: [{ value: dims.map((d) => Number(d.score.toFixed(1))), name: '维度分' }],
      },
    ],
  };
});

const trendOption = computed<ECOption>(() => {
  const pts = props.trend?.points ?? [];
  const evByDate = new Map<string, number>();
  (props.trend?.events ?? []).forEach((e) => evByDate.set(e.date, (evByDate.get(e.date) ?? 0) + e.points));
  return {
    tooltip: { trigger: 'axis' },
    grid: { left: 40, right: 16, top: 24, bottom: 28 },
    xAxis: { type: 'category', data: pts.map((p) => p.date.slice(5)) },
    yAxis: { type: 'value', min: (v: { min: number }) => Math.max(0, Math.floor(v.min - 5)), max: 100 },
    series: [
      {
        type: 'line',
        name: '总分',
        smooth: true,
        data: pts.map((p) => p.total),
      },
      {
        // 有奖惩事件的日子打点（'-' = 当天无事件）；不用 markPoint，项目 echarts 没注册那个组件
        type: 'scatter',
        name: '奖惩事件',
        symbolSize: 9,
        data: pts.map((p) => (evByDate.has(p.date) ? p.total : '-')),
      },
    ],
  };
});

function canAppeal(ev: ScoreEvent) {
  if (props.readonly || !ev.appealable || ev.status !== 'ACTIVE' || ev.points >= 0) return false;
  return !ev.appeal_due_at || new Date(ev.appeal_due_at).getTime() > Date.now();
}

function pts(n: number) {
  return n > 0 ? `+${n.toFixed(2)}` : n.toFixed(2);
}
</script>

<template>
  <div class="score-panel">
    <ElRow :gutter="12">
      <ElCol :xs="24" :md="8">
        <ElCard shadow="never" class="total-card">
          <ElProgress type="dashboard" :percentage="Math.max(0, Math.min(100, score.total))" :color="band.color" :width="150">
            <template #default>
              <div class="total">{{ score.total.toFixed(1) }}</div>
              <ElTag :type="band.type" effect="dark" size="small">{{ band.label }}</ElTag>
            </template>
          </ElProgress>
          <div class="badges">
            <ElTooltip v-if="score.in_protection" :content="`新入驻保护期至 ${formatDate(score.protection_until)}：分数不会触发限制或暂停`">
              <ElTag type="success">新入驻保护期</ElTag>
            </ElTooltip>
            <ElTooltip v-if="score.shadow.active" :content="`影子期至 ${formatDate(score.shadow.until)}：分数照常计算，但不执行分档处罚`">
              <ElTag type="info">影子期</ElTag>
            </ElTooltip>
          </div>
          <div class="kv">
            <span>维度基础分 {{ score.base.toFixed(1) }}</span>
            <span class="plus">加分 +{{ score.bonus.toFixed(1) }}</span>
            <span class="minus">扣分 −{{ score.penalty.toFixed(1) }}</span>
          </div>
          <div class="kv">
            <span v-if="score.change_7d !== null">
              近 7 天
              <b :class="score.change_7d >= 0 ? 'plus' : 'minus'">{{ score.change_7d >= 0 ? '+' : '' }}{{ score.change_7d.toFixed(1) }}</b>
            </span>
            <span v-if="score.percentile !== null">超过同角色 {{ score.percentile.toFixed(0) }}% 的伙伴</span>
          </div>
          <div class="muted">模型 v{{ score.model_version ?? '-' }} · 统计日 {{ score.stat_date ?? '-' }}</div>
        </ElCard>
      </ElCol>
      <ElCol :xs="24" :md="8">
        <ElCard shadow="never" header="维度雷达">
          <ScoreChart v-if="score.dims.length" :option="radarOption" height="240px" />
          <ElEmpty v-else description="暂无数据" :image-size="60" />
        </ElCard>
      </ElCol>
      <ElCol :xs="24" :md="8">
        <ElCard shadow="never" header="近 90 天趋势">
          <ScoreChart v-if="trend?.points?.length" :option="trendOption" height="240px" />
          <ElEmpty v-else description="暂无趋势" :image-size="60" />
        </ElCard>
      </ElCol>
    </ElRow>

    <ElAlert v-for="(a, i) in score.advice" :key="i" type="success" :closable="false" show-icon class="mt-12px">
      <template #title>{{ a.text }}<b v-if="a.gain"> （预计 +{{ a.gain.toFixed(1) }} 分）</b></template>
    </ElAlert>

    <ElCard shadow="never" header="标签" class="mt-12px">
      <div class="tags">
        <ElTooltip v-for="t in score.tags" :key="t.code" :content="`${t.rule_text || t.reason || ''}${t.expires_at ? ` · 有效期至 ${formatDate(t.expires_at)}` : ''} · ${VISIBILITY[t.visibility]}`">
          <ElTag :color="t.color || undefined" :effect="t.color ? 'dark' : 'light'">{{ t.name }}</ElTag>
        </ElTooltip>
        <span v-if="!score.tags.length" class="muted">还没有标签</span>
      </div>
      <div v-if="score.next_tags.length" class="next-tags">
        <div v-for="n in score.next_tags" :key="n.code" class="muted">
          距离「{{ n.name }}」还差：{{ n.gaps.join('；') }}
        </div>
      </div>
    </ElCard>

    <ElCard shadow="never" header="维度与指标拆解" class="mt-12px">
      <ElTable :data="score.dims" row-key="code" size="small">
        <ElTableColumn type="expand">
          <template #default="{ row }">
            <ElTable :data="row.indicators" size="small" class="inner">
              <ElTableColumn label="指标" prop="name" min-width="180" />
              <ElTableColumn label="权重" prop="weight" width="70" />
              <ElTableColumn label="实际值" width="120">
                <template #default="{ row: ind }">{{ ind.raw === null ? '-' : `${Number(ind.raw).toFixed(2)}${ind.unit ?? ''}` }}</template>
              </ElTableColumn>
              <ElTableColumn label="好 / 差线" width="140">
                <template #default="{ row: ind }">
                  <span v-if="ind.x_good !== null && ind.x_good !== undefined">满分 {{ ind.x_good }}</span>
                  <span v-else>{{ ind.good ?? '-' }} / {{ ind.bad ?? '-' }}</span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="样本" prop="sample_n" width="70" />
              <ElTableColumn label="得分" width="150">
                <template #default="{ row: ind }">
                  {{ Number(ind.norm).toFixed(1) }}
                  <ElTooltip v-if="ind.shrunk" content="样本较少，分数向 70 收缩，样本多了会更接近实际表现">
                    <ElTag size="small" type="info">小样本</ElTag>
                  </ElTooltip>
                </template>
              </ElTableColumn>
            </ElTable>
          </template>
        </ElTableColumn>
        <ElTableColumn label="维度" prop="name" min-width="140" />
        <ElTableColumn label="权重" prop="weight" width="80" />
        <ElTableColumn label="维度分" width="200">
          <template #default="{ row }">
            <ElProgress v-if="row.applicable" :percentage="Math.round(row.score)" :stroke-width="10" />
            <ElTag v-else size="small" type="info">不适用</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="贡献分" width="100">
          <template #default="{ row }">{{ row.applicable ? Number(row.contribution).toFixed(2) : '-' }}</template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <ElCard v-if="events" shadow="never" header="奖惩明细" class="mt-12px">
      <ElTable :data="events" size="small">
        <ElTableColumn label="事件" min-width="150">
          <template #default="{ row }">
            <div>{{ row.type_name }}</div>
            <div class="muted">{{ row.reason }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="来源" width="150">
          <template #default="{ row }">{{ row.source_ref_type ? `${row.source_ref_type} ${row.source_ref_id ?? ''}` : '-' }}</template>
        </ElTableColumn>
        <ElTableColumn label="原分值" width="80">
          <template #default="{ row }"><span :class="row.points >= 0 ? 'plus' : 'minus'">{{ pts(row.points) }}</span></template>
        </ElTableColumn>
        <ElTableColumn label="当前" width="80">
          <template #default="{ row }">{{ pts(row.current_points) }}</template>
        </ElTableColumn>
        <ElTableColumn label="失效时间" width="110">
          <template #default="{ row }">{{ formatDate(row.decay_until) }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="90">
          <template #default="{ row }">
            <ElTag size="small" :type="SCORE_EVENT_STATUS[row.status as ScoreEvent['status']]?.type ?? 'info'">
              {{ SCORE_EVENT_STATUS[row.status as ScoreEvent['status']]?.label ?? row.status }}
            </ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="时间" width="140">
          <template #default="{ row }">{{ formatTime(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="90" fixed="right">
          <template #default="{ row }">
            <ElButton v-if="canAppeal(row)" link type="primary" @click="emit('appeal', row)">申诉</ElButton>
            <ElButton v-if="readonly && row.status !== 'REVOKED'" link type="danger" @click="emit('revoke', row)">撤销</ElButton>
          </template>
        </ElTableColumn>
        <template #empty><ElEmpty description="没有奖惩事件" :image-size="60" /></template>
      </ElTable>
    </ElCard>
  </div>
</template>

<style scoped lang="scss">
.total-card {
  text-align: center;
  .total {
    font-size: 30px;
    font-weight: 700;
    line-height: 1.2;
  }
}
.badges {
  margin: 8px 0;
  display: flex;
  justify-content: center;
  gap: 6px;
}
.kv {
  display: flex;
  justify-content: center;
  gap: 12px;
  font-size: 13px;
  margin-bottom: 4px;
}
.plus {
  color: var(--el-color-success);
}
.minus {
  color: var(--el-color-danger);
}
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.next-tags {
  margin-top: 8px;
}
.inner {
  margin: 0 24px;
  width: calc(100% - 48px);
}
</style>
