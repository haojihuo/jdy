<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElButton, ElIcon, ElTooltip } from 'element-plus';
import { CopyDocument, Document, Refresh } from '@element-plus/icons-vue';
import ThinkingBlock from '@/views/ai-studio/modules/thinking-block.vue';
import { BLUR_REVEAL_DURATION_MS } from '../utils/blur-reveal';
import { splitTrailingCaliber } from '../utils/markdown';
import type { TurnView } from '../types';
import AnswerBody from './answer-body.vue';
import CaliberCard from './caliber-card.vue';
import EvidenceBlock from './evidence-block.vue';
import StepList from './step-list.vue';

/**
 * 一轮问答：右侧用户气泡 + 左侧 AI 回答。
 * AI 这边从上到下：模式标签 → 深度思考（可折叠）→ 查询步骤 → 回答正文（Markdown + 指标卡 / 表格 / 图表块）
 * → 口径卡 → 追问建议 → 依据 → 操作栏。
 * 流式输出时正文逐字从高斯模糊里浮现；历史对话直接显示。
 */
const props = defineProps<{
  turn: TurnView;
  canReport?: boolean;
  /** 页面上有别的问题在跑：追问 chip / 看明细 / 换口径 先别让点 */
  busy?: boolean;
}>();
const emit = defineEmits<{
  retry: [question: string];
  ask: [question: string];
  report: [turn: TurnView];
  copy: [text: string];
}>();

const bodyRef = ref<InstanceType<typeof AnswerBody> | null>(null);
/** 这一轮是边流边看的（而不是打开历史会话），才需要逐字动画 */
const animating = ref(props.turn.streaming);
let settleTimer: ReturnType<typeof setTimeout> | null = null;

function settleLater() {
  if (settleTimer) clearTimeout(settleTimer);
  if (!bodyRef.value || bodyRef.value.settled()) {
    animating.value = false;
    return;
  }
  settleTimer = setTimeout(settleLater, BLUR_REVEAL_DURATION_MS);
}

watch(
  () => props.turn.streaming,
  (streaming) => {
    if (streaming) animating.value = true;
    else if (animating.value) settleLater();
  },
);

onBeforeUnmount(() => {
  if (settleTimer) clearTimeout(settleTimer);
});

/** 依据、操作栏等正文逐字浮现完再出来，不抢在字前面 */
const showExtras = computed(() => props.turn.status === 'done' && !animating.value);
const thinkingStreaming = computed(() => props.turn.streaming && !props.turn.answering);
const cancelled = computed(() => props.turn.status === 'cancelled');
/** 已完成、没别的问题在跑：追问 / 看明细 / 换口径 可点 */
const canAsk = computed(() => showExtras.value && !props.busy);
const duration = computed(() => {
  const ms = props.turn.durationMs;
  if (!ms) return '';
  return ms < 1000 ? `${ms}ms` : `${(ms / 1000).toFixed(1)}s`;
});

/** 模式标签：快速查数 / 明细 / 对比 … 闲聊和默认分析不标 */
const intentTag = computed(() => {
  const it = props.turn.intent;
  if (!it || it.kind === 'chat') return '';
  if (it.kind === 'analysis') return '';
  return it.label;
});
const intentFast = computed(() => props.turn.intent?.thinking === false);

/** 结尾口径原文（完成后抠出来，交给口径卡） */
const caliber = computed(() => (showExtras.value ? splitTrailingCaliber(props.turn.answer).caliber : null));
const hasSources = computed(() => Object.keys(props.turn.verification?.sources ?? {}).length > 0);
</script>

<template>
  <div class="ai-turn">
    <div class="ai-turn__user">
      <div class="ai-turn__bubble">{{ turn.question }}</div>
    </div>

    <div class="ai-turn__ai">
      <div class="ai-turn__avatar"><icon-local-ai-sparkle /></div>
      <div class="ai-turn__content">
        <div v-if="intentTag" class="ai-turn__intent" :class="{ 'is-fast': intentFast }">
          <ElTooltip
            :content="intentFast ? '简单问题走快速通道：不开深度思考，直接查数' : `按「${intentTag}」模式回答`"
            placement="top"
          >
            <span>{{ intentTag }}{{ intentFast ? ' · 快速' : '' }}</span>
          </ElTooltip>
        </div>

        <!-- 快速通道没有思考过程：步骤还没出来前给个「正在查数」占位 -->
        <ThinkingBlock
          v-if="!intentFast || turn.reasoning"
          :scopes="[{ scope: 'main', label: '', text: turn.reasoning }]"
          :streaming="thinkingStreaming"
        />
        <div v-else-if="thinkingStreaming && !turn.steps.length" class="ai-turn__fastwait">
          <span class="ai-turn__cursor" />
          正在查数…
        </div>

        <StepList :steps="turn.steps" />

        <div v-if="turn.status === 'failed'" class="ai-turn__error">
          <span>{{ turn.error || '查询失败' }}</span>
          <ElButton text size="small" type="primary" @click="emit('retry', turn.question)">
            <ElIcon class="mr-2px"><Refresh /></ElIcon>
            重试
          </ElButton>
        </div>

        <AnswerBody
          v-if="turn.answer"
          ref="bodyRef"
          :answer="turn.answer"
          :streaming="turn.streaming"
          :animating="animating"
          :done="turn.status === 'done'"
          :verification="turn.verification"
          :can-ask="canAsk"
          @ask="emit('ask', $event)"
        />
        <span v-if="turn.streaming && turn.answering" class="ai-turn__cursor" />

        <div v-if="cancelled" class="ai-turn__stopped">
          <span>已停止{{ turn.answer ? '，以上是停止前已生成的内容' : turn.steps.length ? '，已查到的步骤保留在上面' : '' }}</span>
          <ElButton text size="small" type="primary" @click="emit('retry', turn.question)">
            <ElIcon class="mr-2px"><Refresh /></ElIcon>
            重新问
          </ElButton>
        </div>

        <div v-if="showExtras && (caliber || hasSources)" class="ai-turn__fade">
          <CaliberCard
            :caliber="caliber"
            :sources="turn.verification?.sources"
            :scope-label="turn.scopeLabel"
            :can-ask="canAsk"
            :question="turn.question"
            @ask="emit('ask', $event)"
          />
        </div>

        <div v-if="showExtras && turn.followUps.length" class="ai-turn__follow ai-turn__fade">
          <button
            v-for="q in turn.followUps"
            :key="q"
            type="button"
            class="ai-turn__chip"
            :disabled="busy"
            @click="emit('ask', q)"
          >
            {{ q }}
          </button>
        </div>

        <div v-if="showExtras" class="ai-turn__fade">
          <EvidenceBlock :evidence="turn.evidence" :scope-label="turn.scopeLabel" />
        </div>

        <div v-if="showExtras" class="ai-turn__actions ai-turn__fade">
          <ElTooltip content="复制回答" placement="top">
            <ElButton text size="small" @click="emit('copy', turn.answer)">
              <ElIcon><CopyDocument /></ElIcon>
            </ElButton>
          </ElTooltip>
          <ElTooltip content="重新提问" placement="top">
            <ElButton text size="small" @click="emit('retry', turn.question)">
              <ElIcon><Refresh /></ElIcon>
            </ElButton>
          </ElTooltip>
          <ElTooltip v-if="canReport" content="基于这个问题生成 Word 报告" placement="top">
            <ElButton text size="small" type="primary" @click="emit('report', turn)">
              <ElIcon class="mr-2px"><Document /></ElIcon>
              生成报告
            </ElButton>
          </ElTooltip>
          <span v-if="duration" class="ai-turn__duration">{{ duration }}</span>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-turn {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.ai-turn__user {
  display: flex;
  justify-content: flex-end;
}

.ai-turn__bubble {
  max-width: 78%;
  padding: 10px 16px;
  border-radius: 18px;
  background: #eef2fb;
  color: #262626;
  font-size: 15px;
  line-height: 1.7;
  white-space: pre-wrap;
  word-break: break-word;
}

.ai-turn__ai {
  display: flex;
  gap: 14px;
}

.ai-turn__avatar {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border: 1px solid #e3e8f4;
  border-radius: 50%;
  background: #fff;
  color: #4d6bfe;
  font-size: 17px;
}

.ai-turn__content {
  flex: 1;
  min-width: 0;
  padding-top: 4px;
}

.ai-turn__cursor {
  display: inline-block;
  width: 8px;
  height: 8px;
  margin-left: 4px;
  border-radius: 50%;
  vertical-align: 1px;
  background: #4d6bfe;
  animation: ai-turn-pulse 1s ease-in-out infinite;
}

.ai-turn__error {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 6px;
  padding: 8px 12px;
  border-radius: 8px;
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
  font-size: 13px;
}

.ai-turn__stopped {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 8px;
  padding: 6px 12px;
  border-radius: 8px;
  background: var(--el-fill-color-light);
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.ai-turn__intent {
  display: inline-flex;
  margin-bottom: 6px;

  span {
    padding: 0 8px;
    border-radius: 999px;
    background: var(--el-fill-color-light);
    color: var(--el-text-color-secondary);
    font-size: 11.5px;
    line-height: 20px;
    cursor: default;
  }

  &.is-fast span {
    background: #fff7e6;
    color: #b26a00;
  }
}

.ai-turn__fastwait {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 4px 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;

  .ai-turn__cursor {
    margin-left: 0;
  }
}

.ai-turn__follow {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 12px;
}

.ai-turn__chip {
  padding: 5px 12px;
  border: 1px solid #dfe5f3;
  border-radius: 999px;
  background: #fff;
  color: #3a4a6b;
  font-size: 13px;
  line-height: 1.4;
  text-align: left;
  cursor: pointer;
  transition:
    border-color 0.15s,
    color 0.15s,
    background 0.15s;

  &:hover:not(:disabled) {
    border-color: #4d6bfe;
    color: #4d6bfe;
    background: #f5f7ff;
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.55;
  }
}

.ai-turn__actions {
  display: flex;
  align-items: center;
  gap: 2px;
  margin-top: 6px;
  color: var(--el-text-color-secondary);
}

.ai-turn__duration {
  margin-left: auto;
  font-size: 11px;
  color: var(--el-text-color-placeholder);
}

@keyframes ai-turn-pulse {
  50% {
    opacity: 0.3;
    transform: scale(0.7);
  }
}

.ai-turn__fade {
  animation: ai-turn-fade-in 0.4s ease both;
}

@keyframes ai-turn-fade-in {
  from {
    opacity: 0;
    transform: translateY(6px);
  }
}
</style>

<style lang="scss">
/* 回答正文里的 Markdown（非 scoped：v-html 的内容拿不到 scoped 属性） */

/* 逐字浮现：先模糊、略下沉、透明，再清晰归位。时长与 utils/blur-reveal.ts 的 BLUR_REVEAL_DURATION_MS 一致 */
.ai-ch {
  display: inline;
  animation: ai-ch-reveal 600ms cubic-bezier(0.22, 1, 0.36, 1) both;
}

@keyframes ai-ch-reveal {
  from {
    opacity: 0;
    filter: blur(6px);
  }

  to {
    opacity: 1;
    filter: blur(0);
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-ch {
    animation: none;
  }
}

.ai-markdown {
  > :first-child {
    margin-top: 0;
  }

  > :last-child {
    margin-bottom: 0;
  }

  p {
    margin: 0 0 8px;
  }

  h2,
  h3,
  h4,
  h5 {
    margin: 14px 0 6px;
    font-weight: 600;
    line-height: 1.4;
  }

  h2 {
    font-size: 17px;
  }

  h3 {
    font-size: 15px;
  }

  h4,
  h5 {
    font-size: 14px;
  }

  ul,
  ol {
    margin: 4px 0 8px;
    padding-left: 22px;
  }

  li {
    margin: 2px 0;
  }

  strong {
    font-weight: 600;
    color: var(--el-color-primary);
  }

  /* 数字溯源：能对上查询结果的数字，虚线下划线，悬停显示第几步、什么口径 */
  .ai-num {
    position: relative;
    border-bottom: 1px dashed rgba(77, 107, 254, 0.55);
    cursor: help;

    &:hover {
      border-bottom-color: #4d6bfe;
    }

    &::after {
      content: attr(data-tip);
      position: absolute;
      left: 50%;
      bottom: calc(100% + 6px);
      z-index: 20;
      width: max-content;
      max-width: 320px;
      padding: 6px 10px;
      border-radius: 6px;
      background: #303133;
      color: #fff;
      font-size: 12px;
      font-weight: 400;
      line-height: 1.5;
      white-space: normal;
      text-align: left;
      transform: translateX(-50%) translateY(2px);
      opacity: 0;
      pointer-events: none;
      transition:
        opacity 0.15s,
        transform 0.15s;
    }

    &:hover::after {
      opacity: 1;
      transform: translateX(-50%) translateY(0);
    }
  }

  code {
    padding: 1px 5px;
    border-radius: 4px;
    background: var(--el-fill-color);
    font-size: 12.5px;
  }

  pre {
    padding: 10px 12px;
    border-radius: 8px;
    background: var(--el-fill-color-light);
    overflow-x: auto;

    code {
      padding: 0;
      background: none;
    }
  }

  blockquote {
    margin: 6px 0;
    padding: 4px 12px;
    border-left: 3px solid var(--el-color-primary-light-5);
    color: var(--el-text-color-secondary);
    background: var(--el-fill-color-lighter);
  }

  hr {
    margin: 10px 0;
    border: 0;
    border-top: 1px solid var(--el-border-color-lighter);
  }

  .md-table-wrap {
    margin: 8px 0 12px;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;
    overflow: auto;
    max-height: 520px;
  }

  table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 13px;
  }

  th,
  td {
    padding: 7px 12px;
    border-bottom: 1px solid var(--el-border-color-lighter);
    text-align: left;
    vertical-align: top;
    line-height: 1.5;
    /* 长文本列换行，别把表撑成横向滚动 */
    max-width: 260px;
    white-space: normal;
    word-break: break-word;
  }

  th:first-child,
  td:first-child {
    white-space: nowrap;
  }

  th {
    position: sticky;
    top: 0;
    z-index: 1;
    background: var(--el-fill-color-light);
    font-weight: 600;
    color: #303133;
  }

  th.is-right,
  td.is-right,
  td.is-num {
    text-align: right;
    white-space: nowrap;
  }

  td.is-num {
    font-variant-numeric: tabular-nums;
  }

  th.is-center,
  td.is-center {
    text-align: center;
  }

  tbody tr:last-child td {
    border-bottom: 0;
  }

  tbody tr:nth-child(even) td {
    background: var(--el-fill-color-lighter);
  }

  tbody tr.is-total td {
    font-weight: 600;
    background: var(--el-fill-color-light);
    border-top: 1px solid var(--el-border-color);
  }

  /* 超过 10 行默认折叠 */
  .is-collapsible:not(.is-expanded) tr.is-extra {
    display: none;
  }

  .md-table-more {
    display: block;
    width: 100%;
    padding: 6px 0;
    border: 0;
    border-top: 1px dashed var(--el-border-color-lighter);
    background: var(--el-bg-color);
    color: var(--el-color-primary);
    font-size: 12.5px;
    cursor: pointer;
    position: sticky;
    bottom: 0;

    &:hover {
      background: var(--el-fill-color-lighter);
    }
  }

  /* 流式期间还没闭合的表格 */
  .md-table-pending {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin: 8px 0 12px;
    padding: 12px 14px;
    border: 1px dashed var(--el-border-color);
    border-radius: 8px;

    span {
      display: block;
      height: 10px;
      border-radius: 5px;
      background: linear-gradient(90deg, var(--el-fill-color-light) 25%, var(--el-fill-color) 50%, var(--el-fill-color-light) 75%) 0 0 / 200% 100%;
      animation: md-table-shimmer 1.4s linear infinite;

      &:nth-child(1) {
        width: 60%;
      }

      &:nth-child(2) {
        width: 90%;
      }

      &:nth-child(3) {
        width: 75%;
      }
    }
  }
}

@keyframes md-table-shimmer {
  to {
    background-position: -200% 0;
  }
}
</style>
