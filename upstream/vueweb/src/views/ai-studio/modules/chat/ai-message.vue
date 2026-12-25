<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElIcon } from 'element-plus';
import { MagicStick } from '@element-plus/icons-vue';
import { useTechDetails } from '../../composables/use-tech-details';
import { type PlanAudit, auditLines, modeTag, stripReconcile } from '../plan-preview/plan-model';
import ProcessLine from './process-line.vue';
import SettledLine from './settled-line.vue';
import ThinkingFold from './thinking-fold.vue';
import { quickReplies } from './thread';
import type { AiItem, ThreadSay } from './thread';

/** AI 回的一条：思考、一行过程、回答、改了什么。要用户拿主意的卡由外面通过插槽放进来。 */
defineOptions({ name: 'AiStudioAiMessage' });

const props = defineProps<{
  item: AiItem;
  busy: boolean;
  /** 还没有任何动静时说什么，如「正在分析…」 */
  fallback: string;
  /** 桌上那份待定方案的 id：它的文字由方案卡来说，这里不重复 */
  proposalId: number | null;
  /** 已经处理过的方案 → 怎么处理的 */
  proposalStates: Record<number, string>;
  /** 进度条在场时不再说过程 */
  hideProcess?: boolean;
  retryable: boolean;
  /** 对话里最后一条 AI 回答：只有它下面才摆「可以 / 不对」 */
  latest?: boolean;
  /** 最近一条说发布的回答：按钮只跟着它，前面几条不重复摆 */
  publishSayId?: number | null;
  /** 消息 id → 改法（直接改 / 先看方案）和「和原型对账」（计划模式，契约 43 · 8.5） */
  meta?: Record<number, { mode: string | null; audit: PlanAudit | null }>;
}>();
const emit = defineEmits<{ skip: []; undo: [blueprintId: number]; retry: []; experts: []; reply: [text: string] }>();

const CHANGES_SHOWN = 3;
/** 「看技术细节」打开时显示原话和技术说法的改动清单 */
const { on: tech } = useTechDetails();

function textOf(say: ThreadSay): string {
  const text = tech.value && say.techText ? say.techText : say.text;
  // 对账已经按单据画成框了，正文里同一段不再说一遍
  return props.meta?.[say.id]?.audit ? stripReconcile(text) : text;
}

/** 气泡上方的小字「先看方案 / 直接改」：按这条回复第一句的消息记的模式，老消息不显示 */
const mode = computed(() => {
  const first = props.item.says.find((say) => props.meta?.[say.id]?.mode);
  return first ? modeTag(props.meta?.[first.id]?.mode) : '';
});

function auditOf(say: ThreadSay) {
  const audit = props.meta?.[say.id]?.audit;
  return audit ? auditLines(audit) : null;
}

function changeList(say: ThreadSay): string[] {
  return tech.value && say.techChanges?.length ? say.techChanges : say.changes;
}

const expanded = ref<number[]>([]);

/** 对话最后一条回答以「……可以吗？」或「可以撤回」收尾：下面给现成的回话（可以 / 不对、撤回） */
function repliesOf(say: ThreadSay): string[] {
  const last = props.item.says[props.item.says.length - 1];
  if (!props.latest || props.item.live || last?.id !== say.id) return [];
  return quickReplies(say);
}

const answered = computed(() => props.item.says.length > 0 || props.item.actionIds.length > 0);

/** 「已回答」后面紧跟着回答，这一行就是废话；在跑、失败、步骤多、有专家时才有用 */
const showProcess = computed(() => {
  const { item } = props;
  if (props.hideProcess) return item.agents.some((a) => a.state === 'working');
  if (item.live) return true;
  if (!item.lines.length && !item.agents.length) return false;
  const failed = item.lines.some((l) => l.state === 'failed');
  return failed || item.agents.length > 0 || item.lines.length > 1 || !answered.value;
});

/** 模型爱用 **加粗**，按加粗画出来；不走 v-html */
function segments(text: string): Array<{ text: string; bold: boolean }> {
  return text
    .split(/\*\*([^*\n]+)\*\*/g)
    .map((part, i) => ({ text: part, bold: i % 2 === 1 }))
    .filter((p) => p.text);
}

function changesOf(say: ThreadSay) {
  const all = changeList(say);
  return expanded.value.includes(say.id) ? all : all.slice(0, CHANGES_SHOWN);
}

const PROPOSAL_WORDS: Record<string, string> = {
  accepted: '方案已执行',
  rejected: '方案先不改',
  superseded: '方案已有新的一版',
};

function proposalText(say: ThreadSay): string {
  const state = props.proposalStates[say.proposalId ?? 0] || say.proposalStatus;
  return PROPOSAL_WORDS[state] ?? '方案已处理';
}
</script>

<template>
  <div class="reply">
    <span class="reply__avatar" aria-hidden="true">
      <ElIcon :size="14"><MagicStick /></ElIcon>
    </span>

    <div class="reply__main">
      <span v-if="mode" class="reply__mode" :class="{ 'is-plan': mode === '先看方案' }">{{ mode }}</span>

      <ThinkingFold
        v-if="item.thinking.length"
        :sections="item.thinking"
        :live="item.live"
        :busy="item.thinkingBusy"
        :answered="answered"
        :seconds="item.seconds"
        :deep="item.deep !== false"
        @skip="emit('skip')"
      />

      <ProcessLine
        v-if="showProcess"
        :live="item.live"
        :lines="item.lines"
        :agents="item.agents"
        :fallback="fallback"
        :agents-only="hideProcess"
        @experts="emit('experts')"
      />

      <template v-for="say in item.says" :key="say.id">
        <slot v-if="say.proposalId && say.proposalId === proposalId" name="proposal" />
        <SettledLine
          v-else-if="say.proposalId"
          :text="proposalText(say)"
          :tone="proposalText(say) === '方案已执行' ? 'ok' : 'off'"
          :details="[textOf(say)]"
        />
        <div v-else class="reply__say">
          <div v-if="textOf(say)" class="reply__text">
            <template v-for="(part, i) in segments(textOf(say))" :key="i">
              <strong v-if="part.bold">{{ part.text }}</strong>
              <template v-else>{{ part.text }}</template>
            </template>
          </div>

          <div v-if="say.changes.length" class="reply__changes">
            <div class="reply__changes-title">改了 {{ say.changes.length }} 处</div>
            <ul>
              <li v-for="(change, i) in changesOf(say)" :key="i">{{ change }}</li>
            </ul>
            <button
              v-if="say.changes.length > CHANGES_SHOWN && !expanded.includes(say.id)"
              type="button"
              class="reply__link"
              @click="expanded.push(say.id)"
            >
              还有 {{ say.changes.length - CHANGES_SHOWN }} 处
            </button>
          </div>

          <div v-if="auditOf(say)" class="reply__audit" :class="{ 'is-short': !auditOf(say)!.ok }">
            <b>{{ auditOf(say)!.title }}</b>
            <ul>
              <li v-for="(line, i) in auditOf(say)!.lines" :key="i" :class="{ 'is-miss': !line.ok }">{{ line.text }}</li>
            </ul>
          </div>

          <slot v-if="say.card === 'publish' && say.id === publishSayId" name="publish" />

          <button
            v-if="say.blueprintId"
            type="button"
            class="reply__link"
            :disabled="busy"
            @click="emit('undo', say.blueprintId)"
          >
            撤回这次改动
          </button>

          <div v-if="repliesOf(say).length" class="reply__quick">
            <ElButton
              v-for="text in repliesOf(say)"
              :key="text"
              size="small"
              round
              :disabled="busy"
              @click="emit('reply', text)"
            >
              {{ text }}
            </ElButton>
          </div>
        </div>
      </template>

      <slot name="actions" />

      <div v-if="item.error" class="reply__error" role="alert">
        <div>这次没有做完：{{ item.error }}</div>
        <ElButton v-if="retryable" size="small" :disabled="busy" @click="emit('retry')">再试一次</ElButton>
      </div>

      <slot name="after" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.reply__mode {
  align-self: flex-start;
  margin-bottom: -6px;
  padding: 0 6px;
  border-radius: 3px;
  background: var(--el-fill-color);
  color: var(--el-text-color-secondary);
  font-size: 11px;
  line-height: 18px;

  &.is-plan {
    background: #f3f0ff;
    color: #6d28d9;
  }
}

.reply__audit {
  margin-top: 8px;
  padding: 8px 10px;
  border: 1px solid #86efac;
  border-radius: 6px;
  background: #f0fdf4;
  color: #166534;
  font-size: 13px;
  line-height: 1.7;

  ul {
    margin: 2px 0 0;
    padding-left: 18px;
    list-style: disc;
  }

  &.is-short {
    border-color: #fcd34d;
    background: #fffbeb;
    color: #92400e;
  }

  .is-miss {
    font-weight: 600;
  }
}

.reply__quick {
  display: flex;
  gap: 8px;
  margin-top: 8px;
}

.reply {
  display: flex;
  align-items: flex-start;
  gap: 10px;
}

.reply__avatar {
  display: flex;
  width: 26px;
  height: 26px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: var(--el-color-primary);
  color: #fff;
}

.reply__main {
  display: flex;
  min-width: 0;
  flex: 1;
  flex-direction: column;
  gap: 10px;
  padding-top: 2px;
}

.reply__text {
  font-size: 14px;
  line-height: 1.7;
  color: var(--el-text-color-primary);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.reply__changes {
  margin-top: 8px;
  font-size: 13px;
  line-height: 1.7;
  color: var(--el-text-color-regular);

  ul {
    margin: 2px 0 0;
    padding-left: 18px;
    list-style: disc;
  }

  li {
    overflow-wrap: anywhere;
  }
}

.reply__changes-title {
  font-weight: 600;
}

.reply__link {
  margin-top: 4px;
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  font-size: 13px;
  line-height: 1.7;
  cursor: pointer;

  &:disabled {
    color: var(--el-text-color-placeholder);
    cursor: not-allowed;
  }
}

.reply__error {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 8px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-color-danger);
  overflow-wrap: anywhere;
}
</style>
