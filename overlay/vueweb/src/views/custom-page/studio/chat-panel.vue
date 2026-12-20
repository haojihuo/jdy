<script setup lang="ts">
import { computed, inject, nextTick, onMounted, ref, watch } from 'vue';
import { ElButton, ElDropdown, ElDropdownItem, ElDropdownMenu, ElIcon, ElMessage, ElMessageBox, ElTooltip } from 'element-plus';
import { CircleCheckFilled, Loading, MoreFilled, Promotion, VideoPause, WarningFilled } from '@element-plus/icons-vue';
import { fetchPointsPrices, quotePoints } from '@/service/api/points';
import { isSendKey, sendKeyHint } from '@/utils/jdy2-send-key';
import ChatQuestion from './chat-question.vue';
import ChatWork from './chat-work.vue';
import PlanView from './plan-view.vue';
import { buildTimeline } from './chat-timeline';
import { saveAndBuild } from './save-action';
import { assistantKey } from './use-assistant';
import { beijingMs, shortTime, spanText, studioKey } from './use-studio';

/**
 * 左边的对话：跟页面助手说要什么、看它一步一步在干什么、回答它的问题、确认方案、叫它停下。
 * 助手干活慢（写一遍页面一两分钟、看一眼截图约两分钟），所以这里最要紧的是让人随时知道它在干什么、已经多久了。
 * 任务在服务器后台跑，刷新、关掉再进来都接得上。
 */
defineOptions({ name: 'CustomPageChatPanel' });

const assistant = inject(assistantKey)!;
const studio = inject(studioKey)!;

const SUGGESTIONS = [
  '做一块给管理层看的数据大屏：上面几个关键数字，中间两张图，下面是明细',
  '做一个「我的待办」页面：每个人只看到和自己有关的记录',
  '做一个可以搜索、筛选的查询页面，点一行能看这条记录',
];

const draft = ref('');
const sending = ref(false);
const scrollRef = ref<HTMLElement | null>(null);
const inputRef = ref<HTMLTextAreaElement | null>(null);
/** 人在看前面的内容时不抢滚动条 */
const stick = ref(true);

const items = computed(() => buildTimeline(assistant.events.value));
const lastWorkKey = computed(() => {
  for (let i = items.value.length - 1; i >= 0; i -= 1) {
    const item = items.value[i];
    if (item.kind === 'work') return item.key;
  }
  return '';
});
const status = computed(() => assistant.status.value);
const running = computed(() => status.value === 'running');
const maxChars = computed(() => assistant.info.value?.limits?.max_message_chars || 4000);
const points = computed(() => assistant.info.value?.usage?.points ?? 0);
const model = computed(() => assistant.info.value?.model ?? '');
const sampleOnly = computed(() => assistant.info.value?.consent?.external_ai === false);
const canSend = computed(() => !running.value && !sending.value && draft.value.trim() !== '');

/**
 * G2：统一点数模式下，页面助手每开一轮按价目表扣「AI 做 / 改一个页面」（page_assist，现价 50 点 / 次；
 * 真调过模型才扣，没做成退回）。开工前把「这一轮要多少点、现在可用多少」摆在输入框上方，和费用中心同一个数。
 * 非点数模式（billing 说 mode=false 或问不到）什么都不显示，照旧。
 */
interface AssistQuote {
  points: number;
  available: number;
  enough: boolean;
  autoTopup: boolean;
}
const assistQuote = ref<AssistQuote | null>(null);
async function loadAssistQuote() {
  try {
    const p = await fetchPointsPrices();
    if (!p?.mode) {
      assistQuote.value = null;
      return;
    }
    const q = await quotePoints('page_assist', 1);
    assistQuote.value = {
      points: Number(q.points ?? 0),
      available: Number(q.available ?? 0),
      enough: Boolean(q.enough),
      autoTopup: Boolean((q as { auto_topup?: boolean }).auto_topup),
    };
  } catch {
    assistQuote.value = null;
  }
}
const fmtPts = (n: number) => Math.round(n).toLocaleString('zh-CN');
/** 只在「发出去就开新一轮」的时候提示（回答问题、确认方案是同一轮，不另扣） */
const quoteLine = computed(() => {
  const q = assistQuote.value;
  if (!q || status.value !== 'idle' || q.points <= 0) return null;
  const avail = q.available < 0 ? '不限' : `${fmtPts(q.available)} 点`;
  if (q.enough) {
    return { warn: false, text: `发出去开始一轮，这一轮要 ${fmtPts(q.points)} 点（做成了才扣，没做成退回），现在可用 ${avail}` };
  }
  const gap = Math.max(0, q.points - Math.max(0, q.available));
  return {
    warn: true,
    text: q.autoTopup
      ? `这一轮要 ${fmtPts(q.points)} 点，现在可用 ${avail}，还差 ${fmtPts(gap)} 点；已开自动续点，开工时会自动买点数包`
      : `点数不够：这一轮要 ${fmtPts(q.points)} 点，现在可用 ${avail}，还差 ${fmtPts(gap)} 点。请到费用中心「点数」页买点数`,
  };
});

const placeholder = computed(() => {
  if (running.value) return '它正在做。想改主意，先点「停下」';
  if (status.value === 'waiting_user') return '也可以直接打字回答上面的问题';
  if (status.value === 'waiting_plan') return '对方案有意见？写在这里发给它';
  return studio.hasVersion.value ? '哪里要改？比如：把表格换成卡片，加一个按部门筛选' : '说说你想要什么样的页面';
});

/** 底下那一行「它现在在干什么」 */
const activityLine = computed(() => {
  if (!running.value) return null;
  const a = assistant.activity.value;
  const since = a?.since ? beijingMs(a.since) : 0;
  const seconds = since ? Math.max(0, Math.round((assistant.now.value - since) / 1000)) : (a?.seconds ?? 0);
  let label = a?.label || '';
  if (!label) {
    if (a?.kind === 'queued') label = '排队中，等后台接手';
    else if (a?.kind === 'writing') label = '正在写';
    else label = '正在想';
  }
  const slow = a?.kind === 'writing' || /写页面|截图/.test(label);
  return {
    label,
    elapsed: seconds >= 10 ? `已经 ${spanText(seconds)}` : '',
    hint: slow ? '这一步一般要一两分钟' : '',
  };
});

const waitingLine = computed(() => {
  if (status.value === 'waiting_user') {
    const n = assistant.pendingQuestions.value.length;
    return n > 1 ? `它在等你回答 ${n} 个问题，都答完才接着做` : '它在等你回答上面的问题';
  }
  if (status.value === 'waiting_plan') return '它在等你确认方案：点「照这个做」，或者告诉它哪里要改';
  return '';
});

function nearBottom(): boolean {
  const el = scrollRef.value;
  if (!el) return true;
  return el.scrollHeight - el.scrollTop - el.clientHeight < 80;
}

function onScroll() {
  stick.value = nearBottom();
}

async function toBottom(force = false) {
  if (!force && !stick.value) return;
  await nextTick();
  const el = scrollRef.value;
  if (el) el.scrollTop = el.scrollHeight;
}

async function deliver(text: string) {
  sending.value = true;
  stick.value = true;
  const result = await assistant.send(text);
  sending.value = false;
  if (!result.ok) {
    ElMessage.error(result.message);
    return false;
  }
  toBottom(true).catch(() => undefined);
  return true;
}

async function send() {
  const text = draft.value.trim();
  if (!text || running.value || sending.value) return;
  if (text.length > maxChars.value) {
    ElMessage.warning(`一次最多 ${maxChars.value} 个字，现在是 ${text.length} 个`);
    return;
  }
  // 助手是在「上次保存的那一版」上接着改的：手上没保存的修改它看不到，它存了新版以后这些修改也对不上了
  if (status.value === 'idle' && studio.dirty.value) {
    try {
      await ElMessageBox.confirm(
        '「代码」或「清单」里有没保存的修改。页面助手是在保存过的那一版上接着改的，看不到没保存的内容；不保存的话，这些修改会丢掉。',
        '先保存你的修改？',
        {
          confirmButtonText: '保存后发送',
          cancelButtonText: '丢掉修改，直接发送',
          distinguishCancelAndClose: true,
          type: 'warning',
        },
      );
      const saved = await saveAndBuild(studio, '发给助手之前保存');
      if (!saved) return;
    } catch (action) {
      if (action !== 'cancel') return;
      studio.discard();
    }
  }
  if (await deliver(text)) draft.value = '';
}

async function retry() {
  const text = assistant.lastUserText.value;
  if (!text || running.value || sending.value) return;
  await deliver(text);
}

async function stop() {
  const result = await assistant.stop();
  if (!result.ok) ElMessage.error(result.message);
}

async function reset() {
  try {
    await ElMessageBox.confirm('对话记录会清掉。页面的各个版本、线上的页面都不动。', '清空对话？', {
      confirmButtonText: '清空',
      cancelButtonText: '取消',
      type: 'warning',
    });
  } catch {
    return;
  }
  const result = await assistant.reset();
  if (!result.ok) ElMessage.error(result.message);
}

function onMenu(command: string) {
  if (command === 'reset') reset().catch(() => undefined);
}

function onKeydown(event: KeyboardEvent) {
  if (!isSendKey(event)) return;
  event.preventDefault();
  send().catch(() => undefined);
}

function autosize() {
  const el = inputRef.value;
  if (!el) return;
  el.style.height = 'auto';
  el.style.height = `${Math.min(160, Math.max(44, el.scrollHeight))}px`;
}

function fill(text: string) {
  draft.value = text;
  focus();
}

function focus() {
  nextTick(() => {
    autosize();
    inputRef.value?.focus();
  }).catch(() => undefined);
}

watch(draft, () => nextTick(autosize));
watch(
  () => [assistant.enabled.value, status.value] as const,
  ([enabled, st], prev) => {
    // 能用了、或一轮刚结束（回到空闲）时重新问一次价和余额
    if (enabled && st === 'idle' && (!prev || !prev[0] || prev[1] !== 'idle')) loadAssistQuote().catch(() => undefined);
  },
  { immediate: true },
);
watch(
  () => [assistant.events.value, status.value] as const,
  () => {
    toBottom().catch(() => undefined);
  },
);
watch(
  () => assistant.ready.value,
  (ready) => {
    if (ready) toBottom(true).catch(() => undefined);
  },
);

onMounted(() => {
  toBottom(true).catch(() => undefined);
});

defineExpose({ focus, fill });
</script>

<template>
  <section class="pg-chat" aria-label="页面助手">
    <header class="pg-chat__head">
      <h2 class="pg-chat__title">页面助手</h2>
      <template v-if="assistant.enabled.value">
        <ElTooltip
          v-if="assistant.fallback.value"
          :content="`主力型号这会儿用不了，这一轮改用备用型号${model ? `（${model}）` : ''}。能照常做，风格可能略有不同。`"
          placement="bottom"
        >
          <span class="atx-tag atx-tag--amber">备用型号</span>
        </ElTooltip>
        <span v-else-if="model" class="atx-tag" :title="`现在用的型号：${model}`">{{ model }}</span>
        <span class="pg-chat__spacer" />
        <ElTooltip v-if="assistQuote" content="页面助手按轮扣点：每开一轮按价目表扣一次（做成了才扣，没做成退回），从企业的 AI 点数里扣" placement="bottom">
          <span class="pg-chat__points">每轮 {{ fmtPts(assistQuote.points) }} 点</span>
        </ElTooltip>
        <ElTooltip v-else content="这个页面的助手累计用掉的 AI 点数（从企业的 AI 额度里扣）" placement="bottom">
          <span class="pg-chat__points">已用 {{ points }} 点</span>
        </ElTooltip>
        <ElDropdown trigger="click" @command="onMenu">
          <button type="button" class="atx-icon-btn" aria-label="更多">
            <ElIcon><MoreFilled /></ElIcon>
          </button>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem command="reset" :disabled="status !== 'idle' || !items.length">清空对话</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </template>
    </header>

    <!-- 还在问「能不能用」 -->
    <div v-if="!assistant.ready.value" class="pg-chat__skeleton" aria-busy="true">
      <i style="width: 62%" />
      <i style="width: 84%" />
      <i style="width: 48%" />
    </div>

    <!-- 用不了：说清楚为什么，以及不用它也能做 -->
    <div v-else-if="!assistant.enabled.value" class="pg-chat__off">
      <h3 class="pg-chat__off-title">
        {{ assistant.unreachable.value ? '页面助手暂时连不上' : '页面助手现在用不了' }}
      </h3>
      <p class="pg-chat__off-text">{{ assistant.reason.value }}</p>
      <p class="pg-chat__off-text">
        不用助手也能做页面：右边的「代码」「清单」可以直接手写，保存、预览、发布都照常。
      </p>
      <ElButton v-if="assistant.unreachable.value" size="small" @click="assistant.recheck()">再连一次</ElButton>
    </div>

    <template v-else>
      <div ref="scrollRef" class="pg-chat__scroll" @scroll.passive="onScroll">
        <!-- 还没聊过 -->
        <div v-if="!items.length" class="pg-chat__hello">
          <h3 class="pg-chat__hello-title">
            {{ studio.hasVersion.value ? '想改哪里，直接说' : '说说你想要什么样的页面' }}
          </h3>
          <p class="pg-chat__hello-text">
            <template v-if="studio.hasVersion.value">
              它会在最新一版上接着改，改好自己编译、存成新的一版，右边的预览跟着刷新。
            </template>
            <template v-else>
              它会先看这个系统里有哪些表单，拿不准的会问你，然后给一份方案。你点头以后才开始做，做一版大约要几分钟。
            </template>
          </p>
          <ul v-if="!studio.hasVersion.value" class="pg-chat__ideas">
            <li v-for="idea in SUGGESTIONS" :key="idea">
              <button type="button" class="pg-chat__idea" @click="fill(idea)">{{ idea }}</button>
            </li>
          </ul>
        </div>

        <ol v-else class="pg-chat__list">
          <li v-for="item in items" :key="item.key" class="pg-chat__item" :class="`is-${item.kind}`">
            <template v-if="item.kind === 'user'">
              <p class="pg-chat__bubble">{{ item.event.text }}</p>
              <span class="pg-chat__meta">{{ item.event.user_name || '' }} {{ shortTime(item.event.at) }}</span>
            </template>

            <p v-else-if="item.kind === 'text'" class="pg-chat__say">
              {{ item.event.text }}<i v-if="item.event.streaming" class="pg-chat__caret" aria-hidden="true" />
            </p>

            <ChatWork v-else-if="item.kind === 'work'" :group="item" :live="running && item.key === lastWorkKey" />

            <ChatQuestion v-else-if="item.kind === 'question'" :question="item.event" />

            <PlanView v-else-if="item.kind === 'plan'" :plan="item.event" brief @detail="studio.activeTab.value = 'plan'" />

            <p v-else-if="item.kind === 'notice'" class="pg-chat__notice" :class="`is-${item.event.level}`">
              {{ item.event.text }}
            </p>

            <div v-else-if="item.kind === 'done'" class="pg-chat__done">
              <p class="pg-chat__done-head">
                <ElIcon><CircleCheckFilled /></ElIcon>
                做完了
                <button
                  v-if="item.event.version_id"
                  type="button"
                  class="atx-link"
                  @click="studio.view(item.event.version_id)"
                >
                  看这一版
                </button>
              </p>
              <p v-if="item.event.summary" class="pg-chat__done-text">{{ item.event.summary }}</p>
            </div>

            <div v-else-if="item.kind === 'error'" class="pg-chat__error" role="alert">
              <p class="pg-chat__error-head">
                <ElIcon><WarningFilled /></ElIcon>
                这一轮没做成
              </p>
              <p class="pg-chat__error-text">{{ item.event.message }}</p>
              <p class="pg-chat__error-text">
                <template v-if="item.event.retryable">可以再试一次；已经存下的版本都还在。</template>
                <template v-else>这个问题再试也一样，换个说法或者把要求拆小一点再发。已经存下的版本都还在。</template>
              </p>
              <ElButton
                v-if="item.event.retryable && item.last && status === 'idle' && assistant.lastUserText.value"
                size="small"
                :loading="sending"
                @click="retry"
              >
                再试一次
              </ElButton>
            </div>
          </li>
        </ol>
      </div>

      <div class="pg-chat__foot">
        <p v-if="assistant.lagging.value" class="pg-chat__status is-warn">有一会儿没问到进展了，正在重连。任务在服务器上照常跑。</p>
        <p v-else-if="activityLine" class="pg-chat__status" aria-live="polite">
          <ElIcon class="is-loading"><Loading /></ElIcon>
          <span class="pg-chat__status-label">{{ activityLine.label }}</span>
          <span v-if="activityLine.elapsed" class="pg-chat__status-time">{{ activityLine.elapsed }}</span>
          <span v-if="activityLine.hint" class="pg-chat__status-hint">{{ activityLine.hint }}</span>
        </p>
        <p v-else-if="waitingLine" class="pg-chat__status is-wait" aria-live="polite">
          <span>{{ waitingLine }}</span>
          <button type="button" class="atx-link" :disabled="assistant.acting.value" @click="stop">这一轮不做了</button>
        </p>
        <p v-if="sampleOnly && !items.length" class="pg-chat__status">
          这家企业没有开外部 AI 授权：助手看不到真实数据，截图里用的是假数据。
        </p>

        <p v-if="quoteLine" class="pg-chat__status" :class="{ 'is-warn': quoteLine.warn }">{{ quoteLine.text }}</p>

        <div class="pg-chat__composer" :class="{ 'is-busy': running }">
          <textarea
            ref="inputRef"
            v-model="draft"
            class="pg-chat__input"
            rows="1"
            :maxlength="maxChars"
            :placeholder="placeholder"
            aria-label="跟页面助手说"
            @keydown="onKeydown"
          />
          <ElButton v-if="running" class="pg-chat__stop" :icon="VideoPause" :loading="assistant.acting.value" @click="stop">
            停下
          </ElButton>
          <ElTooltip v-else :content="`发送（${sendKeyHint()}）`" placement="top" :show-after="600">
            <ElButton
              class="pg-chat__send"
              :type="status === 'idle' ? 'primary' : 'default'"
              :icon="Promotion"
              :loading="sending"
              :disabled="!canSend"
              aria-label="发送"
              @click="send"
            />
          </ElTooltip>
        </div>
        <div class="pg-chat__keytip">{{ sendKeyHint() }}</div>
      </div>
    </template>
  </section>
</template>

<style lang="scss">
.pg-chat {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
}

.pg-chat__head {
  display: flex;
  flex: none;
  gap: 8px;
  align-items: center;
  height: 48px;
  padding: 0 12px 0 16px;
  border-bottom: 1px solid var(--at-line);
}

.pg-chat__title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  color: var(--at-ink);
}

.pg-chat__spacer {
  flex: 1;
}

.pg-chat__points {
  font-size: 12px;
  color: var(--at-faint);
  cursor: default;
}

.pg-chat__skeleton {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 20px 16px;

  i {
    height: 14px;
    background: var(--at-fill-strong);
    border-radius: 6px;
    animation: pg-chat-pulse 1.4s ease-in-out infinite;
  }
}

@keyframes pg-chat-pulse {
  50% {
    opacity: 0.45;
  }
}

.pg-chat__off {
  display: flex;
  flex-direction: column;
  gap: 8px;
  align-items: flex-start;
  margin: 16px;
  padding: 16px;
  background: var(--at-fill);
  border-radius: var(--at-radius);
}

.pg-chat__off-title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  color: var(--at-ink);
}

.pg-chat__off-text {
  margin: 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-text);
}

.pg-chat__scroll {
  flex: 1;
  min-height: 0;
  padding: 16px;
  overflow: hidden auto;
  overscroll-behavior: contain;
}

.pg-chat__hello {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 8px 4px;
}

.pg-chat__hello-title {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  line-height: 1.5;
  color: var(--at-ink);
}

.pg-chat__hello-text {
  margin: 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-muted);
}

.pg-chat__ideas {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 8px 0 0;
  padding: 0;
  list-style: none;
}

.pg-chat__idea {
  width: 100%;
  padding: 10px 12px;
  font: inherit;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-text);
  text-align: left;
  cursor: pointer;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
  transition:
    color 0.15s,
    border-color 0.15s,
    background-color 0.15s;

  &:hover {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
    border-color: var(--at-blue-line);
  }
}

.pg-chat__list {
  display: flex;
  flex-direction: column;
  gap: 12px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.pg-chat__item {
  display: flex;
  flex-direction: column;
  min-width: 0;

  &.is-user {
    align-items: flex-end;
  }
}

.pg-chat__bubble {
  max-width: 88%;
  margin: 0;
  padding: 8px 12px;
  font-size: 14px;
  line-height: 1.7;
  color: var(--at-ink);
  white-space: pre-wrap;
  background: var(--at-blue-soft);
  border-radius: 12px 12px 2px;
  overflow-wrap: anywhere;
}

.pg-chat__meta {
  margin-top: 2px;
  font-size: 12px;
  color: var(--at-faint);
}

.pg-chat__say {
  margin: 0;
  font-size: 14px;
  line-height: 1.75;
  color: var(--at-text);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.pg-chat__caret {
  display: inline-block;
  width: 7px;
  height: 15px;
  margin-left: 2px;
  vertical-align: -2px;
  background: var(--at-blue);
  border-radius: 1px;
  animation: pg-chat-pulse 1s steps(2, start) infinite;
}

.pg-chat__notice {
  margin: 0;
  padding: 6px 10px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--at-muted);
  background: var(--at-fill);
  border-radius: 6px;
  overflow-wrap: anywhere;

  &.is-warning {
    color: var(--at-amber);
    background: var(--at-amber-soft);
  }

  &.is-error {
    color: var(--el-color-danger-dark-2);
    background: var(--el-color-danger-light-9);
  }
}

.pg-chat__done,
.pg-chat__error {
  display: flex;
  flex-direction: column;
  gap: 6px;
  align-items: flex-start;
  padding: 10px 12px;
  border-radius: var(--at-radius-sm);
}

.pg-chat__done {
  background: var(--at-green-soft);
}

.pg-chat__done-head,
.pg-chat__error-head {
  display: flex;
  gap: 6px;
  align-items: center;
  margin: 0;
  font-size: 14px;
  font-weight: 600;
}

.pg-chat__done-head {
  color: var(--at-green);

  .atx-link {
    margin-left: 6px;
  }
}

.pg-chat__done-text {
  margin: 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-text);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.pg-chat__error {
  background: var(--el-color-danger-light-9);
}

.pg-chat__error-head {
  color: var(--el-color-danger-dark-2);
}

.pg-chat__error-text {
  margin: 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-text);
  overflow-wrap: anywhere;
}

.pg-chat__foot {
  display: flex;
  flex: none;
  flex-direction: column;
  gap: 8px;
  padding: 10px 16px 16px;
  border-top: 1px solid var(--at-line-soft);
}

.pg-chat__status {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 8px;
  align-items: center;
  margin: 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--at-muted);

  .el-icon {
    font-size: 14px;
    color: var(--at-blue);
  }

  &.is-warn {
    color: var(--at-amber);
  }

  &.is-wait {
    color: var(--at-blue-ink);
  }
}

.pg-chat__status-label {
  min-width: 0;
  max-width: 100%;
  font-weight: 500;
  color: var(--at-text);
  overflow-wrap: anywhere;
}

.pg-chat__status-time {
  font-variant-numeric: tabular-nums;
}

.pg-chat__status-hint {
  color: var(--at-faint);
}

.pg-chat__keytip {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
  text-align: right;
}

.pg-chat__composer {
  display: flex;
  gap: 8px;
  align-items: flex-end;
  padding: 6px 6px 6px 12px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);
  transition:
    border-color 0.15s,
    box-shadow 0.15s;

  &:focus-within {
    border-color: var(--at-blue);
    box-shadow: 0 0 0 3px var(--el-color-primary-light-8);
  }

  &.is-busy {
    background: var(--at-fill);
  }
}

.pg-chat__input {
  flex: 1;
  min-width: 0;
  height: 44px;
  max-height: 160px;
  padding: 10px 0;
  font: inherit;
  font-size: 14px;
  line-height: 24px;
  color: var(--at-ink);
  resize: none;
  background: transparent;
  border: none;
  outline: none;

  &::placeholder {
    color: var(--at-faint);
  }
}

.pg-chat .pg-chat__send.el-button {
  flex: none;
  width: 36px;
  padding: 0;
}

.pg-chat__stop {
  flex: none;
}

@media (prefers-reduced-motion: reduce) {
  .pg-chat__skeleton i,
  .pg-chat__caret {
    animation: none;
  }
}
</style>
