<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import type { SwarmAct, SwarmWorker } from '../../composables/use-swarm';
import { GRAPH_W } from './swarm-graph';
import { STUDIO_AGENTS, seatName } from './swarm-seat';
import type { SketchBlock } from './swarm-sketch';

/**
 * 蜂群看板上的一张小卡：一个 worker 正在画的那张表单 / 那条审批流 / 那条数据流。
 *
 * 画的是 SVG 草图而不是真画布：表单是标签文字 + 控件轮廓 + 类型特征（下拉的
 * 小箭头、日期的小方块、子表的几行格子）；审批流和数据工厂是节点和连线。
 * 用户点进来才看真画布。
 */

defineOptions({ name: 'AiStudioSwarmCard' });

const agents = inject(STUDIO_AGENTS, null);

const props = defineProps<{
  worker: SwarmWorker;
  /** 每秒跳一下的时钟，算「等了多久」 */
  now: number;
}>();

const emit = defineEmits<{
  (e: 'open', key: string, act: SwarmAct): void;
}>();

const rootRef = ref<HTMLElement>();
const svgRef = ref<SVGSVGElement>();
const homeRef = ref<HTMLElement>();
const thinkRef = ref<HTMLElement>();
const checkRef = ref<HTMLElement>();

// ---------- 草图的几何 ----------

const VIEW_W = 220;
const PAD = 8;
const GAP = 6;
const COL_W = (VIEW_W - PAD * 2 - GAP) / 2;
/** 一行的高度：标签 11 + 控件 12 + 行距 7 */
const ROW_H = 30;
const LABEL_H = 11;
/** 标签最多逐字打几个字，再长的整段出现 */
const TYPE_CHARS = 10;

const sketch = computed(() => props.worker.sketch);

const viewH = computed(() => {
  const rows = sketch.value?.rows ?? 1;
  return rows * ROW_H - 7 + PAD * 2 + (sketch.value?.hidden ? 14 : 0);
});

interface Drawn {
  block: SketchBlock;
  index: number;
  x: number;
  y: number;
  w: number;
  /** 控件框的高度 */
  ch: number;
  chars: string[];
  typed: boolean;
}

const drawnBlocks = computed<Drawn[]>(() => {
  const s = sketch.value;
  if (!s) return [];
  return s.blocks.slice(0, props.worker.drawn).map((block, index) => {
    const label = block.label.length > 14 ? `${block.label.slice(0, 13)}…` : block.label;
    return {
      block,
      index,
      x: PAD + block.x * (COL_W + GAP),
      y: PAD + block.y * ROW_H,
      w: block.w === 2 ? COL_W * 2 + GAP : COL_W,
      ch: block.h * ROW_H - 7 - LABEL_H,
      chars: [...label],
      typed: label.length <= TYPE_CHARS,
    };
  });
});

const total = computed(() => props.worker.total);

// ---------- 审批流 / 数据工厂：节点和连线 ----------

const graph = computed(() => props.worker.graph);

const drawnNodes = computed(() => graph.value?.nodes.slice(0, props.worker.drawn) ?? []);

/** 两头的节点都画出来了，线才接上 */
const drawnEdges = computed(() => {
  const ids = new Set(drawnNodes.value.map((n) => n.id));
  return graph.value?.edges.filter((e) => ids.has(e.from) && ids.has(e.to)) ?? [];
});

/** 两头圆的：发起、结束、分支的名字；其余是方角的节点 */
function isPill(tone: string): boolean {
  return tone === 'start' || tone === 'end' || tone === 'branch';
}

const isForm = computed(() => props.worker.act === 'fields');

/** 这张卡上数的是什么 */
const unit = computed(() => (isForm.value ? '个字段' : '个节点'));

const doneCount = computed(() =>
  isForm.value ? sketch.value?.total ?? 0 : graph.value?.nodes.length ?? 0,
);

// ---------- 状态文字 ----------

const elapsed = computed(() => {
  if (!props.worker.startedAt) return '';
  const sec = Math.max(0, Math.floor((props.now - props.worker.startedAt) / 1000));
  const m = Math.floor(sec / 60);
  const s = sec % 60;
  return `${m}:${String(s).padStart(2, '0')}`;
});

const stateText = computed(() => {
  switch (props.worker.phase) {
    case 'seeking':
      return '打开目录';
    case 'thinking':
      return isForm.value ? '设计中' : '打开中';
    case 'drawing':
      return '绘制中';
    case 'done':
      return '完成';
    case 'failed':
      return '失败';
    default:
      return '空闲';
  }
});

const seat = computed(() => seatName(props.worker, agents?.value ?? []));

const cardStyle = computed(() => ({ '--sw-color': props.worker.color }));

function onClick() {
  if (props.worker.key && props.worker.phase !== 'seeking') {
    emit('open', props.worker.key, props.worker.act);
  }
}

// ---------- 给光标层定位 ----------

function blockRect(blockId: string): DOMRect | null {
  const el = svgRef.value?.querySelector<SVGGElement>(`[data-block-id="${CSS.escape(blockId)}"] rect, [data-block-id="${CSS.escape(blockId)}"] line`);
  return el?.getBoundingClientRect() ?? null;
}

/** 等模型时光标悬在方格纸中间那句话上；其它时候悬在标题旁 */
function homeRect(): DOMRect | null {
  return (
    thinkRef.value?.getBoundingClientRect() ??
    homeRef.value?.getBoundingClientRect() ??
    rootRef.value?.getBoundingClientRect() ??
    null
  );
}

function checkRect(): DOMRect | null {
  return checkRef.value?.getBoundingClientRect() ?? rootRef.value?.getBoundingClientRect() ?? null;
}

defineExpose({ blockRect, homeRect, checkRect });
</script>

<template>
  <div
    ref="rootRef"
    class="swarm-card"
    :class="[`is-${worker.phase}`, { 'is-clickable': worker.key && worker.phase !== 'seeking' }]"
    :style="cardStyle"
    @click="onClick"
  >
    <div class="swarm-card__head">
      <span class="swarm-card__dot" />
      <span class="swarm-card__worker truncate" :title="seat">{{ seat }}</span>
      <span ref="homeRef" class="swarm-card__name truncate">
        {{ worker.name || '空闲' }}
      </span>
      <span class="swarm-card__state">{{ stateText }}</span>
    </div>

    <div class="swarm-card__body">
      <!-- 空闲 -->
      <div v-if="worker.phase === 'idle'" class="swarm-card__placeholder">等待下一个</div>

      <!-- 去树上点 -->
      <div v-else-if="worker.phase === 'seeking'" class="swarm-card__placeholder">
        正在打开「{{ worker.name }}」…
      </div>

      <!-- 真的在等模型：不假装画 -->
      <div v-else-if="worker.phase === 'thinking'" class="swarm-card__thinking">
        <div ref="thinkRef" class="swarm-card__thinking-text">
          {{ isForm ? '正在设计' : '正在打开' }}「{{ worker.name }}」…
        </div>
        <div v-if="isForm" class="swarm-card__timer">{{ elapsed }}</div>
      </div>

      <!-- 失败 -->
      <div v-else-if="worker.phase === 'failed'" class="swarm-card__failed">
        <div class="swarm-card__failed-title">没有生成成功</div>
        <div class="swarm-card__failed-text">{{ worker.failure }}</div>
        <div class="swarm-card__failed-hint">生成结束后在左边让 AI 修一轮，或直接告诉它怎么改。</div>
      </div>

      <!-- 审批流 / 数据工厂：节点一个个落下，线跟着接上 -->
      <svg
        v-else-if="graph"
        ref="svgRef"
        class="swarm-card__svg"
        :viewBox="`0 0 ${GRAPH_W} ${graph.height}`"
        preserveAspectRatio="xMidYMin meet"
      >
        <path v-for="e in drawnEdges" :key="e.id" :d="e.d" class="swarm-graph__edge" pathLength="100" />
        <g
          v-for="n in drawnNodes"
          :key="n.id"
          class="swarm-graph__node"
          :class="`is-${n.tone}`"
          :data-block-id="n.id"
        >
          <rect
            :x="n.x + 0.5"
            :y="n.y + 0.5"
            :width="n.w - 1"
            :height="n.h - 1"
            :rx="isPill(n.tone) ? n.h / 2 : 3"
            class="swarm-graph__box"
            pathLength="100"
          />
          <text :x="n.x + n.w / 2" :y="n.y + n.h / 2 + 3" text-anchor="middle" class="swarm-graph__label">
            {{ n.label }}
          </text>
        </g>
      </svg>

      <!-- 表单：画 / 画完 -->
      <svg
        v-else
        ref="svgRef"
        class="swarm-card__svg"
        :viewBox="`0 0 ${VIEW_W} ${viewH}`"
        preserveAspectRatio="xMidYMin meet"
      >
        <g
          v-for="d in drawnBlocks"
          :key="d.block.id"
          class="swarm-block"
          :class="`is-${d.block.kind}`"
          :data-block-id="d.block.id"
        >
          <!-- 分割线：一根线 + 左边的字 -->
          <template v-if="d.block.kind === 'divider'">
            <text :x="d.x" :y="d.y + 9" class="swarm-block__label">
              <tspan
                v-for="(ch, i) in d.chars"
                :key="i"
                class="swarm-block__char"
                :style="d.typed ? { animationDelay: `${i * 18}ms` } : undefined"
              >{{ ch }}</tspan>
            </text>
            <line :x1="d.x" :x2="d.x + d.w" :y1="d.y + 16" :y2="d.y + 16" class="swarm-block__rule" pathLength="100" />
          </template>

          <!-- 页签标题 -->
          <template v-else-if="d.block.kind === 'heading'">
            <text :x="d.x" :y="d.y + 10" class="swarm-block__label is-heading">
              <tspan
                v-for="(ch, i) in d.chars"
                :key="i"
                class="swarm-block__char"
                :style="d.typed ? { animationDelay: `${i * 18}ms` } : undefined"
              >{{ ch }}</tspan>
            </text>
            <line :x1="d.x" :x2="d.x + 26" :y1="d.y + 15" :y2="d.y + 15" class="swarm-block__rule is-accent" pathLength="100" />
          </template>

          <template v-else>
            <text :x="d.x" :y="d.y + 8" class="swarm-block__label">
              <tspan
                v-for="(ch, i) in d.chars"
                :key="i"
                class="swarm-block__char"
                :style="d.typed ? { animationDelay: `${i * 18}ms` } : undefined"
              >{{ ch }}</tspan>
            </text>

            <!-- 控件框 -->
            <rect
              :x="d.x + 0.5"
              :y="d.y + LABEL_H + 0.5"
              :width="d.w - 1"
              :height="d.ch"
              rx="2"
              class="swarm-block__box"
              :class="{ 'is-dashed': d.block.kind === 'upload' }"
              pathLength="100"
            />

            <!-- 类型特征 -->
            <polyline
              v-if="d.block.kind === 'select'"
              :points="`${d.x + d.w - 10},${d.y + LABEL_H + 5} ${d.x + d.w - 7},${d.y + LABEL_H + 8} ${d.x + d.w - 4},${d.y + LABEL_H + 5}`"
              class="swarm-block__glyph"
            />
            <rect
              v-else-if="d.block.kind === 'date'"
              :x="d.x + d.w - 11"
              :y="d.y + LABEL_H + 3"
              width="7"
              height="7"
              rx="1"
              class="swarm-block__glyph"
            />
            <template v-else-if="d.block.kind === 'textarea'">
              <line :x1="d.x + 5" :x2="d.x + d.w * 0.7" :y1="d.y + LABEL_H + 8" :y2="d.y + LABEL_H + 8" class="swarm-block__faint" />
              <line :x1="d.x + 5" :x2="d.x + d.w * 0.5" :y1="d.y + LABEL_H + 15" :y2="d.y + LABEL_H + 15" class="swarm-block__faint" />
            </template>
            <template v-else-if="d.block.kind === 'table'">
              <rect :x="d.x + 1" :y="d.y + LABEL_H + 1" :width="d.w - 2" height="9" class="swarm-block__thead" />
              <line :x1="d.x + 1" :x2="d.x + d.w - 1" :y1="d.y + LABEL_H + 20" :y2="d.y + LABEL_H + 20" class="swarm-block__faint" />
              <line :x1="d.x + 1" :x2="d.x + d.w - 1" :y1="d.y + LABEL_H + 30" :y2="d.y + LABEL_H + 30" class="swarm-block__faint" />
              <line :x1="d.x + d.w * 0.3" :x2="d.x + d.w * 0.3" :y1="d.y + LABEL_H + 1" :y2="d.y + LABEL_H + d.ch" class="swarm-block__faint" />
              <line :x1="d.x + d.w * 0.6" :x2="d.x + d.w * 0.6" :y1="d.y + LABEL_H + 1" :y2="d.y + LABEL_H + d.ch" class="swarm-block__faint" />
            </template>
            <template v-else-if="d.block.kind === 'upload'">
              <line :x1="d.x + d.w / 2" :x2="d.x + d.w / 2" :y1="d.y + LABEL_H + 3" :y2="d.y + LABEL_H + 9" class="swarm-block__glyph" />
              <line :x1="d.x + d.w / 2 - 3" :x2="d.x + d.w / 2 + 3" :y1="d.y + LABEL_H + 6" :y2="d.y + LABEL_H + 6" class="swarm-block__glyph" />
            </template>
          </template>
        </g>

        <text
          v-if="sketch?.hidden && worker.drawn >= total"
          :x="VIEW_W - PAD"
          :y="viewH - PAD + 2"
          text-anchor="end"
          class="swarm-block__more"
        >
          +{{ sketch.hidden }} 个字段
        </text>
      </svg>
    </div>

    <div class="swarm-card__foot">
      <template v-if="worker.phase === 'drawing'">
        <span class="swarm-card__track">
          <span class="swarm-card__fill" :style="{ width: `${total ? (worker.drawn / total) * 100 : 0}%` }" />
        </span>
        <span class="swarm-card__foot-text">画到第 {{ worker.drawn }} / {{ total }}</span>
      </template>
      <template v-else-if="worker.phase === 'done'">
        <span class="swarm-card__foot-text is-done">✓ 画完 · {{ doneCount }} {{ unit }}</span>
      </template>
      <template v-else-if="worker.phase === 'thinking' && isForm">
        <span class="swarm-card__foot-text">等模型出结果，结果一到就按真实字段画</span>
      </template>
      <span ref="checkRef" class="swarm-card__corner" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.swarm-card {
  --sw-color: var(--el-color-primary);

  position: relative;
  display: flex;
  flex-direction: column;
  min-height: 0;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
  box-shadow: 0 1px 2px rgb(0 0 0 / 4%);
  transition:
    border-color 0.25s,
    box-shadow 0.25s,
    transform 0.25s;

  &.is-clickable {
    cursor: pointer;

    &:hover {
      border-color: color-mix(in srgb, var(--sw-color) 50%, transparent);
    }
  }

  &.is-thinking,
  &.is-drawing {
    border-color: color-mix(in srgb, var(--sw-color) 45%, transparent);
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--sw-color) 10%, transparent);
  }

  &.is-done {
    border-color: var(--el-color-success-light-5);
    animation: swarm-card-pop 0.5s cubic-bezier(0.34, 1.56, 0.64, 1) both;
  }

  &.is-failed {
    border-color: var(--el-color-danger-light-5);
    background: var(--el-color-danger-light-9);
  }
}

@keyframes swarm-card-pop {
  0% {
    transform: scale(1);
  }

  40% {
    transform: scale(0.94);
  }

  100% {
    transform: scale(1);
  }
}

.swarm-card__head {
  display: flex;
  align-items: center;
  gap: 6px;
  height: 30px;
  padding: 0 10px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  font-size: 12px;
}

.swarm-card__dot {
  width: 8px;
  height: 8px;
  flex-shrink: 0;
  border-radius: 50%;
  background: var(--sw-color);

  .is-idle & {
    background: var(--el-border-color);
  }
}

.swarm-card__worker {
  /* 卡片窄的时候先截专家名，表单名要看得全：用户找的是表单 */
  min-width: 48px;
  max-width: 45%;
  flex: 0 100 auto;
  color: var(--el-text-color-placeholder);
  font-variant-numeric: tabular-nums;
}

.swarm-card__name {
  min-width: 0;
  flex: 1 1 auto;
  color: var(--el-text-color-primary);
  font-weight: 600;

  .is-idle & {
    color: var(--el-text-color-placeholder);
    font-weight: 400;
  }
}

.swarm-card__state {
  flex-shrink: 0;
  padding: 0 6px;
  border-radius: 4px;
  background: var(--el-fill-color);
  color: var(--el-text-color-secondary);
  font-size: 11px;
  line-height: 18px;

  .is-thinking &,
  .is-drawing & {
    background: color-mix(in srgb, var(--sw-color) 14%, transparent);
    color: var(--sw-color);
  }

  .is-done & {
    background: var(--el-color-success-light-9);
    color: var(--el-color-success);
  }

  .is-failed & {
    background: var(--el-color-danger-light-8);
    color: var(--el-color-danger);
  }
}

.swarm-card__body {
  position: relative;
  min-height: 0;
  flex: 1;
  overflow: hidden;
  padding: 8px;
}

.swarm-card__placeholder {
  display: grid;
  height: 100%;
  place-items: center;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  color: var(--el-text-color-placeholder);
  font-size: 12px;
}

/* 等模型：一张淡淡的点阵底，像还没落笔的方格纸 */
.swarm-card__thinking {
  display: flex;
  height: 100%;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 6px;
  border-radius: 6px;
  background-image: radial-gradient(color-mix(in srgb, var(--sw-color) 28%, transparent) 1px, transparent 1px);
  background-size: 12px 12px;
}

.swarm-card__thinking-text {
  padding: 2px 8px;
  border-radius: 4px;
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  font-size: 12px;
}

.swarm-card__timer {
  color: var(--el-text-color-placeholder);
  font-size: 12px;
  font-variant-numeric: tabular-nums;
}

.swarm-card__failed {
  display: flex;
  height: 100%;
  flex-direction: column;
  justify-content: center;
  gap: 4px;
  font-size: 12px;
}

.swarm-card__failed-title {
  color: var(--el-color-danger);
  font-weight: 600;
}

.swarm-card__failed-text {
  display: -webkit-box;
  overflow: hidden;
  color: var(--el-text-color-regular);
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.swarm-card__failed-hint {
  color: var(--el-text-color-secondary);
}

.swarm-card__svg {
  display: block;
  width: 100%;
  height: 100%;
}

/* ---------- 草图块 ---------- */

.swarm-block__label {
  fill: var(--el-text-color-regular);
  font-size: 8.5px;

  &.is-heading {
    font-weight: 600;
    font-size: 9px;
  }
}

/* 逐字打出来 */
.swarm-block__char {
  animation: swarm-char-in 0.18s ease-out both;
}

@keyframes swarm-char-in {
  from {
    opacity: 0;
  }
}

/* 控件框：描边从左上角画一圈，再淡淡填上底色 */
.swarm-block__box {
  fill: color-mix(in srgb, var(--sw-color) 7%, var(--el-bg-color));
  stroke: color-mix(in srgb, var(--sw-color) 70%, transparent);
  stroke-width: 1;
  stroke-dasharray: 100;
  animation:
    swarm-stroke 0.3s ease-out both,
    swarm-fill 0.3s ease-out 0.2s both;

  &.is-dashed {
    stroke-dasharray: 3 2;
    animation: swarm-fill 0.3s ease-out both;
  }
}

@keyframes swarm-stroke {
  from {
    stroke-dashoffset: 100;
  }

  to {
    stroke-dashoffset: 0;
  }
}

@keyframes swarm-fill {
  from {
    fill-opacity: 0;
  }

  to {
    fill-opacity: 1;
  }
}

.swarm-block__rule {
  stroke: var(--el-border-color);
  stroke-width: 1;
  stroke-dasharray: 100;
  animation: swarm-stroke 0.3s ease-out both;

  &.is-accent {
    stroke: var(--sw-color);
    stroke-width: 1.5;
  }
}

.swarm-block__glyph {
  fill: none;
  stroke: color-mix(in srgb, var(--sw-color) 70%, transparent);
  stroke-width: 1;
  stroke-linecap: round;
  stroke-linejoin: round;
  animation: swarm-char-in 0.2s ease-out 0.25s both;
}

.swarm-block__faint {
  stroke: color-mix(in srgb, var(--sw-color) 28%, transparent);
  stroke-width: 1;
  animation: swarm-char-in 0.2s ease-out 0.25s both;
}

.swarm-block__thead {
  fill: color-mix(in srgb, var(--sw-color) 14%, transparent);
  animation: swarm-char-in 0.2s ease-out 0.25s both;
}

.swarm-block__more {
  fill: var(--el-text-color-placeholder);
  font-size: 8px;
  animation: swarm-char-in 0.2s ease-out both;
}

/* ---------- 流程图：节点和连线 ---------- */

.swarm-graph__edge {
  fill: none;
  stroke: color-mix(in srgb, var(--sw-color) 45%, var(--el-border-color));
  stroke-width: 1;
  stroke-dasharray: 100;
  animation: swarm-stroke 0.28s ease-out both;
}

.swarm-graph__box {
  fill: color-mix(in srgb, var(--sw-color) 8%, var(--el-bg-color));
  stroke: color-mix(in srgb, var(--sw-color) 70%, transparent);
  stroke-width: 1;
  stroke-dasharray: 100;
  animation:
    swarm-stroke 0.3s ease-out both,
    swarm-fill 0.3s ease-out 0.15s both;

  /* 发起 / 结束：实心一点，一眼看出头尾 */
  .is-start &,
  .is-end &,
  .is-output & {
    fill: color-mix(in srgb, var(--sw-color) 22%, var(--el-bg-color));
  }

  /* 条件、分支：虚线框，和真正要人处理的节点区分开 */
  .is-condition &,
  .is-branch & {
    fill: var(--el-bg-color);
    stroke: color-mix(in srgb, var(--sw-color) 50%, transparent);
    stroke-dasharray: 3 2;
    animation: swarm-fill 0.3s ease-out both;
  }
}

.swarm-graph__label {
  fill: var(--el-text-color-regular);
  font-size: 8.5px;
  animation: swarm-char-in 0.22s ease-out 0.12s both;

  .is-start &,
  .is-end &,
  .is-output & {
    font-weight: 600;
  }

  .is-branch & {
    fill: var(--el-text-color-secondary);
    font-size: 8px;
  }
}

/* ---------- 底栏 ---------- */

.swarm-card__foot {
  position: relative;
  display: flex;
  align-items: center;
  gap: 8px;
  height: 24px;
  padding: 0 10px;
  border-top: 1px solid var(--el-border-color-lighter);
  font-size: 11px;
}

.swarm-card__track {
  position: relative;
  width: 64px;
  height: 4px;
  flex-shrink: 0;
  overflow: hidden;
  border-radius: 2px;
  background: var(--el-fill-color);
}

.swarm-card__fill {
  display: block;
  height: 100%;
  border-radius: 2px;
  background: var(--sw-color);
  transition: width 0.2s ease-out;
}

.swarm-card__foot-text {
  min-width: 0;
  overflow: hidden;
  color: var(--el-text-color-secondary);
  text-overflow: ellipsis;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;

  &.is-done {
    color: var(--el-color-success);
    font-weight: 600;
  }
}

/* 光标画勾的落点：右下角一个看不见的锚 */
.swarm-card__corner {
  position: absolute;
  right: 14px;
  bottom: 6px;
  width: 1px;
  height: 1px;
}
</style>
