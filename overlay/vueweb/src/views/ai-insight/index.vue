<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElIcon,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPopover,
  ElSelect,
  ElTooltip,
} from 'element-plus';
import { ChatLineRound, Collection, Delete, Expand, Fold, Loading, Refresh } from '@element-plus/icons-vue';
import DockContext from '@/views/ai-studio/modules/dock/dock-context.vue';
import {
  type AiInsightSemantic,
  type AiInsightSession,
  type AiInsightStep,
  type AiInsightSystem,
  type AiInsightTurn,
  askInsight,
  cancelInsightTurn,
  createInsightReport,
  createInsightSession,
  deleteInsightSession,
  fetchInsightSemantics,
  fetchInsightSession,
  fetchInsightSessions,
  fetchInsightSystems,
  fetchInsightTurn,
  streamInsight,
} from '@/service/api/ai-insight';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import QuotaBadge from '@/views/ai-studio/modules/quota-badge.vue';
import Composer from './modules/composer.vue';
import TurnMessage from './modules/turn-message.vue';
import type { TurnView } from './types';

/**
 * AI 问数：对一个已发布的 AI 托管系统直接用人话问数。
 *
 * 入口是 AI 系统设置里每张卡片的「AI问数」（新标签页打开，`?system=ID`）。
 * 空白布局，DeepSeek / ChatGPT 式：左边按日期分组的会话栏，右边对话；
 * 还没提问时输入框居中，开始对话后贴底。所有数据查询都在 ai-service 侧完成，
 * 这里只负责把思考、步骤、回答按到达顺序渲染出来。
 */
defineOptions({ name: 'AiInsight' });

const route = useRoute();

const systems = ref<AiInsightSystem[]>([]);
const systemId = ref<number>(Number(route.query.system ?? 0) || 0);
const system = computed(
  () => systems.value.find((s) => s.system_app_id === systemId.value) ?? null,
);

const semantics = ref<AiInsightSemantic[]>([]);
const sessions = ref<AiInsightSession[]>([]);
const sessionId = ref<number | null>(null);
const turns = ref<TurnView[]>([]);
const loadingSession = ref(false);
const sidebarOpen = ref(true);

const question = ref('');
const sending = ref(false);
/** R3：「对话记忆」弹层每次打开、每答完一问就重取 */
const memoKey = ref(0);
watch(sending, (now, before) => {
  if (before && !now) memoKey.value += 1;
});
const abortController = ref<AbortController | null>(null);
const listEl = ref<HTMLElement | null>(null);
const inputRef = ref<InstanceType<typeof Composer> | null>(null);
const autoScroll = ref(true);

const currentSession = computed(() => sessions.value.find((s) => s.id === sessionId.value) ?? null);
const isEmpty = computed(() => !turns.value.length && !loadingSession.value);

/** 侧栏会话按最近活跃时间分组：今天 / 昨天 / 7 天内 / 30 天内 / 更早 */
const sessionGroups = computed(() => {
  const startOfToday = new Date();
  startOfToday.setHours(0, 0, 0, 0);
  const day = 86_400_000;
  const buckets: Array<{ label: string; from: number; items: AiInsightSession[] }> = [
    { label: '今天', from: startOfToday.getTime(), items: [] },
    { label: '昨天', from: startOfToday.getTime() - day, items: [] },
    { label: '7 天内', from: startOfToday.getTime() - 6 * day, items: [] },
    { label: '30 天内', from: startOfToday.getTime() - 29 * day, items: [] },
    { label: '更早', from: Number.NEGATIVE_INFINITY, items: [] },
  ];
  sessions.value.forEach((s) => {
    const raw = s.last_active_at ?? s.created_at;
    const t = raw ? new Date(raw).getTime() : Number.NaN;
    const bucket = Number.isNaN(t) ? buckets[4] : buckets.find((b) => t >= b.from) ?? buckets[4];
    bucket.items.push(s);
  });
  return buckets.filter((b) => b.items.length);
});

/** 系统里的表单名，用来生成开场的「可以问什么」 */
const suggestions = computed(() => {
  const forms = semantics.value.filter((c) => c.node_type !== 'group' && c.metrics.length);
  const out: string[] = [];
  forms.slice(0, 3).forEach((c) => {
    const metric = c.metrics[0];
    const dim = c.dimensions[0];
    if (metric) out.push(`今天${c.name}的${metric}一共多少？`);
    if (metric && dim) out.push(`本月${c.name}按${dim}的${metric}对比，哪个最高？`);
  });
  if (forms.length) out.push(`这周${forms[0].name}和上周比怎么样？`);
  out.push('最近 7 天有什么异常需要我关注的？');
  return out.slice(0, 6);
});

const INTENT_LABELS: Record<string, string> = {
  chat: '闲聊',
  lookup: '快速查数',
  detail: '明细',
  compare: '对比',
  analysis: '深度分析',
  report: '报告',
};

function toView(t: AiInsightTurn): TurnView {
  return {
    id: t.id,
    question: t.question,
    status: t.status,
    reasoning: t.reasoning ?? '',
    steps: t.steps ?? [],
    answer: t.answer_md ?? '',
    evidence: t.evidence ?? [],
    verification: t.verification ?? null,
    // 落库只有 kind；快不快按服务端默认规则推（查数 / 明细走快速通道）
    intent: t.intent
      ? {
          kind: t.intent,
          label: INTENT_LABELS[t.intent] ?? t.intent,
          thinking: !['lookup', 'detail', 'chat'].includes(t.intent),
          effort: '',
        }
      : null,
    followUps: t.follow_ups ?? [],
    scopeLabel: t.scope_label,
    error: t.error,
    durationMs: t.duration_ms,
    streaming: false,
    answering: Boolean(t.answer_md),
  };
}

// ---------- 加载 ----------

async function loadSystems() {
  try {
    systems.value = await fetchInsightSystems();
    if (!systemId.value && systems.value.length) systemId.value = systems.value[0].system_app_id;
    if (systemId.value && !systems.value.some((s) => s.system_app_id === systemId.value)) {
      ElMessage.warning('这个系统还没有发布或你没有权限，已切到第一个可用系统');
      systemId.value = systems.value[0]?.system_app_id ?? 0;
    }
  } catch (e: any) {
    ElMessage.error(jdy2ErrorMessage(e, '加载系统列表失败'));
  }
}

async function loadSemantics() {
  if (!systemId.value) return;
  try {
    semantics.value = await fetchInsightSemantics(systemId.value);
  } catch {
    semantics.value = [];
  }
}

async function loadSessions() {
  if (!systemId.value) return;
  try {
    sessions.value = await fetchInsightSessions(systemId.value);
  } catch (e: any) {
    ElMessage.error(jdy2ErrorMessage(e, '加载会话失败'));
  }
}

async function openSession(id: number) {
  if (sending.value) return;
  sessionId.value = id;
  loadingSession.value = true;
  turns.value = [];
  try {
    const detail = await fetchInsightSession(id);
    turns.value = (detail.turns ?? []).map(toView);
    await scrollToBottom(true);
  } catch (e: any) {
    ElMessage.error(jdy2ErrorMessage(e, '加载会话失败'));
  } finally {
    loadingSession.value = false;
  }
}

function newSession() {
  if (sending.value) return;
  sessionId.value = null;
  turns.value = [];
  nextTick(() => inputRef.value?.focus());
}

async function removeSession(s: AiInsightSession) {
  try {
    await ElMessageBox.confirm(`删除会话「${s.title}」及其全部问答？`, '删除会话', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  try {
    await deleteInsightSession(s.id);
    sessions.value = sessions.value.filter((x) => x.id !== s.id);
    if (sessionId.value === s.id) newSession();
  } catch (e: any) {
    ElMessage.error(jdy2ErrorMessage(e, '删除失败'));
  }
}

// ---------- 提问 ----------

async function ensureSession(firstQuestion: string): Promise<number> {
  if (sessionId.value) return sessionId.value;
  const created = await createInsightSession(systemId.value, firstQuestion.slice(0, 40));
  sessions.value.unshift(created);
  sessionId.value = created.id;
  return created.id;
}

async function send(text?: string) {
  const q = (text ?? question.value).trim();
  if (!q || sending.value) return;
  if (!systemId.value) {
    ElMessage.warning('请先选择系统');
    return;
  }
  question.value = '';
  sending.value = true;
  autoScroll.value = true;

  const view: TurnView = {
    id: null,
    question: q,
    status: 'running',
    reasoning: '',
    steps: [],
    answer: '',
    evidence: [],
    verification: null,
    intent: null,
    followUps: [],
    scopeLabel: null,
    error: null,
    durationMs: null,
    streaming: true,
    answering: false,
  };
  turns.value.push(view);
  const index = turns.value.length - 1;
  const live = () => turns.value[index];
  scrollToBottom(true);

  let watchdog: ReturnType<typeof startWatchdog> | null = null;

  try {
    const sid = await ensureSession(q);
    const controller = new AbortController();
    abortController.value = controller;
    watchdog = startWatchdog(index, sid, q);

    const streamed = await streamInsight(sid, q, {
      signal: controller.signal,
      onEvent: () => watchdog?.touch(),
      onTurn: ({ turn_id }) => {
        live().id = turn_id;
      },
      onIntent: (intent) => {
        live().intent = intent;
      },
      onThinking: (delta) => {
        live().reasoning += delta;
        scrollToBottom();
      },
      onStep: (step: AiInsightStep) => {
        const t = live();
        const idx =
          step.index !== undefined ? t.steps.findIndex((s) => s.index === step.index) : -1;
        if (idx >= 0) t.steps[idx] = { ...t.steps[idx], ...step };
        else t.steps.push(step);
        scrollToBottom();
      },
      onAnswer: (delta) => {
        const t = live();
        t.answering = true;
        t.answer += delta;
        scrollToBottom();
      },
      onAnswerReset: () => {
        live().answer = '';
      },
      onEvidence: (steps) => {
        live().evidence = steps.map((s) => ({
          tool: s.tool,
          title: s.title,
          args: s.args ?? {},
          summary: s.summary ?? null,
        }));
      },
      onFollowUps: (items) => {
        live().followUps = items;
      },
      onDone: (turn) => {
        finish(index, turn);
      },
      onCancelled: (turn) => {
        finish(index, turn);
      },
      onError: (message) => {
        // 审计 Z-178：流里的错误串可能是英文原文，不含中文时用兜底文案
        fail(index, jdy2ErrorMessage(message, '查询失败，请稍后重试'));
      },
    });

    if (!streamed) {
      // 代理层没按流转发：退化成一次性请求
      const turn = await askInsight(sid, q);
      finish(index, turn);
    } else if (live().status === 'running') {
      // 流结束了却没收到 done / error（被 CDN / 代理掐了）：服务端还在跑，改轮询把进度接上
      watchdog?.stop();
      await pollUntilSettled(index, sid, controller.signal);
    }
  } catch (e: any) {
    watchdog?.stop();
    await handleSendError(index, e);
  } finally {
    watchdog?.stop();
    sending.value = false;
    abortController.value = null;
    refreshSessionMeta();
    nextTick(() => inputRef.value?.focus());
  }
}

function finish(index: number, turn: AiInsightTurn) {
  const fresh = toView(turn);
  const t = turns.value[index];
  // 流里拼好的回答和落库的一致，优先用落库（含 steps 最终态 / evidence / scope_label）
  turns.value[index] = {
    ...fresh,
    reasoning: fresh.reasoning || t.reasoning,
    // 流里拿到的 intent 带 thinking / effort，比落库的 kind 全
    intent: t.intent && t.intent.kind === fresh.intent?.kind ? t.intent : fresh.intent,
    // 停止时还在跑的步骤：别让它一直转圈
    steps: fresh.status === 'cancelled' ? stopRunningSteps(fresh.steps, '已停止') : fresh.steps,
    streaming: false,
    answering: true,
  };
  scrollToBottom();
}

function stopRunningSteps(steps: AiInsightStep[], error: string): AiInsightStep[] {
  return steps.map((s) => (s.status === 'running' ? { ...s, status: 'failed' as const, error } : s));
}

function fail(index: number, message: string) {
  const t = turns.value[index];
  t.status = 'failed';
  t.error = message;
  t.streaming = false;
  t.steps = stopRunningSteps(t.steps, message);
}

function sleep(ms: number) {
  return new Promise<void>((resolve) => {
    setTimeout(resolve, ms);
  });
}

/**
 * 链路看门狗：SSE 超过 5 秒没任何帧（CDN / 代理在攒响应）就去拉一次落库进度补上。
 * 每收到一帧调一次 touch()；轮次结束 stop()。
 */
function startWatchdog(index: number, sid: number, q: string) {
  let lastEventAt = Date.now();
  let probing = false;

  const probe = async () => {
    const t = turns.value[index];
    if (probing || !t || t.status !== 'running' || Date.now() - lastEventAt < 5000) return;
    probing = true;
    try {
      if (!t.id) {
        // 连 turn 事件都还没到：从会话里按问题找到这一轮
        const detail = await fetchInsightSession(sid);
        const match = [...(detail.turns ?? [])].reverse().find((x) => x.question === q);
        if (match) t.id = match.id;
      }
      if (t.id) {
        const turn = await fetchInsightTurn(sid, t.id);
        if (turn.status !== 'running') finish(index, turn);
        else mergeProgress(index, turn);
      }
    } catch {
      // 探测失败不影响主流程
    } finally {
      probing = false;
    }
  };
  const timer = setInterval(probe, 2500);

  return {
    touch: () => {
      lastEventAt = Date.now();
    },
    stop: () => clearInterval(timer),
  };
}

/** fetch 读流中途被掐（Chromium 报 TypeError: network error / Failed to fetch） */
function isStreamBreak(e: any): boolean {
  return e instanceof TypeError || /network|fetch|stream/i.test(String(e?.message ?? ''));
}

/** send() 出错：用户停止 → cancelled；读流被掐 → 轮询接上；其它 → 失败 */
async function handleSendError(index: number, e: any) {
  const t = turns.value[index];
  const sid = sessionId.value;
  if (e?.name === 'AbortError') {
    t.streaming = false;
    if (t.status === 'running') {
      t.status = 'cancelled';
      t.steps = stopRunningSteps(t.steps, '已停止');
    }
    // 服务端会把已查到的步骤和半截回答落库，稍后拉一次对齐
    if (sid) setTimeout(() => reconcile(index, sid, true), 1500);
    return;
  }
  if (t.id && sid && t.status === 'running' && isStreamBreak(e)) {
    // 读流中途断了（CDN 掐断常见）：轮次还在服务端跑，轮询接上
    await pollUntilSettled(index, sid, abortController.value?.signal);
    return;
  }
  fail(index, jdy2ErrorMessage(e, '查询失败'));
}

/** 把服务端落库的进度合并到本地视图：只在服务端更靠前时覆盖，不让轮询把流里已有的内容倒退 */
function mergeProgress(index: number, turn: AiInsightTurn) {
  const t = turns.value[index];
  if (!t) return;
  const steps = turn.steps ?? [];
  if (steps.length >= t.steps.length) t.steps = steps;
  if ((turn.reasoning ?? '').length > t.reasoning.length) t.reasoning = turn.reasoning ?? '';
  const answer = turn.answer_md ?? '';
  if (answer.length > t.answer.length) {
    t.answer = answer;
    t.answering = true;
  }
  if (!t.intent && turn.intent) t.intent = toView(turn).intent;
  scrollToBottom();
}

/**
 * SSE 断了但轮次还在服务端跑：每 2 秒拉一次轮次状态把进度接上，直到 done / failed / cancelled。
 * 最多等 15 分钟；用户点停止（signal abort）就退出。
 */
async function pollUntilSettled(index: number, sid: number, signal?: AbortSignal) {
  const t = turns.value[index];
  if (!t?.id) {
    await reconcile(index, sid);
    return;
  }
  const turnId = t.id;
  const deadline = Date.now() + 15 * 60 * 1000;
  let misses = 0;
  while (Date.now() < deadline) {
    if (signal?.aborted) return;
    // eslint-disable-next-line no-await-in-loop -- 轮询
    await sleep(2000);
    if (signal?.aborted) return;
    try {
      // eslint-disable-next-line no-await-in-loop -- 轮询
      const turn = await fetchInsightTurn(sid, turnId);
      misses = 0;
      if (turn.status !== 'running') {
        finish(index, turn);
        return;
      }
      mergeProgress(index, turn);
    } catch {
      misses += 1;
      if (misses >= 5) break;
    }
  }
  fail(index, '连接中断，请重试');
}

/**
 * 流断了 / 停止之后拉一次落库状态对齐。
 * quiet=true（用户主动停止）：拉不到就保持本地 cancelled，不报错。
 */
async function reconcile(index: number, sid: number, quiet = false) {
  try {
    const detail = await fetchInsightSession(sid);
    const t = turns.value[index];
    if (!t) return;
    const match = (detail.turns ?? []).find((x) =>
      t.id ? x.id === t.id : x.question === t.question,
    );
    if (match && match.status !== 'running') finish(index, match);
    else if (!quiet) fail(index, '连接中断，请重试');
  } catch {
    if (!quiet) fail(index, '连接中断，请重试');
  }
}

/** 停止：先告诉服务端（它会在下一个检查点停下并落库），再掐本地流 */
function stop() {
  const t = turns.value[turns.value.length - 1];
  if (t && t.id && sessionId.value && t.status === 'running') {
    cancelInsightTurn(sessionId.value, t.id).catch(() => {
      // 掐流后服务端也会感知到连接断开自行停下
    });
  }
  abortController.value?.abort();
}

/** 追问建议 / 表格行明细 / 换口径 等子组件发起的提问 */
function onAsk(q: string) {
  send(q);
}

async function refreshSessionMeta() {
  if (!sessionId.value) return;
  try {
    const list = await fetchInsightSessions(systemId.value);
    sessions.value = list;
  } catch {
    // 列表刷新失败不影响对话
  }
}

function onRetry(q: string) {
  send(q);
}

async function onCopy(text: string) {
  try {
    await navigator.clipboard.writeText(text);
    ElMessage.success('已复制');
  } catch {
    ElMessage.warning('复制失败，请手动选择文本');
  }
}

async function onReport(turn: TurnView) {
  if (!systemId.value) return;
  try {
    const { value } = await ElMessageBox.prompt(
      'AI 会按这个要求重新查数并生成 Word 报告（约 1~3 分钟），完成后到「AI 系统设置 → 报告管理」下载。',
      '生成报告',
      {
        inputType: 'textarea',
        inputValue: `围绕「${turn.question}」出一份正式报告：给出关键数字、趋势与对比、原因分析和建议。`,
        inputValidator: (v: string) => (v.trim().length >= 4 ? true : '请写清楚报告要求'),
        confirmButtonText: '开始生成',
        cancelButtonText: '取消',
      },
    );
    await createInsightReport({
      system_app_id: systemId.value,
      prompt: value.trim(),
      session_id: sessionId.value,
    });
    ElMessage.success('已提交生成，稍后到「报告管理」下载');
  } catch (e: any) {
    if (e === 'cancel' || e === 'close') return;
    ElMessage.error(jdy2ErrorMessage(e, '提交失败'));
  }
}

// ---------- 滚动 / 输入 ----------

function onScroll() {
  const el = listEl.value;
  if (!el) return;
  autoScroll.value = el.scrollHeight - el.scrollTop - el.clientHeight < 80;
}

async function scrollToBottom(force = false) {
  if (!force && !autoScroll.value) return;
  await nextTick();
  const el = listEl.value;
  if (el) el.scrollTop = el.scrollHeight;
}

async function switchSystem(id: number) {
  if (sending.value) return;
  systemId.value = id;
  sessionId.value = null;
  turns.value = [];
  await Promise.all([loadSemantics(), loadSessions()]);
}

watch(systemId, (id) => {
  if (id) document.title = `AI 问数 · ${system.value?.name ?? ''}`;
});

onMounted(async () => {
  await loadSystems();
  if (systemId.value) await Promise.all([loadSemantics(), loadSessions()]);
  const initialQ = typeof route.query.q === 'string' ? route.query.q.trim() : '';
  if (initialQ) {
    question.value = initialQ;
    if (systemId.value) send(initialQ);
  }
  nextTick(() => inputRef.value?.focus());
});

onBeforeUnmount(() => abortController.value?.abort());
</script>

<template>
  <div class="ai-insight">
    <!-- 左侧：会话栏 -->
    <aside class="ai-side" :class="{ 'is-collapsed': !sidebarOpen }">
      <div class="ai-side__brand">
        <div class="ai-brand">
          <span class="ai-brand__mark"><icon-local-ai-sparkle /></span>
          <span class="ai-brand__name">AI 问数</span>
        </div>
        <ElTooltip content="收起侧栏" placement="bottom">
          <button type="button" class="ai-icon-btn" aria-label="收起侧栏" @click="sidebarOpen = false">
            <ElIcon :size="18"><Fold /></ElIcon>
          </button>
        </ElTooltip>
      </div>

      <ElSelect
        v-if="systems.length > 1"
        :model-value="systemId"
        class="ai-side__system"
        :disabled="sending"
        @update:model-value="switchSystem"
      >
        <ElOption
          v-for="s in systems"
          :key="s.system_app_id"
          :label="s.name"
          :value="s.system_app_id"
        />
      </ElSelect>

      <button type="button" class="ai-side__new" :disabled="sending" @click="newSession">
        <ElIcon :size="16"><ChatLineRound /></ElIcon>
        开启新对话
      </button>

      <div class="ai-side__sessions">
        <section v-for="g in sessionGroups" :key="g.label" class="ai-side__group">
          <div class="ai-side__group-label">{{ g.label }}</div>
          <div
            v-for="s in g.items"
            :key="s.id"
            class="ai-side__item"
            :class="{ 'is-active': s.id === sessionId }"
            :title="s.title"
            @click="openSession(s.id)"
          >
            <span class="ai-side__item-title truncate">{{ s.title }}</span>
            <button
              type="button"
              class="ai-side__item-del"
              title="删除"
              @click.stop="removeSession(s)"
            >
              <ElIcon :size="14"><Delete /></ElIcon>
            </button>
          </div>
        </section>
        <div v-if="!sessions.length" class="ai-side__empty">还没有对话，问点什么吧</div>
      </div>

      <div v-if="system" class="ai-side__foot">
        <span class="ai-side__foot-name truncate">{{ system.name }}</span>
        <span class="ai-side__foot-meta">{{ system.forms }} 张表单可问</span>
        <QuotaBadge class="ai-side__quota" />
      </div>
    </aside>

    <!-- 右侧：对话 -->
    <main class="ai-main">
      <header class="ai-main__bar">
        <template v-if="!sidebarOpen">
          <ElTooltip content="展开侧栏" placement="bottom">
            <button type="button" class="ai-icon-btn" aria-label="展开侧栏" @click="sidebarOpen = true">
              <ElIcon :size="18"><Expand /></ElIcon>
            </button>
          </ElTooltip>
          <ElTooltip content="开启新对话" placement="bottom">
            <button
              type="button"
              class="ai-icon-btn"
              aria-label="开启新对话"
              :disabled="sending"
              @click="newSession"
            >
              <ElIcon :size="18"><ChatLineRound /></ElIcon>
            </button>
          </ElTooltip>
        </template>
        <div class="ai-main__title truncate">
          <template v-if="!isEmpty">{{ currentSession?.title ?? '新对话' }}</template>
        </div>
        <ElPopover v-if="sessionId" placement="bottom-end" :width="400" trigger="click" @show="memoKey += 1">
          <template #reference>
            <button type="button" class="ai-icon-btn" aria-label="对话记忆" title="对话记忆：AI 记得这个对话的什么">
              <ElIcon :size="17"><Collection /></ElIcon>
            </button>
          </template>
          <div class="max-h-70vh overflow-y-auto">
            <div class="mb-2 text-14px font-600">对话记忆</div>
            <DockContext kind="insight" :session-id="sessionId ?? 0" :busy="sending" :refresh-key="memoKey" />
          </div>
        </ElPopover>
        <ElTooltip v-if="sessionId" content="刷新会话" placement="bottom">
          <button
            type="button"
            class="ai-icon-btn"
            aria-label="刷新会话"
            :disabled="sending"
            @click="sessionId && openSession(sessionId)"
          >
            <ElIcon :size="17"><Refresh /></ElIcon>
          </button>
        </ElTooltip>
      </header>

      <!-- 还没提问：标题 + 居中大输入框 -->
      <section v-if="isEmpty" class="ai-hero">
        <div class="ai-hero__head">
          <span class="ai-hero__mark"><icon-local-ai-sparkle /></span>
          <h1 class="ai-hero__title">我是 AI 问数，很高兴见到你！</h1>
        </div>
        <p class="ai-hero__sub">
          <!-- 审计 Z-179：未选系统时原句缺宾语（「问我里的任何数据」） -->
          <template v-if="system">问我「{{ system.name }}」里的任何数据，</template>
          <template v-else>先选择一个系统，然后问我其中的任何数据，</template>我会自己查表、算数、对比，再把结论和依据一起给你。
        </p>
        <Composer
          ref="inputRef"
          v-model="question"
          large
          :sending="sending"
          :disabled="!systemId"
          :system-name="system?.name"
          @send="send()"
          @stop="stop"
        />
        <div v-if="suggestions.length" class="ai-hero__chips">
          <button
            v-for="(s, i) in suggestions"
            :key="i"
            type="button"
            class="ai-hero__chip"
            @click="send(s)"
          >
            {{ s }}
          </button>
        </div>
      </section>

      <!-- 对话中：消息流 + 底部输入框 -->
      <template v-else>
        <div ref="listEl" class="ai-main__list" @scroll.passive="onScroll">
          <div v-if="loadingSession" class="ai-main__loading">
            <ElIcon class="is-loading" :size="20"><Loading /></ElIcon>
          </div>
          <div v-else class="ai-main__turns">
            <TurnMessage
              v-for="(t, i) in turns"
              :key="t.id ?? `pending-${i}`"
              :turn="t"
              :can-report="true"
              :busy="sending"
              @retry="onRetry"
              @ask="onAsk"
              @copy="onCopy"
              @report="onReport"
            />
          </div>
        </div>
        <footer class="ai-main__dock">
          <Composer
            ref="inputRef"
            v-model="question"
            :sending="sending"
            :disabled="!systemId"
            :system-name="system?.name"
            @send="send()"
            @stop="stop"
          />
          <p class="ai-main__hint">
            数字来自系统实时数据，范围以你的数据权限为准；AI 分析仅供参考，关键决策请以原始表单为准。
          </p>
        </footer>
      </template>
    </main>
  </div>
</template>

<style scoped lang="scss">
.ai-insight {
  display: flex;
  width: 100vw;
  height: 100vh;
  overflow: hidden;
  background: #fff;
  color: #262626;
}

.ai-icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border: 0;
  border-radius: 8px;
  background: transparent;
  color: #6b7280;
  cursor: pointer;
  transition:
    background 0.15s,
    color 0.15s;

  &:hover:not(:disabled) {
    background: #eef0f4;
    color: #262626;
  }

  &:disabled {
    opacity: 0.45;
    cursor: not-allowed;
  }
}

/* ---------- 左侧会话栏 ---------- */
.ai-side {
  display: flex;
  flex-direction: column;
  flex-shrink: 0;
  width: 264px;
  padding: 14px 10px 10px;
  background: #f9fafb;
  border-right: 1px solid #f0f1f4;
  transition:
    width 0.22s ease,
    padding 0.22s ease,
    opacity 0.18s ease;

  &.is-collapsed {
    width: 0;
    padding-left: 0;
    padding-right: 0;
    overflow: hidden;
    opacity: 0;
    border-right: 0;
  }
}

.ai-side__brand {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 4px 0 8px;
  margin-bottom: 14px;
}

.ai-brand {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}

.ai-brand__mark {
  display: inline-flex;
  font-size: 24px;
  color: #4d6bfe;
}

.ai-brand__name {
  font-size: 19px;
  font-weight: 700;
  letter-spacing: 0.5px;
  color: #4d6bfe;
  white-space: nowrap;
}

.ai-side__system {
  margin-bottom: 10px;
}

.ai-side__new {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 40px;
  margin-bottom: 14px;
  border: 1px solid #e3e6ec;
  border-radius: 999px;
  background: #fff;
  color: #4d6bfe;
  font-size: 14px;
  font-weight: 500;
  cursor: pointer;
  box-shadow: 0 1px 2px rgb(15 23 42 / 4%);
  transition:
    background 0.15s,
    border-color 0.15s;

  &:hover:not(:disabled) {
    border-color: #c9d3fb;
    background: #f5f7ff;
  }

  &:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }
}

.ai-side__sessions {
  flex: 1;
  margin: 0 -2px;
  padding: 0 2px;
  overflow-y: auto;
}

.ai-side__group + .ai-side__group {
  margin-top: 14px;
}

.ai-side__group-label {
  padding: 0 10px 6px;
  font-size: 12px;
  font-weight: 500;
  color: #9ca3af;
}

.ai-side__item {
  display: flex;
  align-items: center;
  gap: 6px;
  height: 38px;
  padding: 0 6px 0 10px;
  border-radius: 10px;
  font-size: 14px;
  color: #374151;
  cursor: pointer;
  transition: background 0.15s;

  &:hover {
    background: #eef0f4;

    .ai-side__item-del {
      opacity: 1;
    }
  }

  &.is-active {
    background: #e6ecff;
    color: #1f2937;
    font-weight: 500;
  }
}

.ai-side__item-title {
  flex: 1;
  min-width: 0;
}

.ai-side__item-del {
  display: inline-flex;
  flex-shrink: 0;
  padding: 4px;
  border: 0;
  border-radius: 6px;
  background: none;
  color: #9ca3af;
  cursor: pointer;
  opacity: 0;
  transition: opacity 0.15s;

  &:hover {
    color: #ef4444;
    background: #fee2e2;
  }
}

.ai-side__empty {
  padding: 32px 0;
  font-size: 13px;
  text-align: center;
  color: #9ca3af;
}

.ai-side__foot {
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin-top: 8px;
  padding: 10px 10px 4px;
  border-top: 1px solid #eceef2;
}

.ai-side__foot-name {
  font-size: 13px;
  font-weight: 500;
  color: #374151;
}

.ai-side__foot-meta {
  font-size: 12px;
  color: #9ca3af;
}

.ai-side__quota {
  align-self: flex-start;
  margin-top: 6px;
}

/* ---------- 右侧对话 ---------- */
.ai-main {
  position: relative;
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.ai-main__bar {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 4px;
  height: 56px;
  padding: 0 16px;
}

.ai-main__title {
  flex: 1;
  min-width: 0;
  font-size: 15px;
  font-weight: 500;
  text-align: center;
  color: #262626;
}

/* 欢迎页：整体垂直居中 */
.ai-hero {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  width: 100%;
  max-width: 800px;
  margin: 0 auto;
  padding: 0 24px 12vh;
}

.ai-hero__head {
  display: flex;
  align-items: center;
  gap: 12px;
}

.ai-hero__mark {
  display: inline-flex;
  font-size: 40px;
  color: #4d6bfe;
}

.ai-hero__title {
  margin: 0;
  font-size: 24px;
  font-weight: 600;
  color: #262626;
}

.ai-hero__sub {
  margin: 10px 0 26px;
  font-size: 14px;
  line-height: 1.7;
  text-align: center;
  color: #6b7280;
}

.ai-hero__chips {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  margin-top: 18px;
}

.ai-hero__chip {
  padding: 7px 14px;
  border: 1px solid #e5e8ef;
  border-radius: 999px;
  background: #fff;
  font-size: 13px;
  color: #4b5563;
  cursor: pointer;
  transition:
    border-color 0.15s,
    color 0.15s,
    background 0.15s;

  &:hover {
    border-color: #c9d3fb;
    color: #4d6bfe;
    background: #f5f7ff;
  }
}

.ai-main__list {
  flex: 1;
  overflow-y: auto;
  padding: 12px 0 28px;
}

.ai-main__loading {
  display: flex;
  justify-content: center;
  padding-top: 18vh;
  color: #9ca3af;
}

.ai-main__turns {
  display: flex;
  flex-direction: column;
  gap: 34px;
  max-width: 800px;
  margin: 0 auto;
  padding: 0 24px;
}

.ai-main__dock {
  flex-shrink: 0;
  width: 100%;
  max-width: 848px;
  margin: 0 auto;
  padding: 0 24px 12px;
  background: linear-gradient(to bottom, rgb(255 255 255 / 0%), #fff 18px);
}

.ai-main__hint {
  margin: 8px 0 0;
  font-size: 12px;
  text-align: center;
  color: #a3a9b6;
}
</style>
