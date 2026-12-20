<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton } from 'element-plus';
import {
  SWARM_SCENE_TITLES,
  type SwarmAct,
  type SwarmActState,
  type SwarmPrint,
  type SwarmScene,
  type SwarmWorker,
} from '../../composables/use-swarm';
import SwarmCard from './swarm-card.vue';
import SwarmPrintStage from './swarm-print-stage.vue';

/**
 * 蜂群看板：顶上一条导演的状态（现在演到哪个节目、每个节目画了多少），下面是
 * 这个节目的舞台 —— 表单、审批流、数据工厂是一排小卡，每张卡一个 worker；
 * 打印模板是一张大纸，几个 worker 一起画。
 *
 * 只负责摆；谁在画什么、画到哪由 use-swarm 决定，光标由 swarm-cursors 画。
 */

defineOptions({ name: 'AiStudioSwarmBoard' });

const props = defineProps<{
  workers: SwarmWorker[];
  now: number;
  scene: SwarmScene;
  /** 后端现在跑到哪一格，幕间的那句话要用 */
  stage: string;
  acts: SwarmActState[];
  print: SwarmPrint | null;
  /** 后端已经回来几张表单 */
  generatedCount: number;
  queuedCount: number;
  etaText: string;
  /** 后端已经不跑了，动画在补欠的 */
  backendDone: boolean;
  /** 正在跑：可以按停 */
  stoppable: boolean;
  /** 这一场刚结束：卡片收拢、淡出 */
  closing: boolean;
}>();

const emit = defineEmits<{
  (e: 'stop'): void;
  (e: 'skip'): void;
  (e: 'open', key: string, act: SwarmAct): void;
}>();

const cardRefs = ref<Array<InstanceType<typeof SwarmCard> | null>>([]);
const printRef = ref<InstanceType<typeof SwarmPrintStage>>();

function setCardRef(el: unknown, index: number) {
  cardRefs.value[index] = (el as InstanceType<typeof SwarmCard> | null) ?? null;
}

const columns = computed(() => Math.min(3, Math.max(1, props.workers.length)));

const HINTS: Record<SwarmAct, string> = {
  fields: '每个智能体画一张，点任意一张看真实表单',
  flows: '每个智能体画一条，点任意一张看真实审批流',
  prints: '几个智能体一起画同一份，画完一份换下一份',
  reports: '每个智能体画一条，点任意一张看真实数据流',
};

const hint = computed(() => {
  if (props.scene === 'wait') return '';
  // 后端已经全做完了：告诉他为什么还在画
  if (props.backendDone) return '内容已经全部生成，正在把剩下的画完';
  return HINTS[props.scene];
});

/** 幕间：动画把手上的画完了，后端还在做后面的 */
const waitText = computed(() => {
  switch (props.stage) {
    case 'fields':
      return 'AI 正在设计表单字段，做好一张画一张';
    case 'relations':
      return '表单都画完了，AI 正在梳理表单之间的关联';
    case 'artifacts':
      return 'AI 正在设计审批流、打印模板和数据工厂，做好就开画';
    default:
      return '都画完了，AI 正在做最后的检查';
  }
});

/** 光标层问：第 index 个 worker 的光标现在该落在哪 */
function cardRect(index: number, target: SwarmWorker['target']): DOMRect | null {
  if (props.scene === 'prints') return printRef.value?.rectOf(index, target) ?? null;

  const card = cardRefs.value[index];
  if (!card) return null;
  if (target.kind === 'block') return card.blockRect(target.blockId) ?? card.homeRect();
  if (target.kind === 'check') return card.checkRect();
  return card.homeRect();
}

defineExpose({ cardRect });
</script>

<template>
  <div class="swarm-board" :class="{ 'is-closing': closing }">
    <div class="swarm-board__bar">
      <span class="swarm-board__pulse" />
      <span class="swarm-board__title">{{ SWARM_SCENE_TITLES[scene] }}</span>

      <!-- 四个节目：演到哪个、每个画了多少 -->
      <span class="swarm-board__acts">
        <span v-for="a in acts" :key="a.act" class="swarm-board__act" :class="`is-${a.state}`">
          {{ a.label }}
          <template v-if="a.total"> {{ a.done }}/{{ a.total }}</template>
        </span>
      </span>

      <template v-if="scene === 'fields' && !backendDone">
        <span class="swarm-board__stat">已生成 {{ generatedCount }}</span>
        <span v-if="queuedCount" class="swarm-board__stat">排队 {{ queuedCount }}</span>
        <span v-if="etaText" class="swarm-board__stat">预计还要{{ etaText }}</span>
      </template>

      <span class="swarm-board__hint">{{ hint }}</span>

      <ElButton v-if="stoppable" size="small" text class="swarm-board__btn" @click="emit('stop')">停止</ElButton>
      <ElButton v-else-if="backendDone" size="small" text class="swarm-board__btn" @click="emit('skip')">
        跳过动画
      </ElButton>
    </div>

    <SwarmPrintStage
      v-if="scene === 'prints' && print"
      ref="printRef"
      :print="print"
      :workers="workers"
      @open="(key) => emit('open', key, 'prints')"
    />

    <div v-else-if="scene === 'wait' || !workers.length" class="swarm-board__wait">
      <span class="swarm-board__wait-dots"><i /><i /><i /></span>
      {{ waitText }}
    </div>

    <div v-else class="swarm-board__grid" :style="{ gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))` }">
      <!-- 浮现 / 收拢的动画放在格子上，卡片自己的状态动画（打勾回弹）才不会把它重放一遍 -->
      <div
        v-for="worker in workers"
        :key="`${scene}:${worker.index}`"
        class="swarm-board__cell"
        :style="{ '--sw-i': worker.index }"
      >
        <SwarmCard
          :ref="(el) => setCardRef(el, worker.index)"
          class="flex-1"
          :worker="worker"
          :now="now"
          @open="(key, act) => emit('open', key, act)"
        />
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.swarm-board {
  display: flex;
  height: 100%;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  overflow: hidden;
  transition: opacity 0.6s ease 0.5s;

  &.is-closing {
    opacity: 0;
    pointer-events: none;
  }
}

.swarm-board__bar {
  display: flex;
  height: 40px;
  flex-shrink: 0;
  align-items: center;
  gap: 12px;
  padding: 0 14px;
  border-bottom: 1px solid var(--ai-line, var(--el-border-color-lighter));
  background: var(--el-bg-color);
  font-size: 12px;
  color: var(--el-text-color-regular);
}

.swarm-board__pulse {
  width: 8px;
  height: 8px;
  flex-shrink: 0;
  border-radius: 50%;
  background: var(--el-color-primary);
  box-shadow: 0 0 0 0 rgb(64 158 255 / 50%);
  animation: swarm-pulse 1.6s ease-out infinite;
}

@keyframes swarm-pulse {
  from {
    box-shadow: 0 0 0 0 rgb(64 158 255 / 50%);
  }

  to {
    box-shadow: 0 0 0 8px rgb(64 158 255 / 0%);
  }
}

.swarm-board__title {
  flex-shrink: 0;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.swarm-board__acts {
  display: flex;
  flex-shrink: 0;
  gap: 4px;
}

/* 节目牌：没轮到的灰着，正在演的蓝底，画完的绿字 */
.swarm-board__act {
  padding: 0 7px;
  border-radius: 4px;
  background: var(--el-fill-color-light);
  color: var(--el-text-color-placeholder);
  font-variant-numeric: tabular-nums;
  line-height: 20px;
  white-space: nowrap;

  &.is-now {
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
    font-weight: 600;
  }

  &.is-done {
    background: var(--el-color-success-light-9);
    color: var(--el-color-success);
  }
}

.swarm-board__stat {
  flex-shrink: 0;
  font-variant-numeric: tabular-nums;
}

.swarm-board__hint {
  min-width: 0;
  flex: 1;
  overflow: hidden;
  text-align: right;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-placeholder);
}

.swarm-board__btn {
  height: 22px;
  flex-shrink: 0;
  padding: 0 6px;
}

.swarm-board__grid {
  display: grid;
  min-height: 0;
  flex: 1;
  grid-auto-rows: minmax(0, 1fr);
  gap: 12px;
  padding: 12px;
}

/* 幕间：一句话说清楚在等什么 */
.swarm-board__wait {
  display: flex;
  min-height: 0;
  flex: 1;
  align-items: center;
  justify-content: center;
  gap: 10px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.swarm-board__wait-dots {
  display: inline-flex;
  gap: 4px;

  i {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--el-color-primary);
    animation: swarm-wait-dot 1.2s ease-in-out infinite;

    &:nth-child(2) {
      animation-delay: 0.15s;
    }

    &:nth-child(3) {
      animation-delay: 0.3s;
    }
  }
}

@keyframes swarm-wait-dot {
  0%,
  80%,
  100% {
    opacity: 0.25;
    transform: scale(0.8);
  }

  40% {
    opacity: 1;
    transform: scale(1);
  }
}

/* 格子一个个浮上来，第 i 个晚 60ms；收拢时反过来 */
.swarm-board__cell {
  display: flex;
  min-height: 0;
  animation: swarm-card-in 0.36s cubic-bezier(0.22, 1, 0.36, 1) both;
  animation-delay: calc(var(--sw-i, 0) * 60ms);

  .is-closing & {
    animation: swarm-card-out 0.5s ease-in both;
    animation-delay: calc(var(--sw-i, 0) * 40ms);
  }
}

@keyframes swarm-card-in {
  from {
    opacity: 0;
    transform: translateY(10px) scale(0.97);
  }
}

@keyframes swarm-card-out {
  to {
    opacity: 0;
    transform: translateY(-16px) scale(0.92);
  }
}
</style>
