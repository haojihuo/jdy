<script setup lang="ts">
import { computed } from 'vue';
import { ElProgress, ElTag, ElTooltip } from 'element-plus';
import type { HsResearchCardView } from '@/service/api/hardsys';
import type { PmState } from '../composables/use-pm';

/**
 * 中栏：阶段导航（需求 → 研究 → 提问 → 计划书 → 原型 → 开发 → 部署）+ 实时统计 + 研究卡列表 + 右下角资源占位。
 * 第 2 批只有前四段是真的，后三段占位（第 3/4/5 批）。
 */
const props = defineProps<{ pm: PmState; systemStatus: string }>();
const emit = defineEmits<{ (e: 'open-tab', tab: string): void; (e: 'open-card', card: HsResearchCardView): void }>();

const status = computed(() => props.pm.status.value);
const stats = computed(() => props.pm.stats);
const cards = computed(() => props.pm.cards.value);
const completeness = computed(() => Math.round(props.pm.stats.completeness || 0));

type StageState = 'done' | 'active' | 'todo' | 'placeholder';
interface Stage {
  key: string;
  label: string;
  state: StageState;
  tab?: string;
  hint?: string;
}

const PROTO_STEP: Record<string, string> = { generating: '生成中', building: '构建中', shooting: '截图中', judging: '评审中', fixing: '修正中', ready: '待批准', approved: '已批准', failed: '失败', superseded: '已过期' };
const protoState = computed<StageState>(() => {
  const p = props.pm.proto;
  if (p.status === 'approved' || ['developing', 'testing', 'delivered', 'deployed'].includes(props.systemStatus)) return 'done';
  if (p.status && p.status !== 'superseded') return 'active';
  return status.value === 'approved' || props.systemStatus === 'prototyping' ? 'todo' : 'placeholder';
});
const protoHint = computed(() => {
  const p = props.pm.proto;
  if (!p.status) return status.value === 'approved' ? '计划书已批准，可生成原型' : '计划书批准后生成';
  const label = PROTO_STEP[p.status] ?? p.status;
  const score = typeof p.avg === 'number' ? ` · 评分 ${p.avg.toFixed(2)}` : '';
  return `v${p.version} ${label}${p.step && props.pm.protoBusy.value ? ` · ${p.step}` : score}`;
});

/** 第 4 批：开发 / 测试 = 代码流水线 */
const PIPE_STEP: Record<string, string> = { spec: '代码规格', backend: '后端代码', frontend: '前端代码', assemble: '装配', selfcheck: '自检', deploy: '部署沙箱', deliver: '交付' };
const devState = computed<StageState>(() => {
  const p = props.pm.pipeline;
  if (p.status === 'succeeded') return 'done';
  if (props.pm.pipelineBusy.value || p.status === 'failed' || p.status === 'stuck') return 'active';
  if (props.pm.proto.status === 'approved' || props.systemStatus === 'developing') return 'todo';
  return 'placeholder';
});
const devHint = computed(() => {
  const p = props.pm.pipeline;
  if (!p.status) return props.pm.proto.status === 'approved' ? '原型已批准，可开始开发' : '原型批准后开始';
  const st: Record<string, string> = { queued: '排队中', running: '开发中', stuck: '卡住', failed: '失败', succeeded: '已交付', cancelled: '已取消' };
  return `v${p.version} ${st[p.status] ?? p.status}${props.pm.pipelineBusy.value ? ` · ${PIPE_STEP[p.step] ?? p.step}` : ''}`;
});

const stages = computed<Stage[]>(() => {
  const s = status.value;
  const hasReport = !!props.pm.overview.value?.report;
  const planState: StageState = s === 'approved' ? 'done' : s === 'plan_ready' || s === 'planning' ? 'active' : 'todo';
  const researchState: StageState = hasReport ? 'done' : s === 'researching' || s === 'reporting' ? 'active' : cards.value.length ? 'active' : 'todo';
  const askState: StageState =
    completeness.value >= 95 || s === 'plan_ready' || s === 'approved' ? 'done' : s === 'thinking' || s === 'asking' ? 'active' : 'todo';
  return [
    { key: 'brief', label: '一句话需求', state: 'done', tab: 'requirements' },
    { key: 'research', label: '联网研究', state: researchState, tab: 'research', hint: `${stats.value.sources} 来源 · ${stats.value.standards} 标准 · ${stats.value.competitors} 竞品` },
    { key: 'ask', label: '挖需求', state: askState, tab: 'requirements', hint: `完整度 ${completeness.value}% · 已答 ${stats.value.answered}/${stats.value.questions}` },
    { key: 'plan', label: '计划书', state: planState, tab: 'plan' },
    { key: 'proto', label: '原型', state: protoState.value, tab: 'preview', hint: protoHint.value },
    { key: 'dev', label: '开发 / 测试', state: devState.value, tab: props.pm.pipeline.status === 'succeeded' ? 'output' : 'develop', hint: devHint.value },
    { key: 'deploy', label: '部署', state: props.systemStatus === 'deployed' ? 'done' : 'placeholder', tab: 'deploy', hint: props.systemStatus === 'deployed' ? '沙箱运行中' : '第 5 批' },
  ];
});

const kindLabel: Record<string, string> = { standard: '标准', regulation: '法规', industry: '行业', competitor: '竞品', concept: '概念' };
const cardStatus: Record<string, { text: string; type: 'success' | 'warning' | 'info' | 'danger' | 'primary' }> = {
  pending: { text: '待研究', type: 'info' },
  researching: { text: '研究中', type: 'primary' },
  done: { text: '已互证', type: 'success' },
  unverified: { text: '部分未证', type: 'warning' },
  skipped: { text: '没查到', type: 'danger' },
};

function fmtMs(ms: number) {
  if (!ms) return '0s';
  const s = Math.round(ms / 1000);
  if (s < 60) return `${s}s`;
  return `${Math.floor(s / 60)}m${s % 60}s`;
}
function fmtK(n: number) {
  if (n >= 1_000_000) return `${(n / 1_000_000).toFixed(2)}M`;
  if (n >= 1000) return `${(n / 1000).toFixed(1)}k`;
  return String(n);
}
</script>

<template>
  <div class="hs-stage h-full flex flex-col overflow-hidden">
    <div class="shrink-0 px-12px pt-12px">
      <div class="mb-6px flex items-center justify-between">
        <span class="text-12px text-#909399">需求完整度</span>
        <span class="text-13px font-600" :class="completeness >= 95 ? 'text-#67c23a' : 'text-#409eff'">{{ completeness }}% / 95%</span>
      </div>
      <ElProgress :percentage="Math.min(100, completeness)" :show-text="false" :stroke-width="8" :color="completeness >= 95 ? '#67c23a' : '#409eff'" />
    </div>

    <div class="shrink-0 px-8px py-10px">
      <div v-for="(st, i) in stages" :key="st.key" class="hs-stage-row" :class="`is-${st.state}`" @click="st.tab && emit('open-tab', st.tab)">
        <div class="hs-stage-line">
          <span class="hs-stage-dot">{{ st.state === 'done' ? '✓' : i + 1 }}</span>
          <span v-if="i < stages.length - 1" class="hs-stage-bar" />
        </div>
        <div class="min-w-0 flex-1">
          <div class="flex items-center gap-6px">
            <span class="text-13px" :class="st.state === 'placeholder' ? 'text-#c0c4cc' : 'font-500'">{{ st.label }}</span>
            <span v-if="st.state === 'active'" class="hs-dot" />
          </div>
          <div v-if="st.hint" class="truncate text-11px text-#909399">{{ st.hint }}</div>
        </div>
      </div>
    </div>

    <div class="shrink-0 mx-12px rounded-8px bg-#f7f8fa p-10px">
      <div class="mb-6px text-12px text-#909399">实时统计</div>
      <div class="grid grid-cols-3 gap-y-8px text-center">
        <div><div class="text-16px font-600">{{ stats.sources }}</div><div class="text-11px text-#909399">来源</div></div>
        <div><div class="text-16px font-600">{{ stats.standards }}</div><div class="text-11px text-#909399">标准 / 法规</div></div>
        <div><div class="text-16px font-600">{{ stats.competitors }}</div><div class="text-11px text-#909399">竞品</div></div>
        <div><div class="text-16px font-600">{{ stats.searches }}</div><div class="text-11px text-#909399">检索</div></div>
        <div><div class="text-16px font-600">{{ stats.reads }}</div><div class="text-11px text-#909399">阅读</div></div>
        <div><div class="text-16px font-600">{{ fmtMs(stats.thinking_ms) }}</div><div class="text-11px text-#909399">思考时长</div></div>
      </div>
      <div class="mt-6px text-center text-11px text-#c0c4cc">tokens {{ fmtK(stats.prompt_tokens) }} 入 / {{ fmtK(stats.completion_tokens) }} 出</div>
    </div>

    <div class="mt-10px min-h-0 flex-1 overflow-y-auto px-12px">
      <div class="mb-6px flex items-center justify-between">
        <span class="text-12px text-#909399">研究卡（{{ cards.length }}）</span>
        <button type="button" class="text-12px text-#409eff" @click="emit('open-tab', 'research')">看报告</button>
      </div>
      <div v-if="!cards.length" class="py-16px text-center text-12px text-#c0c4cc">{{ status === 'researching' ? '正在识别术语…' : '还没有研究卡' }}</div>
      <div v-for="c in cards" :key="c.id" class="hs-rcard" @click="emit('open-card', c)">
        <div class="flex items-center justify-between gap-6px">
          <ElTooltip :content="c.term" placement="top" :show-after="400">
            <span class="truncate text-13px font-500">{{ c.term }}</span>
          </ElTooltip>
          <ElTag size="small" :type="cardStatus[c.status]?.type ?? 'info'" effect="light" class="shrink-0">{{ cardStatus[c.status]?.text ?? c.status }}</ElTag>
        </div>
        <div class="mt-4px flex items-center gap-8px text-11px text-#909399">
          <span>{{ kindLabel[c.kind] ?? c.kind }}</span>
          <span>问 {{ c.questions_answered }}/{{ c.questions_total }}</span>
          <span>结论 {{ c.verified }}/{{ c.findings }}</span>
          <span>检索 {{ c.searches }}</span>
          <span>读 {{ c.reads }}</span>
        </div>
      </div>
    </div>

    <div class="shrink-0 border-t border-#ebeef5 px-12px py-8px text-11px text-#c0c4cc">
      <div class="flex items-center justify-between">
        <span>资源</span>
        <span>{{ pm.protoBusy.value ? '原型构建 / 截图容器运行中' : '沙箱未分配（部署时分配）' }}</span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.hs-stage-row {
  display: flex;
  gap: 10px;
  padding: 2px 4px;
  cursor: pointer;
  border-radius: 6px;
}
.hs-stage-row:hover {
  background: #f5f7fa;
}
.hs-stage-line {
  display: flex;
  flex-direction: column;
  align-items: center;
  width: 20px;
}
.hs-stage-dot {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  background: #e4e7ed;
  color: #909399;
  flex-shrink: 0;
}
.hs-stage-bar {
  width: 2px;
  flex: 1;
  min-height: 14px;
  background: #e4e7ed;
}
.is-done .hs-stage-dot {
  background: #67c23a;
  color: #fff;
}
.is-done .hs-stage-bar {
  background: #b3e19d;
}
.is-active .hs-stage-dot {
  background: #409eff;
  color: #fff;
}
.is-placeholder {
  cursor: default;
}
.hs-rcard {
  padding: 8px 10px;
  margin-bottom: 8px;
  border: 1px solid #ebeef5;
  border-radius: 8px;
  background: #fff;
  cursor: pointer;
}
.hs-rcard:hover {
  border-color: #c6e2ff;
}
.hs-dot {
  display: inline-block;
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #409eff;
  animation: hs-pulse 1.2s ease-in-out infinite;
}
@keyframes hs-pulse {
  0%,
  100% {
    opacity: 0.25;
  }
  50% {
    opacity: 1;
  }
}
</style>
