<script setup lang="ts">
import { computed, onActivated, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton, ElEmpty, ElMessage, ElMessageBox, ElSkeleton, ElTabPane, ElTabs, ElTag } from 'element-plus';
import { EditPen, Refresh, Share } from '@element-plus/icons-vue';
import type { ECOption } from '@/hooks/common/echarts';
import { jdy2EscapeHtml as esc } from '@/utils/jdy2-safe-url';
import type { SurveyFull, SurveyStats, SurveyStatsQuestion } from '@/service/api/survey';
import { downloadSurveyFile, fetchSurvey, fetchSurveyStats, surveyErrorInfo, surveyErrorMessage } from '@/service/api/survey';
import { useTabStore } from '@/store/modules/tab';
import { STATUS_META, formatDuration } from '../shared/question-types';
import ShareDialog from '../list/modules/share-dialog.vue';
import EChart from './modules/echart.vue';
import QuestionStat from './modules/question-stat.vue';
import ResponsesTab from './modules/responses-tab.vue';

/**
 * 问卷统计与答卷：/survey/stats?id=<问卷id>（multiTab，每份问卷一个页签）。
 * Tab「统计分析」：概览卡 + 30 天趋势 + 逐题统计；Tab「答卷明细」：表格 / 详情 / 删除 / Excel 导出。
 */
defineOptions({ name: 'SurveyStats' });

const route = useRoute();
const router = useRouter();
const tabStore = useTabStore();

const surveyId = computed(() => {
  const raw = route.query.id;
  const n = Number(Array.isArray(raw) ? raw[0] : raw);
  return Number.isInteger(n) && n > 0 ? n : 0;
});

const loading = ref(true);
const error = ref('');
const survey = ref<SurveyFull | null>(null);
const stats = ref<SurveyStats | null>(null);
const activeTab = ref<'stats' | 'responses'>('stats');
const shareVisible = ref(false);
const responsesRef = ref<InstanceType<typeof ResponsesTab> | null>(null);

const schema = computed(() => survey.value?.published_schema ?? survey.value?.schema ?? null);
const color = computed(() => schema.value?.theme.color ?? '#4f6bff');

async function load(fresh = false) {
  if (!surveyId.value) {
    error.value = '链接不完整：缺少问卷编号';
    loading.value = false;
    return;
  }
  loading.value = true;
  error.value = '';
  try {
    const [s, st] = await Promise.all([fetchSurvey(surveyId.value), fetchSurveyStats(surveyId.value, fresh)]);
    survey.value = s;
    stats.value = st;
    tabStore.setTabLabel(`统计 · ${s.title}`);
  } catch (e) {
    error.value = surveyErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}
onMounted(() => load());

/** 从导出的 Excel 里点附件链接进来：/survey/stats?id=&file=&exp=&sig= */
let asking = false;
async function openLinkedFile() {
  const one = (v: unknown) => String((Array.isArray(v) ? v[0] : v) ?? '');
  const file = one(route.query.file);
  if (!file || asking || route.name !== 'survey_stats') return;
  asking = true;
  const signed = { exp: one(route.query.exp), sig: one(route.query.sig) };
  try {
    // 地址里的附件参数用完就去掉，免得刷新页面又弹一次
    await router.replace({ query: { id: route.query.id } });
    await ElMessageBox.confirm('要下载这个答卷附件吗？', '下载附件', { confirmButtonText: '下载', cancelButtonText: '取消', type: 'info' });
    await downloadSurveyFile(file, '附件', signed);
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') ElMessage.error((await surveyErrorInfo(e, '下载失败')).message);
  } finally {
    asking = false;
  }
}
onMounted(openLinkedFile);
onActivated(openLinkedFile);

const trendOption = computed<ECOption>(() => {
  const t = stats.value?.trend ?? [];
  return {
    grid: { left: 8, right: 16, top: 16, bottom: 4, containLabel: true },
    tooltip: { trigger: 'axis', formatter: (p: any) => `${esc(p[0].axisValue)}<br/>${esc(p[0].value)} 份` },
    xAxis: { type: 'category', boundaryGap: false, data: t.map((d) => d.date.slice(5)), axisLine: { show: false }, axisTick: { show: false } },
    yAxis: { type: 'value', minInterval: 1, splitLine: { lineStyle: { type: 'dashed' } } },
    series: [
      {
        type: 'line',
        smooth: true,
        symbol: 'circle',
        symbolSize: 6,
        data: t.map((d) => d.count),
        lineStyle: { width: 3, color: color.value },
        itemStyle: { color: color.value },
        areaStyle: { color: `${color.value}22` },
      },
    ],
  };
});

const bandOption = computed<ECOption>(() => {
  const b = stats.value?.exam?.bands ?? [];
  const colors = ['#ef4444', '#f59e0b', '#eab308', '#22c55e', '#16a34a'];
  return {
    grid: { left: 8, right: 8, top: 22, bottom: 4, containLabel: true },
    tooltip: { trigger: 'axis', formatter: (p: any) => `得分率 ${esc(p[0].axisValue)}<br/>${esc(p[0].value)} 人` },
    xAxis: { type: 'category', data: b.map((x) => x.label), axisTick: { show: false }, axisLine: { show: false } },
    yAxis: { type: 'value', minInterval: 1, splitLine: { lineStyle: { type: 'dashed' } } },
    series: [
      {
        type: 'bar',
        barMaxWidth: 40,
        data: b.map((x, i) => ({ value: x.count, itemStyle: { color: colors[i], borderRadius: [6, 6, 0, 0] } })),
        label: { show: true, position: 'top', formatter: (p: any) => (p.value ? p.value : '') },
      },
    ],
  };
});

function openEditor() {
  if (!survey.value) return;
  const r = router.resolve({ name: 'survey-editor', query: { id: String(survey.value.id) } });
  window.open(r.href, '_blank');
}

function onDetail(_q: SurveyStatsQuestion) {
  activeTab.value = 'responses';
}

async function onResponsesChanged() {
  try {
    stats.value = await fetchSurveyStats(surveyId.value, true);
    if (survey.value) survey.value = await fetchSurvey(surveyId.value);
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '刷新失败'));
  }
}
</script>

<template>
  <div class="st">
    <ElSkeleton v-if="loading && !survey" :rows="8" animated class="p-16px" />
    <ElEmpty v-else-if="error" :description="error">
      <ElButton @click="load()">重试</ElButton>
    </ElEmpty>

    <template v-else-if="survey && stats">
      <header class="st__head" :style="{ '--c': color }">
        <div class="st__title-wrap">
          <h1 class="st__title">{{ survey.title }}</h1>
          <div class="st__sub">
            <ElTag :type="STATUS_META[survey.status]?.type" size="small" effect="dark">{{ STATUS_META[survey.status]?.label }}</ElTag>
            <span>v{{ survey.published_version }}</span>
            <span>·</span>
            <span>{{ survey.question_count }} 题</span>
            <span>·</span>
            <span>{{ survey.access === 'login' ? '需登录填写' : '公开填写' }}</span>
            <template v-if="stats.exam">
              <span>·</span>
              <span>考试 · 满分 {{ stats.exam.total_score }} · {{ stats.exam.pass_score }} 分及格</span>
            </template>
          </div>
        </div>
        <div class="st__actions">
          <ElButton :icon="Refresh" circle @click="load(true)" />
          <ElButton :icon="Share" @click="shareVisible = true">分享</ElButton>
          <ElButton type="primary" :icon="EditPen" @click="openEditor">编辑问卷</ElButton>
        </div>
      </header>

      <ElTabs v-model="activeTab" class="st__tabs">
        <ElTabPane label="统计分析" name="stats">
          <div class="st__kpis">
            <div class="kpi"><div class="kpi__v">{{ stats.total }}</div><div class="kpi__l">答卷总数</div></div>
            <div class="kpi"><div class="kpi__v">{{ stats.today }}</div><div class="kpi__l">今日新增</div></div>
            <div class="kpi"><div class="kpi__v kpi__v--sm">{{ formatDuration(stats.avg_duration_sec) }}</div><div class="kpi__l">平均用时</div></div>
            <div class="kpi"><div class="kpi__v kpi__v--sm">{{ stats.last_at ? stats.last_at.slice(5, 16) : '-' }}</div><div class="kpi__l">最近一份</div></div>
            <div class="kpi kpi--wide">
              <div class="kpi__l mb-4px">最近 30 天回收趋势</div>
              <EChart :option="trendOption" height="120px" />
            </div>
          </div>

          <div v-if="stats.exam && stats.exam.graded" class="st__exam">
            <div class="st__exam-kpis">
              <div class="kpi"><div class="kpi__v">{{ stats.exam.avg }}</div><div class="kpi__l">平均分</div></div>
              <div class="kpi"><div class="kpi__v text-[#16a34a]">{{ stats.exam.max }}</div><div class="kpi__l">最高分</div></div>
              <div class="kpi"><div class="kpi__v text-[#ef4444]">{{ stats.exam.min }}</div><div class="kpi__l">最低分</div></div>
              <div class="kpi">
                <div class="kpi__v">{{ stats.exam.pass_rate }}<small>%</small></div>
                <div class="kpi__l">及格率（{{ stats.exam.pass_count }}/{{ stats.exam.graded }}）</div>
              </div>
            </div>
            <div class="kpi st__exam-chart">
              <div class="kpi__l mb-4px">成绩分布（按得分率）</div>
              <EChart :option="bandOption" height="150px" />
            </div>
          </div>

          <ElEmpty v-if="!stats.total" description="还没有答卷，分享问卷链接开始收集吧">
            <ElButton type="primary" :icon="Share" @click="shareVisible = true">分享问卷</ElButton>
          </ElEmpty>
          <div v-else class="st__questions">
            <QuestionStat
              v-for="(q, i) in stats.questions"
              :key="q.id"
              :q="q"
              :index="i + 1"
              :total="stats.total"
              :color="color"
              @detail="onDetail"
            />
          </div>
        </ElTabPane>
        <ElTabPane label="答卷明细" name="responses" lazy>
          <ResponsesTab ref="responsesRef" :survey="survey" :schema="schema" @changed="onResponsesChanged" />
        </ElTabPane>
      </ElTabs>

      <ShareDialog v-model="shareVisible" :survey="survey" />
    </template>
  </div>
</template>

<style scoped lang="scss">
.st {
  padding: 16px;
}
.st__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 16px 20px;
  border-radius: 14px;
  background: linear-gradient(135deg, var(--c) 0%, color-mix(in srgb, var(--c) 70%, #000) 100%);
  color: #fff;
  margin-bottom: 14px;
}
.st__title {
  margin: 0 0 6px;
  font-size: 20px;
  font-weight: 700;
}
.st__sub {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12.5px;
  opacity: 0.9;
}
.st__actions {
  display: flex;
  flex-shrink: 0;
  gap: 8px;
}
.st__kpis {
  display: grid;
  grid-template-columns: repeat(4, minmax(120px, 1fr)) minmax(280px, 2fr);
  gap: 12px;
  margin-bottom: 14px;

  @media (max-width: 1100px) {
    grid-template-columns: repeat(2, 1fr);
  }
}
.kpi {
  padding: 14px 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
  background: var(--el-bg-color);

  &--wide {
    grid-column: span 1;
    @media (max-width: 1100px) {
      grid-column: span 2;
    }
  }
}
.kpi__v {
  font-size: 28px;
  font-weight: 700;
  line-height: 1.2;
  font-variant-numeric: tabular-nums;

  &--sm {
    font-size: 18px;
    line-height: 1.8;
  }
}
.kpi__l {
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
.st__exam {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(320px, 1.2fr);
  gap: 12px;
  margin-bottom: 14px;

  @media (max-width: 1100px) {
    grid-template-columns: 1fr;
  }
}
.st__exam-kpis {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;

  .kpi {
    border-color: color-mix(in srgb, #f59e0b 30%, transparent);
    background: color-mix(in srgb, #f59e0b 5%, var(--el-bg-color));
  }
  small {
    font-size: 14px;
    font-weight: 500;
  }
}
.st__questions {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
</style>
