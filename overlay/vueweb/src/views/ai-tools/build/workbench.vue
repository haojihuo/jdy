<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElMessage, ElMessageBox, ElSkeleton } from 'element-plus';
import { type ExtOrigin, type ExtTarget, closeExtSession, markExtBound } from '@/service/api/ext-build';
import { toolErrorMessage } from '@/service/api/ai-tools';
import { extName } from '@/utils/ext-name';
import { hasSecret, mayHoldSecret } from '../shared/secret';
import AttachDialog from './attach-dialog.vue';
import ChatPanel from './chat-panel.vue';
import PublishBar from './publish-bar.vue';
import SpecCard from './spec-card.vue';
import TrialCard from './trial-card.vue';
import type { BuildSession } from './use-build-session';
import { STEPS, latestPhotos, stepOf, trialView } from './view-model';
import '../shared/ui.scss';

/**
 * 说话生成扩展的工作区：左边对话，右边说明卡、试跑结果、发布。整页（列表进来）和对话框（搭系统进来）共用这一份。
 */
defineOptions({ name: 'ExtWorkbench' });

const props = defineProps<{
  flow: BuildSession;
  origin: ExtOrigin;
  studioSessionId?: number | null;
  templateKey?: string | null;
  initialText?: string;
  target?: ExtTarget | null;
}>();
const emit = defineEmits<{
  (e: 'back'): void;
  /** 打开时没读到，再读一次 */
  (e: 'reload'): void;
  (e: 'edit', toolId: number): void;
  (e: 'published', v: { toolId: number; sessionId: number }): void;
}>();

const router = useRouter();
const session = computed(() => props.flow.session.value);
const working = computed(() => props.flow.working.value?.kind ?? null);
const failedKind = computed(() => props.flow.failed.value?.kind ?? null);
const problem = computed(() => props.flow.problem.value);
const published = computed(() => session.value?.status === 'published');
const closed = computed(() => Boolean(session.value && session.value.status !== 'active'));
const studio = computed(() => props.origin === 'studio');

const trial = computed(() => (session.value ? trialView(session.value, props.flow.trialInputs.value) : null));
const suggest = computed(() => latestPhotos(session.value?.turns ?? []));
const step = computed(() => stepOf(session.value));

const chat = ref<InstanceType<typeof ChatPanel> | null>(null);
const trialCard = ref<InstanceType<typeof TrialCard> | null>(null);

// ---- 输入框里没发出去的字：刷新、切走再回来还在（只存在这个标签页里） ----
const DRAFT = 'ext-build-text:';
const slot = computed(() => `${DRAFT}${session.value?.id ?? `new${props.origin}`}`);
const text = ref('');

function readDraft(key: string): string {
  try {
    return sessionStorage.getItem(key) ?? '';
  } catch {
    return '';
  }
}
/** 打开、刷新、对话读回来的时候都取一次；正打着字就不动 */
watch(
  slot,
  (key, old) => {
    if (text.value) return;
    text.value = readDraft(key) || (old || hasSecret(props.initialText) ? '' : (props.initialText ?? ''));
  },
  { immediate: true },
);
/** 像在写密钥的不往浏览器里存 */
watch(text, (v) => {
  try {
    if (v && !mayHoldSecret(v)) sessionStorage.setItem(slot.value, v);
    else sessionStorage.removeItem(slot.value);
  } catch {
    // 存不下就不存
  }
});

// ---- 说话 ----
function createBody(first?: string) {
  return {
    origin: props.origin,
    ...(props.studioSessionId ? { studio_session_id: props.studioSessionId } : {}),
    ...(props.target ? { target: props.target } : {}),
    ...(props.templateKey ? { template_key: props.templateKey } : {}),
    ...(first ? { text: first } : {}),
  };
}

async function onSend(v: { text: string; photos: string[] }) {
  text.value = '';
  // 带照片的第一句：先建对话，再把话和照片一起发
  if (!session.value) {
    const ok = await props.flow.create(createBody(v.photos.length && !hasSecret(v.text) ? undefined : v.text));
    if (!ok) {
      if (v.photos.length && !hasSecret(v.text)) text.value = v.text;
      return;
    }
    if (!v.photos.length) return;
  }
  await props.flow.say({ ...(v.text ? { text: v.text } : {}), ...(v.photos.length ? { sample_images: v.photos } : {}) }, v.text || '发了照片');
}

function onAnswer(v: { answers: Record<string, string>; target?: ExtTarget; label: string }) {
  props.flow.say({ answers: v.answers, ...(v.target ? { target: v.target } : {}) }, v.label);
}

/** 从建议进来（带了模板）的：一打开就先把说明卡写出来，不用再说一遍 */
onMounted(() => {
  if (!session.value && !props.flow.failed.value && !props.flow.loading.value && props.templateKey) props.flow.create(createBody(props.initialText));
});

// ---- 试 ----
function onTryPhoto(urls: string[]) {
  trialCard.value?.usePhotos(urls);
  trialCard.value?.run();
}

const doubt = ref(false);
watch(
  () => session.value?.trial?.run_id,
  () => {
    doubt.value = false;
  },
);

async function onRight() {
  if (await props.flow.judge(true)) doubt.value = false;
}

async function onWrong(keys: string[]) {
  const names = session.value?.card?.outputs.filter((o) => keys.includes(o.key)).map((o) => o.label) ?? [];
  // 记上了就以后台的为准；没记上也先不让发布
  doubt.value = !(await props.flow.judge(false, keys));
  chat.value?.focus(names.length ? `「${names.join('」「')}」不对，应该是` : '有不对的：');
}

// ---- 授权 ----
function goConsent() {
  window.open(router.resolve({ path: '/ai-tools', query: { tab: 'consent' } }).href, '_blank', 'noopener');
}
/** 去别的标签页授权、修改完回来，取一次最新的 */
function onFocus() {
  if (session.value?.card && !published.value) props.flow.refresh();
}
onMounted(() => window.addEventListener('focus', onFocus));
onBeforeUnmount(() => window.removeEventListener('focus', onFocus));

// ---- 发布、挂上 ----
const attachVisible = ref(false);
const attachedTo = ref('');

async function onPublish(attach: boolean) {
  if (!(await props.flow.publish())) return;
  afterPublished(attach);
}

function afterPublished(attach: boolean) {
  const s = session.value;
  if (s?.status !== 'published' || !s.tool_id) return;
  if (studio.value) emit('published', { toolId: s.tool_id, sessionId: s.id });
  else if (attach) attachVisible.value = true;
  else ElMessage.success('发布好了');
}

/** 选了「用现成的」会直接变成已发布，接着去挂 */
watch(
  () => session.value?.status,
  (now, old) => {
    if (now === 'published' && old === 'active' && working.value !== 'publish') afterPublished(Boolean(session.value?.target));
  },
);

function onAttached(v: { system_id: number; column_id: number; field_id: string; form_name: string }) {
  attachedTo.value = v.form_name;
  const id = session.value?.id;
  // 只是记一笔；没记上不影响已经挂好的表单
  if (id) markExtBound(id, { system_id: v.system_id, column_id: v.column_id, field_id: v.field_id }).catch(() => undefined);
}

function onAttachVisible(v: boolean) {
  attachVisible.value = v;
  if (!v && !attachedTo.value) ElMessage.warning(`${extName.item}已发布，还没挂上。可以点「重新挂」`);
}

// ---- 不做了 ----
async function onClose() {
  const s = session.value;
  if (!s) {
    emit('back');
    return;
  }
  try {
    await ElMessageBox.confirm(s.tool_id ? '这个对话会结束，做出来的草稿还在列表里。' : '这个对话会结束，以后不能接着说。', '不做了？', { confirmButtonText: '不做了', cancelButtonText: '接着做', type: 'warning' });
  } catch {
    return;
  }
  try {
    await closeExtSession(s.id);
    emit('back');
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '没结束掉，请再试一次'));
  }
}

function saveDraft() {
  ElMessage.success('已经存好了，下次从列表里接着做');
  emit('back');
}

const blocked = computed(() => {
  const e = props.flow.loadError.value;
  if (e) return { text: e.message, retry: e.kind === 'lost' || e.kind === 'other' };
  if (!problem.value || problem.value.kind === 'lost') return null;
  return ['closed', 'gone', 'disabled', 'forbidden', 'login'].includes(problem.value.kind) ? { text: problem.value.message, retry: false } : null;
});

/** 没试成的原因会话里也带着，已经显示了就不再说一遍 */
const trialError = computed(() => {
  const kind = failedKind.value;
  if (kind !== 'trial' && kind !== 'confirm') return '';
  return kind === 'trial' && trial.value?.error && problem.value?.kind !== 'secret' ? '' : (problem.value?.message ?? '');
});
const publishError = computed(() => (failedKind.value === 'publish' ? (problem.value?.message ?? '') : ''));
const conflict = computed(() => (problem.value?.kind === 'conflict' ? problem.value.message : ''));
</script>

<template>
  <div class="ai-tools wb">
    <div class="wb-top">
      <ol class="wb-steps" aria-label="做到哪一步">
        <li v-for="(s, i) in STEPS" :key="s" :class="{ 'is-done': i < step, 'is-now': i === step }" :aria-current="i === step ? 'step' : undefined">
          {{ i < step ? '✓' : i + 1 }} {{ studio && i === 3 ? '发布' : s }}
        </li>
      </ol>
      <div class="wb-acts">
        <button v-if="session && !closed" type="button" class="atx-link" :disabled="flow.busy.value" @click="onClose">不做了</button>
        <ElButton v-if="session?.tool_id && !studio" :disabled="flow.busy.value" @click="$emit('edit', session.tool_id)">自己动手改</ElButton>
        <ElButton v-if="session && !closed" @click="saveDraft">存草稿</ElButton>
      </div>
    </div>

    <p v-if="conflict" class="wb-note" role="alert">{{ conflict }}</p>
    <div v-if="blocked && !session" class="wb-gone" role="alert">
      <p>{{ blocked.text }}</p>
      <ElButton v-if="blocked.retry" type="primary" @click="$emit('reload')">再读一次</ElButton>
      <ElButton @click="$emit('back')">回到列表</ElButton>
    </div>
    <ElSkeleton v-else-if="flow.loading.value" :rows="8" animated class="wb-load" />
    <template v-else>
      <p v-if="blocked" class="wb-note" role="alert">{{ blocked.text }}</p>
      <div class="wb-body">
        <ChatPanel ref="chat" v-model:text="text" :flow="flow" :closed="closed" class="wb-chat" @send="onSend" @answer="onAnswer" @try-photo="onTryPhoto" />
        <div class="wb-side">
          <SpecCard :card="session?.card ?? null" :published="published" :version="session?.tool_version ?? null" @consent="goConsent" />
          <TrialCard
            ref="trialCard"
            :card="session?.card ?? null"
            :trial="trial"
            :can-try="session?.can.trial === true"
            :running="working === 'trial'"
            :judging="working === 'confirm'"
            :busy="flow.busy.value"
            :error="trialError"
            :cost="session?.next_cost?.trial"
            :form-name="session?.target?.form_name ?? ''"
            :suggest="suggest"
            :published="closed"
            @try="(inputs) => flow.tryOut(inputs)"
            @right="onRight"
            @wrong="onWrong"
            @doubt="(on) => (doubt = on)"
            @edit="session?.tool_id && $emit('edit', session.tool_id)"
          />
          <PublishBar
            :session="session"
            :publishing="working === 'publish'"
            :busy="flow.busy.value"
            :error="publishError"
            :attached-to="attachedTo"
            :studio="studio"
            :doubt="doubt"
            @publish="onPublish"
            @attach="attachVisible = true"
            @back="$emit('back')"
          />
        </div>
      </div>
    </template>

    <AttachDialog
      v-if="!studio"
      :visible="attachVisible"
      :tool-id="session?.tool_id ?? null"
      :target="session?.target ?? null"
      :hints="session?.card?.outputs ?? []"
      @update:visible="onAttachVisible"
      @attached="onAttached"
    />
  </div>
</template>

<style scoped lang="scss">
.wb {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 12px;
  min-height: 0;
}

.wb-top {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  align-items: center;
  justify-content: space-between;
}

.wb-steps {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 0;
  margin: 0;
  list-style: none;

  li {
    padding: 3px 12px;
    font-size: 13px;
    color: var(--at-muted);
    background: var(--at-fill-strong);
    border-radius: 14px;

    &.is-done {
      color: var(--at-green);
      background: var(--at-green-soft);
    }

    &.is-now {
      color: #fff;
      background: var(--at-blue);
    }
  }
}

.wb-acts {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;

  .el-button {
    margin-left: 0;
  }
}

.wb-body {
  display: grid;
  flex: 1;
  grid-template-columns: minmax(320px, 5fr) minmax(0, 7fr);
  gap: 16px;
  align-items: start;
  min-height: 0;
}

.wb-chat {
  position: sticky;
  top: 0;
  height: min(860px, calc(100vh - 230px));
  min-height: 420px;
}

.wb-side {
  display: grid;
  gap: 16px;
  min-width: 0;
}

.wb-note {
  padding: 8px 12px;
  margin: 0;
  color: var(--at-amber);
  background: var(--at-amber-soft);
  border-radius: 8px;
}

.wb-gone {
  padding: 48px 16px;
  text-align: center;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);
}

.wb-load {
  padding: 24px;
  background: var(--at-surface);
  border-radius: var(--at-radius);
}

/* 右边几张卡共用的样子 */
.wb-side :deep(.bp-card) {
  padding: 16px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);
}

.wb-side :deep(.bp-card__head) {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}

.wb-side :deep(.bp-card__title) {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  color: var(--at-ink);
}

.wb-side :deep(.bp-empty) {
  margin: 0;
  color: var(--at-muted);
}

@media (max-width: 960px) {
  .wb-body {
    grid-template-columns: minmax(0, 1fr);
  }

  .wb-chat {
    position: static;
    height: auto;
    min-height: 0;
  }

  .wb-chat :deep(.cp-list) {
    max-height: 56vh;
    min-height: 200px;
  }
}
</style>
