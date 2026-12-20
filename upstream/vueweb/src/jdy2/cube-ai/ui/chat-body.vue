<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { ElMessageBox } from 'element-plus';
import { useStudio } from '@/views/ai-studio/composables/use-studio';
import { useAiToolPicker } from '@/views/ai-studio/composables/use-ai-tool-picker';
import ActionCard from '@/views/ai-studio/modules/chat/action-card.vue';
import AiMessage from '@/views/ai-studio/modules/chat/ai-message.vue';
import Composer from '@/views/ai-studio/modules/chat/composer.vue';
import UserMessage from '@/views/ai-studio/modules/chat/user-message.vue';
import { buildThread } from '@/views/ai-studio/modules/chat/thread';
import { useStickScroll } from '@/views/ai-studio/modules/chat/use-stick-scroll';
import ProposalCard from '@/views/ai-studio/modules/proposal-card.vue';
import AskCard from './ask-card.vue';
import ContextPane from './context-pane.vue';
import FinishCard from './finish-card.vue';
import NoticeCard from './notice-card.vue';
import PlanCard from './plan-card.vue';
import { cubeAi } from './controller';
import type { FinishCheck, FinishItem } from './types';

/**
 * 悬浮窗里的对话。专家、附件、联网、模型、规则、记忆都是 AI 工作台那一套，
 * 这里只换了「拿主意」的几张卡：提问、搭建清单、搭完清单。
 */
defineOptions({ name: 'CubeAiChatBody' });

const props = defineProps<{ sessionId: number; pane: boolean }>();
const emit = defineEmits<{ closePane: []; status: [text: string] }>();

const { state } = cubeAi;

/* eslint-disable-next-line vue/no-setup-props-reactivity-loss -- 外面按 sessionId 设了 key，换会话就是换一个组件 */
const studio = useStudio(props.sessionId);
const { view, session, messages, activity, activityLabel, turn, busy, proposal, locals, canSend, viewOnly, caps } = studio;

const building = computed(() => Boolean(state.activeRun));

// ---------- 轮到用户拿主意 ----------

const failure = computed(() => {
  const last = session.value?.turn;
  return !busy.value && last?.status === 'failed' ? last.message || '中途停了' : '';
});
const showCards = computed(() => !viewOnly.value && !busy.value && !turn.revealing);
const inClarify = computed(() => session.value?.stage === 'clarify' && session.value?.phase === 'drafting');
const clarifyReady = computed(() => Boolean(view.value?.clarify?.modules?.length || view.value?.clarify?.questions?.length));
const asking = computed(() => showCards.value && inClarify.value && clarifyReady.value);
const askBroken = computed(() => showCards.value && inClarify.value && !clarifyReady.value && !failure.value);

/** 目录出来了、还没开始搭 */
const outlined = computed(
  () => (session.value?.stage === 'outline' && session.value?.phase === 'clarified') || session.value?.phase === 'outlined',
);
/** 搭完以后又说了要改什么：按改过的再列一份清单 */
const changedAfter = ref(false);
const latestChange = computed(() => messages.value.reduce((max, m) => Math.max(max, m.blueprint_id ?? 0), 0));
watch(latestChange, (now, before) => {
  if (before && now > before && !building.value && !outlined.value) changedAfter.value = true;
});
const planning = computed(
  () =>
    showCards.value &&
    !building.value &&
    !state.resumeOffer &&
    !proposal.value &&
    (state.again || changedAfter.value || (outlined.value && !state.report)),
);
/** 刷新前就搭完了、之后又说过要改的，也要重新列 */
watch(
  () => state.lastFinishedAt,
  (at) => {
    if (at && messages.value.some((m) => m.blueprint_id && Date.parse(m.created_at ?? '') > Date.parse(at))) changedAfter.value = true;
  },
);
/** 清单是空的：要的都已经在系统里了 */
const nothingLeft = computed(() => Boolean(state.plan) && !state.plan?.items.length);
watch(
  () => [planning.value, latestChange.value, view.value?.counts.forms] as const,
  ([on]) => {
    if (on) void cubeAi.loadPlan();
  },
  { immediate: true },
);

const changedWhileHeld = ref(false);
watch(latestChange, (now, before) => {
  if (before && now > before && building.value) changedWhileHeld.value = true;
});
watch(
  () => state.engine.status,
  (status) => {
    if (status === 'running') {
      changedWhileHeld.value = false;
      changedAfter.value = false;
    }
  },
);

const statusText = computed(() => {
  if (building.value) return state.engine.status === 'held' ? '已停下' : '正在搭';
  if (activity.value === 'loading') return '正在打开';
  if (busy.value) return '正在想';
  if (asking.value || planning.value) return '等你回答';
  if (state.report) return state.run?.status === 'stopped' ? '已停止' : '搭好了';
  return '';
});
watch(statusText, (text) => emit('status', text), { immediate: true });

// ---------- 消息 ----------

const formNames = computed(() => Object.fromEntries((view.value?.columns ?? []).map((c) => [c.key, c.name])));
const live = computed(() =>
  turn.status === 'idle'
    ? null
    : {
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
      },
);
const thread = computed(() =>
  buildThread({
    messages: messages.value,
    intentText: session.value?.is_blank ? '' : (session.value?.intent_text ?? ''),
    createdAt: session.value?.created_at ?? null,
    locals: locals.value,
    live: live.value,
    waiting: busy.value && activity.value !== 'loading',
    seconds: {},
    formNames: formNames.value,
    notes: [],
    actions: studio.actions.value,
    failure: failure.value,
  }).filter((item) => item.type !== 'time' && item.type !== 'note'),
);
const fallback = computed(() => `${(activityLabel.value || '正在看你的需求').replace(/…$/, '')}…`);
const proposalPlaced = computed(() => messages.value.some((m) => m.proposal_id && m.proposal_id === proposal.value?.id));

function opening() {
  const name = state.system?.name;
  if (state.columns) return `「${name}」里已经有 ${state.columns} 个栏目。想加什么直接说，你做好的我不会动。`;
  if (state.formsTotal) return `「${name}」里已经有 ${state.formsTotal} 张表单。想加什么直接说，你做好的我不会动。`;
  return `「${name}」建好了。说说你要管什么，我来搭给你看；想自己动手也行，随时可以换人。`;
}
/** 开场白是开头说的话：聊起来以后不再跟着栏目数变，不然会把 AI 刚搭的说成「你做好的」 */
const greeting = ref(opening());
watch(
  () => [state.system?.name, state.columns, state.formsTotal],
  () => {
    if (!messages.value.length && !state.activeRun) greeting.value = opening();
  },
);

const scroller = ref<HTMLElement>();
const content = ref<HTMLElement>();
const { follow, onScroll, toLatest } = useStickScroll(scroller, content);
watch([thread, asking, planning, () => state.plan, () => state.report, () => state.mode], () => void nextTick(follow), { flush: 'post' });

// ---------- 输入 ----------

const composer = ref<InstanceType<typeof Composer>>();
const model = ref('auto');
const deepThink = ref(true);
const picker = useAiToolPicker(view);
watch(
  () => caps.value?.prefs,
  (prefs, before) => {
    if (!prefs || before) return;
    model.value = prefs.model || 'auto';
    deepThink.value = prefs.deep_think;
  },
  { immediate: true },
);

const placeholder = computed(() => {
  if (viewOnly.value) return '你只有查看权限，要搭建请找企业管理员开通';
  if (busy.value) return '可以先写下一句，等这一步做完再发送';
  if (building.value) return '想改哪里直接说，我会先停手';
  if (asking.value) return '点上面的选项，或者直接打字回答';
  if (planning.value) return '想加哪张、去掉哪张，直接说';
  if (state.report || state.columns || state.formsTotal) return '还想加什么、改哪里，直接说';
  return '说说你要管什么，比如：设备报修和保养';
});
const blockedReason = computed(() => (viewOnly.value ? '你只有查看权限' : busy.value ? 'AI 还在想，想完就能发送' : '正在打开'));

function onSend(text: string) {
  cubeAi.listen();
  toLatest();
  void studio.sendMessage({
    text,
    attachmentIds: studio.draftAttachments.value.filter((a) => a.status !== 'failed').map((a) => a.id),
    model: model.value,
    deepThink: deepThink.value,
  });
  void nextTick(toLatest);
}

function onEdit(clientId: string) {
  const local = studio.discardLocal(clientId);
  if (local?.text) composer.value?.appendText(local.text);
}

function onQuote(filename: string) {
  emit('closePane');
  composer.value?.appendText(`参考附件「${filename}」，`);
}

async function onRestorePaste(id: number) {
  const text = await studio.takePastedText(id);
  if (text) composer.value?.appendText(text);
}

async function onUndo(blueprintId: number) {
  try {
    await ElMessageBox.confirm('会回到这次改动之前的样子，这之后说的改动也会一起撤回。已经搭进系统的不受影响。', '撤回这次改动？', {
      confirmButtonText: '撤回',
      cancelButtonText: '不撤回',
      type: 'warning',
    });
  } catch {
    return;
  }
  await studio.undoChange(blueprintId);
}

// ---------- 搭完以后 ----------

function onOpenItem(item: FinishItem) {
  if (item.kind === 'flow') void cubeAi.openFlow(item.columnId, item.name.replace(/的(审批流|流转)$/, ''));
  else void cubeAi.openColumn(item.columnId);
}

function onCheck(check: FinishCheck) {
  if (check.action === 'members') void cubeAi.openMembers();
  else if (check.action === 'flow') void cubeAi.openFlow(check.columnId, check.name);
  else void cubeAi.openColumn(check.columnId);
}

/** 审批流没启用就发布，员工交不上去：先带他去启用 */
async function onPublish() {
  const flow = state.report?.checks.find((c) => !c.ok && c.action === 'flow');
  if (flow) {
    try {
      await ElMessageBox.confirm(`${flow.text}。现在就发布的话，员工填了也交不上去。`, '先启用流转？', {
        confirmButtonText: '先去启用',
        cancelButtonText: '先去发布',
        distinguishCancelAndClose: true,
        type: 'warning',
      });
      onCheck(flow);
      return;
    } catch (action) {
      if (action !== 'cancel') return;
    }
  }
  const people = state.report?.checks.find((c) => !c.ok && c.action === 'members');
  if (people) {
    onCheck(people);
    cubeAi.flash('先在这里给这个系统加上能用它的人，再回来发布。', 12000);
    return;
  }
  const target = state.report?.items.find((i) => i.kind === 'form' && i.columnId);
  await cubeAi.openColumn(target?.columnId ?? null);
  cubeAi.collapse();
  cubeAi.flash('左边选一张表单，点右上角的「发布表单」，选好谁能用再确认。每张表单各发布一次。', 12000);
}

function goStudio() {
  window.open(`/ai-studio?session=${props.sessionId}`, '_blank', 'noopener');
}

function focusInput() {
  composer.value?.focus();
}

onMounted(async () => {
  await studio.bootstrap();
  await nextTick();
  toLatest();
  if (state.mode === 'window') focusInput();
  // 刷新回来，上次已经搭完的把清单再摆出来
  void cubeAi.loadLast();
});

defineExpose({ focus: focusInput });
</script>

<template>
  <ContextPane v-if="pane" :studio="studio" @close="emit('closePane')" @quote="onQuote" />

  <div v-show="!pane" class="cai-chat">
    <div ref="scroller" class="cai-msgs" role="log" aria-label="和搭建助手的对话" @scroll.passive="onScroll">
      <div ref="content" class="cai-msgs__list">
        <div v-if="studio.loadError.value" class="cai-m">
          <NoticeCard title="对话没读出来" :text="studio.loadError.value" tone="warn" :actions="[{ key: 'again', label: '再试一次', main: true }]" @act="studio.bootstrap()" />
        </div>
        <div v-else class="cai-m">{{ greeting }}</div>

        <template v-for="item in thread" :key="item.key">
          <UserMessage
            v-if="item.type === 'user'"
            :item="item"
            :busy="busy"
            @resend="studio.resend(item.clientId)"
            @edit="onEdit(item.clientId)"
            @discard="studio.discardLocal(item.clientId)"
          />
          <AiMessage
            v-else-if="item.type === 'ai'"
            :item="item"
            :busy="busy || viewOnly"
            :fallback="fallback"
            :proposal-id="proposal?.id ?? null"
            :proposal-states="studio.settledProposals.value"
            :retryable="!item.live"
            @skip="studio.skipThinking()"
            @undo="onUndo"
            @retry="studio.retryLastTurn()"
          >
            <template #proposal>
              <ProposalCard
                v-if="proposal"
                :proposal="proposal"
                :busy="busy"
                :form-names="formNames"
                @accept="studio.acceptProposal()"
                @reject="studio.rejectProposal()"
                @answer="studio.answerProposal"
              />
            </template>
            <template #actions>
              <ActionCard
                v-for="action in studio.actions.value.filter((a) => item.actionIds.includes(a.id))"
                :key="action.id"
                :action="action"
                @confirm="studio.confirmAction(action.id)"
                @reject="studio.rejectAction(action.id)"
              />
            </template>
          </AiMessage>
        </template>

        <ProposalCard
          v-if="showCards && proposal && !proposalPlaced"
          :proposal="proposal"
          :busy="busy"
          :form-names="formNames"
          @accept="studio.acceptProposal()"
          @reject="studio.rejectProposal()"
          @answer="studio.answerProposal"
        />

        <AskCard
          v-if="inClarify && clarifyReady && view"
          v-show="asking"
          :clarify="view.clarify"
          :busy="busy"
          @confirm="studio.confirmClarify"
          @adopt="studio.adoptRecommended(true)"
        />
        <NoticeCard
          v-if="askBroken"
          title="刚才没想完"
          text="你说过的话都在，重新来一次就行。"
          tone="warn"
          :actions="[{ key: 'again', label: '重新想一次', main: true }]"
          @act="studio.askAgain()"
        />

        <template v-if="planning">
          <div v-if="nothingLeft" class="cai-m">你要的都已经在系统里了，没有要再搭的。想加什么直接说。</div>
          <PlanCard
            v-else-if="state.plan"
            :plan="state.plan"
            :busy="state.acting === 'start'"
            @start="cubeAi.start"
            @change="focusInput"
            @plans="$router.push('/plan-center')"
            @studio="goStudio"
          />
          <NoticeCard
            v-else-if="state.planError"
            title="清单没算出来"
            :text="state.planError"
            tone="warn"
            :actions="[{ key: 'again', label: '再试一次', main: true }]"
            @act="cubeAi.loadPlan()"
          />
          <div v-else class="cai-m is-think">正在列搭建清单…</div>
        </template>

        <div v-if="building && state.engine.status !== 'held'" class="cai-m">开始了。你在设计器里点一下，我就停手。</div>
        <NoticeCard
          v-if="building && changedWhileHeld && !busy"
          title="听明白了"
          text="点「让 AI 继续」，我先核对一遍现在的样子，再按你刚说的接着搭。"
        />

        <FinishCard
          v-if="state.report && !building && !planning"
          :report="state.report"
          :stopped="state.run?.status === 'stopped'"
          :busy="state.acting"
          @open="onOpenItem"
          @go="onCheck"
          @publish="onPublish"
          @retry="cubeAi.again()"
        />
        <NoticeCard
          v-else-if="state.reportError && state.run && !building && !planning"
          title="搭完了，清单没读出来"
          :text="state.reportError"
          tone="warn"
          :actions="[{ key: 'again', label: '再读一次', main: true }]"
          @act="cubeAi.loadReport(state.run.id)"
        />
      </div>
    </div>

    <slot />

    <Composer
      v-if="session"
      ref="composer"
      v-model:model="model"
      v-model:deep-think="deepThink"
      class="cai-composer"
      :session-id="session.id"
      :placeholder="placeholder"
      :can-send="canSend"
      :blocked-reason="blockedReason"
      :stoppable="false"
      :attachments="studio.draftAttachments.value"
      :uploads="studio.uploads.value"
      :attachment-rules="studio.attachmentRules.value"
      :models="caps?.models ?? []"
      selection-label=""
      :tools-enabled="false"
      :tools="picker.tools.value"
      :forms="[]"
      selection-form-key=""
      :save-pasted="studio.addPastedText"
      @send="onSend"
      @files="studio.addFiles"
      @remove-attachment="studio.removeAttachment"
      @retry-attachment="studio.retryAttachment"
      @restore-paste="onRestorePaste"
      @remove-upload="studio.dropUpload"
      @retry-upload="studio.retryUpload"
    />
  </div>
</template>
