<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, reactive, watch } from 'vue';
import type { SwarmWorker } from '../../composables/use-swarm';
import { STUDIO_AGENTS, seatName } from './swarm-seat';
import { type Flight, type Point, centerOf, fly, prefersReducedMotion } from './swarm-paths';

/**
 * 光标层：盖在整个画布区（含左侧目录树）上的一层，六个虚拟光标在上面飞。
 *
 * 光标该落在哪由父组件的 resolve() 回答（树上的一行、卡片标题旁、草图里的某个
 * 字段框或节点、打印模板上的某一格、卡片右下角）；这里只管飞过去、停稳、画涟漪。
 * 每帧都重新问一次终点，所以树滚了、窗口缩了光标也跟得上。
 */

defineOptions({ name: 'AiStudioSwarmCursors' });

const agents = inject(STUDIO_AGENTS, null);

const props = defineProps<{
  workers: SwarmWorker[];
  /** 这个 worker 的光标现在该落在哪个元素上；还没渲染出来就回 null */
  resolve: (worker: SwarmWorker) => DOMRect | null;
  /** 坐标相对于哪个容器 */
  container: HTMLElement | undefined;
}>();

interface CursorState {
  x: number;
  y: number;
  /** 还没找到过落点，先别画出来 */
  placed: boolean;
  flying: boolean;
  /** 刚落地：顿一下 */
  landedAt: number;
}

interface Ripple {
  id: number;
  x: number;
  y: number;
  color: string;
}

const reduced = prefersReducedMotion();
const cursors = reactive<CursorState[]>([]);
const ripples = reactive<Ripple[]>([]);
const flights = new Map<number, Flight>();
let rippleSeq = 0;
let observer: ResizeObserver | undefined;

function ensure(index: number): CursorState {
  while (cursors.length <= index) {
    cursors.push({ x: 0, y: 0, placed: false, flying: false, landedAt: 0 });
  }
  return cursors[index];
}

function targetOf(worker: SwarmWorker): Point | null {
  const box = props.container?.getBoundingClientRect();
  const rect = props.resolve(worker);
  if (!box || !rect) return null;
  return centerOf(rect, box);
}

/** 起飞；目标还没渲染出来时 fly() 会在原地等 */
function launch(worker: SwarmWorker) {
  const c = ensure(worker.index);
  flights.get(worker.index)?.cancel();

  // 第一次出现（或关了动效）：目标渲染出来就直接落在上面，不从 (0,0) 飞过来
  const snap = !c.placed || reduced;

  c.flying = !snap;
  const flight = fly({
    from: snap ? null : { x: c.x, y: c.y },
    // 赶进度时一步只有几十毫秒：光标飞一趟不能比一步还久，否则永远落在画笔后面
    maxMs: worker.pace > 0 ? worker.pace * 0.9 : undefined,
    resolveTo: () => targetOf(worker),
    onFrame: (p) => {
      c.x = p.x;
      c.y = p.y;
      c.placed = true;
    },
    onArrive: () => {
      c.flying = false;
      c.landedAt = Date.now();
      flights.delete(worker.index);
    },
  });
  flights.set(worker.index, flight);
}

/** 没在飞的光标按现在的目标位置重新放一下（窗口缩放、卡片换内容） */
function snapParked() {
  props.workers.forEach((worker) => {
    const c = ensure(worker.index);
    const to = c.flying ? null : targetOf(worker);
    if (!to) return;
    c.x = to.x;
    c.y = to.y;
    c.placed = true;
  });
}

function ripple(worker: SwarmWorker) {
  const c = ensure(worker.index);
  if (!c.placed) return;
  rippleSeq += 1;
  const id = rippleSeq;
  ripples.push({ id, x: c.x, y: c.y, color: worker.color });
  window.setTimeout(() => {
    const at = ripples.findIndex((r) => r.id === id);
    if (at >= 0) ripples.splice(at, 1);
  }, 700);
}

// 目标一变就起飞
watch(
  () => props.workers.map((w) => w.hop),
  (hops, old) => {
    props.workers.forEach((worker, i) => {
      if (!old || hops[i] !== old[i]) launch(worker);
    });
  },
);

// 点到树上：涟漪。光标到达要一点时间，所以等飞完再画
watch(
  () => props.workers.map((w) => w.clickAt),
  (clicks, old) => {
    props.workers.forEach((worker, i) => {
      if (!old || clicks[i] === old[i] || !clicks[i]) return;
      const c = ensure(worker.index);
      if (c.flying) {
        const stop = watch(
          () => c.flying,
          (flying) => {
            if (!flying) {
              ripple(worker);
              stop();
            }
          },
        );
      } else {
        ripple(worker);
      }
    });
  },
);

onMounted(() => {
  props.workers.forEach(launch);
  if (props.container && typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(() => snapParked());
    observer.observe(props.container);
  }
});

onBeforeUnmount(() => {
  for (const flight of flights.values()) flight.cancel();
  flights.clear();
  observer?.disconnect();
});

/**
 * 名牌上写什么：画的时候是正在画的字段 / 节点 / 格子，等的时候是手上那件的名字。
 * 几个光标画同一份打印模板时名字都一样，没在落笔的就只写自己是几号。
 */
function tagOf(worker: SwarmWorker): string {
  const seat = seatName(worker, agents?.value ?? []);
  if (worker.phase === 'drawing' && worker.tag) return worker.tag;
  if (worker.act === 'prints' && worker.phase !== 'seeking') return seat;
  return worker.name || seat;
}

const visible = computed(() =>
  props.workers
    .map((worker) => ({ worker, c: cursors[worker.index] }))
    .filter((pair) => pair.c?.placed && pair.worker.phase !== 'idle'),
);
</script>

<template>
  <div v-if="!reduced" class="swarm-cursors" aria-hidden="true">
    <span
      v-for="r in ripples"
      :key="r.id"
      class="swarm-ripple"
      :style="{ left: `${r.x}px`, top: `${r.y}px`, '--sw-color': r.color }"
    />

    <div
      v-for="{ worker, c } in visible"
      :key="worker.index"
      class="swarm-cursor"
      :class="[`is-${worker.phase}`, { 'is-flying': c.flying }]"
      :style="{ transform: `translate(${c.x}px, ${c.y}px)`, '--sw-color': worker.color }"
    >
      <svg class="swarm-cursor__arrow" viewBox="0 0 14 20" width="14" height="20">
        <path d="M1 1 L1 15.5 L4.6 12.2 L7.4 18.6 L10 17.4 L7.3 11.1 L12.4 11.1 Z" />
      </svg>
      <span class="swarm-cursor__tag truncate">{{ tagOf(worker) }}</span>
      <!-- 画完打一个勾 -->
      <svg v-if="worker.phase === 'done'" class="swarm-cursor__check" viewBox="0 0 20 20" width="20" height="20">
        <path d="M3 10.5 L8 15 L17 5" pathLength="100" />
      </svg>
    </div>
  </div>
</template>

<style scoped lang="scss">
.swarm-cursors {
  position: absolute;
  inset: 0;
  z-index: 20;
  overflow: hidden;
  pointer-events: none;
}

.swarm-cursor {
  --sw-color: var(--el-color-primary);

  position: absolute;
  top: 0;
  left: 0;
  will-change: transform;
  /* 箭头尖在 (1,1)，往左上挪一点让尖端正好落在目标上 */
  margin: -1px 0 0 -1px;
}

.swarm-cursor__arrow {
  display: block;
  overflow: visible;
  filter: drop-shadow(0 1px 1.5px rgb(0 0 0 / 35%));

  path {
    fill: #fff;
    stroke: var(--sw-color);
    stroke-width: 1.4;
    stroke-linejoin: round;
  }

  .is-thinking & {
    animation: swarm-hover 1.8s ease-in-out infinite;
  }

  .is-drawing & {
    transform: rotate(-8deg);
    transform-origin: 1px 1px;
  }

  .is-flying & {
    transform: rotate(-14deg) scale(1.05);
    transform-origin: 1px 1px;
  }
}

@keyframes swarm-hover {
  0%,
  100% {
    transform: translateY(0);
  }

  50% {
    transform: translateY(-2px);
  }
}

.swarm-cursor__tag {
  position: absolute;
  top: 16px;
  left: 12px;
  max-width: 120px;
  padding: 1px 6px;
  border-radius: 4px;
  background: var(--sw-color);
  color: #fff;
  font-size: 11px;
  line-height: 16px;
  white-space: nowrap;
  box-shadow: 0 1px 2px rgb(0 0 0 / 20%);

  .is-failed & {
    background: var(--el-color-danger);
  }
}

.swarm-cursor__check {
  position: absolute;
  top: -22px;
  left: 8px;
  overflow: visible;

  path {
    fill: none;
    stroke: var(--el-color-success);
    stroke-width: 2.4;
    stroke-linecap: round;
    stroke-linejoin: round;
    stroke-dasharray: 100;
    animation: swarm-check 0.45s ease-out 0.35s both;
  }
}

@keyframes swarm-check {
  from {
    stroke-dashoffset: 100;
  }

  to {
    stroke-dashoffset: 0;
  }
}

.swarm-ripple {
  position: absolute;
  width: 10px;
  height: 10px;
  margin: -5px 0 0 -5px;
  border: 2px solid var(--sw-color);
  border-radius: 50%;
  animation: swarm-ripple 0.65s ease-out both;
}

@keyframes swarm-ripple {
  from {
    opacity: 0.9;
    transform: scale(0.4);
  }

  to {
    opacity: 0;
    transform: scale(3.2);
  }
}
</style>
