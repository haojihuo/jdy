<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElMessageBox } from 'element-plus';
import { plainText } from '@/views/ai-studio/composables/plain-words';
import { useTechDetails } from '@/views/ai-studio/composables/use-tech-details';
import type { CubeAiSpeed } from '../contract';
import { cubeAi } from './controller';
import { etaOf, percentOf, totalOf } from './map';
import { ENDED, PARKED } from './transport';
import { HELD_HINT, remainText } from './words';

/** 搭建时底下那一条：第几张、正在做什么、还要多久，和几个马上要用到的按钮 */
defineOptions({ name: 'CubeAiStrip' });

/** 细条让到屏幕上方时，菜单往下弹，不然会被切掉 */
defineProps<{ menuDown?: boolean }>();

const { state } = cubeAi;
const e = state.engine;

const SPEEDS: Array<{ key: CubeAiSpeed; label: string; tip: string }> = [
  { key: 'slow', label: '慢', tip: '看得最清楚' },
  { key: 'normal', label: '标准', tip: '第一张讲清楚，后面加快' },
  { key: 'fast', label: '快', tip: '看个大概' },
];

const held = computed(() => e.status === 'held');
const kind = computed(() => (held.value ? (e.hold?.kind ?? 'pause') : ''));
/** 这一张已经放进待处理：再试没有用，只能搭下一张 */
const parked = computed(() => state.haltCode === PARKED);
/** 后台已经把这次搭建停了（权限被收回等）：只剩看结果 */
const ended = computed(() => state.haltCode === ENDED);
const percent = computed(() => percentOf(state.planned, { kind: e.kind, index: e.index, done: e.doneSteps, steps: e.totalSteps }));
const preparing = computed(() => !held.value && (Boolean(state.waiting) || !e.name));

const title = computed(() => {
  if (held.value) {
    const text = e.hold?.text || '已暂停';
    if (ended.value) return '搭建已停止';
    if (parked.value) return `「${e.name || '这一张'}」先放进待处理了`;
    if (state.haltCode === 'ASK') return `「${e.name || '这一张'}」要你拿个主意`;
    if (kind.value === 'failed') return `「${e.name || '这一步'}」卡住了`;
    if (kind.value === 'offline' && state.online) return '网络恢复了，可以接着搭';
    return text;
  }
  if (preparing.value) return '正在准备';
  return `正在搭「${e.name}」`;
});
const total = computed(() => totalOf(state.planned, e.kind, e.total));
const count = computed(() => (e.total && e.index ? (e.kind === 'flow' ? `审批流第 ${e.index} 条，共 ${total.value} 条` : `第 ${e.index} 张，共 ${total.value} 张`) : ''));
const eta = computed(() => etaOf(state.planned, e.speed, { kind: e.kind, index: e.index, total: e.total, eta: e.etaSeconds }));

/** 插进来的一句话（「你改了名字，后面都按这个叫」）搭的时候只显示几秒，再让给「正在做什么」 */
const NOTE_MS = 6000;
const noteFresh = ref(false);
let noteTimer = 0;
watch(
  () => [e.note, held.value] as const,
  ([note, stopped], before) => {
    window.clearTimeout(noteTimer);
    // 停下来不会让一句过了时的话重新冒出来；停着时新说的（「撤销了…」）一直留着
    if (note !== before?.[0]) noteFresh.value = Boolean(note);
    if (noteFresh.value && !stopped) noteTimer = window.setTimeout(() => (noteFresh.value = false), NOTE_MS);
  },
  { immediate: true },
);
onBeforeUnmount(() => window.clearTimeout(noteTimer));

/** 边搭边解说说业务话（「拖入单行文本」→「加上：供应商名称」由服务端给；这里兜住漏网的技术词）；打开「看技术细节」照原话 */
const { on: tech } = useTechDetails();
const say = (text: string) => (tech.value ? text : plainText(text));
const line = computed(() => {
  if (!held.value) return say((preparing.value ? state.waiting : '') || (noteFresh.value ? e.note : '') || e.caption || '马上开始');
  // 卡住、断网、被接走时先说原因，前面留下的那句话让位
  if (noteFresh.value && !['failed', 'offline', 'lost', 'away'].includes(kind.value)) return e.note;
  switch (kind.value) {
    case 'failed':
      return (parked.value || ended.value ? '' : e.error?.message) || e.hold?.text || '这一步没做成，什么都没改坏';
    case 'offline':
      return state.online ? '点「让 AI 继续」，从停下的地方接着搭' : '已经保存的都在。网络恢复后点「让 AI 继续」';
    case 'away':
      return '点「回去继续」，从停下的地方接着搭';
    case 'lost':
      return '已经保存的都在，没保存的这一张会重新搭';
    case 'pause':
      return '我停在这里。改过的地方我不会动，点「让 AI 继续」接着搭';
    default:
      return HELD_HINT;
  }
});

/** 没权限、系统已发布这类，再试多少次都没用 */
const dead = computed(() => ended.value || ['CUBE_SYSTEM_PUBLISHED', 'CUBE_FORBIDDEN', 'CUBE_DELEGATE_FORBIDDEN'].includes(state.haltCode));
const retryable = computed(() => !dead.value && !parked.value && (e.error ? e.error.retryable : true));

async function askStop() {
  try {
    await ElMessageBox.confirm('搭好并保存的都留着，没搭的不会再搭。以后想接着加，再跟我说就行。', '不搭了？', {
      confirmButtonText: '停止搭建',
      cancelButtonText: '接着搭',
      type: 'warning',
    });
  } catch {
    return;
  }
  void cubeAi.stop();
}

/**
 * 「更多」菜单自己做：现成的下拉菜单会把 AI 在画布上的点击当成「点了别处」，
 * 搭得快时刚打开就被关掉。这里只认真人的点击。
 */
const menuOpen = ref(false);
const menuBox = ref<HTMLElement>();
const menuItems = () => Array.from(menuBox.value?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]:not(:disabled)') ?? []);

async function toggleMenu() {
  menuOpen.value = !menuOpen.value;
  if (!menuOpen.value) return;
  await nextTick();
  menuItems()[0]?.focus();
}

function closeMenu() {
  menuOpen.value = false;
  menuBox.value?.querySelector<HTMLElement>('.is-more')?.focus();
}

function onMenuKey(ev: KeyboardEvent) {
  if (!menuOpen.value || !ev.isTrusted) return;
  if (ev.key === 'Escape') closeMenu();
  else if (ev.key === 'Tab') menuOpen.value = false;
  else if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
    const items = menuItems();
    const at = items.indexOf(document.activeElement as HTMLButtonElement);
    items[(at + (ev.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length]?.focus();
  } else return;
  if (ev.key !== 'Tab') ev.preventDefault();
  ev.stopPropagation();
}

const onOutside = (ev: PointerEvent) => {
  if (ev.isTrusted && menuOpen.value && !menuBox.value?.contains(ev.target as Node)) menuOpen.value = false;
};
onMounted(() => document.addEventListener('pointerdown', onOutside, true));
onBeforeUnmount(() => document.removeEventListener('pointerdown', onOutside, true));

function onMore(key: string) {
  closeMenu();
  if (key === 'all') cubeAi.setSkipAll(!e.skipAll);
  if (key === 'form') void cubeAi.undoForm();
  if (key === 'stop') void askStop();
}
</script>

<template>
  <section class="cai-strip" :class="{ 'is-hold': held, 'is-bad': kind === 'failed' }" aria-label="AI 搭建进度">
    <div class="cai-strip__in">
      <span class="cai-av" data-drag title="按住可以拖走">AI</span>
      <div class="cai-strip__tx">
        <div class="cai-strip__first">
          <b role="status">{{ title }}</b>
          <span v-if="count" class="cai-strip__count">{{ count }}</span>
          <span v-if="!held" class="cai-strip__eta">{{ remainText(eta) }}</span>
        </div>
        <div class="cai-strip__second" :title="line">
          <em v-if="!held && (e.fast || e.skipAll)">{{ e.skipAll ? '不放动画' : '加速' }}</em>
          <em v-if="!held && e.rule" class="is-rule">按规则：{{ e.rule }}</em>
          <span>{{ line }}</span>
        </div>
      </div>

      <template v-if="held">
        <button v-if="ended" type="button" class="cai-btn is-sm" :class="{ 'is-ai': !state.endedNoAccess }" @click="cubeAi.closeEnded()">
          {{ state.endedNoAccess ? '知道了' : '看看搭了什么' }}
        </button>
        <template v-else-if="kind === 'failed'">
          <button v-if="retryable" type="button" class="cai-btn is-sm is-ai" :disabled="Boolean(state.acting)" @click="cubeAi.retry()">{{ state.haltCode === 'ASK' ? '弄好了，接着搭' : '再试一次' }}</button>
          <button v-if="!dead" type="button" class="cai-btn is-sm" :disabled="Boolean(state.acting)" :class="{ 'is-ai': parked }" @click="cubeAi.skipFailed()">{{ parked ? '搭下一张' : '这张先放着' }}</button>
        </template>
        <template v-else>
          <button v-if="kind !== 'lost' && kind !== 'away'" type="button" class="cai-btn is-sm" :disabled="!e.canUndoStep || Boolean(state.acting)" @click="cubeAi.undoStep()">撤销上一步</button>
          <button
            v-if="!dead"
            type="button"
            class="cai-btn is-sm is-ai"
            data-cube-ai-confirm
            :disabled="Boolean(state.acting) || (kind === 'offline' && !state.online)"
            @click="cubeAi.resume()"
          >
            {{ state.acting === 'resume' ? '请稍等' : kind === 'away' ? '回去继续' : kind === 'lost' ? '换到这里搭' : '让 AI 继续' }}
          </button>
        </template>
      </template>
      <template v-else>
        <div class="cai-seg" role="group" aria-label="速度">
          <button v-for="s in SPEEDS" :key="s.key" type="button" :class="{ 'is-on': e.speed === s.key }" :aria-pressed="e.speed === s.key" :title="s.tip" @click="cubeAi.setSpeed(s.key)">
            {{ s.label }}
          </button>
        </div>
        <button type="button" class="cai-btn is-sm is-txt" title="这一张不播放过程，直接搭好" :disabled="preparing" @click="cubeAi.skipForm()">跳过这张</button>
        <button type="button" class="cai-btn is-sm is-txt" title="撤销 AI 的上一步，并先停住" :disabled="!e.canUndoStep || Boolean(state.acting)" @click="cubeAi.undoStep()">撤销</button>
        <button type="button" class="cai-btn is-sm" @click="cubeAi.pause()">暂停</button>
      </template>

      <button type="button" class="cai-btn is-sm is-txt" @click="cubeAi.openWindow()">对话</button>
      <!-- 菜单不挂到 body 上：要留在带标记的根节点里，人点它不算插手 -->
      <div v-if="!ended" ref="menuBox" class="cai-more" @keydown="onMenuKey">
        <button type="button" class="cai-btn is-sm is-txt is-more" aria-haspopup="menu" :aria-expanded="menuOpen" @click="toggleMenu">更多</button>
        <div v-if="menuOpen" class="cai-more__list" :class="{ 'is-down': menuDown }" role="menu">
          <button type="button" role="menuitem" @click="onMore('all')">{{ e.skipAll ? '恢复播放过程' : '后面都不放动画' }}</button>
          <button type="button" role="menuitem" :disabled="!e.canUndoForm" @click="onMore('form')">撤回这一张</button>
          <button type="button" role="menuitem" class="is-apart" @click="onMore('stop')">停止搭建</button>
        </div>
      </div>
    </div>
    <!-- 放在细条里面：单独弹一张会压住按钮，也会挡 AI 要点的地方 -->
    <div v-if="state.leaseAsk" class="cai-strip__ask" role="alert">
      <span>{{ state.leaseAsk }}想接手搭这个系统。让给对方以后你这边会停下，已经保存的都在。</span>
      <button type="button" class="cai-btn is-sm" data-cube-ai-confirm @click="cubeAi.giveWay()">让给对方</button>
      <button type="button" class="cai-btn is-sm is-ai" @click="state.leaseAsk = ''">我接着搭</button>
    </div>
    <div class="cai-strip__pg" role="progressbar" aria-label="搭建进度" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100">
      <i :style="{ width: `${percent}%` }" />
    </div>
  </section>
</template>
