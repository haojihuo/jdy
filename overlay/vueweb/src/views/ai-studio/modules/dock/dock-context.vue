<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElMessage, ElMessageBox, ElProgress, ElTag } from 'element-plus';
import {
  type AiConversationKind,
  type AiConversationView,
  clearConversation,
  compressConversation,
  conversationErrorMessage,
  fetchConversation,
} from '@/service/api/ai-conversation';
import DockEmpty from './dock-empty.vue';
import { shortTime } from './dock-model';

/**
 * 对话上下文（R3）：这个对话 AI 现在记得什么——较早对话整理成的要点、用户提过的要求、已经定下的事、
 * 最近的原话、发过的附件、记忆用了多少；可以手动整理，也可以清空、新开话题。
 *
 * 工作台悬浮窗、AI 鼠标搭建的浮窗、AI 问数、教程问答共用这一个面板（kind 不同）。
 */
defineOptions({ name: 'AiStudioDockContext' });

const props = defineProps<{
  kind: AiConversationKind;
  sessionId: number;
  readonly?: boolean;
  /** 正在回答时不让整理 / 清空，免得和这一问抢 */
  busy?: boolean;
  /** 变了就重新取（比如一轮跑完） */
  refreshKey?: number | string;
}>();

const view = ref<AiConversationView | null>(null);
const failed = ref(false);
const loading = ref(false);
const working = ref<'' | 'compress' | 'clear'>('');
const showRecent = ref(false);

async function load() {
  if (!props.sessionId) return;
  loading.value = true;
  try {
    view.value = await fetchConversation(props.kind, props.sessionId);
    failed.value = false;
  } catch {
    failed.value = true;
  } finally {
    loading.value = false;
  }
}

watch(() => [props.kind, props.sessionId, props.refreshKey], load, { immediate: true });

const fmt = (n: number) => n.toLocaleString('zh-CN');

const meterStatus = computed(() => {
  const p = view.value?.used_percent ?? 0;
  if (p >= 90) return 'exception';
  if (p >= 70) return 'warning';
  return undefined;
});

const empty = computed(() => {
  const v = view.value;
  return !!v && !v.summary && v.kept_count === 0 && v.constraints.length === 0 && v.decisions.length === 0;
});

const noteText = computed(() => {
  const v = view.value;
  if (!v) return '';
  const parts: string[] = [];
  if (v.kept_count > 0) parts.push(`AI 记得最近 ${v.kept_count} ${v.unit}原话`);
  if (v.folded_count > 0) parts.push(`更早的 ${v.folded_count} ${v.unit}已整理成下面的要点`);
  if (v.waiting_count > 0) parts.push(`另有 ${v.waiting_count} ${v.unit}超出了，你下一次说话时会自动整理`);
  return parts.join('；');
});

async function compress() {
  if (working.value) return;
  working.value = 'compress';
  try {
    const next = await compressConversation(props.kind, props.sessionId);
    view.value = next;
    const r = next.result;
    if (r?.status === 'done') ElMessage.success(r.message);
    else if (r) ElMessage.info(r.message);
  } catch (e) {
    ElMessage.error(conversationErrorMessage(e, '这次没整理成，请稍后再试'));
  } finally {
    working.value = '';
  }
}

async function clear() {
  if (working.value) return;
  try {
    await ElMessageBox.confirm(
      '清空后，前面的对话和整理好的要点都不再交给 AI，相当于新开一个话题。对话记录还在，已经做好的东西不受影响。',
      '清空记忆，新开话题？',
      { confirmButtonText: '清空', cancelButtonText: '再想想', type: 'warning' },
    );
  } catch {
    return;
  }
  working.value = 'clear';
  try {
    view.value = await clearConversation(props.kind, props.sessionId);
    ElMessage.success(view.value.result?.message ?? '已经新开话题');
  } catch (e) {
    ElMessage.error(conversationErrorMessage(e, '没清空成，请稍后再试'));
  } finally {
    working.value = '';
  }
}

defineExpose({ reload: load });
</script>

<template>
  <div class="dock-context">
    <DockEmpty v-if="failed" title="这一页没读出来" hint="可能是网络不稳，不影响正在进行的对话。">
      <button type="button" class="dock-context__retry" @click="load">再试一次</button>
    </DockEmpty>

    <template v-else-if="view">
      <!-- 记忆用了多少 -->
      <div class="dock-context__meter">
        <div class="flex items-baseline justify-between gap-2">
          <span class="text-13px font-600">AI 的记忆用了 {{ view.used_percent }}%</span>
          <span class="text-12px text-[var(--el-text-color-secondary)]">约 {{ fmt(view.used_chars) }} / {{ fmt(view.budget_chars) }} 字</span>
        </div>
        <ElProgress :percentage="view.used_percent" :status="meterStatus" :show-text="false" :stroke-width="8" class="mt-1.5" />
        <p v-if="noteText" class="mb-0 mt-2 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">{{ noteText }}。</p>
        <p class="mb-0 mt-1 text-12px text-[var(--el-text-color-placeholder)] leading-relaxed">
          超过 {{ view.auto_limit.count }} {{ view.unit }}或 {{ fmt(view.auto_limit.chars) }} 字时，AI 会自动把较早的部分整理成要点，只留最近 {{ view.auto_limit.keep }} {{ view.unit }}原话。
        </p>
      </div>

      <DockEmpty v-if="empty" title="这个对话还没有内容" hint="说过的话、提过的要求，AI 都会记着；对话变长后会自动整理成要点。" />

      <template v-else>
        <section class="dock-context__block">
          <h4>较早对话的要点</h4>
          <p v-if="view.summary" class="m-0 whitespace-pre-wrap text-13px leading-relaxed">{{ view.summary }}</p>
          <p v-else-if="view.fresh_after_clear" class="m-0 text-13px text-[var(--el-text-color-secondary)]">
            已新开话题，之前的对话 AI 不再参考；新话题还没整理过，AI 记得新话题的全部原话。
          </p>
          <p v-else class="m-0 text-13px text-[var(--el-text-color-secondary)]">还没整理过，对话不长，AI 记得全部原话。</p>
        </section>

        <section v-if="view.constraints.length" class="dock-context__block">
          <h4>你提过的要求</h4>
          <ul>
            <li v-for="(c, i) in view.constraints" :key="i">{{ c }}</li>
          </ul>
        </section>

        <section v-if="view.decisions.length" class="dock-context__block">
          <h4>已经定下的事</h4>
          <ul>
            <li v-for="(d, i) in view.decisions" :key="i">{{ d }}</li>
          </ul>
        </section>

        <section v-if="view.attachments.length" class="dock-context__block">
          <h4>这次对话发过的附件</h4>
          <ul class="dock-context__files">
            <li v-for="a in view.attachments" :key="a.id">
              <span class="min-w-0 flex-1 truncate" :title="a.filename">{{ a.filename }}</span>
              <ElTag v-if="a.in_use" size="small" type="success" disable-transitions>AI 现在能看</ElTag>
              <ElTag v-else size="small" type="info" disable-transitions>这件事办完了，提到文件名会再看</ElTag>
            </li>
          </ul>
        </section>

        <section v-if="view.recent.length" class="dock-context__block">
          <button type="button" class="dock-context__toggle" :aria-expanded="showRecent" @click="showRecent = !showRecent">
            {{ showRecent ? '收起' : '看看' }} AI 记得的最近原话
          </button>
          <ol v-if="showRecent" class="dock-context__recent">
            <li v-for="(u, i) in view.recent" :key="i">
              <div v-for="(l, j) in u.lines" :key="j" :class="l.role === 'user' ? 'is-user' : 'is-ai'">
                <b>{{ l.role === 'user' ? '你' : 'AI' }}：</b>{{ l.text }}
              </div>
            </li>
          </ol>
        </section>
      </template>

      <div class="dock-context__actions">
        <ElButton
          size="small"
          :loading="working === 'compress'"
          :disabled="readonly || busy || !view.can_compress || working === 'clear'"
          @click="compress"
        >
          现在整理
        </ElButton>
        <ElButton
          size="small"
          type="danger"
          plain
          :loading="working === 'clear'"
          :disabled="readonly || busy || empty || working === 'compress'"
          @click="clear"
        >
          清空记忆，新开话题
        </ElButton>
      </div>
      <p class="mb-0 mt-2 text-12px text-[var(--el-text-color-placeholder)] leading-relaxed">
        整理由 AI 完成，会用掉少量点数<template v-if="view.compress_count">；已整理 {{ view.compress_count }} 次，共用了 {{ view.points_total }} 点</template
        ><template v-if="view.compressed_at">，最近一次 {{ shortTime(view.compressed_at) }}</template
        ><template v-if="view.cleared_at">；{{ shortTime(view.cleared_at) }} 新开过话题</template>。
        <template v-if="busy">AI 正在回答，答完再整理或清空。</template>
      </p>
    </template>

    <p v-else-if="loading" class="text-13px text-[var(--el-text-color-secondary)]">正在读取…</p>
  </div>
</template>

<style scoped>
.dock-context__meter {
  padding: 12px 14px;
  margin-bottom: 14px;
  border-radius: 8px;
  background: var(--el-fill-color-extra-light);
  border: 1px solid var(--el-border-color-lighter);
}

.dock-context__block {
  margin-bottom: 14px;
}

.dock-context__block h4 {
  margin: 0 0 6px;
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.dock-context__block ul {
  margin: 0;
  padding-left: 18px;
  font-size: 13px;
  line-height: 1.7;
}

.dock-context__files {
  list-style: none;
  padding-left: 0 !important;
}

.dock-context__files li {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 2px 0;
}

.dock-context__toggle {
  padding: 0;
  font-size: 13px;
  color: var(--el-color-primary);
  cursor: pointer;
  border: none;
  background: none;
}

.dock-context__recent {
  margin: 8px 0 0;
  padding-left: 18px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-regular);
}

.dock-context__recent li {
  margin-bottom: 6px;
}

.dock-context__recent .is-user b {
  color: var(--el-color-primary);
}

.dock-context__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 6px;
}

.dock-context__retry {
  padding: 4px 12px;
  font-size: 13px;
  color: var(--el-color-primary);
  cursor: pointer;
  border: 1px solid var(--el-border-color);
  border-radius: 4px;
  background: var(--el-bg-color);
}
</style>
