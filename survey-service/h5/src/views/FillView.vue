<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ApiError, fetchFill, getToken, setToken, startAttempt, submitFill, uploadFile } from '../api';
import ExamResult from '../components/ExamResult.vue';
import LoginSheet from '../components/LoginSheet.vue';
import SurveyRunner from '../components/SurveyRunner.vue';
import { clearDraft, loadDraft, markSubmitted, saveDraft } from '../storage';
import type { Answers, Ending, ExamResult as ExamResultData, FillPayload, Others } from '../types';

/**
 * 填写页 /s/:code
 * 状态机：loading → (closed | login | fill) → submitting → done
 * - 公开问卷走 survey-public；需登录问卷先探测（公开接口拿到 need_login），登录后改走 survey/fill + Bearer
 * - 草稿：答案 / 当前页 localStorage 7 天，版本变了作废
 */
const props = defineProps<{ code: string }>();

type Stage = 'loading' | 'error' | 'closed' | 'fill' | 'done';
const stage = ref<Stage>('loading');
const payload = ref<FillPayload | null>(null);
const error = ref('');
const authed = ref(false);
const authNote = ref('');
const showLogin = ref(false);
const submitting = ref(false);
const submitError = ref('');
const ending = ref<Ending | null>(null);
const runner = ref<InstanceType<typeof SurveyRunner> | null>(null);
const startedAt = ref<string>(new Date().toISOString());
/** 考试的开考令牌：开考时间和用时以服务端为准，交卷时带回去 */
const attemptToken = ref<string | null>(null);
const draft = ref<{ answers: Answers; others: Others; page: number } | null>(null);
const countdown = ref(0);
const begun = ref(false);
const examResult = ref<ExamResultData | null>(null);
const timedOut = ref(false);

const survey = computed(() => payload.value?.survey ?? null);

/** 限时考试：从「开始答题」（或上次草稿的开始时间）起算，刷新页面不重置 */
const deadline = computed(() => {
  const ex = survey.value?.exam;
  if (!ex?.enabled || !ex.timeLimit || !(begun.value || draft.value)) return null;
  return new Date(startedAt.value).getTime() + ex.timeLimit * 60000;
});
const themeColor = computed(() => survey.value?.theme?.color ?? '#4f6bff');

watch(
  themeColor,
  (c) => {
    document.documentElement.style.setProperty('--c', c);
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', c);
  },
  { immediate: true },
);
watch(survey, (s) => {
  if (s) document.title = s.title || '问卷';
});

async function load() {
  stage.value = 'loading';
  error.value = '';
  authNote.value = '';
  try {
    // 有 token 就先试登录入口；401（token 失效）/ 403（非本企业）时回退公开入口
    let useAuth = false;
    let p: FillPayload;
    if (getToken()) {
      try {
        p = await fetchFill(props.code, true);
        useAuth = true;
      } catch (e) {
        if (e instanceof ApiError && (e.status === 401 || e.status === 403)) {
          if (e.status === 401) setToken(null);
          else authNote.value = e.message;
          p = await fetchFill(props.code, false);
        } else throw e;
      }
    } else {
      p = await fetchFill(props.code, false);
    }
    authed.value = useAuth && p.state.logged_in;
    payload.value = p;

    if (p.state.need_login) {
      stage.value = 'fill';
      // 刚因为企业不符被拒的，不自动弹登录，先把原因亮出来
      showLogin.value = !authNote.value;
      return;
    }
    if (!p.state.open) {
      stage.value = 'closed';
      return;
    }
    const d = loadDraft(props.code, p.survey.version);
    draft.value = d ? { answers: d.answers, others: d.others, page: d.page } : null;
    startedAt.value = d?.started_at ?? new Date().toISOString();
    attemptToken.value = d?.attempt_token ?? null;
    // 补领令牌时会重写草稿，先把已有的答案放进去，别被空内容覆盖
    if (d) lastDraft.value = { answers: d.answers, others: d.others, page: d.page };
    stage.value = 'fill';
    // 有草稿说明已经开考过：没有令牌（旧版本留下的草稿）就补领一枚，服务端会给回第一次的开考时间
    if (d && !attemptToken.value) void ensureAttempt();
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) {
      error.value = '问卷不存在或已被删除';
    } else {
      error.value = e instanceof ApiError ? e.message : '加载失败，请稍后重试';
    }
    stage.value = 'error';
  }
}
onMounted(load);

async function onLoginDone() {
  showLogin.value = false;
  await load();
}

const lastDraft = ref<{ answers: Answers; others: Others; page: number }>({ answers: {}, others: {}, page: 0 });

function persistDraft() {
  if (!survey.value) return;
  saveDraft(props.code, { version: survey.value.version, ...lastDraft.value, started_at: startedAt.value, attempt_token: attemptToken.value });
}

function onChange(v: { answers: Answers; others: Others; page: number }) {
  lastDraft.value = { answers: v.answers, others: v.others, page: v.page };
  persistDraft();
}

/**
 * 考试：向服务端领开考令牌，并把倒计时对到服务端记录的开考时间上（按 server_now 换算成本机时钟）。
 * 领不到（断网等）不拦着答题，交卷前会再试一次。
 */
async function ensureAttempt(): Promise<void> {
  if (attemptToken.value || !survey.value?.exam?.enabled) return;
  try {
    const a = await startAttempt(props.code, authed.value);
    if (!a.token) return;
    attemptToken.value = a.token;
    if (a.started_at && a.server_now) {
      const skew = Date.now() - new Date(a.server_now).getTime();
      startedAt.value = new Date(new Date(a.started_at).getTime() + skew).toISOString();
    }
    persistDraft();
  } catch {
    /* 交卷时再试 */
  }
}

function onBegin() {
  begun.value = true;
  if (draft.value || !survey.value) return;
  startedAt.value = new Date().toISOString();
  persistDraft();
  void ensureAttempt();
}

const uploader = computed(() => (survey.value ? (qid: string, f: File) => uploadFile(props.code, authed.value, qid, f) : null));

async function onSubmit(v: { answers: Answers; others: Others; timeout?: boolean }) {
  if (submitting.value) return;
  submitting.value = true;
  submitError.value = '';
  try {
    await ensureAttempt();
    const duration = Math.max(0, Math.round((Date.now() - new Date(startedAt.value).getTime()) / 1000));
    const r = await submitFill(props.code, authed.value, {
      answers: v.answers,
      others: v.others,
      duration_sec: duration,
      started_at: startedAt.value,
      attempt_token: attemptToken.value,
      ...(v.timeout ? { timeout: true } : {}),
    });
    ending.value = r.ending ?? survey.value?.ending ?? null;
    examResult.value = r.exam ?? null;
    timedOut.value = Boolean(r.timed_out);
    clearDraft(props.code);
    markSubmitted(props.code);
    stage.value = 'done';
    window.scrollTo({ top: 0 });
    startRedirect();
  } catch (e) {
    if (e instanceof ApiError) {
      if (e.status === 422 && e.errors) {
        runner.value?.applyServerErrors(e.errors);
        submitError.value = '有题目填写不符合要求，请检查';
      } else if (e.status === 401) {
        setToken(null);
        authed.value = false;
        showLogin.value = true;
      } else if (e.status === 409) {
        // 已满 / 已填过 / 已关闭 → 当成关闭态展示
        payload.value = payload.value && { ...payload.value, state: { ...payload.value.state, open: false, reason: 'closed', message: e.message } };
        stage.value = 'closed';
      } else {
        submitError.value = e.message;
      }
    } else {
      submitError.value = '提交失败，请重试';
    }
  } finally {
    submitting.value = false;
  }
}

function startRedirect() {
  const url = ending.value?.redirectUrl;
  if (!url || !/^https?:\/\//i.test(url)) return;
  countdown.value = Math.max(0, Number(ending.value?.redirectSeconds ?? 3));
  if (countdown.value === 0) {
    location.href = url;
    return;
  }
  const t = setInterval(() => {
    countdown.value -= 1;
    if (countdown.value <= 0) {
      clearInterval(t);
      location.href = url;
    }
  }, 1000);
}

const closedIcon = computed(() => {
  switch (payload.value?.state.reason) {
    case 'already':
      return '✓';
    case 'ended':
    case 'full':
      return '⏹';
    case 'not_started':
      return '⏰';
    case 'paused':
      return '⏸';
    default:
      return '!';
  }
});
</script>

<template>
  <!-- 加载 -->
  <div v-if="stage === 'loading'" class="state">
    <div class="spinner" />
    <p class="muted" style="margin-top: 14px">正在加载问卷…</p>
  </div>

  <!-- 错误 -->
  <div v-else-if="stage === 'error'" class="state">
    <div class="state__icon state__icon--muted">!</div>
    <h1 class="state__title">暂时无法打开</h1>
    <p class="state__desc">{{ error }}</p>
    <button type="button" class="btn btn--ghost" @click="load">重试</button>
  </div>

  <!-- 不可填写 -->
  <div v-else-if="stage === 'closed' && payload" class="state">
    <div class="state__icon" :class="{ 'state__icon--muted': payload.state.reason !== 'already' }">{{ closedIcon }}</div>
    <h1 class="state__title">{{ payload.survey.title }}</h1>
    <p class="state__desc">{{ payload.state.message || '问卷当前不可填写' }}</p>
  </div>

  <!-- 完成：考试且公布成绩 -->
  <div v-else-if="stage === 'done' && examResult && survey">
    <ExamResult :result="examResult" :title="survey.title" :timed-out="timedOut" />
    <p v-if="ending?.message" class="done__msg">{{ ending.message }}</p>
    <p v-if="countdown > 0" class="muted done__msg" style="font-size: 13px">{{ countdown }} 秒后自动跳转…</p>
  </div>

  <!-- 完成 -->
  <div v-else-if="stage === 'done'" class="state done">
    <div class="done__burst">
      <span v-for="i in 8" :key="i" class="done__dot" :style="{ '--i': i }" />
      <div class="state__icon done__check">
        <svg viewBox="0 0 24 24" width="36" height="36"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
      </div>
    </div>
    <h1 class="state__title">{{ survey?.exam?.enabled ? '交卷成功' : '提交成功' }}</h1>
    <p v-if="timedOut" class="done__timeout">答题时间已到，系统已自动交卷</p>
    <p class="state__desc">{{ ending?.message || '感谢您的参与！' }}</p>
    <p v-if="countdown > 0" class="muted" style="font-size: 13px">{{ countdown }} 秒后自动跳转…</p>
  </div>

  <!-- 填写 -->
  <template v-else-if="stage === 'fill' && survey">
    <SurveyRunner
      v-if="!payload?.state.need_login"
      ref="runner"
      :survey="survey"
      :initial-answers="draft?.answers"
      :initial-others="draft?.others"
      :initial-page="draft?.page"
      :submitting="submitting"
      :upload="uploader"
      :max-file-mb="payload?.limits.max_file_mb ?? 10"
      :me="payload?.me"
      :deadline="deadline"
      @begin="onBegin"
      @change="onChange"
      @submit="onSubmit"
    />
    <div v-else class="state">
      <div class="state__icon">🔒</div>
      <h1 class="state__title">{{ survey.title }}</h1>
      <p class="state__desc">{{ authNote || '该问卷需要登录后填写' }}</p>
      <button type="button" class="btn btn--primary" @click="showLogin = true">{{ authNote ? '换个账号登录' : '登录' }}</button>
    </div>
    <Transition name="toast">
      <div v-if="submitError" class="toast" @click="submitError = ''">{{ submitError }}</div>
    </Transition>
    <LoginSheet v-if="showLogin" :survey-title="survey.title" @done="onLoginDone" />
  </template>
</template>

<style scoped>
.done__msg {
  margin: 18px 24px 0;
  text-align: center;
  font-size: 14px;
  line-height: 1.7;
  color: var(--text-2);
}
.done__timeout {
  margin: 0 0 8px;
  padding: 4px 12px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--danger) 10%, transparent);
  color: var(--danger);
  font-size: 13px;
}
.done__burst {
  position: relative;
  margin-bottom: 6px;
}
.done__check {
  background: var(--c);
  color: #fff;
  box-shadow: 0 10px 30px color-mix(in srgb, var(--c) 40%, transparent);
}
.done__dot {
  position: absolute;
  top: 50%;
  left: 50%;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--c);
  opacity: 0;
  animation: burst 0.9s ease-out 0.15s both;
  transform: rotate(calc(var(--i) * 45deg)) translateY(-10px);
}
@keyframes burst {
  0% {
    opacity: 1;
    transform: rotate(calc(var(--i) * 45deg)) translateY(-20px) scale(1);
  }
  100% {
    opacity: 0;
    transform: rotate(calc(var(--i) * 45deg)) translateY(-70px) scale(0.3);
  }
}
.toast {
  position: fixed;
  left: 50%;
  bottom: calc(96px + var(--safe-b));
  max-width: 88vw;
  padding: 10px 16px;
  border-radius: 12px;
  background: rgb(20 24 40 / 88%);
  color: #fff;
  font-size: 14px;
  transform: translateX(-50%);
  z-index: 40;
}
.toast-enter-active,
.toast-leave-active {
  transition: opacity 0.2s, transform 0.2s;
}
.toast-enter-from,
.toast-leave-to {
  opacity: 0;
  transform: translate(-50%, 8px);
}
</style>
