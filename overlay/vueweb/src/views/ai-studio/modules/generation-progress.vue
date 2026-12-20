<script setup lang="ts">
import { computed } from 'vue';
import { ElButton } from 'element-plus';
import type { AiStudioPipelineProgress } from '@/service/api/ai-studio';
import type { SwarmProgress } from '../composables/use-swarm';
import { plainText } from '../composables/plain-words';

/**
 * 流水线进度条。
 *
 * 一条按阶段权重折算的百分比，加一行「刚做好：xxx」。它不替代状态行和深度思考，
 * 只回答用户最常问的那个问题 ——「还要多久」。
 *
 * 右边蜂群看板开着的时候（`shown` 有值），数字跟着看板走：后端做完了 100 张、
 * 台上才画到第 57 张，这里就是 57。后端全做完、看板还在补画的那一段也照样显示。
 */
const props = defineProps<{
  progress: AiStudioPipelineProgress | null;
  /** 看板画到哪了；没有看板时不传，照后端的数显示 */
  shown?: SwarmProgress | null;
  /** 正在跑：可以按停 */
  stoppable?: boolean;
}>();

const emit = defineEmits<{
  (e: 'stop'): void;
}>();

const percent = computed(() => {
  if (props.shown) return Math.max(0, Math.min(99, props.shown.percent));
  const p = props.progress;
  if (!p) return 0;
  if (p.status === 'done') return 100;
  return Math.max(0, Math.min(100, p.percent ?? 0));
});

/** 后端的流水线还在跑（能按停的只有它） */
const backendRunning = computed(
  () => props.progress?.status === 'running' || props.progress?.status === 'queued',
);

/** 进度条还在走：后端在跑，或者看板还在画 */
const running = computed(() => Boolean(props.shown) || backendRunning.value);

const status = computed(() => (props.shown ? 'running' : props.progress?.status ?? 'running'));

/** 后端当前这一格做到第几项 */
const backendCounter = computed(() => {
  const p = props.progress;
  if (!p) return '';
  const current = p.stages.find((s) => s.status === 'running');
  if (!current || !current.total) return '';
  return `${Math.min(current.done_items ?? 0, current.total)}/${current.total}`;
});

/** 台上正在画东西：说的是画的那一件；幕间台上是空的，说后端在忙什么 */
const drawing = computed(() => Boolean(props.shown?.label));

const label = computed(() => {
  if (drawing.value) return props.shown?.label ?? '';
  const p = props.progress;
  if (p && backendRunning.value) return p.message || p.stage_label;
  // 后端已经停了、看板还没收：只会是刚做好的东西还在往回取的那一两秒
  if (props.shown) return '正在把做好的内容摆上来';
  return p ? p.message || p.stage_label : '';
});

const counter = computed(() => {
  if (drawing.value) return props.shown?.counter ?? '';
  return backendRunning.value ? backendCounter.value : '';
});

const backendForms = computed(
  () => (props.progress?.items ?? []).filter((i) => i.kind === 'form' && i.ok).length,
);

const recent = computed(() => {
  if (props.shown) return props.shown.recent;
  return backendRunning.value ? props.progress?.current_item ?? '' : '';
});

const doneForms = computed(() => (props.shown ? props.shown.forms : backendForms.value));
</script>

<template>
  <div v-if="progress || shown" class="ai-progress" :class="{ 'is-running': running, [`is-${status}`]: true }">
    <div class="ai-progress__head">
      <span class="ai-progress__label truncate">
        {{ plainText(label) }}
        <span v-if="counter" class="ai-progress__counter">{{ counter }}</span>
      </span>
      <span class="ai-progress__percent">{{ percent }}%</span>
      <ElButton v-if="stoppable && backendRunning" size="small" text class="ai-progress__stop" @click="emit('stop')">
        停止
      </ElButton>
    </div>

    <div class="ai-progress__track">
      <div class="ai-progress__fill" :style="{ width: `${percent}%` }">
        <span v-if="running" class="ai-progress__glow" />
      </div>
    </div>

    <div v-if="recent" class="ai-progress__item">
      刚做好：{{ recent }}
      <span v-if="doneForms" class="ai-progress__done">· 已完成 {{ doneForms }} 张单据</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-progress {
  padding: 8px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
}

.ai-progress__head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 6px;
  font-size: 12px;
  color: var(--el-text-color-regular);
}

.ai-progress__label {
  min-width: 0;
  flex: 1;
  font-weight: 500;
}

.ai-progress__counter {
  margin-left: 4px;
  color: var(--el-text-color-placeholder);
  font-variant-numeric: tabular-nums;
}

.ai-progress__percent {
  color: var(--el-color-primary);
  font-variant-numeric: tabular-nums;
  font-weight: 600;

  .is-failed &,
  .is-aborted & {
    color: var(--el-color-danger);
  }

  .is-done & {
    color: var(--el-color-success);
  }
}

.ai-progress__stop {
  height: 20px;
  padding: 0 4px;
}

.ai-progress__track {
  position: relative;
  height: 6px;
  overflow: hidden;
  border-radius: 3px;
  background: var(--el-fill-color);
}

/* 蓝到紫：和画布上的揭示波浪一个色系，让人感到「这是同一件事在推进」 */
.ai-progress__fill {
  position: relative;
  height: 100%;
  border-radius: 3px;
  background: linear-gradient(90deg, #409eff 0%, #6a7cff 60%, #8b5cf6 100%);
  transition: width 0.6s cubic-bezier(0.22, 1, 0.36, 1);
}

.ai-progress__glow {
  position: absolute;
  inset: 0;
  background: linear-gradient(90deg, transparent 0%, rgb(255 255 255 / 55%) 50%, transparent 100%);
  background-size: 200% 100%;
  animation: ai-progress-sweep 1.6s ease-in-out infinite;
}

.ai-progress__item {
  margin-top: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ai-progress__done {
  color: var(--el-text-color-placeholder);
}

@keyframes ai-progress-sweep {
  from {
    background-position: 200% 0;
  }

  to {
    background-position: -200% 0;
  }
}
</style>
