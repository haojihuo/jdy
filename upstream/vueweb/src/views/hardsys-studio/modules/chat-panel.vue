<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElButton, ElInput, ElMessage, ElTag, ElTooltip } from 'element-plus';
import { Promotion } from '@element-plus/icons-vue';
import { type HsPmMessage, answerHsPm, defaultsHsPm, hsErrorMessage, hsNotifyError, messageHsPm } from '@/service/api/hardsys';
import { renderMarkdown } from '@/views/ai-insight/utils/markdown';
import { sendKeyHint, trySend } from '@/utils/jdy2-send-key';
import type { PmState } from '../composables/use-pm';

/**
 * 左栏：对话流 + 阶段卡片。
 *  - user / assistant 文本：Markdown 渲染
 *  - question：选择题卡（选项 + 推荐项 + 「为什么问」），答完原地变灰
 *  - card：阶段卡（完整度 a% → b%、研究报告 vN、计划书 vN）
 *  - error：红条
 * 底部输入框：自由补充；「你看着办」直接走 defaults。
 */
const props = defineProps<{ systemId: number; pm: PmState }>();
const emit = defineEmits<{ (e: 'open-tab', tab: string): void }>();

const listRef = ref<HTMLElement | null>(null);
const draft = ref('');
const sending = ref(false);
const answering = ref<number | null>(null);
const customAnswer = ref<Record<number, string>>({});

const messages = computed(() => props.pm.messages.value);
const status = computed(() => props.pm.status.value);
const busy = computed(() => props.pm.busy.value);
const pendingCount = computed(() => messages.value.filter((m) => m.kind === 'question' && m.meta?.status === 'pending').length);
/** 第 3 批：原型阶段（计划书已批准、系统在 prototyping）：对话 = 改原型 */
const protoStage = computed(() => status.value === 'approved' || status.value === 'prototyping' || !!props.pm.proto.status);
const protoBusy = computed(() => props.pm.protoBusy.value);
const protoReady = computed(() => props.pm.proto.status === 'ready');
/** 第 4 批：流水线在跑 → 对话只读（改需求要等这版交付后再说） */
const pipelineBusy = computed(() => props.pm.pipelineBusy.value);
const PIPE_STEP: Record<string, string> = { spec: '提炼代码规格', backend: '生成后端代码', frontend: '生成前端代码', assemble: '装配', selfcheck: '自检', deploy: '部署沙箱', deliver: '交付版本' };
const PROTO_STEP: Record<string, string> = { generating: '生成原型页面', building: '构建原型', shooting: '原型截图', judging: '评审原型', fixing: '修正原型' };

function scrollToBottom() {
  nextTick(() => {
    const el = listRef.value;
    if (el) el.scrollTop = el.scrollHeight;
  });
}
watch(() => messages.value.length, scrollToBottom, { immediate: true });

const statusText: Record<string, string> = {
  idle: '排队中',
  researching: '联网研究中',
  thinking: 'PM 思考中',
  asking: '等您回答',
  reporting: '撰写研究报告',
  planning: '撰写计划书',
  plan_ready: '计划书待批准',
  approved: '计划书已批准',
  prototyping: '原型生成中',
  failed: '出错了',
  stopped: '已停止',
};

function html(md: string | null) {
  return renderMarkdown(md || '');
}

function cardIcon(m: HsPmMessage) {
  if (m.kind === 'research') return '📚';
  if (m.kind === 'plan') return '📄';
  if (m.kind === 'prototype') return '🖥️';
  if (m.kind === 'pipeline') return '🛠️';
  return '📈';
}

function cardClick(m: HsPmMessage) {
  if (m.kind === 'research') emit('open-tab', 'research');
  else if (m.kind === 'plan') emit('open-tab', 'plan');
  else if (m.kind === 'prototype') emit('open-tab', 'preview');
  else if (m.kind === 'pipeline') emit('open-tab', m.meta?.version_id ? 'output' : 'develop');
  else emit('open-tab', 'requirements');
}

async function answer(m: HsPmMessage, value: string) {
  const qid = m.meta?.question_id;
  if (!qid || !value.trim()) return;
  answering.value = qid;
  try {
    await answerHsPm(props.systemId, qid, value.trim());
    if (m.meta) m.meta = { ...m.meta, status: 'answered', answer: value.trim() };
    await props.pm.nudge();
  } catch (err) {
    hsNotifyError(err, '提交失败');
  } finally {
    answering.value = null;
  }
}

async function send() {
  const text = draft.value.trim();
  if (!text) return;
  sending.value = true;
  try {
    const r = await messageHsPm(props.systemId, text);
    draft.value = '';
    if (r.queued) ElMessage.info(r.message || 'PM 正在工作，您的补充已记下，下一步会读到');
    else if (r.prototype_id) {
      ElMessage.success('已按您的意见开始生成下一版原型');
      emit('open-tab', 'preview');
    }
    await props.pm.nudge();
  } catch (err) {
    hsNotifyError(err, '发送失败');
  } finally {
    sending.value = false;
  }
}

async function useDefaults() {
  sending.value = true;
  try {
    await defaultsHsPm(props.systemId);
    await props.pm.nudge();
  } catch (err) {
    hsNotifyError(err, '操作失败');
  } finally {
    sending.value = false;
  }
}

function optionLabel(m: HsPmMessage, v: string | null | undefined) {
  if (!v) return '';
  const o = (m.meta?.options ?? []).find((x) => x.value === v);
  return o ? o.label : v;
}

function timeText(iso: string | null) {
  if (!iso) return '';
  return iso.slice(11, 16);
}
</script>

<template>
  <div class="hs-chat h-full flex flex-col">
    <div class="shrink-0 flex items-center justify-between border-b border-#ebeef5 px-14px py-10px">
      <div class="flex items-center gap-8px">
        <span class="text-14px font-600">AI 产品经理</span>
        <ElTag v-if="status" :type="status === 'failed' ? 'danger' : busy ? 'warning' : status === 'approved' ? 'success' : 'info'" size="small" effect="light">
          <span v-if="busy" class="hs-dot mr-4px" />{{ statusText[status] ?? status }}
        </ElTag>
      </div>
      <span v-if="pendingCount" class="text-12px text-#e6a23c">{{ pendingCount }} 个问题待回答</span>
    </div>

    <div ref="listRef" class="flex-1 overflow-y-auto px-14px py-12px">
      <template v-for="m in messages" :key="m.id">
        <!-- 阶段卡 -->
        <div v-if="m.role === 'card'" class="my-10px flex justify-center">
          <button type="button" class="hs-card-chip" @click="cardClick(m)">
            <span>{{ cardIcon(m) }}</span>
            <span>{{ m.content }}</span>
            <span v-if="m.kind === 'research' && m.meta" class="text-#909399">· 标准 {{ m.meta.standards ?? 0 }} / 竞品 {{ m.meta.competitors ?? 0 }} / 建议 {{ m.meta.adopt ?? 0 }}</span>
            <span v-if="m.kind === 'plan' && m.meta?.approved" class="text-#67c23a">已批准</span>
            <span v-if="m.kind === 'prototype' && typeof m.meta?.avg === 'number'" class="text-#909399">· 评分 {{ Number(m.meta.avg).toFixed(2) }} · {{ m.meta.pages }} 页</span>
            <span v-if="m.kind === 'prototype' && m.meta?.approved" class="text-#67c23a">已批准</span>
          </button>
        </div>

        <!-- 问题卡 -->
        <div v-else-if="m.kind === 'question'" class="my-10px">
          <div class="hs-bubble hs-bubble-pm w-full max-w-620px" :class="{ 'opacity-70': m.meta?.status !== 'pending' }">
            <div class="flex items-start justify-between gap-8px">
              <div class="font-500 leading-22px">{{ m.content }}</div>
              <ElTag size="small" effect="plain" type="info" class="shrink-0">{{ m.meta?.checklist_key }}</ElTag>
            </div>
            <div v-if="m.meta?.why" class="mt-6px rounded-6px bg-#f4f6fa px-10px py-6px text-12px text-#606266">
              <span class="font-500 text-#409eff">为什么问：</span>{{ m.meta.why }}
            </div>

            <template v-if="m.meta?.status === 'pending'">
              <div class="mt-10px flex flex-wrap gap-8px">
                <ElTooltip v-for="o in m.meta?.options ?? []" :key="o.value" :content="o.note || ''" :disabled="!o.note" placement="top">
                  <ElButton
                    size="small"
                    :type="o.value === m.meta?.recommended ? 'primary' : 'default'"
                    :plain="o.value === m.meta?.recommended"
                    :loading="answering === m.meta?.question_id"
                    @click="answer(m, o.label)"
                  >
                    {{ o.label }}
                    <span v-if="o.value === m.meta?.recommended" class="ml-4px text-11px">推荐</span>
                  </ElButton>
                </ElTooltip>
              </div>
              <div v-if="m.meta?.recommend_reason" class="mt-6px text-12px text-#909399">推荐理由：{{ m.meta.recommend_reason }}</div>
              <div class="mt-8px flex items-center gap-6px">
                <ElInput
                  v-model="customAnswer[m.meta!.question_id!]"
                  size="small"
                  placeholder="或者直接写您的答案"
                  @keydown.enter.prevent="answer(m, customAnswer[m.meta!.question_id!] || '')"
                />
                <ElButton size="small" :disabled="!customAnswer[m.meta!.question_id!]" @click="answer(m, customAnswer[m.meta!.question_id!] || '')">提交</ElButton>
              </div>
            </template>
            <div v-else class="mt-8px text-13px">
              <span class="text-#909399">{{ m.meta?.status === 'defaulted' ? '按推荐默认：' : '您的回答：' }}</span>
              <span class="font-500">{{ m.meta?.answer || optionLabel(m, m.meta?.recommended) }}</span>
            </div>
          </div>
        </div>

        <!-- 错误 -->
        <div v-else-if="m.kind === 'error'" class="my-10px">
          <div class="rounded-8px border border-#fde2e2 bg-#fef0f0 px-12px py-8px text-13px text-#f56c6c">{{ m.content }}</div>
        </div>

        <!-- 普通文本 -->
        <div v-else class="my-10px flex" :class="m.role === 'user' ? 'justify-end' : 'justify-start'">
          <div class="max-w-85% flex flex-col" :class="m.role === 'user' ? 'items-end' : 'items-start'">
            <div class="hs-bubble hs-md" :class="m.role === 'user' ? 'hs-bubble-user' : 'hs-bubble-pm'" v-html="html(m.content)" />
            <span class="mt-2px text-11px text-#c0c4cc">{{ timeText(m.created_at) }}</span>
          </div>
        </div>
      </template>

      <div v-if="busy" class="my-10px flex justify-start">
        <div class="hs-bubble hs-bubble-pm flex items-center gap-8px text-13px text-#909399">
          <span class="hs-dot" />{{ statusText[status || 'thinking'] }}…
        </div>
      </div>
      <div v-else-if="protoBusy" class="my-10px flex justify-start">
        <div class="hs-bubble hs-bubble-pm flex items-center gap-8px text-13px text-#909399">
          <span class="hs-dot" />原型 v{{ pm.proto.version }}：{{ pm.proto.step || PROTO_STEP[pm.proto.status || ''] || '处理中' }}…
        </div>
      </div>
      <div v-else-if="pipelineBusy" class="my-10px flex justify-start">
        <div class="hs-bubble hs-bubble-pm flex items-center gap-8px text-13px text-#909399 cursor-pointer" @click="emit('open-tab', 'develop')">
          <span class="hs-dot" />开发 v{{ pm.pipeline.version }}：{{ PIPE_STEP[pm.pipeline.step] || pm.pipeline.step }}{{ pm.pipeline.message ? ` · ${pm.pipeline.message}` : '' }}…
        </div>
      </div>
    </div>

    <div class="shrink-0 border-t border-#ebeef5 p-10px">
      <div class="mb-6px flex flex-wrap gap-6px">
        <template v-if="protoStage">
          <ElButton v-if="protoReady" size="small" round type="success" plain @click="emit('open-tab', 'preview')">去预览 / 批准原型</ElButton>
          <ElButton v-if="pipelineBusy" size="small" round type="primary" plain @click="emit('open-tab', 'develop')">看开发进度</ElButton>
          <ElButton size="small" round text :disabled="protoBusy || pipelineBusy" @click="draft = '把「」页改成：'">改某一页</ElButton>
          <ElButton size="small" round text :disabled="protoBusy || pipelineBusy" @click="draft = '加一个页面：'">加页面</ElButton>
        </template>
        <template v-else>
          <ElButton size="small" round :disabled="busy || status === 'approved'" :loading="sending" @click="useDefaults">够了，按推荐默认生成计划书</ElButton>
          <ElButton size="small" round text @click="draft = '补充一点：'">补充需求</ElButton>
        </template>
      </div>
      <div class="flex items-end gap-8px">
        <ElInput
          v-model="draft"
          type="textarea"
          :autosize="{ minRows: 1, maxRows: 5 }"
          resize="none"
          :disabled="pipelineBusy"
          :placeholder="pipelineBusy ? '正在开发这一版，交付后再提修改意见（右侧「开发」可取消）' : protoStage ? '对原型提意见：哪一页、哪里不对、想怎么改（发送后出下一版）' : '补充需求、纠正 PM 的理解，或者说「你看着办」'"
          @keydown="(e: Event) => trySend(e, send)"
        />
        <ElButton type="primary" :icon="Promotion" :loading="sending" :disabled="!draft.trim() || pipelineBusy" @click="send">发送</ElButton>
      </div>
      <div class="mt-4px text-right text-12px text-#a8abb2">{{ sendKeyHint() }}</div>
    </div>
  </div>
</template>

<style scoped>
.hs-bubble {
  padding: 8px 12px;
  border-radius: 10px;
  font-size: 13px;
  line-height: 1.6;
  word-break: break-word;
}
.hs-bubble-pm {
  background: #fff;
  border: 1px solid #ebeef5;
}
.hs-bubble-user {
  background: #ecf5ff;
  border: 1px solid #d9ecff;
}
.hs-card-chip {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 6px 14px;
  border-radius: 999px;
  border: 1px dashed #c6e2ff;
  background: #f5f9ff;
  color: #303133;
  font-size: 12px;
  cursor: pointer;
}
.hs-card-chip:hover {
  border-style: solid;
  background: #ecf5ff;
}
.hs-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #409eff;
  animation: hs-pulse 1.2s ease-in-out infinite;
}
@keyframes hs-pulse {
  0%,
  100% {
    opacity: 0.25;
  }
  50% {
    opacity: 1;
  }
}
.hs-md :deep(p) {
  margin: 0 0 6px;
}
.hs-md :deep(p:last-child) {
  margin-bottom: 0;
}
.hs-md :deep(ul),
.hs-md :deep(ol) {
  padding-left: 18px;
  margin: 4px 0;
}
.hs-md :deep(code) {
  background: #f4f4f5;
  padding: 0 4px;
  border-radius: 3px;
}
</style>
