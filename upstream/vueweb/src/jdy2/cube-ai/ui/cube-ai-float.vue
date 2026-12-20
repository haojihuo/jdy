<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAuthStore } from '@/store/modules/auth';
import BuildStrip from './build-strip.vue';
import ChatWindow from './chat-window.vue';
import NoticeCard from './notice-card.vue';
import { cubeAi, mayUse, reportRoute } from './controller';
import { type Area, type Point, type Size, clampPoint, covers, dodge, homeOf } from './layout';
import './cube-ai.scss';

/**
 * AI 搭建悬浮窗的根。挂在整个页面外框上，换页面不会消失。
 * 三种样子：小按钮、对话窗、搭建时的细条。都能拖，都记得位置，挡住 AI 要点的地方就自己让开。
 */
defineOptions({ name: 'CubeAiFloat' });

const { state } = cubeAi;
const route = useRoute();
const auth = useAuthStore();

/** 开关没开、没有搭建权限、引擎自检没过：什么都不出现。只有正在搭的那一次留着，好让人看到为什么停了 */
const available = computed(
  () =>
    Boolean(state.activeRun) || (mayUse(state) && auth.formDesignerMaintainAccess === 'edit'),
);
const inSystem = computed(() => Boolean(state.system) && ['column', 'designer', 'flow'].includes(state.page));
/** 在系统列表上，而上次有没搭完的：问一句 */
const lastOffer = computed(() => available.value && state.page === 'list' && !state.activeRun && Boolean(state.last) && state.last?.uid === auth.userInfo.userId);
const shown = computed(() => available.value && ((inSystem.value && state.known) || Boolean(state.activeRun)));
const mode = computed(() => (state.mode === 'strip' && !state.activeRun ? 'ball' : state.mode));

watch(
  () => [route.name, route.query.systemAppId] as const,
  () => reportRoute(String(route.name ?? ''), route.query),
  { immediate: true },
);

/** 在审批流页面上直接刷新时，没人去读过「能不能维护表单」，这里补读一次；读之前不显示入口 */
watch(
  () => inSystem.value && state.known && mayUse(state) && auth.formDesignerMaintainAccess === null,
  (need) => {
    if (need) void auth.refreshFormDesignerMaintainAccess();
  },
  { immediate: true },
);

// ---------- 摆在哪 ----------

type Kind = 'ball' | 'window' | 'strip';
const root = ref<HTMLElement>();
const winRef = ref<InstanceType<typeof ChatWindow>>();
const spots = reactive<Record<Kind, Point>>({ ball: { left: 0, top: 0 }, window: { left: 0, top: 0 }, strip: { left: 0, top: 0 } });
/** 用户拖过的位置；没拖过就用默认 */
const moved: Partial<Record<Kind, Point>> = {};
const dragging = ref(false);
const placed = ref(false);

const posKey = (kind: Kind) => `jdy2-cube-ai:pos:${kind}`;
(['ball', 'window', 'strip'] as Kind[]).forEach((kind) => {
  try {
    const v = JSON.parse(localStorage.getItem(posKey(kind)) ?? 'null') as Point | null;
    if (v && Number.isFinite(v.left) && Number.isFinite(v.top)) moved[kind] = v;
  } catch {
    // 记的东西坏了就用默认位置
  }
});

const SELECTORS: Record<Kind, string> = { ball: '.cai-ball', window: '.cai-win', strip: '.cai-strip' };
const elOf = (kind: Kind) => root.value?.querySelector<HTMLElement>(SELECTORS[kind]) ?? null;

/** 菜单和顶栏以外的那一块 */
function areaOf(): Area {
  const sider = document.querySelector('aside')?.getBoundingClientRect();
  const left = sider && sider.width > 0 && sider.width < window.innerWidth / 2 && sider.left <= 0 ? sider.right : 0;
  const header = document.querySelector('header')?.getBoundingClientRect();
  const top = header && header.top <= 0 && header.height < 120 ? header.bottom : 0;
  return { left: left + 8, top: top + 8, width: window.innerWidth - left - 16, height: window.innerHeight - top - 16 };
}

/** 设计器和审批流右边是属性栏，正是人要改东西的地方 */
function rightReserve(): number {
  if (state.page !== 'designer' && state.page !== 'flow') return 0;
  const panel = Array.from(document.querySelectorAll<HTMLElement>('.form-designer__right, .settings-panel')).find((n) => n.offsetWidth > 0);
  return panel ? window.innerWidth - panel.getBoundingClientRect().left - 8 : 0;
}

function place(kind: Kind = mode.value) {
  const el = elOf(kind);
  if (!el || dragging.value) return;
  const size: Size = { width: el.offsetWidth, height: el.offsetHeight };
  const area = areaOf();
  const home = moved[kind] ?? homeOf(kind === 'strip' ? 'strip' : 'window', size, area, kind === 'window' ? rightReserve() : 0);
  const base = clampPoint(home, size, area);
  const target = state.activeRun && state.engine.status === 'running' ? state.target : null;
  if (!target) {
    spots[kind] = base;
    return;
  }
  // 现在的位置没挡住就别动：来回跳比挡住还烦
  const now = clampPoint(spots[kind], size, area);
  if (!covers(now, size, target)) spots[kind] = now;
  else spots[kind] = dodge(base, size, area, target);
}

let observer: ResizeObserver | undefined;
function watchSize() {
  observer?.disconnect();
  const el = elOf(mode.value);
  if (el) observer?.observe(el);
}

watch(
  [shown, mode, () => state.page],
  async () => {
    await nextTick();
    place();
    watchSize();
    placed.value = true;
  },
  { immediate: true, flush: 'post' },
);
watch(
  () => [state.target, state.engine.status],
  () => place(),
);
watch(mode, async (now, before) => {
  await nextTick();
  // 收起后焦点回到小按钮，键盘用户不会丢
  if (now === 'window') winRef.value?.focus();
  else if (before === 'window' && now === 'ball') elOf('ball')?.focus();
});

/**
 * AI 拖完一个字段后，拖拽库会在整个页面上吞掉紧接着的一次点击，人点「暂停」「更多」可能正好被吞。
 * 人点到这里的按钮时，先发一下空的给它吞掉，人的这一下就能到。
 */
const onHumanClick = (e: MouseEvent) => {
  if (e.isTrusted && root.value?.contains(e.target as Node)) root.value.dispatchEvent(new MouseEvent('click', { bubbles: false, cancelable: true }));
};
const onResize = () => place();
onMounted(() => {
  cubeAi.install();
  observer = new ResizeObserver(() => place());
  window.addEventListener('resize', onResize);
  window.addEventListener('click', onHumanClick, true);
  watchSize();
});
onBeforeUnmount(() => {
  observer?.disconnect();
  window.removeEventListener('resize', onResize);
  window.removeEventListener('click', onHumanClick, true);
});

// ---------- 拖 ----------

let suppressClick = false;

function onPointerDown(e: PointerEvent) {
  const hit = e.target as HTMLElement;
  if (e.button !== 0 || !hit.closest('[data-drag]') || (hit.closest('button') && !hit.closest('.cai-ball'))) return;
  const kind = mode.value;
  const el = elOf(kind);
  if (!el) return;
  const rect = el.getBoundingClientRect();
  const from = { x: e.clientX, y: e.clientY };
  suppressClick = false;
  const move = (v: PointerEvent) => {
    // AI 正拖着字段时，引擎会吞掉人松开的那一下；键已经松了就当松开处理，免得窗口粘在鼠标上
    if (v.isTrusted && v.buttons === 0) {
      up();
      return;
    }
    if (!v.isTrusted) return;
    if (!dragging.value && Math.hypot(v.clientX - from.x, v.clientY - from.y) < 5) return;
    dragging.value = true;
    suppressClick = true;
    spots[kind] = clampPoint(
      { left: rect.left + v.clientX - from.x, top: rect.top + v.clientY - from.y },
      { width: rect.width, height: rect.height },
      areaOf(),
    );
  };
  const up = () => {
    window.removeEventListener('pointermove', move);
    window.removeEventListener('pointerup', up);
    window.removeEventListener('pointercancel', up);
    if (!dragging.value) return;
    dragging.value = false;
    keep(kind);
  };
  window.addEventListener('pointermove', move);
  window.addEventListener('pointerup', up);
  window.addEventListener('pointercancel', up);
}

function keep(kind: Kind) {
  moved[kind] = { ...spots[kind] };
  try {
    localStorage.setItem(posKey(kind), JSON.stringify(moved[kind]));
  } catch {
    // 记不住就只管这一次
  }
}

function onBallClick() {
  if (suppressClick) {
    suppressClick = false;
    return;
  }
  void cubeAi.openWindow();
}

/** Alt 加方向键也能挪 */
function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape' && mode.value === 'window' && !e.defaultPrevented) {
    e.stopPropagation();
    cubeAi.collapse();
    return;
  }
  if (!e.altKey || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) return;
  const kind = mode.value;
  const el = elOf(kind);
  if (!el) return;
  e.preventDefault();
  const step = 24;
  const dx = e.key === 'ArrowLeft' ? -step : e.key === 'ArrowRight' ? step : 0;
  const dy = e.key === 'ArrowUp' ? -step : e.key === 'ArrowDown' ? step : 0;
  spots[kind] = clampPoint({ left: spots[kind].left + dx, top: spots[kind].top + dy }, { width: el.offsetWidth, height: el.offsetHeight }, areaOf());
  keep(kind);
}

/** 开始搭、接着搭、接手这几个按钮只认真人：AI 鼠标或页面脚本点了不算 */
function onlyHuman(e: MouseEvent) {
  if (e.isTrusted || !(e.target as HTMLElement).closest('[data-cube-ai-confirm]')) return;
  e.preventDefault();
  e.stopImmediatePropagation();
}

/** 人点了输入框或者开始打字 */
function onSpeak(e: Event) {
  if (e.isTrusted && (e.target as HTMLElement).closest('textarea, input')) cubeAi.listen();
}

const spotStyle = (kind: Kind) => ({ left: `${spots[kind].left}px`, top: `${spots[kind].top}px` });

function actLast(key: string) {
  if (key === 'go') void cubeAi.openLast();
  else cubeAi.forgetLast();
}
</script>

<template>
  <div v-if="available" ref="root" class="cai" :class="{ 'is-drag': dragging, 'is-placed': placed }" data-cube-ai-ui @pointerdown="onPointerDown" @keydown="onKeydown" @click.capture="onlyHuman" @pointerdown.capture="onSpeak" @beforeinput.capture="onSpeak">
    <template v-if="shown">
      <!-- 收起时不拆：对话、写了一半的话、没传完的附件都还在 -->
      <ChatWindow v-show="mode === 'window'" ref="winRef" :style="spotStyle('window')" />
      <BuildStrip v-if="mode === 'strip'" :menu-down="spots.strip.top < 190" :style="spotStyle('strip')" />
      <button v-if="mode === 'ball'" type="button" class="cai-ball" data-drag :style="spotStyle('ball')" @click="onBallClick">
        <span class="cai-av" aria-hidden="true">AI</span>
        {{ state.resumeOffer ? '接着搭' : state.report ? '搭完清单' : '帮我搭' }}
      </button>
    </template>

    <NoticeCard
      v-if="lastOffer"
      class="cai-corner"
      :title="`上次的「${state.last?.name}」还没搭完`"
      text="已经搭好的都在，去看看要不要接着搭。"
      :actions="[{ key: 'go', label: '去接着搭', main: true }, { key: 'no', label: '不用提醒了' }]"
      @act="actLast"
    />
    <div v-if="state.flash" class="cai-flash" role="status">{{ state.flash }}</div>
  </div>
</template>
