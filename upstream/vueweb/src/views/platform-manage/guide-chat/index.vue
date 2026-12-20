<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElIcon, ElMessage, ElPopover } from 'element-plus';
import { Collection, UploadFilled } from '@element-plus/icons-vue';
import DockContext from '@/views/ai-studio/modules/dock/dock-context.vue';
import type { GuideAskMode, GuideRef } from '@/service/api/ai-guide';
import type { GuideCard, GuideFile } from '@/service/api/ai-guide-config';
import { THIRD_PARTY_NOTICE } from '@/views/ai-studio/modules/chat/composer-rules';
import Composer from './modules/composer.vue';
import ReviewDrawer from './modules/review-drawer.vue';
import SessionList from './modules/session-list.vue';
import SourceDrawer from './modules/source-drawer.vue';
import TurnMessage from './modules/turn-message.vue';
import {
  EXAMPLE_CONFIGS,
  EXAMPLE_NEEDS,
  EXAMPLE_QUESTIONS,
  type GuideTurnView,
} from './modules/guide-turn';
import { useConfigCards } from './modules/use-config-cards';
import { useConfigReviews } from './modules/use-config-reviews';
import { useDraft } from './modules/use-draft';
import { useFileDrop } from './modules/use-file-drop';
import { useGuideChat } from './modules/use-guide-chat';
import { useGuideFiles } from './modules/use-guide-files';

/**
 * 平台管理 → AI 配置助手（原教程问答，product/guide + product/34）：
 * 问怎么做就答；要它改配置就给确认卡，平台管理员逐张点了「同意执行」才会动数据。
 * 支不支持只认教程资料库；搭建方案是 AI 建议，页面上分开标。
 * 提问和断线补全在 use-guide-chat，确认卡在 use-config-cards，附件在 use-guide-files。
 */
defineOptions({ name: 'PlatformGuideChat' });

const route = useRoute();
const router = useRouter();

const cardBox = useConfigCards(() => sessionId.value);
const { byTurn, busy: submitting, now } = cardBox;
const chat = useGuideChat((list) => cardBox.merge(list));
const { sessions, sessionId, turns, loading, sending, denied, currentTitle } = chat;
const fileBox = useGuideFiles({
  ensureSession: chat.ensureSession,
  currentSession: () => sessionId.value,
});
const { files, uploads, rules } = fileBox;
const { draft, clearDraft } = useDraft(
  () => sessionId.value,
  () => loading.value,
);
const { dragging, dropEvents } = useFileDrop((list) => fileBox.addFiles(list));

const { api: reviewApi, mine: reviewCount, enabled: configOn, refresh: refreshReviews } =
  useConfigReviews();
const reviewing = ref(false);
/** R3：「对话记忆」弹层每次打开、每答完一问就重取 */
const memoKey = ref(0);
watch(sending, (now, before) => {
  if (before && !now) memoKey.value += 1;
});

const source = ref<GuideRef | null>(null);
const listRef = ref<HTMLElement | null>(null);
const composerRef = ref<InstanceType<typeof Composer> | null>(null);
/** 用户往上翻看时不要把他拽回底部 */
let following = true;

const exampleGroups = computed(() => [
  ...(configOn.value ? [{ lead: '想改配置，直接说', items: EXAMPLE_CONFIGS }] : []),
  { lead: '想知道怎么做', items: EXAMPLE_QUESTIONS },
  { lead: '想看一个业务能不能搭出来', items: EXAMPLE_NEEDS },
]);

function onScroll() {
  const el = listRef.value;
  if (el) following = el.scrollHeight - el.scrollTop - el.clientHeight < 80;
}

async function toBottom(force = false) {
  if (force) following = true;
  await nextTick();
  const el = listRef.value;
  if (el && following) el.scrollTop = el.scrollHeight;
}

const cardCount = computed(() => cardBox.cards.value.length);
watch(
  () => {
    const last = turns.value[turns.value.length - 1];
    return [
      turns.value.length,
      last?.answer.length,
      last?.status,
      Boolean(last?.verdict),
      cardCount.value,
    ];
  },
  () => toBottom(),
);

/** 当前对话写在地址里：刷新、复制链接到另一个标签页都还是这个对话 */
watch(sessionId, (id) => {
  const session = id ? String(id) : undefined;
  if (route.query.session !== session) router.replace({ query: { ...route.query, session } });
});

function ask(question: string, mode: GuideAskMode = 'auto', attachments: GuideFile[] = []) {
  const asked = chat.ask(question, mode, attachments);
  // 答完以后附件读到第几行会变，前几条消息带的也可能接着读了
  asked.then((ok) => {
    if (ok) fileBox.reload();
  });
  toBottom(true);
  return asked;
}

/** 例子、选项、「我要改一下」都只填进输入框，由用户自己发 */
const fill = (text: string) => composerRef.value?.append(text);

async function sendDraft(mode: GuideAskMode) {
  const text = draft.value;
  const taken = fileBox.take();
  clearDraft();
  if (await ask(text, mode, taken)) return;
  if (!draft.value) draft.value = text;
  fileBox.putBack(taken);
}

/** 附件被拒绝、这条没发成：话和附件都放回输入框，由用户重新选 */
function editAgain(turn: GuideTurnView) {
  fileBox.putBack(turn.attachments);
  fill(turn.question);
}

function restorePaste(id: number) {
  const text = fileBox.textOf(id);
  if (text === undefined) {
    ElMessage.info('页面刷新过，原文不在这里了。附件还在，可以直接发送');
    return;
  }
  fileBox.remove(id).then((ok) => ok && fill(text));
}

async function open(id: number) {
  if (sending.value || id === sessionId.value) return;
  cardBox.reset();
  fileBox.reset();
  following = true;
  const opening = chat.openSession(id);
  fileBox.reload();
  await opening;
  cardBox.reload();
}

function create() {
  if (sending.value) return;
  chat.newSession();
  cardBox.reset();
  fileBox.reset();
  composerRef.value?.focus();
}

async function remove(id: number) {
  const current = id === sessionId.value;
  await chat.removeSession(id);
  if (current && !sessionId.value) {
    cardBox.reset();
    fileBox.reset();
  }
}

async function withdraw(card: GuideCard) {
  await cardBox.withdraw(card);
  refreshReviews();
}

function onReviewed() {
  refreshReviews();
  cardBox.reload();
}

/** 审核链接带着 ?review=编号 进来，直接打开审核抽屉 */
watch(
  () => route.query.review,
  (id) => {
    if (id) reviewing.value = true;
  },
  { immediate: true },
);
watch(reviewing, (on) => {
  if (on) return;
  refreshReviews();
  if (route.query.review) router.replace({ query: { ...route.query, review: undefined } });
});

onMounted(() => {
  chat.loadSessions();
  const id = Number(route.query.session);
  if (Number.isInteger(id) && id > 0) open(id);
  composerRef.value?.focus();
});
</script>

<template>
  <div class="guide-chat">
    <div v-if="denied" class="guide-chat__card guide-chat__denied">
      <p>只有平台管理员能用这个页面。需要的话，请联系你们的平台超级管理员开通。</p>
    </div>
    <div v-else class="guide-chat__card">
      <SessionList
        :sessions="sessions"
        :active-id="sessionId"
        :disabled="sending"
        :reviews="configOn ? reviewCount : null"
        @create="create"
        @open="open"
        @remove="remove"
        @review="reviewing = true"
      />
      <section class="guide-chat__main" v-on="dropEvents">
        <header v-if="turns.length" class="guide-chat__title flex items-center gap-2">
          <span class="min-w-0 flex-1 truncate">{{ currentTitle }}</span>
          <ElPopover v-if="sessionId" placement="bottom-end" :width="400" trigger="click" @show="memoKey += 1">
            <template #reference>
              <button type="button" class="guide-chat__memo" aria-label="对话记忆" title="对话记忆：AI 记得这个对话的什么">
                <ElIcon :size="15"><Collection /></ElIcon><span>对话记忆</span>
              </button>
            </template>
            <div class="max-h-70vh overflow-y-auto">
              <DockContext kind="guide" :session-id="sessionId ?? 0" :busy="sending" :refresh-key="memoKey" />
            </div>
          </ElPopover>
        </header>
        <div
          ref="listRef"
          v-loading="loading"
          class="guide-chat__scroll"
          @scroll.passive="onScroll"
        >
          <div class="guide-chat__col">
            <div v-if="!turns.length && !loading" class="guide-chat__empty">
              <template v-if="configOn">
                <h2>平台要改什么，直接说</h2>
                <p>我会先讲清改前改后、影响谁、能不能改回来，你点「同意执行」后才会动。</p>
              </template>
              <template v-else>
                <h2>想实现什么，直接问</h2>
                <p>会告诉你系统支不支持、在哪里操作、做不到时怎么替代。</p>
              </template>
              <template v-for="g in exampleGroups" :key="g.lead">
                <p class="guide-chat__lead">{{ g.lead }}</p>
                <div class="guide-chat__examples">
                  <button v-for="q in g.items" :key="q" type="button" @click="fill(q)">
                    {{ q }}
                  </button>
                </div>
              </template>
            </div>
            <TurnMessage
              v-for="t in turns"
              :key="t.uid"
              :turn="t"
              :files="fileBox.latest(t.attachments)"
              :busy="sending"
              :cards="(t.id && byTurn.get(t.id)) || []"
              :submitting="submitting"
              :now="now"
              @ask="ask"
              @fill="fill"
              @approve="cardBox.approve"
              @decline="cardBox.decline"
              @review="reviewing = true"
              @withdraw="withdraw"
              @retry-file="fileBox.retry"
              @edit="editAgain(t)"
              @source="source = $event"
              @feedback="(value, note) => chat.feedback(t.uid, value, note)"
            />
          </div>
        </div>
        <footer class="guide-chat__foot">
          <Composer
            ref="composerRef"
            v-model="draft"
            :sending="sending"
            :files="files"
            :uploads="uploads"
            :rules="rules"
            :can-config="configOn"
            :save-pasted="fileBox.addText"
            @send="sendDraft"
            @stop="chat.stop"
            @files="fileBox.addFiles"
            @remove-file="fileBox.remove"
            @retry-file="fileBox.retry"
            @restore-paste="restorePaste"
            @remove-upload="fileBox.dropUpload"
            @retry-upload="fileBox.retryUpload"
          />
          <p v-if="configOn">
            只有点「同意执行」才会改数据，打字说同意不算。密码、密钥、收款账户不在这里改。
          </p>
          <p v-else>支不支持以教程资料库为准，搭建方案是 AI 建议。</p>
        </footer>
        <div v-if="dragging" class="guide-chat__drop">
          <template v-if="rules.enabled">
            <ElIcon :size="36"><UploadFilled /></ElIcon>
            <b>松开就上传</b>
            <span>支持 {{ rules.ext.join('、') }}，单个不超过 {{ rules.maxMb }} MB</span>
            <span>{{ THIRD_PARTY_NOTICE }}</span>
          </template>
          <b v-else>{{ rules.reason || '现在不能传附件' }}</b>
        </div>
      </section>
    </div>
    <ReviewDrawer v-model="reviewing" :api="reviewApi" @changed="onReviewed" />
    <SourceDrawer :source="source" @close="source = null" />
  </div>
</template>

<style scoped lang="scss">
.guide-chat {
  height: 100%;
  min-height: 0;
  overflow: hidden;
}

.guide-chat__card {
  display: flex;
  height: 100%;
  border-radius: 8px;
  overflow: hidden;
  background: var(--el-bg-color);
  color: var(--el-text-color-primary);
  font-size: 14px;
}

.guide-chat__denied {
  align-items: center;
  justify-content: center;
  color: var(--el-text-color-secondary);
}

.guide-chat__main {
  position: relative;
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.guide-chat__memo {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  font-size: 12px;
  font-weight: 400;
  color: var(--el-text-color-secondary);
  cursor: pointer;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 4px;
  background: var(--el-bg-color);

  &:hover {
    color: var(--el-color-primary);
  }
}

.guide-chat__title {
  flex: none;
  padding: 10px 24px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  overflow: hidden;
  font-weight: 500;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.guide-chat__scroll {
  flex: 1;
  min-height: 0;
  padding: 20px 24px 0;
  overflow-x: hidden;
  overflow-y: auto;
}

.guide-chat__col {
  max-width: 760px;
  margin: 0 auto;
}

.guide-chat__empty {
  padding: 5vh 0 24px;

  h2 {
    margin: 0 0 6px;
    font-size: 20px;
    font-weight: 600;
  }

  p {
    margin: 0 0 12px;
    color: var(--el-text-color-secondary);
  }
}

.guide-chat__empty .guide-chat__lead {
  margin: 20px 0 8px;
  font-size: 13px;
}

.guide-chat__examples {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;

  button {
    padding: 12px 14px;
    border: 1px solid var(--el-border-color);
    border-radius: 8px;
    background: none;
    color: var(--el-text-color-primary);
    line-height: 1.6;
    text-align: left;
    cursor: pointer;

    &:hover,
    &:focus-visible {
      border-color: var(--el-color-primary);
      color: var(--el-color-primary);
    }
  }
}

.guide-chat__foot {
  flex: none;
  width: 100%;
  max-width: 808px;
  margin: 0 auto;
  padding: 8px 24px 12px;

  p {
    margin: 6px 0 0;
    color: var(--el-text-color-secondary);
    font-size: 12px;
    text-align: center;
  }
}

.guide-chat__drop {
  position: absolute;
  inset: 8px;
  z-index: 30;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 24px;
  border: 2px dashed var(--el-color-primary);
  border-radius: 12px;
  background: var(--el-bg-color);
  color: var(--el-text-color-secondary);
  font-size: 13px;
  text-align: center;
  opacity: 0.96;
  pointer-events: none;

  b {
    color: var(--el-text-color-primary);
    font-size: 16px;
  }
}

/* 窄屏：对话列表放到上面，别和回答抢宽度 */
@media (max-width: 720px) {
  .guide-chat__card {
    flex-direction: column;
  }

  .guide-chat__card :deep(.sessions) {
    width: auto;
    max-height: 168px;
    border-right: 0;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }

  .guide-chat__main {
    min-height: 0;
  }

  .guide-chat__scroll,
  .guide-chat__foot {
    padding-right: 12px;
    padding-left: 12px;
  }
}
</style>
