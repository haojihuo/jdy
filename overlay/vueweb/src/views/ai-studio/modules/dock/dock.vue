<script setup lang="ts">
import { type Component, computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElDrawer, ElIcon, ElMessage } from 'element-plus';
import {
  Aim,
  ChatLineRound,
  Clock,
  Collection,
  Link,
  MagicStick,
  Monitor,
  Paperclip,
  Tickets,
  User,
} from '@element-plus/icons-vue';
import type { AiAttachment } from '@/service/api/ai-context';
import { type AiSessionExperts, fetchSessionExperts, saveSessionExperts } from '@/service/api/ai-expert';
import { type AiMemory, fetchMemories, memoryErrorMessage } from '@/service/api/ai-memory';
import {
  type AiCompanyRulesView,
  type AiCustomPagesView,
  type AiFitView,
  fetchCapabilityFit,
  fetchCompanyRules,
  fetchCustomPages,
} from '@/service/api/ai-rules';
import { fetchAiAclMe } from '@/service/api/ai-system';
import type { AiTool } from '@/service/api/ai-tools';
import type { useAiToolPicker } from '../../composables/use-ai-tool-picker';
import type { useStudio } from '../../composables/use-studio';
import DockAttachments from './dock-attachments.vue';
import DockContext from './dock-context.vue';
import DockBall from './dock-ball.vue';
import DockEmpty from './dock-empty.vue';
import DockExperts from './dock-experts.vue';
import DockFit from './dock-fit.vue';
import DockMemory from './dock-memory.vue';
import DockPages from './dock-pages.vue';
import DockRules from './dock-rules.vue';
import DockSources from './dock-sources.vue';
import DockTools from './dock-tools.vue';
import DockVersions from './dock-versions.vue';
import { DOCK_SECTION_LABELS, type DockSection, signatures, unseenSections, visibleSections } from './dock-model';

/**
 * 工作台的悬浮球 + 抽屉。
 *
 * 对话区里只留「我说的」和「AI 说的」，其余常驻的东西 —— 附件、查到的资料、小工具、
 * 自定义页面、能力匹配、记忆、规则、专家、版本 —— 都收在这里，要用的时候点开。
 */
defineOptions({ name: 'AiStudioDock' });

const props = defineProps<{
  studio: ReturnType<typeof useStudio>;
  toolPicker: ReturnType<typeof useAiToolPicker>;
  /** 悬浮球不能盖住的元素（对话输入框） */
  avoid?: () => HTMLElement[];
}>();

const emit = defineEmits<{
  (e: 'quote', attachment: AiAttachment): void;
  (e: 'use-tool', payload: { tool: AiTool; formKey: string }): void;
}>();

const ICONS: Record<DockSection, Component> = {
  context: ChatLineRound,
  attachments: Paperclip,
  sources: Link,
  tools: MagicStick,
  pages: Monitor,
  fit: Aim,
  memory: Collection,
  rules: Tickets,
  experts: User,
  versions: Clock,
};

const { session, caps, attachments, research, agents, busy, view, isBlank } = props.studio;

const sessionId = computed(() => session.value?.id ?? 0);
/** AI 权限名单里只有「只读」的人：看得到，改不了 */
const viewerOnly = ref(false);
const readonly = computed(() => viewerOnly.value || session.value?.phase === 'archived');

const open = ref(false);
const current = ref<DockSection>('context');
/** 对话上下文那一页自己取数：每次翻到它、每跑完一轮就加一，让它重取 */
const contextKey = ref(0);
const ballRef = ref<InstanceType<typeof DockBall>>();

const fit = ref<AiFitView | null>(null);
const pages = ref<AiCustomPagesView | null>(null);
const memories = ref<AiMemory[] | null>(null);
const rules = ref<AiCompanyRulesView | null>(null);
const experts = ref<AiSessionExperts | null>(null);
/** 哪几页没读出来：那一页给「再试一次」，别摆成「还没有」 */
const failed = ref<Partial<Record<DockSection, boolean>>>({});
const savingExperts = ref(false);

const toolsAvailable = computed(() => caps.value?.ai_tools.available === true);
const sections = computed(() => visibleSections(toolsAvailable.value));

// 权限在打开期间被收走（或套餐到期）：当前页没了就回第一页
watch(sections, (list) => {
  if (!list.includes(current.value)) current.value = list[0];
});

watch(
  toolsAvailable,
  (ok) => {
    if (ok) props.toolPicker.load();
  },
  { immediate: true },
);

// ---------- 取数 ----------

let pagesTimer: number | undefined;
let alive = true;

async function pull<T>(key: DockSection, work: () => Promise<T>, into: (value: T) => void) {
  if (!sessionId.value) return;
  try {
    const value = await work();
    if (!alive) return;
    into(value);
    failed.value = { ...failed.value, [key]: false };
  } catch {
    if (alive) failed.value = { ...failed.value, [key]: true };
  }
}

const loadFit = () => pull('fit', () => fetchCapabilityFit(sessionId.value), (v) => (fit.value = v));
const loadMemory = () => pull('memory', () => fetchMemories(sessionId.value), (v) => (memories.value = v));
const loadRules = () => pull('rules', fetchCompanyRules, (v) => (rules.value = v));
const loadExperts = () => pull('experts', () => fetchSessionExperts(sessionId.value), (v) => (experts.value = v));

async function loadPages() {
  await pull('pages', () => fetchCustomPages(sessionId.value), (v) => (pages.value = v));
  window.clearTimeout(pagesTimer);
  // 有页面在生成就隔 5 秒看一眼，做好了球上会亮红点
  if (alive && pages.value?.items.some((p) => p.status === 'generating')) {
    pagesTimer = window.setTimeout(loadPages, 5000);
  }
}

const LOADERS: Partial<Record<DockSection, () => Promise<void>>> = {
  pages: loadPages,
  fit: loadFit,
  memory: loadMemory,
  rules: loadRules,
  experts: loadExperts,
  attachments: async () => {
    await props.studio.reloadContext();
  },
  sources: async () => {
    await props.studio.reloadContext();
  },
};

function load(key: DockSection) {
  if (key === 'context') contextKey.value += 1;
  LOADERS[key]?.();
}

async function loadAmbient() {
  await Promise.all([loadFit(), loadPages(), loadMemory(), loadExperts()]);
  snapshotBaseline();
}

watch(
  sessionId,
  (id) => {
    if (id) loadAmbient();
  },
  { immediate: true },
);

// 生成中途有新专家进来：名单跟着更新
watch(
  () => new Set(agents.value.map((a) => a.expert_id ?? a.name)).size,
  (n, before) => {
    if (n > (before ?? 0)) loadExperts();
  },
);

// 一轮跑完，匹配结果、自定义页面、记忆、专家都可能变了
watch(busy, (now, before) => {
  // 打开页面时的第一次取数还没回来：那一次就是最新的，别再取一遍
  if (before && !now && seen.value) loadAmbient();
  if (before && !now) contextKey.value += 1;
});

// ---------- 小红点 ----------

const SEEN_KEY = computed(() => `ai-studio:dock-seen:${sessionId.value}`);
const seen = ref<Partial<Record<DockSection, string>> | null>(null);

const now = computed(() =>
  signatures({
    research: research.value,
    pages: pages.value?.items,
    fit: fit.value,
    memories: memories.value,
    team: experts.value?.team,
  }),
);

function readSeen() {
  try {
    const raw = window.localStorage.getItem(SEEN_KEY.value);
    return raw ? (JSON.parse(raw) as Partial<Record<DockSection, string>>) : null;
  } catch {
    return null;
  }
}

function writeSeen() {
  try {
    window.localStorage.setItem(SEEN_KEY.value, JSON.stringify(seen.value ?? {}));
  } catch {
    // 存不了就只管这一次打开
  }
}

/** 头一回打开这套系统（换了电脑、或这功能刚上线）：已经在的都算看过，别一进来就一片红点 */
function snapshotBaseline() {
  if (seen.value) return;
  seen.value = readSeen();
  if (!seen.value) {
    seen.value = { ...now.value };
    writeSeen();
  }
}

const unseen = computed(() => (seen.value ? unseenSections(now.value, seen.value) : []));

function markSeen(key: DockSection) {
  if (!seen.value || now.value[key] === undefined) return;
  if (seen.value[key] === now.value[key]) return;
  seen.value = { ...seen.value, [key]: now.value[key] };
  writeSeen();
}

// 正看着这一页时来了新内容，也算看过
watch([open, current, now], () => {
  if (open.value) markSeen(current.value);
});

// ---------- 打开 / 关闭 ----------

function show(section?: DockSection) {
  // 有新内容就直接翻到那一页，省得他一页页找
  const target = section ?? unseen.value.find((key) => sections.value.includes(key)) ?? current.value;
  current.value = sections.value.includes(target) ? target : sections.value[0];
  open.value = true;
  load(current.value);
}

function pick(key: DockSection) {
  current.value = key;
  load(key);
}

function onNavKeydown(e: KeyboardEvent) {
  const step = e.key === 'ArrowDown' || e.key === 'ArrowRight' ? 1 : e.key === 'ArrowUp' || e.key === 'ArrowLeft' ? -1 : 0;
  if (!step) return;
  e.preventDefault();
  const list = sections.value;
  pick(list[(list.indexOf(current.value) + step + list.length) % list.length]);
  nextTick(() => document.getElementById(`dock-tab-${current.value}`)?.focus());
}

function onClosed() {
  ballRef.value?.focus();
}

const counts = computed<Partial<Record<DockSection, number>>>(() => ({
  attachments: attachments.value.length,
  sources: research.value.filter((n) => n.status === 'done').length,
  tools: props.toolPicker.tools.value.length,
  pages: pages.value?.items.length ?? 0,
  fit: fit.value?.counts.total ?? 0,
  memory: memories.value?.filter((m) => m.enabled).length ?? 0,
  rules: rules.value?.company.filter((r) => r.enabled).length ?? 0,
  experts: (experts.value?.team.lead ? 1 : 0) + (experts.value?.team.members.length ?? 0),
}));

// ---------- 各页的动作 ----------

/** 目录确认之前可以整体换专家 */
const switchable = computed(() =>
  experts.value?.locked === undefined ? ['intent', 'clarify'].includes(session.value?.stage ?? '') : !experts.value.locked,
);
const workingIds = computed(() =>
  agents.value.filter((a) => a.state === 'working' && a.expert_id !== null).map((a) => Number(a.expert_id)),
);

async function onSaveExperts(payload: { lead_id: number | null; member_ids: number[] }) {
  const rerun = switchable.value && !isBlank.value;
  savingExperts.value = true;
  try {
    await saveSessionExperts(sessionId.value, payload);
    await Promise.all([loadExperts(), props.studio.reloadAll()]);
    markSeen('experts');
  } catch (e) {
    ElMessage.error(memoryErrorMessage(e, '专家没换成，请稍后再试'));
    return;
  } finally {
    savingExperts.value = false;
  }

  if (rerun) {
    // 换专家的价值在于换一套问题和栏目蓝本，留着上一位问出来的答案等于没换
    ElMessage.success('专家已更新，正在重新分析需求');
    open.value = false;
    await props.studio.runClarify();
  } else {
    ElMessage.success('专家已更新');
  }
}

function onQuote(a: AiAttachment) {
  open.value = false;
  emit('quote', a);
}

function onUseTool(payload: { tool: AiTool; formKey: string }) {
  open.value = false;
  emit('use-tool', payload);
}

function onRevert(id: number) {
  open.value = false;
  props.studio.revert(id);
}

function onFitChanged(next: AiFitView) {
  fit.value = next;
  loadPages();
}

onMounted(async () => {
  // 拿不到就当能改：写接口后端还会再拦，别因为一次网络抖动把按钮都收走
  const me = await fetchAiAclMe().catch(() => null);
  viewerOnly.value = me?.can.write === false;
});

onBeforeUnmount(() => {
  alive = false;
  window.clearTimeout(pagesTimer);
});

defineExpose({ show, reloadExperts: loadExperts, team: computed(() => experts.value?.team ?? null) });
</script>

<template>
  <DockBall v-show="!open" ref="ballRef" :dot="unseen.length > 0" :avoid="avoid" :layout-key="`${sessionId}:${open}`" @open="show()" />

  <ElDrawer
    v-model="open"
    class="ai-dock"
    direction="rtl"
    size="min(640px, 94vw)"
    title="资料与设置"
    append-to-body
    @closed="onClosed"
  >
    <div class="ai-dock__body">
      <nav class="ai-dock__nav" role="tablist" aria-label="资料与设置" @keydown="onNavKeydown">
        <button
          v-for="key in sections"
          :id="`dock-tab-${key}`"
          :key="key"
          type="button"
          role="tab"
          class="ai-dock__tab"
          :class="{ 'is-active': key === current }"
          :aria-selected="key === current"
          :tabindex="key === current ? 0 : -1"
          aria-controls="dock-panel"
          @click="pick(key)"
        >
          <ElIcon :size="16" class="shrink-0"><component :is="ICONS[key]" /></ElIcon>
          <span class="min-w-0 flex-1 truncate text-left">{{ DOCK_SECTION_LABELS[key] }}</span>
          <span v-if="unseen.includes(key)" class="ai-dock__new" aria-label="有新内容" />
          <span v-else-if="counts[key]" class="ai-dock__count">{{ counts[key] }}</span>
        </button>
      </nav>

      <section id="dock-panel" class="ai-dock__panel" role="tabpanel" :aria-labelledby="`dock-tab-${current}`">
        <h3 class="m-0 mb-3 text-15px font-600">{{ DOCK_SECTION_LABELS[current] }}</h3>

        <DockEmpty v-if="failed[current]" title="这一页没读出来" hint="可能是网络不稳，不影响正在进行的生成。">
          <button type="button" class="ai-dock__retry" @click="load(current)">再试一次</button>
        </DockEmpty>

        <DockContext
          v-else-if="current === 'context'"
          kind="studio"
          :session-id="sessionId"
          :readonly="readonly"
          :busy="busy"
          :refresh-key="contextKey"
        />
        <DockAttachments
          v-else-if="current === 'attachments'"
          :session-id="sessionId"
          :attachments="attachments"
          :readonly="readonly"
          @changed="studio.reloadContext()"
          @quote="onQuote"
        />
        <DockSources v-else-if="current === 'sources'" :notes="research" />
        <DockTools
          v-else-if="current === 'tools'"
          :tools="toolPicker.tools.value"
          :suggestions="toolPicker.suggestions.value"
          :can-create="caps?.ai_tools.can_create === true"
          :can-use="studio.canModify.value && (view?.counts.forms ?? 0) > 0"
          @use="onUseTool"
        />
        <DockPages
          v-else-if="current === 'pages'"
          :session-id="sessionId"
          :view="pages"
          :readonly="readonly || busy"
          @changed="loadPages"
        />
        <DockFit
          v-else-if="current === 'fit'"
          :session-id="sessionId"
          :fit="fit"
          :busy="busy"
          :readonly="readonly"
          :can-run="(view?.counts.forms ?? 0) > 0"
          @changed="onFitChanged"
        />
        <DockMemory
          v-else-if="current === 'memory'"
          :session-id="sessionId"
          :memories="memories ?? []"
          :can-manage="caps?.memory.can_manage === true"
          :readonly="readonly"
          @changed="loadMemory"
        />
        <DockRules v-else-if="current === 'rules'" :view="rules" :can-manage="caps?.rules.can_manage === true" />
        <DockExperts
          v-else-if="current === 'experts'"
          :team="experts?.team ?? null"
          :available="experts?.available ?? []"
          :routing="session?.expert?.routing ?? null"
          :switchable="switchable"
          :busy="busy"
          :readonly="readonly"
          :saving="savingExperts"
          :working-ids="workingIds"
          :blank="isBlank"
          @save="onSaveExperts"
        />
        <DockVersions
          v-else-if="current === 'versions'"
          :session-id="sessionId"
          :busy="busy"
          :readonly="readonly"
          :published-blueprint-id="session?.published_blueprint_id ?? null"
          @revert="onRevert"
        />
      </section>
    </div>
  </ElDrawer>
</template>

<!-- 抽屉挂在 body 上，scoped 样式够不着它自己的外壳 -->
<style lang="scss">
.ai-dock {
  .el-drawer__header {
    margin: 0;
    padding: 14px 20px;
    border-bottom: 1px solid var(--el-border-color-lighter);
    color: var(--el-text-color-primary);
    font-weight: 600;
  }

  .el-drawer__body {
    padding: 0;
    overflow: hidden;
  }
}

.ai-dock__body {
  display: flex;
  height: 100%;
}

.ai-dock__nav {
  display: flex;
  width: 152px;
  flex-shrink: 0;
  flex-direction: column;
  gap: 2px;
  padding: 10px 8px;
  overflow-y: auto;
  border-right: 1px solid var(--el-border-color-lighter);
  background: var(--el-fill-color-extra-light);
}

.ai-dock__tab {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 36px;
  padding: 0 10px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  cursor: pointer;
  border: none;
  border-radius: 6px;
  background: transparent;

  &:hover {
    background: var(--el-fill-color);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary-light-5);
    outline-offset: -2px;
  }

  &.is-active {
    font-weight: 600;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
}

.ai-dock__count {
  font-size: 12px;
  font-weight: 400;
  font-variant-numeric: tabular-nums;
  color: var(--el-text-color-secondary);
}

.ai-dock__new {
  width: 8px;
  height: 8px;
  flex-shrink: 0;
  border-radius: 50%;
  background: var(--el-color-danger);
}

.ai-dock__panel {
  min-width: 0;
  flex: 1;
  padding: 16px 20px 24px;
  overflow-y: auto;
}

.ai-dock__retry {
  padding: 4px 12px;
  font-size: 13px;
  color: var(--el-color-primary);
  cursor: pointer;
  border: 1px solid var(--el-border-color);
  border-radius: 4px;
  background: var(--el-bg-color);
}

/* 窄屏：左边那列放不下，换成顶上一排能横着滑的 */
@media (max-width: 640px) {
  .ai-dock__body {
    flex-direction: column;
  }

  .ai-dock__nav {
    width: 100%;
    flex-direction: row;
    padding: 8px;
    overflow: auto hidden;
    border-right: none;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }

  .ai-dock__tab {
    flex-shrink: 0;
  }
}
</style>
