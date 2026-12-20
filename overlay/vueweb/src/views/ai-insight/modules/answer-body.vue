<script setup lang="ts">
import { computed } from 'vue';
import type { AiInsightVerification } from '@/service/api/ai-insight';
import { type BlurRevealer, createBlurRevealer } from '../utils/blur-reveal';
import {
  type AnswerSegment,
  extractChartTable,
  hasBlocks,
  renderMarkdown,
  sanitizeHtml,
  splitSegments,
  splitTrailingCaliber,
  traceNumbers,
} from '../utils/markdown';
import { describeSource } from '../utils/source';
import AnswerChart from './answer-chart.vue';
import DataTable from './data-table.vue';
import KpiCards from './kpi-cards.vue';

/**
 * 回答正文：Markdown 段 + 结构化块（jdy:kpi / jdy:table / jdy:chart）按顺序渲染。
 *  - Markdown 段：轻量渲染 + 流式期间逐字模糊浮现（每段一个 revealer，块把文字隔开后各自接着播）；
 *  - 块：服务端回填过的 JSON 交给对应组件；还没闭合的围栏显示骨架；JSON 坏了退化成代码块；
 *  - 老式回答（没有块）：结束后从第一张数字表格自动画一张图；
 *  - 完成后：叙述里能对上工具结果的数字可悬停看来源（verification.traced），
 *    结尾的口径引用抠出来交给父组件做口径卡（caliber）。
 */
const props = defineProps<{
  answer: string;
  /** 还在流式输出 */
  streaming: boolean;
  /** 需要逐字动画（流式进行中或刚结束、动画还没播完） */
  animating: boolean;
  /** 本轮已完成（决定要不要给老式回答补图） */
  done: boolean;
  /** 服务端核对结果（done 后才有） */
  verification?: AiInsightVerification | null;
  /** 允许表格点行「看明细」 */
  canAsk?: boolean;
}>();
const emit = defineEmits<{ ask: [question: string] }>();

const revealers = new Map<number, BlurRevealer>();

/** 完成且动画播完后，结尾的口径引用不再渲染进正文 */
const settledDone = computed(() => props.done && !props.animating);

const split = computed(() =>
  settledDone.value ? splitTrailingCaliber(props.answer) : { body: props.answer, caliber: null },
);

const traced = computed(() => (settledDone.value ? (props.verification?.traced ?? []) : []));

function tip(step: number): string {
  return describeSource(step, props.verification?.sources?.[String(step)]);
}

function revealer(i: number): BlurRevealer {
  let r = revealers.get(i);
  if (!r) {
    r = createBlurRevealer();
    revealers.set(i, r);
  }
  return r;
}

const segments = computed<AnswerSegment[]>(() => splitSegments(split.value.body));

const rendered = computed(() =>
  segments.value.map((seg, i) => {
    if (seg.kind !== 'md') return { seg, html: '' };
    let html = renderMarkdown(seg.markdown, { streaming: props.streaming });
    if (props.animating) html = revealer(i).decorate(html);
    else if (traced.value.length) html = sanitizeHtml(traceNumbers(html, traced.value, tip));
    return { seg, html };
  }),
);

const legacyChart = computed(() =>
  props.done && !props.animating && !hasBlocks(props.answer) ? extractChartTable(props.answer) : null,
);

const PENDING_LABEL: Record<string, string> = { kpi: '正在整理指标…', table: '正在整理表格…', chart: '正在绘制图表…' };

function onClick(e: MouseEvent) {
  const target = e.target as HTMLElement | null;
  const more = target?.closest('.md-table-more');
  if (!more) return;
  const wrap = more.closest('.md-table-wrap');
  if (!wrap) return;
  const expanded = wrap.classList.toggle('is-expanded');
  more.textContent = expanded ? '收起' : `展开全部 ${more.getAttribute('data-more')} 行`;
}

/** 所有段的逐字动画都播完了 */
function settled(): boolean {
  for (const r of revealers.values()) if (!r.settled()) return false;
  return true;
}

defineExpose({ settled });
</script>

<template>
  <div class="ai-answer" @click="onClick">
    <template v-for="(item, i) in rendered" :key="i">
      <!-- eslint-disable-next-line vue/no-v-html -- 已过 DOMPurify -->
      <div v-if="item.seg.kind === 'md'" class="ai-markdown" v-html="item.html" />

      <template v-else>
        <div v-if="!item.seg.complete" class="ai-block-pending">
          <span class="ai-block-pending__dot" />
          {{ PENDING_LABEL[item.seg.type] }}
        </div>
        <pre v-else-if="!item.seg.data" class="ai-block-raw"><code>{{ item.seg.raw }}</code></pre>
        <KpiCards v-else-if="item.seg.type === 'kpi'" :items="(item.seg.data.items as any) ?? []" />
        <DataTable
          v-else-if="item.seg.type === 'table'"
          :block="item.seg.data as any"
          :can-ask="canAsk && settledDone"
          @ask="emit('ask', $event)"
        />
        <AnswerChart v-else-if="item.seg.type === 'chart'" :block="item.seg.data as any" />
      </template>
    </template>

    <div v-if="legacyChart" class="ai-answer__fade">
      <AnswerChart :table="legacyChart" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-answer {
  margin-top: 6px;
  font-size: 15px;
  line-height: 1.8;
  color: #262626;
  word-break: break-word;
}

.ai-block-pending {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 10px 0 12px;
  padding: 14px 14px;
  border: 1px dashed var(--el-border-color);
  border-radius: 10px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  background:
    linear-gradient(90deg, transparent 0%, rgba(255, 255, 255, 0.6) 50%, transparent 100%) 0 0 / 200% 100%,
    var(--el-fill-color-lighter);
  animation: ai-block-shimmer 1.4s linear infinite;
}

.ai-block-pending__dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #4d6bfe;
  animation: ai-block-pulse 1s ease-in-out infinite;
}

.ai-block-raw {
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--el-fill-color-light);
  font-size: 12px;
  overflow-x: auto;
}

.ai-answer__fade {
  animation: ai-answer-fade-in 0.4s ease both;
}

@keyframes ai-block-shimmer {
  to {
    background-position: -200% 0;
  }
}

@keyframes ai-block-pulse {
  50% {
    opacity: 0.3;
    transform: scale(0.7);
  }
}

@keyframes ai-answer-fade-in {
  from {
    opacity: 0;
    transform: translateY(6px);
  }
}
</style>
