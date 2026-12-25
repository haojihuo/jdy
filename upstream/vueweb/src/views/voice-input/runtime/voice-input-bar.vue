<script setup lang="ts">
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { type SpeechContext, type SpeechResult, fetchSpeechStatus, forgetSpeechStatus, recognizeSpeech, resolveSpeechError } from '@/service/api/voice-input';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { RUNTIME_SCOPE_KEY, type RuntimeScope } from '@/views/form-designer/modules/runtime/context';
import type { FormRuntimeMode } from '@/views/form-designer/modules/runtime/types';
import { getTextMaxLength } from '@/views/form-designer/utils/text-length-validation';
import { handleBillingError, resolveBillingError } from '@/components/billing/billing-guard';
import { clock, tidyForSingleLine, voiceInputEnabled } from '../shared/voice';
import { VoiceRecorder, VoiceRecorderError, type VoiceRecorderFailure, type VoiceSegment, claimMicrophone, voiceRecorderSupport } from './recorder';
import { extName } from '@/utils/ext-name';

/**
 * 挂在运行态单行文本 / 多行文本下方的「语音输入」（runtime-field.vue 锚点插入）。
 * 字段没开语音输入（specialSettings.voiceInput）、查看态、只读、禁用时什么都不渲染。
 *
 * 点「语音输入」开始听，说一句停一下就转一句，文字接在输入框已有内容的后面；点「完成」结束。
 * 一句一个请求，按顺序发、按顺序填；用量按每句录音的时长计入套餐的「语音转文字」。
 * 额度不够时服务端回 402：默认 axios 上的 billing 拦截器弹统一的对话框，这里只管停下来。
 */

defineOptions({ name: 'VoiceInputBar' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  /** 本字段当前值（RuntimeField 的 resolvedModel） */
  value: unknown;
  readonly?: boolean;
  disabled?: boolean;
}>();

const emit = defineEmits<{ update: [value: string] }>();

/** 一次语音输入最长多久（秒）：防止忘了关一直开着麦克风 */
const MAX_SESSION_SECONDS = 300;
/** 连着几句都没识别出文字就停（多半是环境噪声被当成了说话） */
const MAX_EMPTY_RUN = 3;

type Phase = 'idle' | 'starting' | 'recording' | 'finishing';

const scope = inject<RuntimeScope | undefined>(RUNTIME_SCOPE_KEY, undefined);

const visible = computed(() => voiceInputEnabled(props.field) && props.mode !== 'view' && !props.readonly && !props.disabled);
const singleLine = computed(() => props.field.type === 'input_text');

const phase = ref<Phase>('idle');
const speaking = ref(false);
const level = ref(0);
const elapsed = ref(0);
/** 还没转完的句子数（排队的 + 正在转的） */
const pending = ref(0);

let recorder: VoiceRecorder | null = null;
let releaseMicrophone: (() => void) | null = null;
let queue: VoiceSegment[] = [];
let sending = false;
let emptyRun = 0;
let startedAt = 0;
let ticker: ReturnType<typeof setInterval> | null = null;
/** 上一次由语音填进去以后输入框里的内容：用来判断两句之间要不要补逗号 */
let lastWritten: string | null = null;
let alive = true;
/** 每开始一次加一：上一次的请求晚回来时不再往输入框里填 */
let session = 0;

const stateText = computed(() => {
  if (phase.value === 'starting') return '正在打开麦克风…';
  if (phase.value === 'finishing') return '正在转成文字…';
  if (speaking.value) return '正在听…';
  return pending.value > 0 ? '正在转成文字…' : '请说话';
});

/** 五根音量柱：中间高两边低 */
const bars = computed(() => [0.45, 0.75, 1, 0.75, 0.45].map((w) => Math.max(0.18, Math.min(1, level.value * w * 1.6))));

function currentText(): string {
  const v = props.value;
  if (typeof v === 'string') return v;
  return v === null || v === undefined ? '' : String(v);
}

function context(): SpeechContext {
  const cut = (v: unknown) => (v === null || v === undefined || v === '' ? undefined : String(v).slice(0, 128));
  return {
    system_key: cut(scope?.systemId),
    column_key: cut(scope?.columnId),
    field_id: cut(props.field.id),
    field_label: cut(props.field.label),
  };
}

const FAILURE_TEXT: Record<VoiceRecorderFailure, string> = {
  insecure: '当前页面不是安全连接（HTTPS），浏览器不允许使用麦克风。',
  unsupported: '这个浏览器不支持录音，请换用新版的 Chrome、Edge 或 Safari。',
  denied: '没有麦克风权限。请点浏览器地址栏左侧的图标，允许本站使用麦克风后再试。',
  'no-device': '没有找到麦克风，请接好麦克风后再试。',
  busy: '麦克风打不开，可能正被别的程序占用。',
  unknown: '麦克风打不开，请稍后再试。',
};

/** 开始之前先问一句能不能用；问不到（网络抖动）不拦，让识别时的回答说了算 */
async function precheck(): Promise<boolean> {
  let status;
  try {
    status = await fetchSpeechStatus();
  } catch (error) {
    // 套餐相关的拒绝在这里就弹框
    return !handleBillingError(error);
  }
  if (!status.configured) {
    ElMessage.warning('语音输入还没有开通，请联系管理员。');
    return false;
  }
  if (!status.consent_ok) {
    ElMessage.warning(`企业还没有授权使用语音识别。请企业管理员在「${extName.center} → 外部 AI 授权」里开启后再用。`);
    return false;
  }
  const q = status.quota;
  if (q?.exhausted) {
    forgetSpeechStatus();
    handleBillingError({
      code: 'QUOTA_EXCEEDED',
      message: '语音转文字额度不足',
      data: { meter: 'asr_minutes', name: '语音转文字', unit: q.unit || '分钟', limit: q.limit, used: q.used, can_overage: false, upgrade_to: q.upgrade_to },
    });
    return false;
  }
  return true;
}

async function start() {
  if (phase.value !== 'idle') return;
  if (props.mode === 'preview') {
    ElMessage.info('这里是预览。正式填表时点这里，说话就能转成文字填进来。');
    return;
  }
  const unsupported = voiceRecorderSupport();
  if (unsupported) {
    ElMessage.warning(FAILURE_TEXT[unsupported]);
    return;
  }

  phase.value = 'starting';
  session += 1;
  const mine = session;
  if (!(await precheck())) {
    if (mine === session) phase.value = 'idle';
    return;
  }
  if (!alive || mine !== session || phase.value !== 'starting') return;

  // 同一时间只让一个输入框在听：先把正在听的那个停掉
  releaseMicrophone = claimMicrophone(() => finish());

  queue = [];
  emptyRun = 0;
  pending.value = 0;
  lastWritten = null;
  speaking.value = false;
  level.value = 0;
  elapsed.value = 0;

  const rec = new VoiceRecorder({
    onSegment: (segment) => {
      if (mine !== session) return;
      queue.push(segment);
      pending.value += 1;
      pump(mine);
    },
    onLevel: (v) => {
      level.value = v;
    },
    onSpeaking: (v) => {
      speaking.value = v;
    },
    onIdle: () => finish('一直没有听到声音，语音输入已停止。'),
    onLost: () => finish('麦克风断开了，语音输入已停止。'),
  });
  recorder = rec;

  try {
    await rec.start();
  } catch (error) {
    if (recorder === rec) {
      recorder = null;
      releaseMicrophone?.();
      releaseMicrophone = null;
    }
    if (mine === session) phase.value = 'idle';
    ElMessage.warning(FAILURE_TEXT[error instanceof VoiceRecorderError ? error.reason : 'unknown']);
    return;
  }
  // 权限框开着的时候被停掉了（切走、卸载、点了别的输入框的语音输入）
  if (recorder !== rec || phase.value !== 'starting') return;

  phase.value = 'recording';
  startedAt = Date.now();
  ticker = setInterval(() => {
    elapsed.value = (Date.now() - startedAt) / 1000;
    if (elapsed.value >= MAX_SESSION_SECONDS) finish(`一次语音输入最长 ${MAX_SESSION_SECONDS / 60} 分钟，已自动停止。要继续请再点一次。`);
  }, 250);
}

function stopRecorder(flush: boolean) {
  if (ticker) {
    clearInterval(ticker);
    ticker = null;
  }
  const rec = recorder;
  recorder = null;
  releaseMicrophone?.();
  releaseMicrophone = null;
  // flush 会同步回调 onSegment，把最后半句排进队列
  rec?.stop(flush);
  speaking.value = false;
  level.value = 0;
}

/** 正常结束：正在说的这一句收尾，排着的句子转完再回到空闲 */
function finish(message?: string) {
  if (phase.value === 'idle' || phase.value === 'finishing') return;
  stopRecorder(true);
  phase.value = sending || queue.length > 0 ? 'finishing' : 'idle';
  if (message) ElMessage.info(message);
}

/** 出错中止：不再录、排着的句子不发了 */
function abort(message?: string) {
  session += 1;
  queue = [];
  pending.value = 0;
  stopRecorder(false);
  phase.value = 'idle';
  if (message) ElMessage.warning(message);
}

function sleep(ms: number) {
  return new Promise<void>((resolve) => {
    setTimeout(resolve, ms);
  });
}

/** 按顺序一句一句发：后一句等前一句回来再发，文字不会乱序，服务端同一时间也只为这个人预留一句的额度 */
async function pump(mine: number) {
  if (sending) return;
  sending = true;
  try {
    await drain(mine);
  } finally {
    sending = false;
    if (mine === session && phase.value === 'finishing' && queue.length === 0) phase.value = 'idle';
  }
}

async function drain(mine: number): Promise<void> {
  const segment = mine === session ? queue.shift() : undefined;
  if (!segment) return;
  // 这一段录音的号：重发时带同一个，服务端不会重复识别、重复计时
  const key = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
  const ok = await sendOne({ audio: segment.audio, key }, mine, 0);
  if (mine !== session) return;
  pending.value = Math.max(0, pending.value - 1);
  if (ok) await drain(mine);
}

/** @returns false = 已经中止，后面的不用发了 */
async function sendOne(job: { audio: string; key: string }, mine: number, attempt: number): Promise<boolean> {
  let result: SpeechResult;
  try {
    result = await recognizeSpeech(job.audio, context(), job.key);
  } catch (error) {
    if (!alive || mine !== session) return false;
    const verdict = judgeFailure(error, attempt);
    if (verdict === 'skip') return true;
    if (verdict === 'stop') return false;
    await sleep(verdict);
    if (!alive || mine !== session) return false;
    return sendOne(job, mine, attempt + 1);
  }
  if (!alive || mine !== session) return false;
  return accept(result);
}

/** 一句识别回来了。@returns false = 已经中止 */
function accept(result: SpeechResult): boolean {
  if (result.billed) forgetSpeechStatus();
  if (result.text.trim()) {
    emptyRun = 0;
    return append(result.text);
  }
  emptyRun += 1;
  if (emptyRun >= MAX_EMPTY_RUN && phase.value === 'recording') {
    abort('没有听清。请靠近麦克风、在安静一点的地方再试一次。');
    return false;
  }
  return true;
}

/**
 * 一句没识别成。
 * @returns 'skip' = 这一句不要了，接着听；'stop' = 已经中止；数字 = 等这么多毫秒再发一次（带同一个号）
 */
function judgeFailure(error: unknown, attempt: number): 'skip' | 'stop' | number {
  if (resolveBillingError(error)) {
    // 额度 / 余额不够：对话框由全局拦截器弹（这里再调一次是幂等的，同一个错误只弹一次）
    handleBillingError(error);
    forgetSpeechStatus();
    abort();
    return 'stop';
  }
  const body = resolveSpeechError(error);
  // 这一段太短 / 不合格
  if (body?.code === 'SPEECH_BAD_AUDIO') return 'skip';
  if (attempt === 0 && body?.code === 'SPEECH_RATE_LIMITED') return Math.min(10, Math.max(1, body.retry_after ?? 3)) * 1000;
  // 没有回包（断网、超时）或者服务端说可以重试
  if (attempt === 0 && (!body || body.retryable)) return 800;
  abort(body?.message || '语音识别暂时不可用，请稍后再试。');
  return 'stop';
}

/** 把识别出来的一句接在输入框已有内容后面。@returns false = 到最大长度了，已中止 */
function append(text: string): boolean {
  const current = currentText();
  let piece = text.trim();
  if (singleLine.value) piece = tidyForSingleLine(piece);
  if (!piece) return true;

  // 单行文本：连着说的两句之间补一个逗号（前一句句末的句号已经去掉了）
  const needComma = singleLine.value && current !== '' && lastWritten === current && !/[，。；：、,.;:!?！？\s]$/.test(current);
  let next = current + (needComma ? '，' : '') + piece;

  let full = false;
  if (singleLine.value) {
    const max = getTextMaxLength(props.field);
    if (typeof max === 'number' && max > 0 && next.length > max) {
      next = next.slice(0, max);
      full = true;
    }
  }
  if (next !== current) {
    emit('update', next);
    lastWritten = next;
  }
  if (full) {
    abort(`「${props.field.label || '这一项'}」最多 ${getTextMaxLength(props.field)} 个字，已经填满，语音输入已停止。`);
    return false;
  }
  return true;
}

// 字段中途变成只读 / 禁用 / 关掉了语音输入：停
watch(visible, (v) => {
  if (!v && phase.value !== 'idle') abort();
});

onBeforeUnmount(() => {
  alive = false;
  if (phase.value !== 'idle') abort();
});
</script>

<template>
  <div v-if="visible" class="voice-input-bar" :class="{ 'voice-input-bar--live': phase !== 'idle' }">
    <button v-if="phase === 'idle'" type="button" class="voice-input-bar__start" @click="start">
      <svg class="voice-input-bar__mic" viewBox="0 0 24 24" aria-hidden="true">
        <path
          d="M12 15a3.5 3.5 0 0 0 3.5-3.5v-5a3.5 3.5 0 1 0-7 0v5A3.5 3.5 0 0 0 12 15Zm6-3.5a.9.9 0 0 0-1.8 0 4.2 4.2 0 0 1-8.4 0 .9.9 0 0 0-1.8 0 6 6 0 0 0 5.1 5.93V19.6H8.9a.9.9 0 0 0 0 1.8h6.2a.9.9 0 0 0 0-1.8h-2.2v-2.17A6 6 0 0 0 18 11.5Z"
        />
      </svg>
      <span>语音输入</span>
    </button>
    <template v-else>
      <span class="voice-input-bar__dot" :class="{ 'voice-input-bar__dot--on': speaking }" aria-hidden="true"></span>
      <span class="voice-input-bar__state" role="status" aria-live="polite">{{ stateText }}</span>
      <span v-if="phase === 'recording'" class="voice-input-bar__level" aria-hidden="true">
        <i v-for="(h, i) in bars" :key="i" :style="{ transform: `scaleY(${h})` }"></i>
      </span>
      <span v-if="phase === 'recording'" class="voice-input-bar__time">{{ clock(elapsed) }}</span>
      <button v-if="phase === 'recording' || phase === 'starting'" type="button" class="voice-input-bar__stop" @click="finish()">完成</button>
    </template>
  </div>
</template>

<style scoped lang="scss">
.voice-input-bar {
  display: flex;
  gap: 8px;
  align-items: center;
  min-height: 24px;
  margin-top: 6px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.voice-input-bar--live {
  padding: 4px 6px 4px 10px;
  background: var(--el-fill-color-light);
  border-radius: 6px;
}

.voice-input-bar__start,
.voice-input-bar__stop {
  display: inline-flex;
  gap: 4px;
  align-items: center;
  padding: 2px 8px;
  font: inherit;
  cursor: pointer;
  background: transparent;
  border: 1px solid transparent;
  border-radius: 4px;
  transition:
    background-color 0.15s,
    border-color 0.15s,
    color 0.15s;

  &:focus-visible {
    outline: 2px solid var(--el-color-primary-light-5);
    outline-offset: 1px;
  }
}

.voice-input-bar__start {
  margin-left: -8px;
  color: var(--el-color-primary);

  &:hover {
    background: var(--el-color-primary-light-9);
  }
}

.voice-input-bar__mic {
  width: 14px;
  height: 14px;
  fill: currentcolor;
}

.voice-input-bar__stop {
  margin-left: auto;
  color: var(--el-color-primary);
  background: var(--el-bg-color);
  border-color: var(--el-color-primary-light-5);

  &:hover {
    background: var(--el-color-primary-light-9);
  }
}

.voice-input-bar__dot {
  flex: none;
  width: 8px;
  height: 8px;
  background: var(--el-color-danger);
  border-radius: 50%;
  opacity: 0.45;
}

.voice-input-bar__dot--on {
  opacity: 1;
  animation: voice-input-pulse 1.1s ease-in-out infinite;
}

.voice-input-bar__state {
  color: var(--el-text-color-regular);
  white-space: nowrap;
}

.voice-input-bar__level {
  display: inline-flex;
  gap: 2px;
  align-items: center;
  height: 14px;

  i {
    display: block;
    width: 2px;
    height: 14px;
    background: var(--el-color-primary);
    border-radius: 1px;
    transition: transform 0.08s linear;
  }
}

.voice-input-bar__time {
  font-variant-numeric: tabular-nums;
  color: var(--el-text-color-secondary);
}

@keyframes voice-input-pulse {
  0%,
  100% {
    box-shadow: 0 0 0 0 rgb(245 108 108 / 45%);
  }

  50% {
    box-shadow: 0 0 0 5px rgb(245 108 108 / 0%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .voice-input-bar__dot--on {
    animation: none;
  }

  .voice-input-bar__level i {
    transition: none;
  }
}
</style>
