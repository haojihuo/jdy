<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElIcon } from 'element-plus';
import { Briefcase } from '@element-plus/icons-vue';
import {
  BALL_SIZE,
  type Box,
  clampToViewport,
  nudge,
  parseSpot,
  resolvePosition,
  spotFromDrop,
} from './dock-position';

/**
 * 悬浮球。能拖、松手吸边、记住位置、窗口变小自己回到看得见的地方。
 *
 * 它就是一个按钮：Tab 能走到，回车 / 空格打开，方向键挪位置。拖动和点击靠位移区分 ——
 * 动了 5px 以上算拖，松手后不打开抽屉。
 */
defineOptions({ name: 'AiStudioDockBall' });

const props = defineProps<{
  /** 有没看过的新内容 */
  dot: boolean;
  /** 不能盖住的元素（输入框和发送按钮）。每次要算位置时再问，元素可能还没画出来 */
  avoid?: () => HTMLElement[];
  /** 变了就重算一次位置（例如输入框长高了） */
  layoutKey?: string | number;
}>();

const emit = defineEmits<{ (e: 'open'): void }>();

const STORE_KEY = 'ai-studio:dock-spot';
const DRAG_THRESHOLD = 5;

function readStore() {
  try {
    return window.localStorage.getItem(STORE_KEY);
  } catch {
    return null;
  }
}

const spot = ref(parseSpot(readStore()));
const position = ref({ x: -100, y: -100 });
const dragging = ref(false);
const ready = ref(false);
const root = ref<HTMLButtonElement>();

let observer: ResizeObserver | null = null;
let watched: HTMLElement[] = [];

function viewport() {
  return { width: document.documentElement.clientWidth, height: window.innerHeight };
}

function place() {
  if (dragging.value) return;

  const els = (props.avoid?.() ?? []).filter((el) => el.isConnected);
  const boxes: Box[] = els.map((el) => {
    const r = el.getBoundingClientRect();
    return { left: r.left, top: r.top, right: r.right, bottom: r.bottom };
  });
  position.value = resolvePosition(spot.value, viewport(), boxes);

  // 输入框会随着字数、附件长高：盯着它，长高了球就让开
  if (observer && (els.length !== watched.length || els.some((el, i) => el !== watched[i]))) {
    observer.disconnect();
    els.forEach((el) => observer?.observe(el));
    watched = els;
  }
}

function save() {
  try {
    window.localStorage.setItem(STORE_KEY, JSON.stringify(spot.value));
  } catch {
    // 隐私模式存不了：这一次还是能用，只是下次回到默认位置
  }
}

// ---------- 拖动 ----------

let start: { px: number; py: number; x: number; y: number; id: number } | null = null;
let suppressClick = false;

function onPointerDown(e: PointerEvent) {
  if (e.button !== 0) return;
  start = { px: e.clientX, py: e.clientY, x: position.value.x, y: position.value.y, id: e.pointerId };
  suppressClick = false;
  root.value?.setPointerCapture(e.pointerId);
}

function onPointerMove(e: PointerEvent) {
  if (!start || e.pointerId !== start.id) return;
  const dx = e.clientX - start.px;
  const dy = e.clientY - start.py;
  if (!dragging.value && Math.hypot(dx, dy) < DRAG_THRESHOLD) return;

  dragging.value = true;
  position.value = clampToViewport(start.x + dx, start.y + dy, viewport());
}

function onPointerEnd(e: PointerEvent) {
  if (!start || e.pointerId !== start.id) return;
  start = null;
  if (!dragging.value) return;

  dragging.value = false;
  suppressClick = true;
  spot.value = spotFromDrop(position.value.x, position.value.y, viewport());
  save();
  place();
}

function onClick() {
  // 拖完松手浏览器还会补一个 click，这一下不算
  if (suppressClick) {
    suppressClick = false;
    return;
  }
  emit('open');
}

function onKeydown(e: KeyboardEvent) {
  const next = nudge(spot.value, e.key);
  if (!next) return;
  e.preventDefault();
  spot.value = next;
  save();
  place();
}

const style = computed(() => ({
  width: `${BALL_SIZE}px`,
  height: `${BALL_SIZE}px`,
  transform: `translate3d(${position.value.x}px, ${position.value.y}px, 0)`,
}));

watch(() => props.layoutKey, () => requestAnimationFrame(place));

onMounted(() => {
  if (typeof ResizeObserver !== 'undefined') observer = new ResizeObserver(() => place());
  place();
  requestAnimationFrame(() => {
    place();
    ready.value = true;
  });
  window.addEventListener('resize', place);
});

onBeforeUnmount(() => {
  observer?.disconnect();
  window.removeEventListener('resize', place);
});

defineExpose({ focus: () => root.value?.focus(), place });
</script>

<template>
  <button
    ref="root"
    type="button"
    class="dock-ball"
    :class="{ 'is-dragging': dragging, 'is-ready': ready, 'is-left': spot.side === 'left' }"
    :style="style"
    :aria-label="dot ? '资料与设置，有新内容' : '资料与设置'"
    aria-haspopup="dialog"
    title="资料与设置：附件、资料来源、记忆、规则、专家、版本（可拖动）"
    @pointerdown="onPointerDown"
    @pointermove="onPointerMove"
    @pointerup="onPointerEnd"
    @pointercancel="onPointerEnd"
    @click="onClick"
    @keydown="onKeydown"
  >
    <ElIcon :size="22"><Briefcase /></ElIcon>
    <span v-if="dot" class="dock-ball__dot" />
  </button>
</template>

<style scoped lang="scss">
.dock-ball {
  position: fixed;
  top: 0;
  left: 0;
  /* 压在画布和光标层上面，弹窗和抽屉下面 */
  z-index: 1500;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 0;
  color: #fff;
  cursor: grab;
  touch-action: none;
  user-select: none;
  border: none;
  border-radius: 50%;
  background: var(--el-color-primary);
  box-shadow: 0 4px 14px rgb(0 0 0 / 18%);

  &.is-ready:not(.is-dragging) {
    transition:
      transform 0.24s cubic-bezier(0.22, 1, 0.36, 1),
      background-color 0.15s;
  }

  &:hover {
    background: var(--el-color-primary-dark-2);
  }

  &:focus-visible {
    outline: 3px solid var(--el-color-primary-light-5);
    outline-offset: 2px;
  }

  &.is-dragging {
    cursor: grabbing;
    box-shadow: 0 8px 22px rgb(0 0 0 / 28%);
  }
}

.dock-ball__dot {
  position: absolute;
  top: 1px;
  right: 1px;
  width: 11px;
  height: 11px;
  border: 2px solid var(--el-bg-color);
  border-radius: 50%;
  background: var(--el-color-danger);
}

@media (prefers-reduced-motion: reduce) {
  .dock-ball {
    transition: none !important;
  }
}
</style>
