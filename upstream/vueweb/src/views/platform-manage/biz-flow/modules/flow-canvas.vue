<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { useElementSize, useScroll } from '@vueuse/core';
import { ElIcon } from 'element-plus';
import {
  ArrowLeft,
  ArrowRight,
  CaretRight,
  CircleCheckFilled,
  Cpu,
  EditPen,
  LocationInformation,
  QuestionFilled,
} from '@element-plus/icons-vue';
import type { BizFlow, StepKind } from '../flow-types';
import { SIDE_NAMES } from '../flow-types';
import { DECISION_CUT, arrowPath, layoutFlow, linePath } from './flow-layout';
import { KIND_NAMES, SIDE_SHORT, isHandover, shortWhere, viewSteps } from './flow-model';

/** 泳道图：底层是泳道底色，中间是连线（SVG），上层是可点的步骤卡片，最左边的角色格滚动时不动 */
const props = defineProps<{
  flow: BizFlow;
  activeId: string;
  /** 「一步一步看」时已走过的步骤；空 = 没在走 */
  trail: string[];
}>();
const emit = defineEmits<{ select: [id: string] }>();

const KIND_ICONS: Record<StepKind, typeof Cpu> = {
  start: CaretRight,
  action: EditPen,
  decision: QuestionFilled,
  auto: Cpu,
  end: CircleCheckFilled,
};

const scroller = ref<HTMLElement | null>(null);
const { width } = useElementSize(scroller);
const { arrivedState, measure } = useScroll(scroller);

const headW = computed(() => (width.value && width.value < 600 ? 92 : 128));
/** 滚到某一步时右边多留一张卡片的位置，让下一步也露出来 */
const ahead = computed(() => (width.value < 700 ? 16 : 250));
const layout = computed(() =>
  layoutFlow(props.flow, Math.max(0, Math.floor(width.value) - headW.value)),
);
const overflowing = computed(() => layout.value.width + headW.value > width.value + 1);

watch(layout, () => nextTick(measure), { flush: 'post' });

const cards = computed(() => {
  const boxes = new Map(layout.value.cards.map((c) => [c.id, c]));
  const trail = new Set(props.trail);
  const next = new Set(props.flow.edges.filter((e) => e.from === props.activeId).map((e) => e.to));
  return viewSteps(props.flow).map((v) => ({
    ...v,
    box: boxes.get(v.step.id)!,
    dim: trail.size > 0 && !trail.has(v.step.id) && !next.has(v.step.id),
  }));
});

const laneViews = computed(() =>
  layout.value.lanes.map((box, i) => ({ box, lane: props.flow.lanes[i] })),
);

const lines = computed(() =>
  layout.value.lines.map((line) => {
    const { edge } = line;
    const walked = props.trail.some((id, i) => id === edge.from && props.trail[i + 1] === edge.to);
    return {
      key: `${edge.from}>${edge.to}`,
      d: linePath(line.points),
      arrow: arrowPath(line.points),
      label: line.label,
      start: line.points[0],
      cls: {
        'is-back': edge.kind === 'back',
        'is-handover': isHandover(props.flow, edge),
        'is-active': edge.from === props.activeId || walked,
        'is-dim': props.trail.length > 0 && edge.from !== props.activeId && !walked,
      },
      handover: isHandover(props.flow, edge),
    };
  }),
);

/** 卡片外形：开始 / 结束是圆头，判断是尖角，自动是两侧双竖线，操作是方角 */
function shape(kind: StepKind, w: number, h: number) {
  if (kind !== 'decision') return '';
  const c = DECISION_CUT;
  return `M${c} 1 H${w - c} L${w - 1} ${h / 2} L${w - c} ${h - 1} H${c} L1 ${h / 2} Z`;
}

function ariaLabel(c: (typeof cards.value)[number]) {
  const { step, lane, no, handover } = c;
  const parts = [
    `第 ${no} 步`,
    `${SIDE_NAMES[lane.side]} ${lane.name}`,
    KIND_NAMES[step.kind],
    step.title,
  ];
  if (handover) parts.push('换人接手');
  if (step.where) parts.push(`在 ${step.where}`);
  return parts.join('，');
}

function cardEl(id: string) {
  return scroller.value?.querySelector<HTMLElement>(`[data-step="${CSS.escape(id)}"]`) ?? null;
}

/** 左右方向键按顺序号在步骤之间移动 */
function move(index: number, by: number) {
  const target = cards.value[index + by];
  if (target) cardEl(target.step.id)?.focus();
}

function behavior(): ScrollBehavior {
  return window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
}

/** 把某一步滚到看得见的地方：横向滚图，纵向滚外层页面。自己算位置，两层同时平滑滚动才不会互相打断 */
async function reveal(id: string) {
  await nextTick();
  const el = cardEl(id);
  const inner = scroller.value;
  const outer = inner?.closest<HTMLElement>('[data-flow-scroll]');
  if (!el || !inner || !outer) return;
  const card = el.getBoundingClientRect();
  const x = inner.getBoundingClientRect();
  const y = outer.getBoundingClientRect();
  const shift = (from: number, to: number, min: number, max: number) => {
    if (from < min) return from - min;
    return to > max ? Math.min(to - max, from - min) : 0;
  };
  inner.scrollBy({
    left: shift(card.left, card.right, x.left + headW.value + 24, x.right - ahead.value),
    behavior: behavior(),
  });
  outer.scrollBy({
    top: shift(card.top, card.bottom, y.top + 24, y.bottom - 24),
    behavior: behavior(),
  });
}

// 刚打开时还不知道宽度，知道以后再滚到地址栏里记着的那一步
watch(
  width,
  (now, before) => {
    if (now && !before && props.activeId) reveal(props.activeId);
  },
  { flush: 'post' },
);

function slide(by: 1 | -1) {
  scroller.value?.scrollBy({ left: by * (width.value - headW.value) * 0.8, behavior: behavior() });
}

defineExpose({ reveal, focusStep: (id: string) => cardEl(id)?.focus({ preventScroll: true }) });
</script>

<template>
  <div class="canvas">
    <div v-if="overflowing" class="canvas__bar">
      <span>图比较宽，可以左右滑动</span>
      <button type="button" :disabled="arrivedState.left" @click="slide(-1)">
        <ElIcon :size="14"><ArrowLeft /></ElIcon>往左
      </button>
      <button type="button" :disabled="arrivedState.right" @click="slide(1)">
        往右<ElIcon :size="14"><ArrowRight /></ElIcon>
      </button>
    </div>
    <div
      ref="scroller"
      class="canvas__scroll"
      role="group"
      :aria-label="`${flow.title}流程图，共 ${flow.steps.length} 步。按 Tab 或左右方向键逐步查看`"
    >
      <div
        class="canvas__body"
        :style="{
          width: `${layout.width + headW}px`,
          height: `${layout.height}px`,
          '--head': `${headW}px`,
        }"
      >
        <div
          v-for="{ box, lane } in laneViews"
          :key="lane.id"
          class="canvas__lane"
          :class="`bf-${lane.side}`"
          :style="{ top: `${box.y}px`, height: `${box.h}px` }"
        >
          <div class="canvas__head">
            <span v-if="lane.name !== SIDE_NAMES[lane.side]" class="canvas__side">
              {{ headW < 100 ? SIDE_SHORT[lane.side] : SIDE_NAMES[lane.side] }}
            </span>
            <strong>{{ lane.name }}</strong>
            <span class="canvas__who">{{ lane.who }}</span>
          </div>
        </div>

        <div class="canvas__stage" :style="{ width: `${layout.width}px` }">
          <svg :width="layout.width" :height="layout.height" aria-hidden="true">
            <g v-for="l in lines" :key="l.key" class="line" :class="l.cls">
              <path class="line__path" :d="l.d" />
              <path class="line__arrow" :d="l.arrow" />
              <circle v-if="l.handover" class="line__dot" :cx="l.start.x" :cy="l.start.y" r="4" />
            </g>
          </svg>
          <template v-for="l in lines" :key="l.key">
            <span
              v-if="l.label"
              class="branch"
              :class="l.cls"
              aria-hidden="true"
              :style="{
                left: `${l.label.x}px`,
                top: `${l.label.y}px`,
                width: `${l.label.w}px`,
                height: `${l.label.h}px`,
              }"
            >
              {{ l.label.text }}
            </span>
          </template>
          <button
            v-for="(c, i) in cards"
            :key="c.step.id"
            type="button"
            class="step"
            :class="[
              `bf-${c.lane.side}`,
              `is-${c.step.kind}`,
              { 'is-active': c.step.id === activeId, 'is-dim': c.dim, 'is-tight': c.box.w < 138 },
            ]"
            :data-step="c.step.id"
            :aria-label="ariaLabel(c)"
            :aria-current="c.step.id === activeId ? 'step' : undefined"
            :title="[c.step.title, c.step.where].filter(Boolean).join('\n')"
            :style="{
              left: `${c.box.x}px`,
              top: `${c.box.y}px`,
              width: `${c.box.w}px`,
              height: `${c.box.h}px`,
            }"
            @click="emit('select', c.step.id)"
            @keydown.right.prevent="move(i, 1)"
            @keydown.left.prevent="move(i, -1)"
          >
            <svg
              v-if="c.step.kind === 'decision'"
              class="step__shape"
              :width="c.box.w"
              :height="c.box.h"
            >
              <path :d="shape(c.step.kind, c.box.w, c.box.h)" />
            </svg>
            <span class="step__top">
              <b class="step__no">{{ c.no }}</b>
              <span class="step__kind">
                <ElIcon :size="13"><component :is="KIND_ICONS[c.step.kind]" /></ElIcon>
                {{ KIND_NAMES[c.step.kind] }}
              </span>
              <span v-if="c.handover" class="step__hand">接手</span>
            </span>
            <span class="step__title">{{ c.step.title }}</span>
            <span class="step__where">
              <template v-if="c.step.where">
                <ElIcon :size="12"><LocationInformation /></ElIcon>
                <span>{{ shortWhere(c.step.where, c.box.w - 51) }}</span>
              </template>
              <span v-else>不用人操作</span>
            </span>
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.canvas {
  position: relative;
  border: 1px solid var(--el-border-color);
  border-radius: 8px;
  overflow: hidden;
}

.canvas__scroll {
  overflow-x: auto;
  overflow-y: hidden;
}

.canvas__body {
  position: relative;
}

.canvas__lane {
  position: absolute;
  right: 0;
  left: 0;
  border-bottom: 1px solid var(--el-border-color);
  background: color-mix(in srgb, var(--side) 4%, var(--el-bg-color));

  &:nth-last-child(2) {
    border-bottom: 0;
  }
}

/* 比步骤卡片高一层，横向滚动时卡片从它下面穿过 */
.canvas__head {
  position: sticky;
  left: 0;
  z-index: 3;
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 3px;
  width: var(--head);
  /* 盖住泳道分隔线和左边缘，滚动时不漏出下面的卡片和连线 */
  height: calc(100% + 1px);
  box-shadow: -2px 0 0 var(--side);
  border-bottom: 1px solid var(--el-border-color);
  padding: 6px 8px 6px 12px;
  border-right: 1px solid var(--el-border-color);
  border-left: 5px solid var(--side);
  background: color-mix(in srgb, var(--side) 13%, var(--el-bg-color));
  line-height: 1.4;

  strong {
    font-size: 15px;
    font-weight: 600;
  }
}

.canvas__side {
  color: var(--side);
  font-size: 12px;
  font-weight: 600;
}

.canvas__who {
  color: var(--el-text-color-regular);
  font-size: 12px;
}

.canvas__stage {
  position: absolute;
  top: 0;
  bottom: 0;
  left: var(--head);
  z-index: 1;

  > svg {
    display: block;
  }
}

.line {
  --line: var(--el-text-color-secondary);

  &.is-handover {
    --line: var(--el-text-color-primary);
  }

  &.is-back {
    --line: var(--el-color-danger);
  }

  &.is-active {
    --line: var(--el-color-primary);
  }

  &.is-dim {
    opacity: 0.35;
  }
}

.line__path {
  fill: none;
  stroke: var(--line);
  stroke-width: 1.5;

  .is-handover & {
    stroke-width: 2.5;
  }

  .is-back & {
    stroke-dasharray: 6 4;
  }

  .is-active & {
    stroke-width: 3;
  }
}

.line__arrow,
.line__dot {
  fill: var(--line);
}

.branch {
  position: absolute;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid var(--el-border-color-dark);
  border-radius: 10px;
  background: var(--el-bg-color);
  color: var(--el-text-color-primary);
  font-size: 12px;
  line-height: 1;
  white-space: nowrap;
  pointer-events: none;

  &.is-back {
    border-color: var(--el-color-danger);
    color: var(--el-color-danger);
  }

  &.is-active {
    border-color: var(--el-color-primary);
    color: var(--el-color-primary);
  }

  &.is-dim {
    opacity: 0.45;
  }
}

.step {
  position: absolute;
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 9px 10px 7px;
  border: 1.5px solid var(--side);
  border-radius: 6px;
  background: var(--el-bg-color);
  color: var(--el-text-color-primary);
  text-align: left;
  cursor: pointer;
  scroll-margin: 24px 24px 24px calc(var(--head) + 24px);
  transition: box-shadow 0.15s;

  &:hover {
    box-shadow: 0 2px 10px color-mix(in srgb, var(--side) 35%, transparent);
  }

  &:focus-visible {
    outline: 3px solid var(--el-color-primary);
    outline-offset: 3px;
  }

  &.is-active {
    box-shadow: 0 0 0 3px var(--el-color-primary);
  }

  &.is-dim {
    opacity: 0.5;
  }
}

.step.is-start,
.step.is-end {
  padding-right: 16px;
  padding-left: 16px;
  border-radius: 26px;
}

.step.is-start {
  background: color-mix(in srgb, var(--side) 14%, var(--el-bg-color));
}

.step.is-end {
  border-width: 4px;
  padding: 6px 13px 4px;
}

.step.is-auto {
  padding-right: 14px;
  padding-left: 14px;
  background:
    linear-gradient(var(--side), var(--side)) 5px 0 / 1.5px 100% no-repeat,
    linear-gradient(var(--side), var(--side)) calc(100% - 5px) 0 / 1.5px 100% no-repeat,
    var(--el-fill-color-light);
}

.step.is-decision {
  padding-right: 13px;
  padding-left: 13px;
  border-color: transparent;
  background: none;

  &:hover {
    box-shadow: none;
  }

  &.is-active {
    box-shadow: none;
  }
}

.step.is-tight {
  padding-right: 8px;
  padding-left: 8px;

  &.is-start,
  &.is-end,
  &.is-auto,
  &.is-decision {
    padding-right: 11px;
    padding-left: 11px;
  }

  &.is-end {
    padding-right: 8px;
    padding-left: 8px;
  }

  /* 太窄时只留文字，「接手」才放得下 */
  .step__kind .el-icon {
    display: none;
  }
}

.step__shape {
  position: absolute;
  inset: -1.5px;
  z-index: -1;

  path {
    fill: color-mix(in srgb, var(--el-color-warning) 12%, var(--el-bg-color));
    stroke: var(--side);
    stroke-width: 2;
  }

  .step:hover & path {
    stroke-width: 3;
  }

  .step.is-active & path {
    stroke: var(--el-color-primary);
    stroke-width: 4;
  }
}

.step__top {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 12px;
  line-height: 18px;
}

.step__no {
  flex: none;
  min-width: 20px;
  padding: 0 4px;
  border-radius: 10px;
  background: var(--side);
  color: var(--bf-on-side);
  font-weight: 600;
  text-align: center;
}

.step__kind {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  color: var(--side);
  white-space: nowrap;
}

.step__hand {
  margin-left: auto;
  padding: 0 5px;
  border-radius: 4px;
  background: var(--el-text-color-primary);
  color: var(--el-bg-color);
  white-space: nowrap;
}

.step__title {
  display: -webkit-box;
  flex: 1;
  overflow: hidden;
  font-size: 14px;
  font-weight: 600;
  line-height: 19px;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.step__where {
  display: flex;
  align-items: center;
  gap: 3px;
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 16px;

  span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.canvas__bar {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  padding: 4px 8px;
  border-bottom: 1px solid var(--el-border-color);
  color: var(--el-text-color-secondary);
  font-size: 13px;

  button {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 4px 8px;
    border: 0;
    border-radius: 4px;
    background: none;
    color: var(--el-color-primary);
    cursor: pointer;

    &:hover:not(:disabled) {
      background: var(--el-color-primary-light-9);
    }

    &:disabled {
      color: var(--el-text-color-disabled);
      cursor: default;
    }

    &:focus-visible {
      outline: 2px solid var(--el-color-primary);
    }
  }
}

@media (prefers-reduced-motion: reduce) {
  .step {
    transition: none;
  }
}
</style>
