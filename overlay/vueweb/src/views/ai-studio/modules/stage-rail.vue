<script setup lang="ts">
import { computed } from 'vue';
import type { AiStage } from '@/service/api/ai-generator';

defineOptions({ name: 'AiStudioStageRail' });

const props = defineProps<{
  stage: AiStage | '';
  /** 正在跑：当前那一格要有动静，否则用户分不清「卡住了」和「在想」 */
  busy: boolean;
  /** 此刻在干的那件具体的事（最新一条状态行），摆在右边 */
  detail?: string;
  /** 流水线总进度 0~100；不在跑流水线时是 null */
  percent?: number | null;
}>();

interface Step {
  key: string;
  label: string;
  /** 落在这一格里的后端阶段 */
  stages: AiStage[];
}

/**
 * 把后端的九个阶段收成五格。
 *
 * relations（打通表单关联）和 fields 对用户是同一件事：「在做表单」。precheck 之后
 * 没有任何要他决定的东西，也并成「就绪」。格子越少，进度条越像在走。
 */
const STEPS: Step[] = [
  { key: 'intent', label: '理解需求', stages: ['intent', 'clarify'] },
  { key: 'outline', label: '规划目录', stages: ['outline'] },
  { key: 'fields', label: '设计单据', stages: ['fields', 'relations'] },
  { key: 'artifacts', label: '审批·打印·报表', stages: ['artifacts'] },
  { key: 'done', label: '就绪', stages: ['precheck', 'import', 'done'] },
];

const activeIndex = computed(() => {
  const index = STEPS.findIndex((step) => step.stages.includes(props.stage as AiStage));
  return index < 0 ? 0 : index;
});
</script>

<template>
  <div class="stage-rail flex items-center gap-1 px-4">
    <template v-for="(step, index) in STEPS" :key="step.key">
      <span
        class="stage-rail__step flex items-center gap-1.5 text-12px"
        :class="{
          'is-done': index < activeIndex,
          'is-active': index === activeIndex,
          'is-busy': index === activeIndex && busy,
        }"
      >
        <i class="stage-rail__dot" />
        {{ step.label }}
      </span>
      <i v-if="index < STEPS.length - 1" class="stage-rail__line" />
    </template>

    <span v-if="detail" class="stage-rail__detail ml-auto truncate text-12px">
      <span v-if="percent !== null && percent !== undefined" class="stage-rail__percent">{{ percent }}%</span>
      {{ detail }}
    </span>

    <!-- 流水线跑着时底边是一条进度线：和对话区的进度条同一个数 -->
    <i
      v-if="percent !== null && percent !== undefined"
      class="stage-rail__progress"
      :style="{ width: `${Math.max(0, Math.min(100, percent))}%` }"
    />
  </div>
</template>

<style scoped lang="scss">
.stage-rail {
  position: relative;
  height: 34px;
  border-bottom: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

.stage-rail__detail {
  max-width: 40%;
  color: var(--el-text-color-secondary);
}

.stage-rail__percent {
  margin-right: 6px;
  color: var(--el-color-primary);
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.stage-rail__progress {
  position: absolute;
  bottom: -1px;
  left: 0;
  height: 2px;
  background: linear-gradient(90deg, #409eff, #8b5cf6);
  transition: width 0.6s cubic-bezier(0.22, 1, 0.36, 1);
}

.stage-rail__step {
  color: var(--el-text-color-placeholder);
  white-space: nowrap;

  &.is-done {
    color: var(--el-text-color-secondary);
  }

  &.is-active {
    font-weight: 600;
    color: var(--el-color-primary);
  }
}

.stage-rail__dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentcolor;
  opacity: 0.45;

  .is-done &,
  .is-active & {
    opacity: 1;
  }
}

/* 当前格在跑时呼吸一下：静止的高亮和卡死长得一样 */
.stage-rail__step.is-busy .stage-rail__dot {
  animation: stage-rail-pulse 1.2s ease-in-out infinite;
}

.stage-rail__line {
  width: 22px;
  height: 1px;
  background: var(--el-border-color);
}

@keyframes stage-rail-pulse {
  0%,
  100% {
    box-shadow: 0 0 0 0 var(--el-color-primary-light-5);
  }

  60% {
    box-shadow: 0 0 0 4px transparent;
  }
}
</style>
