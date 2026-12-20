<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import ChatBody from './chat-body.vue';
import NoticeCard from './notice-card.vue';
import { cubeAi } from './controller';
import type { NoticeAction } from './types';

/** 对话窗的外框：标题、现在的情况、能做什么。对话本身在 chat-body.vue */
defineOptions({ name: 'CubeAiWindow' });

const { state } = cubeAi;
const pane = ref(false);
const bodyStatus = ref('');
const bodyRef = ref<InstanceType<typeof ChatBody>>();

watch(
  () => state.sessionId,
  () => {
    pane.value = false;
  },
);

interface Notice {
  title: string;
  text: string;
  tone: 'plain' | 'warn';
  actions: NoticeAction[];
}

/** 压在对话上面的一张说明，同一时刻只说最要紧的一件 */
const notice = computed<Notice | null>(() => {
  const { block, holder, run } = state;
  if (block) {
    const studio: NoticeAction = { key: 'studio', label: '去 AI 工作台', main: true };
    const own: NoticeAction = { key: 'own', label: '我自己改' };
    if (block.kind === 'published') {
      return { title: '这个系统已经发布，员工正在用', text: `${block.message || '在用的表单一保存，员工马上就会用上新的。'}想让 AI 搭，可以新建一个系统；这个系统请你自己改。`, tone: 'plain', actions: [{ ...own, main: true }] };
    }
    if (block.kind === 'studio') return { title: '这套系统由 AI 工作台管着', text: block.message || '请回工作台接着改，两边同时改会对不上。', tone: 'plain', actions: [studio, own] };
    if (block.kind === 'many') return { title: '这个系统的表单太多了', text: block.message, tone: 'plain', actions: [studio, own] };
    if (block.kind === 'forbidden') return { title: '你还不能用 AI 搭建', text: block.message || '请找企业管理员开通「AI 编辑」和「表单设计」权限，开通后回到这里点重新检查。', tone: 'warn', actions: [{ key: 'again', label: '重新检查', main: true }, own] };
    if (block.kind === 'error') return { title: '没读出来', text: block.message, tone: 'warn', actions: [{ key: 'again', label: '再试一次', main: true }] };
    return { title: '现在不能让 AI 搭', text: block.message, tone: 'plain', actions: [own] };
  }
  if (state.activeRun && state.leaseAsk) {
    return {
      title: `${state.leaseAsk}想接手搭这个系统`,
      text: '让给对方以后你这边会停下，已经保存的都在。',
      tone: 'warn',
      actions: [{ key: 'give', label: '让给对方', confirm: true }, { key: 'keep', label: '我接着搭', main: true }],
    };
  }
  if (state.activeRun) return null;
  if (holder) {
    if (holder.mine) {
      return { title: '你在另一个页面里正在搭', text: '同一个系统只能有一处在搭。要换到这里，那边会马上停下，已经保存的都在。', tone: 'warn', actions: [{ key: 'take', label: '换到这里搭', main: true, confirm: true }, { key: 'again', label: '重新检查' }] };
    }
    return {
      title: `${holder.name}正在让 AI 搭这个系统`,
      text: state.asked ? '已经告诉对方了，等对方让出来再点「看看好了没」。这期间你照样可以自己改。' : '同时两处让 AI 搭会互相覆盖，所以先等一等。你照样可以自己改。',
      tone: 'warn',
      actions: [
        ...(state.asked ? [] : [{ key: 'ask', label: '请对方让给我', main: true }]),
        { key: 'again', label: '看看好了没', main: state.asked },
        ...(holder.canTake ? [{ key: 'take', label: '直接接手', confirm: true }] : []),
      ],
    };
  }
  if (state.resumeOffer && run) {
    const where = run.currentName ? `「${run.currentName}」` : `第 ${run.doneForms + 1} 张`;
    return {
      title: `上次搭到${where}，接着搭吗？`,
      text: `${run.why ? `${run.why}。` : ''}${run.totalForms > run.doneForms ? `一共 ${run.totalForms} 张，` : ''}${run.doneForms ? `已经搭好 ${run.doneForms} 张，都在` : '还没有搭完的'}。没保存的那一张会从头搭，不另外花点数。`,
      tone: 'plain',
      actions: [
        { key: 'resume', label: '接着搭', main: true, confirm: true },
        { key: 'later', label: '先不搭' },
        { key: 'drop', label: '不要剩下的了', confirm: true },
      ],
    };
  }
  return null;
});

function act(key: string) {
  if (key === 'again') void cubeAi.refresh();
  if (key === 'own' || key === 'later') cubeAi.collapse();
  if (key === 'studio') window.open('/ai-system', '_blank', 'noopener');
  if (key === 'take') void cubeAi.takeOver();
  if (key === 'ask') void cubeAi.askHolder();
  if (key === 'resume') void cubeAi.resumeSaved();
  if (key === 'give') cubeAi.giveWay();
  if (key === 'keep') state.leaseAsk = '';
  if (key === 'drop') void cubeAi.stop();
}

const busyKey = computed(() => ({ resume: 'resume', stop: 'drop', ask: 'ask', take: 'take' })[state.acting] ?? state.acting);
/** 没权限、已发布、别人占着：对话先不摆出来，免得说了半天搭不了 */
const closed = computed(() => Boolean(state.block || state.holder));
const held = computed(() => Boolean(state.activeRun) && state.engine.status === 'held');

const rootRef = ref<HTMLElement>();
/** 有输入框就到输入框；只有一张说明时停在窗口上，按一下 Tab 就是第一个按钮 */
const focus = () => (bodyRef.value && !closed.value ? bodyRef.value.focus() : rootRef.value?.focus());

defineExpose({ focus });
</script>

<template>
  <section ref="rootRef" tabindex="-1" class="cai-win" :class="{ 'is-short': closed }" role="dialog" aria-label="AI 搭建助手">
    <header data-drag>
      <span class="cai-av" aria-hidden="true">AI</span>
      <b>搭建助手</b>
      <small role="status">{{ closed ? '' : bodyStatus }}</small>
      <span class="cai-grow" />
      <button v-if="state.sessionId && !closed" type="button" class="cai-btn is-sm is-txt" :aria-pressed="pane" @click="pane = !pane">
        {{ pane ? '返回对话' : '资料' }}
      </button>
      <button type="button" class="cai-btn is-sm is-txt" @click="cubeAi.collapse()">收起</button>
    </header>

    <NoticeCard v-if="notice" class="cai-win__notice" v-bind="notice" :busy="busyKey" @act="act" />

    <template v-if="!closed">
      <ChatBody v-if="state.sessionId" ref="bodyRef" :key="state.sessionId" :session-id="state.sessionId" :pane="pane" @close-pane="pane = false" @status="bodyStatus = $event">
        <div v-if="held" class="cai-win__held">
          <span>{{ state.engine.hold?.text }}</span>
          <button type="button" class="cai-btn is-ai" data-cube-ai-confirm :disabled="Boolean(state.acting)" @click="cubeAi.resume()">让 AI 继续</button>
        </div>
      </ChatBody>
      <div v-else class="cai-msgs"><div class="cai-m is-think">正在打开…</div></div>
    </template>
  </section>
</template>
