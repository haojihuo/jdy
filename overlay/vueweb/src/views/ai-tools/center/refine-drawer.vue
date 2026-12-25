<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElButton, ElIcon, ElInput } from 'element-plus';
import { CircleCheckFilled, Close, Promotion } from '@element-plus/icons-vue';
import { type AiToolDefinition, type AiToolDraftResult, refineAiTool, resolveToolError, toolErrorMessage } from '@/service/api/ai-tools';
import { sendKeyHint, trySend } from '@/utils/jdy2-send-key';
import { type DefinitionDiff, diffDefinitions } from './definition-diff';
import { extName } from '@/utils/ext-name';
import NoSecret from '../shared/no-secret.vue';
import { hasSecret } from '../shared/secret';

/**
 * 搭建器右侧的「对话修改」面板（和主页面并排，不遮挡）：
 * 说一句话 → 后端返回整份新定义 → 面板逐项列出「改了哪个字段、修改前、修改后」→ 点「应用到草稿」才写进草稿。
 * 每一轮都是相对当前草稿（含未保存修改）算的；应用后仍需保存 / 发布，由用户决定。
 *
 * 文件名沿用 refine-drawer.vue（早期是抽屉），组件已经是并排面板。
 */

defineOptions({ name: 'AiToolRefinePanel' });

const props = defineProps<{
  visible: boolean;
  /** 工具 id；null = 还没保存过，要先保存 */
  toolId: number | null;
  toolName: string;
  /** 当前草稿上的定义（含未保存修改） */
  current: () => AiToolDefinition;
}>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  /** 需要先把工具保存一次拿到 id；返回 id 或 null */
  (e: 'need-save', done: (id: number | null) => void): void;
  (e: 'apply', result: AiToolDraftResult): void;
}>();

/** pending 待应用；applied 已应用；dismissed 用户取消；stale 之后又提了新要求，这份已过期 */
type ProposalState = 'pending' | 'applied' | 'dismissed' | 'stale';

interface Turn {
  id: number;
  side: 'user' | 'assistant';
  text: string;
  error?: boolean;
  result?: AiToolDraftResult;
  diff?: DefinitionDiff;
  /** 前端没比出差异时，退回用后端给的文字清单 */
  fallback?: string[];
  state?: ProposalState;
  appliedAt?: string;
}

const turns = ref<Turn[]>([]);
const draft = ref('');
const busy = ref(false);
const scroller = ref<HTMLElement>();
const composer = ref<InstanceType<typeof ElInput> | null>(null);
let seq = 0;

function nextId(): number {
  seq += 1;
  return seq;
}

const EXAMPLES = ['加一个「出厂编号」输出字段', '把风险等级的选项改成 高 / 中 / 低', '任务说明里补充：看不清的字不要猜', '去掉「补充说明」这个输入'];

const NO_SECRET = '为了安全，密钥不能写在对话里。请不带密钥重新说一遍';

const canSend = computed(() => draft.value.trim() !== '' && !busy.value);

async function scrollToEnd() {
  await nextTick();
  if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight;
}

watch(() => turns.value.length, scrollToEnd);
watch(busy, scrollToEnd);

watch(
  () => props.visible,
  async (v) => {
    if (!v) return;
    await scrollToEnd();
    composer.value?.focus();
  },
);

function resolveToolId(): Promise<number | null> {
  if (props.toolId) return Promise.resolve(props.toolId);
  return new Promise((resolve) => {
    emit('need-save', resolve);
  });
}

function useExample(text: string) {
  draft.value = text;
  composer.value?.focus();
}

function hasChanges(t: Turn): boolean {
  return Boolean(t.diff?.changes.length) || Boolean(t.fallback?.length);
}

async function send() {
  const instruction = draft.value.trim();
  if (!instruction || busy.value) return;
  draft.value = '';
  // 有密钥的那句不发、不显示
  if (extName.enabled && hasSecret(instruction)) {
    turns.value.push({ id: nextId(), side: 'user', text: '这句话里有密钥，没有发送' }, { id: nextId(), side: 'assistant', text: NO_SECRET, error: true });
    return;
  }
  // 新要求是相对当前草稿算的：之前没应用的方案作废，免得后应用的把先应用的盖掉
  turns.value.forEach((t) => {
    if (t.state === 'pending') t.state = 'stale';
  });
  const asked = nextId();
  turns.value.push({ id: asked, side: 'user', text: instruction });
  busy.value = true;
  try {
    const id = await resolveToolId();
    if (!id) {
      turns.value.push({ id: nextId(), side: 'assistant', text: `需要先把${extName.tool}保存一次才能对话修改。请先填写${extName.tool}名称，再试一次。`, error: true });
      return;
    }
    const before = JSON.parse(JSON.stringify(props.current())) as AiToolDefinition;
    const result = await refineAiTool(id, instruction, before);
    const diff = diffDefinitions(before, result.definition);
    const fallback = diff.changes.length ? [] : (result.changes ?? []);
    const changed = diff.changes.length > 0 || fallback.length > 0;
    turns.value.push({
      id: nextId(),
      side: 'assistant',
      text: result.summary || (changed ? '已按你的要求准备好修改，确认后应用到草稿。' : '对照当前草稿，没有需要修改的地方。可以换个说法，或者说得更具体一些。'),
      result,
      diff,
      fallback,
      state: changed ? 'pending' : undefined,
    });
  } catch (error) {
    if (resolveToolError(error)?.code === 'EXT_SECRET_IN_TEXT') {
      const mine = turns.value.find((t) => t.id === asked);
      if (mine) mine.text = '这句话里有密钥，没有保存';
    }
    turns.value.push({ id: nextId(), side: 'assistant', text: toolErrorMessage(error, '这次修改没有成功，请稍后再试'), error: true });
  } finally {
    busy.value = false;
  }
}

function apply(turn: Turn) {
  if (!turn.result || turn.state !== 'pending') return;
  emit('apply', turn.result);
  turn.state = 'applied';
  turn.appliedAt = new Date().toLocaleTimeString('zh-CN', { hour: '2-digit', minute: '2-digit', hour12: false });
}

function dismiss(turn: Turn) {
  if (turn.state === 'pending') turn.state = 'dismissed';
}

function cardTitle(t: Turn): string {
  if (t.state === 'applied') return '已应用的变更';
  if (t.state === 'pending') return '待应用变更';
  return '未应用的变更';
}

function changeCount(t: Turn): number {
  return t.diff?.changes.length || t.fallback?.length || 0;
}
</script>

<template>
  <aside class="rf atx-panel" aria-label="对话修改">
    <header class="rf-head">
      <div>
        <h2 class="atx-h3">对话修改</h2>
        <p class="atx-sub">用一句话调整当前{{ extName.tool }}，确认后才会写进草稿。</p>
      </div>
      <button type="button" class="atx-icon-btn" aria-label="收起对话修改" @click="emit('update:visible', false)">
        <ElIcon><Close /></ElIcon>
      </button>
    </header>

    <div class="rf-target">
      <span>正在编辑</span>
      <b :title="toolName">{{ toolName || `未命名${extName.tool}` }}</b>
    </div>

    <div ref="scroller" class="rf-log" role="log" aria-live="polite">
      <div v-if="!turns.length" class="rf-start">
        <p class="atx-sub">可以增加、删除、修改输入输出字段，也可以调整任务说明。比如：</p>
        <button v-for="e in EXAMPLES" :key="e" type="button" class="rf-example" @click="useExample(e)">{{ e }}</button>
      </div>

      <template v-for="t in turns" :key="t.id">
        <div v-if="t.side === 'user'" class="rf-user">{{ t.text }}</div>

        <div v-else class="rf-reply" :class="{ 'is-error': t.error }">
          <p class="rf-reply__text">{{ t.text }}</p>

          <section v-if="hasChanges(t)" class="rf-card" :class="`is-${t.state}`">
            <header class="rf-card__head">
              <h3>{{ cardTitle(t) }}</h3>
              <span>{{ changeCount(t) }} 处</span>
            </header>

            <div v-for="c in t.diff?.changes ?? []" :key="c.id" class="rf-change">
              <h4 class="rf-change__title">{{ c.title }}</h4>
              <!-- 修改：每一项上下两行「修改前 / 修改后」，值占满面板宽度；长文本只对照改动处 -->
              <dl v-if="c.kind === 'modify'" class="rf-rows">
                <div v-for="r in c.rows" :key="r.label" class="rf-row">
                  <dt>{{ r.label }}</dt>
                  <dd>
                    <span class="rf-row__tag">修改前</span>
                    <span v-if="r.beforeParts" class="rf-row__val is-before">
                      <template v-for="(s, i) in r.beforeParts" :key="i">
                        <del v-if="s.changed">{{ s.text }}</del>
                        <template v-else>{{ s.text }}</template>
                      </template>
                    </span>
                    <span v-else class="rf-row__val is-before">{{ r.before }}</span>
                  </dd>
                  <dd>
                    <span class="rf-row__tag">修改后</span>
                    <span v-if="r.afterParts" class="rf-row__val is-after">
                      <template v-for="(s, i) in r.afterParts" :key="i">
                        <ins v-if="s.changed">{{ s.text }}</ins>
                        <template v-else>{{ s.text }}</template>
                      </template>
                    </span>
                    <span v-else class="rf-row__val is-after">{{ r.after }}</span>
                  </dd>
                </div>
              </dl>
              <table v-else-if="c.rows.length" class="rf-table">
                <tbody>
                  <tr v-for="r in c.rows" :key="r.label">
                    <th scope="row">{{ r.label }}</th>
                    <td>{{ r.after }}</td>
                  </tr>
                </tbody>
              </table>
            </div>

            <ul v-if="t.fallback?.length" class="rf-fallback">
              <li v-for="(c, i) in t.fallback" :key="i">{{ c }}</li>
            </ul>

            <p v-if="t.diff && t.diff.unchangedFields > 0" class="rf-card__rest">其他 {{ t.diff.unchangedFields }} 个字段保持不变</p>

            <footer class="rf-card__foot">
              <template v-if="t.state === 'pending'">
                <ElButton type="primary" @click="apply(t)">应用到草稿</ElButton>
                <ElButton @click="dismiss(t)">取消</ElButton>
              </template>
              <p v-else-if="t.state === 'applied'" class="rf-applied">
                <ElIcon><CircleCheckFilled /></ElIcon>
                <span>
                  已于 {{ t.appliedAt }} 应用到草稿
                  <small>还需要保存或发布后才会生效</small>
                </span>
              </p>
              <p v-else-if="t.state === 'dismissed'" class="rf-idle">已取消，草稿没有变化</p>
              <p v-else class="rf-idle">之后又提了新的修改，这份方案已过期，没有应用</p>
            </footer>
          </section>
        </div>
      </template>

      <div v-if="busy" class="rf-reply rf-busy">
        正在准备修改方案
        <span class="rf-dots" aria-hidden="true"><i /><i /><i /></span>
      </div>
    </div>

    <footer class="rf-composer">
      <ElInput
        ref="composer"
        v-model="draft"
        type="textarea"
        :autosize="{ minRows: 2, maxRows: 6 }"
        resize="none"
        maxlength="2000"
        :disabled="busy"
        aria-label="修改要求"
        placeholder="想怎么改？例如：把风险等级改成 高 / 中 / 低"
        @keydown="(e: Event) => trySend(e, send)"
      />
      <NoSecret />
      <div class="rf-composer__foot">
        <span class="atx-hint">{{ sendKeyHint() }}</span>
        <ElButton type="primary" plain :disabled="!canSend" :loading="busy" :icon="Promotion" @click="send">发送</ElButton>
      </div>
    </footer>
  </aside>
</template>

<style scoped lang="scss">
.rf {
  display: flex;
  flex: 0 0 400px;
  flex-direction: column;
  width: 400px;
  min-height: 0;
}

.rf-head {
  display: flex;
  flex: 0 0 auto;
  gap: 12px;
  align-items: flex-start;
  justify-content: space-between;
  padding: 16px 16px 12px 20px;
}

.rf-target {
  display: flex;
  flex: 0 0 auto;
  gap: 8px;
  align-items: baseline;
  padding: 8px 20px;
  font-size: 13px;
  color: var(--at-muted);
  background: var(--at-fill);
  border-top: 1px solid var(--at-line-soft);
  border-bottom: 1px solid var(--at-line-soft);

  b {
    min-width: 0;
    overflow: hidden;
    font-weight: 500;
    color: var(--at-ink);
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.rf-log {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 16px;
  min-height: 0;
  padding: 16px 20px;
  overflow-y: auto;
}

.rf-start {
  display: flex;
  flex-direction: column;
  gap: 8px;
  align-items: flex-start;

  .atx-sub {
    margin: 0 0 4px;
  }
}

.rf-example {
  max-width: 100%;
  padding: 6px 12px;
  font: inherit;
  font-size: 13px;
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

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: 1px;
  }
}

/* 用户的话：靠右的浅灰气泡（实心蓝留给「应用到草稿」） */
.rf-user {
  align-self: flex-end;
  max-width: 88%;
  padding: 8px 12px;
  font-size: 14px;
  line-height: 1.6;
  color: var(--at-ink);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  background: var(--at-fill-strong);
  border-radius: 12px 12px 4px;
}

.rf-reply {
  font-size: 14px;
  line-height: 1.7;
  color: var(--at-text);

  &.is-error .rf-reply__text {
    color: var(--at-red);
  }
}

.rf-reply__text {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

/* ---- 变更卡片 ---- */

.rf-card {
  margin-top: 10px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);

  &.is-pending {
    border-color: var(--at-blue-line);
  }

  &.is-stale,
  &.is-dismissed {
    .rf-change,
    .rf-fallback,
    .rf-card__rest {
      opacity: 0.6;
    }
  }
}

.rf-card__head {
  display: flex;
  gap: 8px;
  align-items: baseline;
  padding: 12px 14px 0;

  h3 {
    margin: 0;
    font-size: 14px;
    font-weight: 600;
    color: var(--at-ink);
  }

  span {
    font-size: 12px;
    color: var(--at-faint);
  }
}

.rf-change {
  padding: 12px 14px 0;
}

.rf-change__title {
  margin: 0 0 6px;
  font-size: 13px;
  font-weight: 500;
  color: var(--at-ink);
  overflow-wrap: anywhere;
}

/* 修改项：项目名一行，下面「修改前 / 修改后」各一行 */
.rf-rows {
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  border: 1px solid var(--at-line-soft);
  border-radius: var(--at-radius-sm);
}

.rf-row {
  padding: 8px 10px;

  & + & {
    border-top: 1px solid var(--at-line-soft);
  }

  dt {
    margin-bottom: 2px;
    font-size: 12px;
    color: var(--at-faint);
  }

  dd {
    display: grid;
    grid-template-columns: 44px minmax(0, 1fr);
    gap: 8px;
    padding: 2px 0;
    margin: 0;
  }
}

.rf-row__tag {
  font-size: 12px;
  line-height: 20.8px;
  color: var(--at-faint);
  white-space: nowrap;
}

.rf-row__val {
  min-width: 0;
  overflow-wrap: anywhere;
  white-space: pre-line;

  &.is-before {
    color: var(--at-muted);
  }

  &.is-after {
    font-weight: 500;
    color: var(--at-ink);
  }

  /* 被换掉的文字划掉；新写的文字浅蓝底（待确认的内容） */
  del {
    color: var(--at-faint);
    text-decoration: line-through;
    background: var(--at-fill-strong);
    border-radius: 3px;
  }

  ins {
    color: var(--at-blue-ink);
    text-decoration: none;
    background: var(--at-blue-soft);
    border-radius: 3px;
  }
}

/* 新增项：只有「项目 / 内容」两列 */
.rf-table {
  width: 100%;
  table-layout: fixed;
  font-size: 13px;
  line-height: 1.6;
  border-spacing: 0;
  border: 1px solid var(--at-line-soft);
  border-radius: var(--at-radius-sm);

  th,
  td {
    padding: 6px 10px;
    font-weight: 400;
    text-align: left;
    vertical-align: top;
    overflow-wrap: anywhere;
    white-space: pre-line;
  }

  tr + tr > * {
    border-top: 1px solid var(--at-line-soft);
  }

  th {
    width: 84px;
    font-size: 12px;
    line-height: 20.8px;
    color: var(--at-faint);
  }

  td {
    font-weight: 500;
    color: var(--at-ink);
  }
}

.rf-fallback {
  padding: 0 14px 0 30px;
  margin: 10px 0 0;
  font-size: 13px;
  line-height: 1.8;
}

.rf-card__rest {
  padding: 0 14px;
  margin: 10px 0 0;
  font-size: 12px;
  color: var(--at-faint);
}

.rf-card__foot {
  display: flex;
  gap: 8px;
  align-items: center;
  padding: 12px 14px 14px;

  .el-button + .el-button {
    margin-left: 0;
  }

  p {
    margin: 0;
  }
}

.rf-applied {
  display: flex;
  gap: 8px;
  align-items: flex-start;
  font-size: 13px;
  font-weight: 500;
  color: var(--at-green);

  .el-icon {
    margin-top: 3px;
    font-size: 15px;
    color: var(--at-green-dot);
  }

  small {
    display: block;
    font-size: 12px;
    font-weight: 400;
    color: var(--at-muted);
  }
}

.rf-idle {
  font-size: 13px;
  color: var(--at-muted);
}

.rf-busy {
  display: flex;
  gap: 8px;
  align-items: center;
  color: var(--at-muted);
}

.rf-dots {
  display: inline-flex;
  gap: 4px;

  i {
    width: 4px;
    height: 4px;
    background: var(--at-faint);
    border-radius: 50%;
    animation: rf-pulse 1.2s ease-in-out infinite;

    &:nth-child(2) {
      animation-delay: 0.15s;
    }

    &:nth-child(3) {
      animation-delay: 0.3s;
    }
  }
}

.rf-composer {
  flex: 0 0 auto;
  padding: 12px 16px 14px;
  border-top: 1px solid var(--at-line-soft);
}

.rf-composer__foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 8px;
}

@keyframes rf-pulse {
  0%,
  80%,
  100% {
    opacity: 0.3;
  }

  40% {
    opacity: 1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .rf-dots i {
    animation: none;
  }
}

@media (max-width: 1280px) {
  .rf {
    flex-basis: 344px;
    width: 344px;
  }
}
</style>
