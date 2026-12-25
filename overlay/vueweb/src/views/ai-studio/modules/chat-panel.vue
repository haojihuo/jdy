<script setup lang="ts">
import { computed, h, nextTick, onMounted, ref, watch } from 'vue';
import { ElButton, ElIcon, ElMessageBox, ElSwitch } from 'element-plus';
import { ArrowDown, UploadFilled } from '@element-plus/icons-vue';
import type { AiStudioExtSuggestItem, AiStudioReviewItem } from '@/service/api/ai-studio';
import type { AiTool } from '@/service/api/ai-tools';
import { type ToolPickChip, composeBindInstruction, useAiToolPicker } from '../composables/use-ai-tool-picker';
import type { SwarmProgress } from '../composables/use-swarm';
import type { StudioApi } from '../composables/use-studio';
import { useTechDetails } from '../composables/use-tech-details';
import ActionCard from './chat/action-card.vue';
import AiMessage from './chat/ai-message.vue';
import CardShell from './chat/card-shell.vue';
import Composer from './chat/composer.vue';
import ExtSuggestCard from './chat/ext-suggest-card.vue';
import PlanNotes from './chat/plan-notes.vue';
import PublishCard from './chat/publish-card.vue';
import ReviewCard from './chat/review-card.vue';
import { openGap } from './chat/capability/mention-store';
import SettledLine from './chat/settled-line.vue';
import UserMessage from './chat/user-message.vue';
import { THIRD_PARTY_NOTICE } from './chat/composer-rules';
import { type NoteItem, buildThread } from './chat/thread';
import { useStickScroll } from './chat/use-stick-scroll';
import LaterList from './later-list.vue';
import OutlineScale from './outline-scale.vue';
import { addLaterText, estimateShort, estimateText } from './outline-extra';
import ClarifyCard from './clarify-card.vue';
import GenerationProgress from './generation-progress.vue';
import ProposalCard from './proposal-card.vue';
import PlanPreviewDialog from './plan-preview/plan-preview-dialog.vue';
import { PLAN_PLACEHOLDER, planAuditOf, refinePlaceholder } from './plan-preview/plan-model';

/**
 * 对话区。
 *
 * 只有两种东西：我说的靠右，AI 回的靠左，按先后排下来。要用户拿主意的卡（需求、目录、方案、确认执行）
 * 跟在提出它的那条 AI 消息后面，处理完收成一行。状态、思考、进度都收进那条 AI 消息里，不单独成块。
 */
defineOptions({ name: 'AiStudioChatPanel' });

const props = withDefaults(
  defineProps<{
    /** useStudio() 的返回值 */
    studio: StudioApi;
    /** 标题栏的字；空串就不画标题栏 */
    title?: string;
    /** 画布选区的人话，空串 = 没选中东西 */
    selectionLabel?: string;
    selectionFormKey?: string;
    /** 栏目 key → 栏目名 */
    formNames?: Record<string, string>;
    /** 右边蜂群看板画到哪了；进度条跟着它走 */
    swarmProgress?: SwarmProgress | null;
  }>(),
  { title: '对话', selectionLabel: '', selectionFormKey: '', formNames: () => ({}), swarmProgress: null },
);
/** 「看技术细节」：AI 原话、改动的技术说法、方案的操作清单（product/41 第 6 节）；工作台和悬浮窗共用 */
const { on: techDetails } = useTechDetails();

const emit = defineEmits<{
  /** 想看专家分工：请打开悬浮球对应那一页 */
  openDock: [tab: 'experts'];
  /** 点了发布 / 继续发布：要不要带演示数据由外面那个确认框问 */
  publish: [];
  /** 检查建议里点「去看看」 */
  place: [place: AiStudioReviewItem['places'][number], rule: string];
  /** E4：输入框「/」菜单里要工作台做的事 */
  act: [action: { type: string; [key: string]: unknown }];
}>();

/* eslint-disable-next-line vue/no-setup-props-reactivity-loss -- 整页只有一个 studio，不会换 */
const { studio } = props;
const {
  view,
  session,
  messages,
  activity,
  activityLabel,
  pipelineProgress,
  turn,
  busy,
  expert,
  proposal,
  locals,
  canSend,
  viewOnly,
  caps,
  draftAttachments,
  attachmentRules,
  uploads,
  actions,
  settledProposals,
  editModeInfo,
  editModeValue,
  editModeSwitching,
  planSummary,
  planView,
  planPreview,
  refineTarget,
} = studio;

// ---------- 现在等用户拿什么主意 ----------

const clarifyStage = computed(() => session.value?.stage === 'clarify' && session.value?.phase === 'drafting');
const clarifyReady = computed(() => {
  const clarify = view.value?.clarify;
  return Boolean(clarify && (clarify.modules?.length || clarify.questions?.length));
});
const awaitingClarify = computed(() => clarifyStage.value && clarifyReady.value);
const outlineStep = computed(() => session.value?.stage === 'outline' && session.value?.phase === 'clarified');
/** 目录里一张表单都没有（规划目录那一步挂了，会话 63）：不出「确认目录」卡，让他重新规划 */
const awaitingOutline = computed(() => outlineStep.value && (view.value?.counts.forms ?? 0) > 0);
const outlineMissing = computed(() => outlineStep.value && !!view.value && (view.value.counts?.forms ?? 0) === 0);
/**
 * 目录确认过、却没开始做（多半是点数不够被拦下来了）：没有这张卡，充完值回来界面上一个能点的都没有。
 * 流水线自己失败的那种，失败消息下面已经有「再试一次」。
 */
const paused = computed(() => {
  const last = session.value?.turn;
  return session.value?.phase === 'outlined' && !(last?.status === 'failed' && last.kind === 'pipeline');
});
/** 用户自己按停的：不是哪里坏了，给一个接着做的按钮 */
const stopped = studio.stopped;
const needsFix = computed(() => session.value?.phase === 'needs_fix' && !stopped.value);

const failure = computed(() => {
  const last = session.value?.turn;
  if (busy.value || last?.status !== 'failed') return '';
  return last.message || '中途停了';
});
const clarifyMissing = computed(() => clarifyStage.value && !clarifyReady.value && !failure.value);

/** 卡片只在轮到用户时出现：AI 在干活、思考还没放完时都不摆 */
const showCards = computed(() => !viewOnly.value && !busy.value && !turn.revealing);

const fixList = computed(() => {
  const errors = (view.value?.precheck?.issues ?? []).filter((i) => i.level === 'error').map((i) => i.message);
  const missing = Object.keys(view.value?.field_failures ?? {}).map(
    (key) => `「${props.formNames[key] ?? '有一张表单'}」还没有字段`,
  );
  return [...errors, ...missing];
});

/** 已经确认过的，收成一行 */
const notes = computed<Array<Pick<NoteItem, 'kind' | 'text' | 'details'>>>(() => {
  const stage = session.value?.stage;
  const clarify = view.value?.clarify;
  if (!stage || stage === 'intent' || stage === 'clarify') return [];

  const out: Array<Pick<NoteItem, 'kind' | 'text' | 'details'>> = [];
  if (clarify && clarifyReady.value) {
    const picked = new Set(clarify.selected_module_keys);
    const modules = clarify.modules.filter((m) => picked.has(m.key)).map((m) => m.name);
    const answered = clarify.questions
      .map((q) => {
        const said = (clarify.answers[q.key] ?? []).map((v) =>
          v.startsWith('custom:') ? v.slice(7) : (q.options.find((o) => o.key === v)?.label ?? ''),
        );
        return said.filter(Boolean).length ? `${q.title}：${said.filter(Boolean).join('、')}` : '';
      })
      .filter(Boolean);
    out.push({
      kind: 'clarify',
      text: modules.length ? `已确认需求，共 ${modules.length} 个模块` : '已确认需求',
      details: [...(modules.length ? [`模块：${modules.join('、')}`] : []), ...answered],
    });
  }
  if (stage !== 'outline') out.push({ kind: 'outline', text: '已确认目录，开始生成', details: [] });
  return out;
});

// ---------- 消息 ----------

/** 打开页面期间量到的思考用时；落库的消息里没有 */
const seconds = ref<Record<string, number>>({});

const live = computed(() => {
  if (turn.status === 'idle') return null;
  return {
    turnId: turn.id,
    startedAt: turn.startedAt,
    baselineId: turn.baselineId,
    thinking: turn.reveal,
    thinkingBusy: turn.revealing,
    seconds: turn.thinkingSeconds,
    lines: turn.statusLines,
    agents: turn.agents,
    says: turn.says,
    actionIds: turn.actionIds,
    error: turn.status === 'failed' ? (turn.message ?? '') : '',
  };
});

// FX112：输入区的模型 / 深度思考开关要在 thread 之前声明——thread 里读 deepThink，
// 下面 watch(thread) 建立时会立刻算一次，声明在后面就会 TDZ 报错（打开任何会话都弹「页面出现异常」）。
const model = ref('auto');
const deepThink = ref(true);

const thread = computed(() =>
  buildThread({
    messages: messages.value,
    intentText: session.value?.is_blank ? '' : (session.value?.intent_text ?? ''),
    createdAt: session.value?.created_at ?? null,
    locals: locals.value,
    live: live.value,
    waiting: busy.value && activity.value !== 'loading',
    seconds: seconds.value,
    formNames: props.formNames,
    notes: notes.value,
    actions: actions.value,
    failure: failure.value,
    liveDeep: deepThink.value && session.value?.stage !== 'outline',
  }),
);

const liveItem = computed(() => {
  const item = thread.value.find((i) => i.type === 'ai' && i.live);
  return item?.type === 'ai' ? item : null;
});
watch(
  () => [liveItem.value?.key, liveItem.value?.seconds] as const,
  ([key, value]) => {
    // 必须先比一次：这里一写，对话列表就重算，重算又会走到这里；值没变还写就成了死循环，整页卡死
    if (key && value && seconds.value[key] !== value) seconds.value = { ...seconds.value, [key]: value };
  },
);

const fallback = computed(() =>
  activity.value === 'thinking' || !activityLabel.value ? '正在分析…' : `${activityLabel.value.replace(/…$/, '')}…`,
);

/** 方案的文字有没有一条消息在说；没有就把方案卡放在最后 */
const proposalPlaced = computed(() =>
  messages.value.some((m) => m.proposal_id && m.proposal_id === proposal.value?.id),
);
const proposalStates = computed<Record<number, string>>(() => {
  const states: Record<number, string> = {};
  const ids = messages.value.map((m) => m.proposal_id).filter((id): id is number => Boolean(id));
  ids.slice(0, -1).forEach((id) => {
    states[id] = 'superseded';
  });
  return { ...states, ...settledProposals.value };
});

/** 消息 id → 改法小字、和原型对账（计划模式） */
const messageMeta = computed(() => {
  const out: Record<number, { mode: string | null; audit: ReturnType<typeof planAuditOf> }> = {};
  messages.value.forEach((m) => {
    const audit = planAuditOf(m.payload);
    if (m.edit_mode || audit) out[m.id] = { mode: m.edit_mode ?? null, audit };
  });
  return out;
});

/** 对话里最近一条说发布的回答；按钮只摆在它下面 */
const publishSayId = computed(
  () => [...messages.value].reverse().find((m) => m.role !== 'user' && m.payload?.card === 'publish')?.id ?? null,
);
const publishFacts = computed(() => (viewOnly.value ? null : (session.value?.publish_facts ?? null)));
/** 剩下的错都能先不建时，服务端才给这个按钮 */
const skipAction = computed(() => publishFacts.value?.actions?.find((a) => a.key === 'publish_skip') ?? null);

function onPublishAct(key: string) {
  toLatest();
  if (key === 'sync') void studio.sync();
  else if (key === 'fix') void studio.autofix();
  else if (key === 'publish_skip') void onPublishSkip();
  else emit('publish');
}

/** 有问题的先不建：每一条都列出来给人看过，点了才拿掉，再走平常那个发布确认框 */
async function onPublishSkip() {
  const items = publishFacts.value?.skippable ?? [];
  const ok = await ElMessageBox.confirm(
    h('div', [
      h('p', { style: 'margin:0 0 6px' }, '下面这几样有问题，先不建，其余照常发布：'),
      h('ul', { style: 'margin:0;padding-left:18px;max-height:40vh;overflow:auto' }, items.map((i) => h('li', { key: i.name + i.reason }, `${i.name}：${i.reason}`))),
      h('p', { style: 'margin:8px 0 0;color:var(--el-text-color-secondary)' }, '不扣点。以后可以在检查建议里一样一样补上，不用重做。'),
    ]),
    '有问题的先不建',
    { confirmButtonText: '先不建，去发布', cancelButtonText: '再看看' },
  ).then(() => true, () => false);
  if (ok && (await studio.skipBroken())) emit('publish');
}

/** 有步骤没有审批人：三个办法摆到输入框上面；点过「先不管」的，这几步没变就不再冒出来 */
watch(
  () => JSON.stringify(viewOnly.value ? [] : (publishFacts.value?.approver_steps ?? [])),
  (now) => {
    if (session.value) openGap(session.value.id, JSON.parse(now));
  },
  { immediate: true },
);

/** 检查建议：没发布的先展开给人看，在用的系统收着，不打扰 */
const review = computed(() => (viewOnly.value || busy.value ? null : (session.value?.review ?? null)));
/** 可以加的扩展：只问，点了才加 */
const extSuggest = computed(() => (viewOnly.value || busy.value ? null : (session.value?.ext_suggest ?? null)));

async function onExtAccept(item: AiStudioExtSuggestItem) {
  const done = await studio.acceptExt(item.key);
  if (done?.next === 'trial') emit('act', { type: 'ext_build', key: item.key, template: done.template_key ?? item.template, form: item.form_name, name: item.name });
  else if (done) toLatest();
}

const reviewToggled = ref<boolean | null>(null);
const reviewOpen = computed(() => reviewToggled.value ?? session.value?.phase !== 'published');

async function onReviewFix(item: AiStudioReviewItem) {
  const lines = item.fix?.preview ?? [];
  const ok = await ElMessageBox.confirm(
    h('div', [
      h('ul', { style: 'margin:0;padding-left:18px' }, lines.slice(0, 8).map((t) => h('li', { key: t }, t))),
      lines.length > 8 ? h('p', `还有 ${lines.length - 8} 处同样的改动`) : null,
      h('p', { style: 'margin:8px 0 0;color:var(--el-text-color-secondary)' }, session.value?.phase === 'published'
        ? '不扣点，改完可以撤回。正在用的系统要再点「同步到系统」才会变。'
        : '不扣点，改完可以撤回。'),
    ]),
    '这样改',
    { confirmButtonText: '改吧', cancelButtonText: '先不改' },
  ).then(() => true, () => false);
  if (!ok) return;
  toLatest();
  await studio.fixReview(item.keys);
}

function actionsOf(ids: number[]) {
  return actions.value.filter((a) => ids.includes(a.id));
}

// ---------- 进度 ----------

const pipelineLive = computed(
  () => turn.status !== 'idle' && turn.kind === 'pipeline' && Boolean(pipelineProgress.value),
);
/** 后端做完了，右边的看板还在补画：进度条单独留在最后，画完才撤 */
const swarmTail = computed(() => Boolean(props.swarmProgress) && !pipelineLive.value);
const stoppable = computed(() => activity.value === 'running' && !studio.stopping.value);

// ---------- 滚动 ----------

const scroller = ref<HTMLElement>();
const content = ref<HTMLElement>();
const { stick, follow, onScroll, toLatest } = useStickScroll(scroller, content);
watch(thread, follow, { flush: 'post' });

// ---------- 输入 ----------

const composer = ref<InstanceType<typeof Composer>>();
const picker = useAiToolPicker(view);
const toolsEnabled = computed(() => caps.value?.ai_tools?.available === true && studio.canModify.value);

watch(
  () => caps.value?.prefs,
  (prefs, before) => {
    // 只在第一次拿到时带出上次的选择，之后听用户的
    if (!prefs || before) return;
    model.value = prefs.model || 'auto';
    deepThink.value = prefs.deep_think;
  },
  { immediate: true },
);

const archived = computed(() => session.value?.phase === 'archived' || viewOnly.value);
const archivedReason = computed(() => (viewOnly.value ? '你只有查看权限，不能修改' : '这个系统已归档'));
const isEmpty = computed(() => !thread.value.length && activity.value !== 'loading');
const placeholder = computed(() => {
  if (archived.value) return viewOnly.value ? '你只有查看权限，要修改请找企业管理员开通' : '这个系统已归档，不能再改了';
  if (busy.value) return '可以先写下一句，等这一步做完再发送';
  if (isEmpty.value) return '说说你想管什么，也可以直接传表格、文档或截图';
  if (proposal.value && refineTarget.value) return refinePlaceholder(refineTarget.value.name);
  if (proposal.value && planSummary.value) return '对方案有什么意见，直接说，可以点名是哪张单据';
  if (proposal.value) return '对方案有什么意见，直接说';
  if (props.selectionLabel) return `说说${props.selectionLabel}要怎么改`;
  if (awaitingClarify.value) return '还有要补充的，也可以直接说';
  if (editModeInfo.value?.applicable && editModeValue.value === 'plan') return PLAN_PLACEHOLDER;
  return '想改哪里、想加什么，直接说';
});
const blockedReason = computed(() =>
  archived.value ? archivedReason.value : busy.value ? 'AI 还在处理，做完就能发送' : '正在载入',
);

function onSend(text: string, tool: ToolPickChip | null) {
  const formName = tool ? (picker.forms.value.find((f) => f.key === tool.formKey)?.name ?? '') : '';
  toLatest();
  // 在原型某张单据页签里点了「我还要改」：这句话走 refine，带上是哪张单（句子由服务端拼）
  const target = refineTarget.value;
  if (target && proposal.value && planSummary.value && !tool && text && !draftAttachments.value.length) {
    studio
      .refinePlan(text, target.formKey)
      .then((ok) => {
        if (!ok) composer.value?.appendText(text);
      })
      .catch(() => composer.value?.appendText(text));
    nextTick(toLatest);
    return;
  }
  refineTarget.value = null;
  void studio.sendMessage({
    text: tool ? composeBindInstruction(tool, formName, text) : text,
    // 没读出来的留在输入框里，让他重试或移除，别发一个空的过去
    attachmentIds: draftAttachments.value.filter((a) => a.status !== 'failed').map((a) => a.id),
    model: model.value,
    deepThink: deepThink.value,
  });
  void nextTick(toLatest);
}

/** 对话最后一条是 AI 回答时它的 key：「可以 / 不对」只跟着它 */
const latestAiKey = computed(() => {
  const last = thread.value[thread.value.length - 1];
  return last && last.type === 'ai' ? last.key : '';
});

/** 点「可以 / 不对」：等于他自己打了这两个字发出去，不带附件 */
async function onQuickReply(text: string) {
  if (busy.value || viewOnly.value) return;
  toLatest();
  const sending = studio.sendMessage({ text, model: model.value, deepThink: deepThink.value });
  await nextTick(toLatest);
  await sending;
}

/** 没发出去的话放回输入框改；附件自己会回到输入框里 */
function onEdit(clientId: string) {
  const local = studio.discardLocal(clientId);
  if (local?.text) composer.value?.appendText(local.text);
}

/** E4：名字对应到哪位同事选好了，换成 @ 放回输入框，看一眼再发 */
function onSettle(clientId: string, text: string) {
  studio.discardLocal(clientId);
  composer.value?.appendText(text);
}

async function onRestorePaste(id: number) {
  const text = await studio.takePastedText(id);
  if (text) composer.value?.appendText(text);
}

async function onUndo(blueprintId: number) {
  try {
    await ElMessageBox.confirm('会回到这次改动之前的样子，这之后做的改动也会一起撤回。', '撤回这次改动？', {
      confirmButtonText: '撤回',
      cancelButtonText: '不撤回',
      type: 'warning',
    });
  } catch {
    return;
  }
  await studio.undoChange(blueprintId);
  void nextTick(toLatest);
}

// ---------- 计划模式：我还要改 ----------

/** 方案卡上点「我还要改」：不针对哪张单，焦点回输入框 */
function onCardRefine() {
  refineTarget.value = null;
  composer.value?.focus();
}

/** 原型里点「我还要改」：关弹窗；在某张单据页签里点的，输入框提示变成那张单 */
function onDialogRefine(formKey: string) {
  studio.startRefine(formKey);
  composer.value?.focus();
}

// ---------- 整个对话区都能拖文件进来 ----------

const dragging = ref(false);
/** 在子元素之间移动时 enter / leave 成对乱跳，数着来才不闪 */
let depth = 0;

function hasFiles(e: DragEvent) {
  return Array.from(e.dataTransfer?.types ?? []).includes('Files');
}

function onDragEnter(e: DragEvent) {
  if (!hasFiles(e)) return;
  e.preventDefault();
  depth += 1;
  dragging.value = true;
}

function onDragOver(e: DragEvent) {
  if (!hasFiles(e)) return;
  e.preventDefault();
  if (e.dataTransfer) e.dataTransfer.dropEffect = attachmentRules.value.enabled && !archived.value ? 'copy' : 'none';
}

function onDragLeave(e: DragEvent) {
  if (!hasFiles(e)) return;
  depth = Math.max(0, depth - 1);
  if (depth === 0) dragging.value = false;
}

function onDrop(e: DragEvent) {
  if (!hasFiles(e)) return;
  e.preventDefault();
  depth = 0;
  dragging.value = false;
  if (!archived.value) void studio.addFiles(Array.from(e.dataTransfer?.files ?? []));
}

// ---------- 给外面用的 ----------

/** 填进输入框，不发送；已有内容时先问 */
async function setDraft(text: string): Promise<boolean> {
  if (composer.value?.hasText()) {
    try {
      await ElMessageBox.confirm('输入框里已经写了内容，要换成这一段吗？', '替换输入框内容', {
        confirmButtonText: '替换',
        cancelButtonText: '保留原来的',
        type: 'info',
      });
    } catch {
      return false;
    }
  }
  composer.value?.setText(text);
  return true;
}

/** 接在已有内容后面（换行），不问、不发送 */
function appendDraft(text: string) {
  composer.value?.appendText(text);
}

defineExpose({
  setDraft,
  appendDraft,
  focus: () => composer.value?.focus(),
  addFiles: (files: File[]) => studio.addFiles(files),
  pickTool: async (tool: AiTool, formKey?: string) => {
    await picker.load();
    composer.value?.pickTool(tool, formKey);
  },
});

onMounted(() => void nextTick(toLatest));
</script>

<template>
  <div
    class="chat"
    @dragenter="onDragEnter"
    @dragover="onDragOver"
    @dragleave="onDragLeave"
    @drop="onDrop"
  >
    <header v-if="title" class="chat__title">
      <span>{{ title }}</span>
      <label class="chat__tech" title="打开后显示 AI 的原话、字段类型、审批节点和操作清单">
        <ElSwitch v-model="techDetails" size="small" aria-label="看技术细节" />
        <span>看技术细节</span>
      </label>
    </header>

    <div class="chat__view">
      <div ref="scroller" class="chat__scroller" @scroll.passive="onScroll">
        <div ref="content" class="chat__list" role="log" aria-label="对话">
          <div v-if="isEmpty" class="chat__empty">
            <div class="chat__empty-title">想管什么，直接说</div>
            <p>像跟同事交代工作一样说就行。手上有现成的表格、制度或截图，拖进来我会照着建。</p>
          </div>

          <template v-for="item in thread" :key="item.key">
            <div v-if="item.type === 'time'" class="chat__time">{{ item.text }}</div>

            <UserMessage
              v-else-if="item.type === 'user'"
              :item="item"
              :busy="busy"
              @resend="studio.resend(item.clientId)"
              @edit="onEdit(item.clientId)"
              @settle="onSettle(item.clientId, $event)"
              @discard="studio.discardLocal(item.clientId)"
            />

            <SettledLine v-else-if="item.type === 'note'" class="chat__note" :text="item.text" :details="item.details" />

            <AiMessage
              v-else
              :item="item"
              :busy="busy || viewOnly"
              :fallback="fallback"
              :proposal-id="proposal?.id ?? null"
              :proposal-states="proposalStates"
              :hide-process="item.live && pipelineLive"
              :retryable="!item.live"
              :latest="item.key === latestAiKey"
              :meta="messageMeta"
              :publish-say-id="publishSayId"
              @reply="onQuickReply"
              @skip="studio.skipThinking()"
              @undo="onUndo"
              @retry="studio.retryLastTurn()"
              @experts="emit('openDock', 'experts')"
            >
              <template #proposal>
                <ProposalCard
                  v-if="proposal"
                  :proposal="proposal"
                  :busy="busy"
                  :form-names="formNames"
                  plan-mode
                  @accept="studio.acceptProposal()"
                  @reject="studio.rejectProposal()"
                  @answer="studio.answerProposal"
                  @preview="(tab) => studio.openPlanPreview(tab)"
                  @refine="onCardRefine"
                  @resolve="studio.resolvePlanItem"
                />
              </template>
              <template #publish>
                <PublishCard v-if="publishFacts" :facts="publishFacts" :busy="busy" @act="onPublishAct" />
              </template>
              <template #actions>
                <ActionCard
                  v-for="action in actionsOf(item.actionIds)"
                  :key="action.id"
                  :action="action"
                  @confirm="studio.confirmAction(action.id)"
                  @reject="studio.rejectAction(action.id)"
                />
              </template>
              <template #after>
                <GenerationProgress
                  v-if="item.live && pipelineLive"
                  :progress="pipelineProgress ?? null"
                  :shown="swarmProgress"
                />
              </template>
            </AiMessage>
          </template>

          <div v-if="swarmTail" class="chat__cards">
            <GenerationProgress
              :progress="pipelineProgress ?? null"
              :shown="swarmProgress"
            />
          </div>

          <!-- 轮到用户拿主意。用 v-show：确认失败退回来时，他勾好的答案还在 -->
          <div v-if="awaitingClarify && view && session" v-show="showCards" class="chat__cards" data-ask>
            <ClarifyCard
              :clarify="view.clarify"
              :rounds="session.clarify"
              :has-expert="(expert?.id ?? null) !== null"
              :busy="busy"
              @confirm="studio.confirmClarify"
              @adopt="studio.adoptRecommended(true)"
              @ask-again="studio.askAgain()"
            />
          </div>

          <div v-if="showCards && (clarifyMissing || outlineMissing || awaitingOutline || paused || stopped || needsFix || (proposal && !proposalPlaced))" class="chat__cards" data-ask>
            <ProposalCard
              v-if="proposal && !proposalPlaced"
              :proposal="proposal"
              :busy="busy"
              :form-names="formNames"
              plan-mode
              @accept="studio.acceptProposal()"
              @reject="studio.rejectProposal()"
              @answer="studio.answerProposal"
              @preview="(tab) => studio.openPlanPreview(tab)"
              @refine="onCardRefine"
              @resolve="studio.resolvePlanItem"
            />

            <CardShell v-if="clarifyMissing" title="需求还没分析完" tone="warning">
              上一轮停在半路，没有留下可以确认的内容。重新来一次就行，你说过的话都在。
              <template #footer>
                <ElButton size="small" type="primary" @click="studio.askAgain()">重新分析</ElButton>
              </template>
            </CardShell>

            <CardShell v-if="outlineMissing" title="目录还没规划出来" tone="warning">
              上一次规划目录没成功，现在目录是空的，不能确认。点一下重新规划，你选过的答案都还在。
              <template #footer>
                <ElButton size="small" type="primary" @click="studio.runOutline()">重新规划目录</ElButton>
              </template>
            </CardShell>

            <CardShell
              v-if="awaitingOutline"
              title="确认目录"
              :meta="`${view?.counts.forms ?? 0} 张表单，其中 ${view?.counts.flow_forms ?? 0} 张要审批`"
            >
              右边是打算建的表单。要增减或改名，直接在下面说；没问题就开始生成。
              <OutlineScale :scale="view?.scale" :busy="busy" @choose="(size) => studio.replanOutline(size)" />
              <LaterList class="chat__later" :later="view?.later" @add="(name) => appendDraft(addLaterText(name))" />
              <p v-if="estimateText(view?.estimate)" class="chat__estimate">{{ estimateText(view?.estimate) }}</p>
              <PlanNotes :notes="view?.plan_notes" />
              <p v-if="estimateShort(view?.estimate)" class="chat__short">
                剩余点数可能不够做完，可以换成精简版、先减几张表单，或去费用中心升级套餐
              </p>
              <template #footer>
                <ElButton size="small" type="primary" @click="studio.confirmOutline()">确认，开始生成</ElButton>
              </template>
            </CardShell>

            <CardShell v-if="paused" title="表单还没开始做">
              目录已经确认好了，点一下接着往下做。
              <p v-if="estimateText(view?.estimate)" class="chat__estimate">{{ estimateText(view?.estimate) }}</p>
              <PlanNotes :notes="view?.plan_notes" />
              <template #footer>
                <ElButton size="small" type="primary" @click="studio.runPipeline()">开始生成</ElButton>
              </template>
            </CardShell>

            <CardShell v-if="stopped" title="已经停下了">
              做好的都留着。点一下接着往下做，也可以先说要改什么。
              <template #footer>
                <ElButton size="small" type="primary" @click="studio.runPipeline()">接着生成</ElButton>
              </template>
            </CardShell>

            <CardShell v-if="needsFix" title="有几处没生成好" tone="warning">
              <ul class="chat__fix">
                <li v-for="(text, i) in fixList.slice(0, 5)" :key="i">{{ text }}</li>
                <li v-if="fixList.length > 5">还有 {{ fixList.length - 5 }} 处</li>
              </ul>
              <p class="chat__estimate">目录里标红的栏目就是要改的，点红色数字能直接跳过去。</p>
              <template #footer>
                <ElButton size="small" type="primary" @click="studio.autofix()">让 AI 修一遍</ElButton>
                <ElButton v-if="skipAction" size="small" @click="onPublishSkip()">{{ skipAction.label }}</ElButton>
              </template>
            </CardShell>
          </div>

          <div v-if="extSuggest" class="chat__cards">
            <ExtSuggestCard :suggest="extSuggest" :busy="busy" @accept="onExtAccept" @dismiss="(item) => studio.dismissExt(item.key)" />
          </div>

          <div v-if="review && (review.total || review.dismissed)" class="chat__cards">
            <ReviewCard
              :review="review"
              :busy="busy"
              :open="reviewOpen"
              @toggle="reviewToggled = !reviewOpen"
              @jump="(place, rule) => emit('place', place, rule)"
              @fix="onReviewFix"
              @ask="appendDraft"
              @dismiss="studio.dismissReview"
              @restore="studio.restoreReview()"
            />
          </div>
        </div>
      </div>

      <button v-if="!stick" type="button" class="chat__latest" @click="toLatest">
        <ElIcon :size="14"><ArrowDown /></ElIcon>
        回到最新
      </button>
    </div>

    <Composer
      v-if="session"
      ref="composer"
      v-model:model="model"
      v-model:deep-think="deepThink"
      :session-id="session.id"
      :placeholder="placeholder"
      :can-send="canSend"
      :blocked-reason="blockedReason"
      :stoppable="stoppable"
      :attachments="draftAttachments"
      :uploads="uploads"
      :attachment-rules="attachmentRules"
      :models="caps?.models ?? []"
      :selection-label="selectionLabel"
      :tools-enabled="toolsEnabled"
      :tools="picker.tools.value"
      :forms="picker.forms.value"
      :selection-form-key="selectionFormKey"
      :save-pasted="studio.addPastedText"
      :edit-mode="editModeInfo"
      :mode-value="editModeValue"
      :mode-busy="editModeSwitching !== null"
      @switch-mode="studio.setEditMode"
      @send="onSend"
      @act="emit('act', $event)"
      @stop="studio.stop()"
      @files="studio.addFiles"
      @unselect="studio.clearSelection()"
      @need-tools="picker.load()"
      @remove-attachment="studio.removeAttachment"
      @retry-attachment="studio.retryAttachment"
      @restore-paste="onRestorePaste"
      @remove-upload="studio.dropUpload"
      @retry-upload="studio.retryUpload"
    />

    <PlanPreviewDialog
      :open="planView.open"
      :preview="planPreview"
      :loading="planView.loading"
      :error="planView.error"
      :busy="busy || viewOnly"
      :tech="techDetails"
      :tab="planView.tab"
      @update:tab="(tab) => (planView.tab = tab)"
      @close="studio.closePlanPreview()"
      @accept="studio.acceptProposal()"
      @reject="studio.rejectProposal()"
      @refine="onDialogRefine"
      @resolve="studio.resolvePlanItem"
      @regenerate="studio.regeneratePlan()"
      @retry="proposal && studio.loadPlanPreview(proposal.id)"
    />

    <div v-if="dragging" class="chat__drop">
      <template v-if="attachmentRules.enabled && !archived">
        <ElIcon :size="36"><UploadFilled /></ElIcon>
        <b>松开就上传</b>
        <span>支持 {{ attachmentRules.ext.join('、') }}，单个不超过 {{ attachmentRules.maxMb }} MB</span>
        <span>{{ THIRD_PARTY_NOTICE }}</span>
      </template>
      <b v-else>{{ archived ? `${archivedReason}，不能再传附件` : attachmentRules.reason }}</b>
    </div>
  </div>
</template>

<style scoped lang="scss">
.chat {
  position: relative;
  display: flex;
  overflow: hidden;
  flex-direction: column;
  background: var(--ai-chat-bg, var(--el-bg-color));
}

.chat__tech {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 400;
  color: var(--el-text-color-secondary);
  cursor: pointer;
}

.chat__title {
  display: flex;
  justify-content: space-between;
  height: 40px;
  flex-shrink: 0;
  align-items: center;
  padding: 0 16px;
  border-bottom: 1px solid var(--ai-line, var(--el-border-color-lighter));
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.chat__view {
  position: relative;
  min-height: 0;
  flex: 1;
}

.chat__scroller {
  height: 100%;
  overflow-y: auto;
  scrollbar-width: thin;
}

.chat__list {
  display: flex;
  max-width: 820px;
  min-height: 100%;
  box-sizing: border-box;
  flex-direction: column;
  gap: 20px;
  margin: 0 auto;
  padding: 18px 14px 20px;
}

.chat__empty {
  margin: auto;
  max-width: 300px;
  text-align: center;

  p {
    margin: 8px 0 0;
    font-size: 13px;
    line-height: 1.7;
    color: var(--el-text-color-secondary);
  }
}

.chat__empty-title {
  font-size: 18px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.chat__later {
  margin-top: 8px;
}

.chat__estimate,
.chat__short {
  margin: 8px 0 0;
  color: var(--el-text-color-secondary);
}

.chat__short {
  padding: 6px 10px;
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning-dark-2);
}

.chat__time {
  margin-bottom: -8px;
  font-size: 12px;
  text-align: center;
  color: var(--el-text-color-placeholder);
}

/* 和 AI 消息的正文对齐：头像 26 + 间距 10 */
.chat__note,
.chat__cards {
  margin-left: 36px;
}

.chat__note {
  margin-top: -8px;
}

.chat__cards {
  display: flex;
  flex-direction: column;
  gap: 12px;
  margin-top: -8px;
}

.chat__fix {
  margin: 0;
  padding-left: 18px;
  list-style: disc;
}

.chat__latest {
  position: absolute;
  bottom: 12px;
  left: 50%;
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 6px 14px;
  border: 1px solid var(--el-border-color);
  border-radius: 16px;
  background: var(--el-bg-color-overlay);
  box-shadow: var(--el-box-shadow-light);
  color: var(--el-text-color-primary);
  font-size: 13px;
  transform: translateX(-50%);
  cursor: pointer;

  &:hover {
    color: var(--el-color-primary);
  }
}

.chat__drop {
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
    font-size: 16px;
    color: var(--el-text-color-primary);
  }

  .el-icon {
    color: var(--el-color-primary);
  }
}
</style>
