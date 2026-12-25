<script setup lang="ts">
import { computed } from 'vue';
import { ElIcon, ElTag, ElTooltip } from 'element-plus';
import type { ECOption } from '@/hooks/common/echarts';
import { jdy2EscapeHtml as esc } from '@/utils/jdy2-safe-url';
import type { SurveyStatsQuestion } from '@/service/api/survey';
import { typeMeta } from '../../shared/question-types';
import EChart from './echart.vue';

/** 单题统计卡片：选择题横条 + 饼图；评分 / NPS / 滑块分布柱；矩阵热力表；排序平均名次；文本样例 */
const props = defineProps<{ q: SurveyStatsQuestion; index: number; total: number; color: string }>();
const emit = defineEmits<{ (e: 'detail', q: SurveyStatsQuestion): void }>();

const meta = computed(() => typeMeta(props.q.type));
const isChoice = computed(() => ['radio', 'checkbox', 'select', 'judge', 'scale'].includes(props.q.type));
const isScale = computed(() => ['rating', 'nps', 'slider', 'number'].includes(props.q.type));
const rateColor = computed(() => {
  const r = props.q.exam?.correct_rate ?? 0;
  return r >= 80 ? '#16a34a' : r >= 60 ? '#d97706' : '#ef4444';
});
const isMatrix = computed(() => props.q.type === 'matrix_radio' || props.q.type === 'matrix_checkbox');

const maxCount = computed(() => Math.max(1, ...(props.q.options ?? []).map((o) => o.count)));

const pieOption = computed<ECOption>(() => ({
  tooltip: { trigger: 'item', formatter: '{b}<br/>{c} 份（{d}%）' },
  series: [
    {
      type: 'pie',
      radius: ['42%', '72%'],
      center: ['50%', '50%'],
      avoidLabelOverlap: true,
      itemStyle: { borderRadius: 6, borderColor: '#fff', borderWidth: 2 },
      label: { show: false },
      data: (props.q.options ?? []).filter((o) => o.count > 0).map((o) => ({ name: o.label, value: o.count })),
    },
  ],
}));

const distOption = computed<ECOption>(() => {
  const dist = props.q.distribution ?? [];
  const npsColor = (v: number) => (props.q.type !== 'nps' ? props.color : v >= 9 ? '#16a34a' : v >= 7 ? '#f59e0b' : '#ef4444');
  return {
    grid: { left: 8, right: 8, top: 24, bottom: 4, containLabel: true },
    tooltip: { trigger: 'axis', 
      // R2-10：选项文字是问卷内容，tooltip 回调的返回值按 HTML 渲染，要转义
      formatter: (p: any) => `${esc(p[0].axisValue)}：${esc(p[0].value)} 份`,
    },
    xAxis: { type: 'category', data: dist.map((d) => String(d.value)), axisTick: { show: false }, axisLine: { show: false } },
    yAxis: { type: 'value', minInterval: 1, splitLine: { lineStyle: { type: 'dashed' } } },
    series: [
      {
        type: 'bar',
        barMaxWidth: 36,
        data: dist.map((d) => ({ value: d.count, itemStyle: { color: npsColor(d.value), borderRadius: [6, 6, 0, 0] } })),
        label: { show: true, position: 'top', formatter: (p: any) => (p.value ? p.value : '') },
      },
    ],
  };
});

function heat(percent: number) {
  const alpha = Math.min(0.85, 0.08 + percent / 120);
  return { background: `${props.color}${Math.round(alpha * 255).toString(16).padStart(2, '0')}`, color: percent > 55 ? '#fff' : 'inherit' };
}
</script>

<template>
  <section class="qs">
    <header class="qs__head">
      <div class="qs__title">
        <span class="qs__num">{{ index }}</span>
        <span class="qs__text">{{ q.title }}</span>
      </div>
      <div class="qs__meta">
        <ElTag size="small" effect="plain">
          <ElIcon class="mr-2px"><component :is="meta.icon" /></ElIcon>
          {{ meta.label }}
        </ElTag>
        <span>{{ q.answered }} / {{ total }} 人作答</span>
        <span v-if="q.mismatched">另有 {{ q.mismatched }} 份是改题型前填的，没有计入</span>
      </div>
    </header>

    <div v-if="q.exam" class="qs__exam">
      <span class="qs__rate" :style="{ color: rateColor }">正确率 {{ q.exam.correct_rate }}%</span>
      <span>答对 {{ q.exam.right }}</span>
      <span v-if="q.exam.partial">部分对 {{ q.exam.partial }}</span>
      <span>答错/未答 {{ q.exam.wrong }}</span>
      <span>分值 {{ q.exam.max }}</span>
      <span class="qs__answer" :title="q.exam.answer">正确答案：{{ q.exam.answer }}</span>
    </div>

    <!-- 选择题 -->
    <div v-if="isChoice" class="qs__choice">
      <ul class="bars">
        <li v-for="o in q.options" :key="o.id" class="bars__row">
          <div class="bars__label" :title="o.label">{{ o.label }}</div>
          <div class="bars__track">
            <div class="bars__fill" :style="{ width: `${(o.count / maxCount) * 100}%`, background: color }" />
          </div>
          <div class="bars__val">{{ o.count }} <small>({{ o.percent }}%)</small></div>
          <ElTooltip v-if="o.others.length" placement="top">
            <template #content>
              <div v-for="(t, i) in o.others" :key="i">· {{ t }}</div>
            </template>
            <span class="bars__others">{{ o.others.length }} 条填写</span>
          </ElTooltip>
        </li>
      </ul>
      <div v-if="q.answered" class="qs__pie"><EChart :option="pieOption" height="200px" /></div>
    </div>

    <!-- 评分 / NPS / 滑块 -->
    <div v-else-if="isScale" class="qs__scale">
      <div class="qs__kpis">
        <div class="kpi">
          <div class="kpi__v">{{ q.avg ?? 0 }}</div>
          <div class="kpi__l">{{ q.type === 'number' ? '平均值' : '平均分' }}</div>
        </div>
        <template v-if="q.type === 'number' && q.answered">
          <div class="kpi"><div class="kpi__v">{{ q.min ?? '-' }}</div><div class="kpi__l">最小值</div></div>
          <div class="kpi"><div class="kpi__v">{{ q.max ?? '-' }}</div><div class="kpi__l">最大值</div></div>
          <div class="kpi"><div class="kpi__v">{{ q.sum ?? '-' }}</div><div class="kpi__l">合计</div></div>
        </template>
        <template v-if="q.nps">
          <div class="kpi kpi--nps">
            <div class="kpi__v" :style="{ color: q.nps.score >= 0 ? '#16a34a' : '#ef4444' }">{{ q.nps.score }}</div>
            <div class="kpi__l">NPS</div>
          </div>
          <div class="kpi"><div class="kpi__v text-[#16a34a]">{{ q.nps.promoters }}</div><div class="kpi__l">推荐者 9-10</div></div>
          <div class="kpi"><div class="kpi__v text-[#f59e0b]">{{ q.nps.passives }}</div><div class="kpi__l">中立者 7-8</div></div>
          <div class="kpi"><div class="kpi__v text-[#ef4444]">{{ q.nps.detractors }}</div><div class="kpi__l">贬损者 0-6</div></div>
        </template>
      </div>
      <EChart v-if="q.answered" :option="distOption" height="200px" />
    </div>

    <!-- 矩阵 -->
    <div v-else-if="isMatrix" class="qs__matrix">
      <table class="mtx">
        <thead>
          <tr>
            <th></th>
            <th v-for="c in q.columns" :key="c.id">{{ c.label }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in q.rows" :key="r.id">
            <td class="mtx__row">{{ r.label }}</td>
            <td v-for="(cell, i) in r.cells" :key="i" class="mtx__cell" :style="heat(cell.percent)">
              {{ cell.count }}<small>{{ cell.percent }}%</small>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- 排序 -->
    <div v-else-if="q.type === 'sort'" class="qs__sort">
      <table class="mtx">
        <thead>
          <tr><th>名次</th><th>项目</th><th>平均名次</th><th>排第一次数</th></tr>
        </thead>
        <tbody>
          <tr v-for="(r, i) in q.rows" :key="r.id">
            <td><span class="rank" :class="{ 'rank--top': i < 3 }">{{ i + 1 }}</span></td>
            <td class="mtx__row">{{ r.label }}</td>
            <td>{{ r.avg_rank }}</td>
            <td>{{ r.first_count }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- 文本 / 日期 / 文件 / 联系方式 -->
    <div v-else class="qs__text-list">
      <ul v-if="q.samples?.length">
        <li v-for="s in q.samples" :key="s.response_id">
          <span class="qs__sample">{{ s.text }}</span>
          <span class="qs__sample-time">{{ s.submitted_at.slice(5, 16) }}</span>
        </li>
      </ul>
      <p v-else class="qs__empty">暂无作答</p>
      <a v-if="q.answered > (q.samples?.length ?? 0)" class="qs__more" @click="emit('detail', q)">
        查看全部 {{ q.answered }} 条 →
      </a>
    </div>
  </section>
</template>

<style scoped lang="scss">
.qs {
  padding: 16px 18px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 14px;
  background: var(--el-bg-color);
}
.qs__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}
.qs__title {
  display: flex;
  gap: 8px;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.5;
}
.qs__num {
  flex-shrink: 0;
  min-width: 22px;
  height: 22px;
  border-radius: 6px;
  background: var(--el-fill-color);
  font-size: 12px;
  line-height: 22px;
  text-align: center;
  color: var(--el-text-color-secondary);
}
.qs__meta {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 10px;
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
.qs__exam {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 14px;
  margin: -4px 0 12px;
  padding: 7px 12px;
  border-radius: 8px;
  background: color-mix(in srgb, #f59e0b 7%, transparent);
  font-size: 12.5px;
  color: var(--el-text-color-regular);
}
.qs__rate {
  font-weight: 700;
}
.qs__answer {
  min-width: 0;
  max-width: 100%;
  overflow: hidden;
  color: var(--el-color-success);
  white-space: nowrap;
  text-overflow: ellipsis;
}
.qs__choice {
  display: grid;
  grid-template-columns: 1fr 220px;
  gap: 12px;
  align-items: center;

  @media (max-width: 900px) {
    grid-template-columns: 1fr;
  }
}
.bars {
  margin: 0;
  padding: 0;
  list-style: none;
}
.bars__row {
  display: grid;
  grid-template-columns: minmax(80px, 160px) 1fr 86px auto;
  gap: 10px;
  align-items: center;
  padding: 5px 0;
  font-size: 13px;
}
.bars__label {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.bars__track {
  height: 10px;
  overflow: hidden;
  border-radius: 999px;
  background: var(--el-fill-color);
}
.bars__fill {
  height: 100%;
  border-radius: 999px;
  transition: width 0.4s ease;
}
.bars__val {
  text-align: right;
  font-variant-numeric: tabular-nums;

  small {
    color: var(--el-text-color-secondary);
  }
}
.bars__others {
  font-size: 12px;
  color: var(--el-color-primary);
  cursor: pointer;
}
.qs__kpis {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 6px;
}
.kpi {
  min-width: 96px;
  padding: 8px 12px;
  border-radius: 10px;
  background: var(--el-fill-color-lighter);
  text-align: center;

  &--nps {
    background: var(--el-color-primary-light-9);
  }
}
.kpi__v {
  font-size: 22px;
  font-weight: 700;
  line-height: 1.2;
  font-variant-numeric: tabular-nums;
}
.kpi__l {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.mtx {
  width: 100%;
  border-collapse: separate;
  border-spacing: 3px;
  font-size: 13px;

  th {
    padding: 6px 8px;
    font-weight: 500;
    color: var(--el-text-color-secondary);
  }
  td {
    padding: 8px;
    border-radius: 8px;
    text-align: center;
  }
}
.mtx__row {
  text-align: left !important;
  font-weight: 500;
}
.mtx__cell {
  font-variant-numeric: tabular-nums;

  small {
    display: block;
    opacity: 0.8;
    font-size: 11px;
  }
}
.rank {
  display: inline-block;
  width: 22px;
  height: 22px;
  border-radius: 50%;
  background: var(--el-fill-color);
  font-size: 12px;
  line-height: 22px;

  &--top {
    background: var(--el-color-warning-light-7);
    color: var(--el-color-warning-dark-2);
    font-weight: 600;
  }
}
.qs__text-list ul {
  margin: 0;
  padding: 0;
  list-style: none;
  li {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 7px 0;
    border-bottom: 1px dashed var(--el-border-color-lighter);
    font-size: 13px;
  }
}
.qs__sample {
  overflow: hidden;
  white-space: pre-wrap;
  word-break: break-word;
}
.qs__sample-time {
  flex-shrink: 0;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.qs__empty {
  margin: 0;
  font-size: 13px;
  color: var(--el-text-color-placeholder);
}
.qs__more {
  display: inline-block;
  margin-top: 8px;
  font-size: 12.5px;
  color: var(--el-color-primary);
  cursor: pointer;
}
</style>
