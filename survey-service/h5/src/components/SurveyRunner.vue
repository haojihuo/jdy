<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { numbering, paginate, validate, visibleIds } from '../logic';
import type { Answers, FillSurvey, Others, Question, UploadedFile } from '../types';
import { ANSWERABLE } from '../types';
import QuestionItem from './QuestionItem.vue';

/**
 * 问卷渲染 + 作答流程（填写页与预览页共用）：
 * 封面头 → 分页题目（显示逻辑 / 跳题实时重放）→ 进度条 → 底部上一页 / 下一页 / 提交。
 * 校验在本地做一遍（与后端一致），提交后端 422 时按 qid 回填错误并滚到第一处。
 */
const props = defineProps<{
  survey: FillSurvey;
  initialAnswers?: Answers;
  initialOthers?: Others;
  initialPage?: number;
  submitting?: boolean;
  upload: ((questionId: string, file: File) => Promise<UploadedFile>) | null;
  maxFileMb: number;
  preview?: boolean;
  me?: { user_name: string | null } | null;
  /** 限时考试的交卷截止时间（ms 时间戳）；到点自动以 timeout 方式提交 */
  deadline?: number | null;
}>();
const emit = defineEmits<{
  (e: 'submit', payload: { answers: Answers; others: Others; timeout?: boolean }): void;
  (e: 'change', payload: { answers: Answers; others: Others; page: number }): void;
  (e: 'begin'): void;
}>();

const answers = reactive<Answers>({ ...(props.initialAnswers ?? {}) });
const others = reactive<Others>({ ...(props.initialOthers ?? {}) });
const errors = reactive<Record<string, string | null>>({});
const page = ref(props.initialPage ?? 0);
const started = ref(false);

const questions = computed<Question[]>(() => props.survey.questions ?? []);
const theme = computed(() => props.survey.theme);
const numbers = computed(() => numbering(questions.value));

const visible = computed(() => new Set(visibleIds(questions.value, answers)));
const pages = computed(() => paginate(questions.value, visible.value, Boolean(theme.value.onePerPage)));
const pageCount = computed(() => pages.value.length);
const current = computed(() => pages.value[Math.min(page.value, pageCount.value - 1)] ?? []);
const isLast = computed(() => page.value >= pageCount.value - 1);
const showCover = computed(
  () => !started.value && !props.preview && questions.value.length > 0 && Boolean(props.survey.description || props.survey.cover || props.survey.exam?.enabled),
);

/** 进度 = 可见可答题中已作答的比例 */
const progress = computed(() => {
  const list = questions.value.filter((q) => ANSWERABLE[q.type] && visible.value.has(q.id));
  if (!list.length) return 0;
  const done = list.filter((q) => validate(q, answers[q.id]) === null && answers[q.id] !== undefined).length;
  return Math.round((done / list.length) * 100);
});

watch(pageCount, (n) => {
  if (page.value > n - 1) page.value = Math.max(0, n - 1);
});

watch(
  [answers, others, page],
  () => {
    emit('change', { answers: clone(answers), others: clone(others), page: page.value });
  },
  { deep: true },
);

function clone<T>(v: T): T {
  return JSON.parse(JSON.stringify(v));
}

function setAnswer(q: Question, v: unknown) {
  if (v === undefined || v === null || v === '') delete answers[q.id];
  else answers[q.id] = v;
  if (errors[q.id]) errors[q.id] = validate(q, answers[q.id]);
  // 跳题 / 显示逻辑变化后，被隐藏题目的答案保留（后端会按可见性忽略），但清掉其错误
  for (const id of Object.keys(errors)) if (!visible.value.has(id)) errors[id] = null;
}

function setOthers(q: Question, v: Record<string, string>) {
  others[q.id] = v;
}

function validatePage(list: Question[]): string | null {
  let first: string | null = null;
  for (const q of list) {
    if (!ANSWERABLE[q.type]) continue;
    const msg = validate(q, answers[q.id]);
    errors[q.id] = msg;
    if (msg && !first) first = q.id;
  }
  return first;
}

async function scrollTo(qid: string) {
  await nextTick();
  document.getElementById(`q-${qid}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function begin() {
  started.value = true;
  emit('begin');
  window.scrollTo({ top: 0 });
}

// ---------- 考试 ----------
const exam = computed(() => (props.survey.exam?.enabled ? props.survey.exam : null));
function scoreOf(q: Question): number {
  return exam.value ? Number(q.exam?.score ?? 0) : 0;
}

const now = ref(Date.now());
let ticker: ReturnType<typeof setInterval> | null = null;
let timedOut = false;
const timerActive = computed(() => Boolean(props.deadline) && !props.preview && (started.value || !showCover.value));
const remaining = computed(() => (props.deadline ? Math.max(0, Math.floor((props.deadline - now.value) / 1000)) : 0));
const remainingText = computed(() => {
  const s = remaining.value;
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const pad = (n: number) => String(n).padStart(2, '0');
  return h ? `${h}:${pad(m)}:${pad(s % 60)}` : `${pad(m)}:${pad(s % 60)}`;
});

watch(
  timerActive,
  (on) => {
    if (on && !ticker) {
      now.value = Date.now();
      ticker = setInterval(() => {
        now.value = Date.now();
        if (remaining.value <= 0) autoSubmit();
      }, 500);
    }
  },
  { immediate: true },
);
onBeforeUnmount(() => ticker && clearInterval(ticker));

/** 时间到：不再校验，提交当前可见题的答案 */
function autoSubmit() {
  if (timedOut || props.submitting) return;
  timedOut = true;
  if (ticker) clearInterval(ticker);
  ticker = null;
  const out: Answers = {};
  const outOthers: Others = {};
  for (const q of questions.value) {
    if (!visible.value.has(q.id)) continue;
    if (q.id in answers) out[q.id] = answers[q.id];
    if (others[q.id]) outOthers[q.id] = others[q.id];
  }
  emit('submit', { answers: clone(out), others: clone(outOthers), timeout: true });
}

/** 预计用时：每题约 15 秒，最少 1 分钟 */
const estimateMin = computed(() => Math.max(1, Math.ceil((props.survey.question_count * 15) / 60)));

async function next() {
  const bad = validatePage(current.value);
  if (bad) {
    scrollTo(bad);
    return;
  }
  if (isLast.value) {
    // 提交前再校验一遍全部可见题（跳页改答案可能让前页失效）
    const all = questions.value.filter((q) => visible.value.has(q.id));
    const firstBad = validatePage(all);
    if (firstBad) {
      const idx = pages.value.findIndex((p) => p.some((q) => q.id === firstBad));
      if (idx >= 0) page.value = idx;
      scrollTo(firstBad);
      return;
    }
    // 只提交可见题的答案
    const out: Answers = {};
    const outOthers: Others = {};
    for (const q of all) {
      if (q.id in answers) out[q.id] = answers[q.id];
      if (others[q.id]) outOthers[q.id] = others[q.id];
    }
    emit('submit', { answers: clone(out), others: clone(outOthers) });
    return;
  }
  page.value += 1;
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function prev() {
  if (page.value > 0) {
    page.value -= 1;
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }
}

/** 后端 422：按 qid 回填错误并定位 */
function applyServerErrors(map: Record<string, string[]>) {
  let first: string | null = null;
  for (const [qid, msgs] of Object.entries(map)) {
    errors[qid] = msgs[0] ?? '填写有误';
    if (!first) first = qid;
  }
  if (first) {
    const idx = pages.value.findIndex((p) => p.some((q) => q.id === first));
    if (idx >= 0) page.value = idx;
    scrollTo(first);
  }
}

defineExpose({ applyServerErrors });
</script>

<template>
  <div class="run" :class="[`run--${theme.layout}`, { 'is-preview': preview }]" :style="{ '--c': theme.color }">
    <!-- 顶部进度 -->
    <div v-if="theme.showProgress && (started || preview)" class="run__progress">
      <div class="run__progress-bar" :style="{ width: `${progress}%` }" />
    </div>

    <!-- 限时考试倒计时 -->
    <Transition name="fade">
      <div v-if="timerActive" class="timer" :class="{ 'is-warn': remaining <= 60, 'is-low': remaining <= 300 && remaining > 60 }">
        <svg viewBox="0 0 24 24" width="15" height="15"><circle cx="12" cy="13" r="8" fill="none" stroke="currentColor" stroke-width="2" /><path d="M12 9v4l2.5 2M9.5 2.5h5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" /></svg>
        <span>{{ remainingText }}</span>
      </div>
    </Transition>

    <!-- 封面页：整屏主题色渐变（或封面图 + 暗角），信息卡 + 底部开始按钮 -->
    <div v-if="showCover" class="cover" :class="{ 'has-image': !!survey.cover }">
      <div class="cover__bg" :style="survey.cover ? { backgroundImage: `url(${survey.cover})` } : undefined">
        <span class="cover__glow cover__glow--a" />
        <span class="cover__glow cover__glow--b" />
        <span class="cover__dots" />
      </div>

      <main class="cover__main">
        <div class="cover__badge fade-up">
          <svg v-if="exam" viewBox="0 0 24 24" width="14" height="14"><path d="M4 19.5V5a2 2 0 012-2h9l5 5v11.5a1.5 1.5 0 01-1.5 1.5h-13A1.5 1.5 0 014 19.5zM14 3v5h5M8 13h8M8 17h5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" /></svg>
          <svg v-else viewBox="0 0 24 24" width="14" height="14"><path d="M9 4h6M9 4a1 1 0 00-1 1v1h8V5a1 1 0 00-1-1M8 6H6.5A1.5 1.5 0 005 7.5v12A1.5 1.5 0 006.5 21h11a1.5 1.5 0 001.5-1.5v-12A1.5 1.5 0 0017.5 6H16M8.5 13l2.2 2.2L15.5 10.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" /></svg>
          {{ exam ? '在线考试' : '问卷调查' }}
        </div>

        <!-- 插画：浮动的答题卡（考试版右上角是秒表，问卷版是对勾） -->
        <div v-if="!survey.cover" class="cover__art" aria-hidden="true">
          <svg viewBox="0 0 220 170" width="220" height="170">
            <rect x="52" y="22" width="128" height="140" rx="16" fill="#fff" opacity="0.22" transform="rotate(-8 116 92)" />
            <g class="cover__card-front">
              <rect x="40" y="14" width="132" height="146" rx="16" fill="#fff" />
              <rect x="40" y="14" width="132" height="34" rx="16" style="fill: var(--c)" opacity="0.14" />
              <rect x="56" y="27" width="62" height="8" rx="4" style="fill: var(--c)" opacity="0.75" />
              <g v-for="i in 3" :key="i" :transform="`translate(0 ${(i - 1) * 32})`">
                <circle cx="64" cy="70" r="9" :style="{ fill: i < 3 ? 'var(--c)' : 'none', stroke: 'var(--c)' }" stroke-width="2" />
                <path v-if="i < 3" d="M60 70.5l3 3 5.5-6" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
                <rect x="82" y="64" :width="i === 2 ? 58 : 74" height="6" rx="3" fill="#d9dde8" />
                <rect x="82" y="74" :width="i === 1 ? 40 : 30" height="5" rx="2.5" fill="#eceff5" />
              </g>
            </g>
            <g class="cover__sticker">
              <circle cx="176" cy="34" r="22" fill="#fff" />
              <template v-if="exam">
                <circle cx="176" cy="36" r="11" fill="none" style="stroke: var(--c)" stroke-width="2.4" />
                <path d="M176 30v6.5l4 2.5M172 20h8" fill="none" style="stroke: var(--c)" stroke-width="2.4" stroke-linecap="round" />
              </template>
              <path v-else d="M166 34.5l7 7 13-14" fill="none" style="stroke: var(--c)" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round" />
            </g>
            <circle cx="30" cy="120" r="6" fill="#fff" opacity="0.5" />
            <circle cx="198" cy="132" r="4" fill="#fff" opacity="0.45" />
          </svg>
        </div>

        <h1 class="cover__title fade-up">{{ survey.title }}</h1>
        <p v-if="survey.description" class="cover__desc fade-up">{{ survey.description }}</p>

        <ul class="cover__facts fade-up">
          <template v-if="exam">
            <li><b>{{ exam.totalScore }}</b><span>满分</span></li>
            <li><b>{{ exam.passScore }}</b><span>及格分</span></li>
            <li><b>{{ exam.timeLimit ? exam.timeLimit : '不限' }}</b><span>{{ exam.timeLimit ? '限时(分钟)' : '时长' }}</span></li>
          </template>
          <template v-else>
            <li><b>{{ survey.question_count }}</b><span>道题目</span></li>
            <li><b>{{ estimateMin }}</b><span>分钟左右</span></li>
            <li><b class="cover__fact-text">{{ me?.user_name ? '实名' : survey.requires_login ? '登录' : '匿名' }}</b><span>{{ me?.user_name || '填写方式' }}</span></li>
          </template>
        </ul>
      </main>

      <footer class="cover__foot">
        <button type="button" class="cover__start" @click="begin">
          {{ exam ? '开始答题' : '开始填写' }}
          <svg viewBox="0 0 20 20" width="18" height="18"><path d="M4 10h11M11 5.5L15.5 10 11 14.5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" /></svg>
        </button>
        <p class="cover__note">
          <template v-if="exam && exam.timeLimit">开始后计时，时间到将自动交卷</template>
          <template v-else-if="exam">共 {{ survey.question_count }} 题，交卷后自动判分</template>
          <template v-else>您的回答仅用于统计分析，请放心填写</template>
        </p>
      </footer>
    </div>

    <!-- 题目页 -->
    <template v-else>
      <header class="run__head" :class="{ 'run__head--compact': started }">
        <div v-if="survey.cover" class="run__cover" :style="{ backgroundImage: `url(${survey.cover})` }" />
        <h1 class="run__title">{{ survey.title }}</h1>
        <p v-if="survey.description && (preview || !started)" class="run__desc">{{ survey.description }}</p>
        <div v-if="pageCount > 1 || exam" class="run__chips">
          <span v-if="pageCount > 1" class="run__pager">第 {{ page + 1 }} / {{ pageCount }} 页</span>
          <span v-if="exam" class="run__pager">满分 {{ exam.totalScore }} · {{ exam.passScore }} 分及格</span>
        </div>
      </header>

      <main class="run__body">
        <Transition :name="preview ? '' : 'page'" mode="out-in">
          <div :key="page" class="run__page">
            <div v-if="!current.length" class="run__empty">
              <p>这份问卷还没有题目</p>
            </div>
            <QuestionItem
              v-for="q in current"
              :key="q.id"
              class="run__q fade-up"
              :q="q"
              :number="numbers.get(q.id)"
              :show-number="theme.showNumber"
              :model-value="answers[q.id]"
              :others="others[q.id] ?? {}"
              :error="errors[q.id] ?? null"
              :upload="upload"
              :max-file-mb="maxFileMb"
              :score="scoreOf(q)"
              @update:model-value="setAnswer(q, $event)"
              @update:others="setOthers(q, $event)"
            />
          </div>
        </Transition>
      </main>

      <footer class="run__foot">
        <button v-if="page > 0" type="button" class="btn btn--plain" @click="prev">上一页</button>
        <button type="button" class="btn btn--primary run__main-btn" :disabled="submitting || !questions.length" @click="next">
          <span v-if="submitting" class="spinner" style="width: 18px; height: 18px; border-width: 2px; border-top-color: #fff" />
          {{ isLast ? (preview ? '提交（预览不生效）' : exam ? '交卷' : '提交') : '下一页' }}
        </button>
      </footer>
    </template>
  </div>
</template>

<style scoped>
.run {
  min-height: 100vh;
  min-height: 100dvh;
  padding-bottom: calc(96px + var(--safe-b));
}
.run__progress {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  height: 3px;
  background: transparent;
  z-index: 10;
}
.run__progress-bar {
  height: 100%;
  background: var(--c);
  transition: width 0.3s ease;
  box-shadow: 0 0 8px color-mix(in srgb, var(--c) 60%, transparent);
}

/* 封面：整屏沉浸式 */
.cover {
  position: fixed;
  inset: 0;
  z-index: 20;
  display: flex;
  flex-direction: column;
  overflow-y: auto;
  color: #fff;
  -webkit-overflow-scrolling: touch;
}
.cover__bg {
  position: fixed;
  inset: 0;
  z-index: -1;
  overflow: hidden;
  background:
    radial-gradient(120% 70% at 85% 0%, color-mix(in srgb, var(--c) 55%, #fff) 0%, transparent 55%),
    linear-gradient(165deg, color-mix(in srgb, var(--c) 88%, #fff) 0%, var(--c) 42%, color-mix(in srgb, var(--c) 52%, #000) 100%);
  background-size: cover;
  background-position: center;
}
.cover.has-image .cover__bg::after {
  content: '';
  position: absolute;
  inset: 0;
  background: linear-gradient(180deg, rgb(0 0 0 / 20%) 0%, rgb(0 0 0 / 35%) 45%, color-mix(in srgb, var(--c) 70%, #000) 100%);
}
.cover.has-image .cover__glow,
.cover.has-image .cover__dots {
  display: none;
}
.cover__glow {
  position: absolute;
  border-radius: 50%;
  filter: blur(40px);
}
.cover__glow--a {
  width: 320px;
  height: 320px;
  top: -120px;
  left: -100px;
  background: rgb(255 255 255 / 22%);
  animation: drift 14s ease-in-out infinite alternate;
}
.cover__glow--b {
  width: 280px;
  height: 280px;
  bottom: -80px;
  right: -90px;
  background: color-mix(in srgb, var(--c) 40%, #fff);
  opacity: 0.35;
  animation: drift 18s ease-in-out infinite alternate-reverse;
}
.cover__dots {
  position: absolute;
  inset: 0;
  background-image: radial-gradient(rgb(255 255 255 / 16%) 1px, transparent 1.3px);
  background-size: 20px 20px;
  mask-image: linear-gradient(180deg, #000 0%, transparent 55%);
  -webkit-mask-image: linear-gradient(180deg, #000 0%, transparent 55%);
}
.cover__main {
  display: flex;
  flex: 1;
  flex-direction: column;
  justify-content: center;
  padding: calc(28px + var(--safe-t)) 26px 12px;
}
.cover__badge {
  display: inline-flex;
  align-self: flex-start;
  align-items: center;
  gap: 6px;
  padding: 5px 12px;
  border: 1px solid rgb(255 255 255 / 28%);
  border-radius: 999px;
  background: rgb(255 255 255 / 14%);
  backdrop-filter: blur(8px);
  -webkit-backdrop-filter: blur(8px);
  font-size: 12.5px;
  font-weight: 600;
  letter-spacing: 0.04em;
}
.cover__art {
  display: flex;
  justify-content: center;
  margin: 26px 0 10px;
  filter: drop-shadow(0 18px 28px rgb(0 0 0 / 18%));
}
.cover__art svg {
  max-width: 62vw;
  height: auto;
}
.cover__card-front {
  animation: float 5s ease-in-out infinite;
  transform-origin: center;
}
.cover__sticker {
  animation: float 5s ease-in-out 0.6s infinite;
}
.cover__title {
  margin: 22px 0 0;
  font-size: 28px;
  font-weight: 800;
  line-height: 1.28;
  letter-spacing: -0.01em;
  text-shadow: 0 2px 14px rgb(0 0 0 / 12%);
  word-break: break-word;
  animation-delay: 0.05s;
}
.cover__desc {
  max-height: 32vh;
  margin: 12px 0 0;
  overflow-y: auto;
  font-size: 15px;
  line-height: 1.75;
  opacity: 0.88;
  white-space: pre-wrap;
  animation-delay: 0.1s;
}
.cover__facts {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  margin: 24px 0 0;
  padding: 14px 0;
  border: 1px solid rgb(255 255 255 / 22%);
  border-radius: 18px;
  background: rgb(255 255 255 / 13%);
  backdrop-filter: blur(12px);
  -webkit-backdrop-filter: blur(12px);
  list-style: none;
  animation-delay: 0.15s;
}
.cover__facts li {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
  min-width: 0;
  padding: 0 6px;
}
.cover__facts li + li {
  border-left: 1px solid rgb(255 255 255 / 20%);
}
.cover__facts b {
  font-size: 22px;
  font-weight: 800;
  line-height: 1.3;
  font-variant-numeric: tabular-nums;
}
.cover__facts b.cover__fact-text {
  font-size: 18px;
  line-height: 1.6;
}
.cover__facts span {
  max-width: 100%;
  overflow: hidden;
  font-size: 12px;
  opacity: 0.75;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.cover__foot {
  padding: 14px 22px calc(18px + var(--safe-b));
}
.cover__start {
  display: flex;
  width: 100%;
  height: 54px;
  align-items: center;
  justify-content: center;
  gap: 8px;
  border-radius: 999px;
  background: #fff;
  color: color-mix(in srgb, var(--c) 85%, #000);
  font-size: 17px;
  font-weight: 700;
  letter-spacing: 0.04em;
  box-shadow: 0 12px 30px rgb(0 0 0 / 18%);
  transition: transform 0.12s;
  animation: fade-up 0.4s ease 0.2s both;
}
.cover__start:active {
  transform: scale(0.98);
}
.cover__start svg {
  transition: transform 0.2s;
}
.cover__start:active svg {
  transform: translateX(3px);
}
.cover__note {
  margin: 12px 0 0;
  text-align: center;
  font-size: 12.5px;
  opacity: 0.72;
}
@keyframes float {
  0%,
  100% {
    transform: translateY(0);
  }
  50% {
    transform: translateY(-7px);
  }
}
@keyframes drift {
  to {
    transform: translate(40px, 30px) scale(1.12);
  }
}
@media (max-height: 640px) {
  .cover__art {
    display: none;
  }
}

/* 倒计时 */
.timer {
  position: fixed;
  top: calc(10px + var(--safe-t));
  right: 12px;
  z-index: 15;
  display: flex;
  align-items: center;
  gap: 5px;
  padding: 6px 12px;
  border-radius: 999px;
  background: rgb(20 24 40 / 78%);
  color: #fff;
  font-size: 14px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  backdrop-filter: blur(10px);
  -webkit-backdrop-filter: blur(10px);
  box-shadow: 0 6px 18px rgb(0 0 0 / 18%);
}
.timer.is-low {
  background: rgb(217 119 6 / 92%);
}
.timer.is-warn {
  background: rgb(229 72 77 / 95%);
  animation: pulse 1s ease-in-out infinite;
}
@keyframes pulse {
  50% {
    transform: scale(1.06);
  }
}
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s;
}
.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}

/* 头部 */
.run__head {
  position: relative;
  padding: calc(22px + var(--safe-t)) 20px 18px;
  background: linear-gradient(160deg, var(--c) 0%, color-mix(in srgb, var(--c) 65%, #000) 100%);
  color: #fff;
  border-radius: 0 0 26px 26px;
  overflow: hidden;
}
.run__head::after {
  content: '';
  position: absolute;
  width: 220px;
  height: 220px;
  top: -110px;
  right: -70px;
  border-radius: 50%;
  background: rgb(255 255 255 / 12%);
}
.run__cover {
  margin: -22px -20px 14px;
  height: 150px;
  background-size: cover;
  background-position: center;
}
.run__title {
  position: relative;
  margin: 0;
  font-size: 21px;
  font-weight: 800;
  line-height: 1.35;
}
.run__head--compact .run__title {
  font-size: 18px;
}
.run__desc {
  position: relative;
  margin: 8px 0 0;
  font-size: 14px;
  line-height: 1.6;
  opacity: 0.9;
  white-space: pre-wrap;
}
.run__chips {
  position: relative;
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 10px;
}
.run__pager {
  display: inline-block;
  padding: 2px 10px;
  border-radius: 999px;
  background: rgb(255 255 255 / 20%);
  font-size: 12px;
}

/* 题目 */
.run__body {
  padding: 14px 14px 0;
}
.run__q {
  margin-bottom: 12px;
}
.run--card .run__q {
  padding: 18px 16px 16px;
  border-radius: var(--radius);
  background: var(--card);
  box-shadow: var(--shadow);
}
.run--card .run__q.qi--section {
  background: transparent;
  box-shadow: none;
  padding: 8px 4px 0;
}
.run--flat .run__page {
  padding: 6px 16px 8px;
  border-radius: var(--radius);
  background: var(--card);
  box-shadow: var(--shadow);
}
.run--flat .run__q {
  padding: 18px 0;
  border-bottom: 1px solid var(--line);
  margin-bottom: 0;
}
.run--flat .run__q:last-child {
  border-bottom: none;
}
.run__empty {
  padding: 60px 0;
  text-align: center;
  color: var(--text-3);
}

/* 底部 */
.run__foot {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  display: flex;
  gap: 10px;
  padding: 12px 16px calc(12px + var(--safe-b));
  background: color-mix(in srgb, var(--bg) 85%, transparent);
  backdrop-filter: blur(14px);
  -webkit-backdrop-filter: blur(14px);
  border-top: 1px solid var(--line);
  z-index: 9;
}
.run__main-btn {
  flex: 1;
}
/* 翻页动画 */
.page-enter-active,
.page-leave-active {
  transition: opacity 0.18s ease, transform 0.18s ease;
}
.page-enter-from {
  opacity: 0;
  transform: translateX(16px);
}
.page-leave-to {
  opacity: 0;
  transform: translateX(-16px);
}
</style>
