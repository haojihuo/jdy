<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import {
  ChatDotSquare,
  Check,
  Loading as LoadingIcon,
  Promotion,
  RefreshRight,
} from '@element-plus/icons-vue';
import DOMPurify from 'dompurify';
import StandardDialog from '@/components/common/standard-dialog.vue';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { ChatMessage, ChatStatus } from '../composables/use-coze-chat';
import { listSubformContainers } from '../utils/subform-containers';

// 模板里不能直接用 navigator（Vue 模板只认白名单全局量，会变成 _ctx.navigator 而报错），放到脚本里算
const isMacLike = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/i.test(navigator.platform || navigator.userAgent);

const NON_BINDABLE_TYPES = new Set([
  'subform',
  'child_table',
  'divider',
  'tabs',
  'query',
  'select_data',
]);

const props = defineProps<{
  modelValue: boolean;
  fields: PersistedFieldSchema[];
  systemId?: number;
  columnId?: number;
  formTitle?: string;
  messages: ChatMessage[];
  status: ChatStatus;
  errorMessage: string;
}>();

const emit = defineEmits<{
  'update:modelValue': [val: boolean];
  send: [text: string];
  cancel: [];
  reset: [];
  'use-requirement': [json: Record<string, unknown>];
  'generate-direct': [json: Record<string, unknown>];
}>();

const visible = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
});

const inputText = ref('');
const chatContainer = ref<HTMLElement | null>(null);

watch(
  () => props.messages.length,
  async () => {
    await nextTick();
    scrollToBottom();
  },
);

watch(
  () => {
    const last = props.messages[props.messages.length - 1];
    return last?.content?.length ?? 0;
  },
  async () => {
    await nextTick();
    scrollToBottom();
  },
);

function scrollToBottom(): void {
  if (chatContainer.value) {
    chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
  }
}

const mainFields = computed(() =>
  props.fields.filter((f) => !f.parentId && !NON_BINDABLE_TYPES.has(f.type) && !f.tabId),
);

const subformContainers = computed(() => listSubformContainers(props.fields));

function getSubformChildren(parentId: string): PersistedFieldSchema[] {
  return props.fields.filter((f) => f.parentId === parentId && !NON_BINDABLE_TYPES.has(f.type));
}

const fieldSummary = computed(() => {
  const mainCount = mainFields.value.length;
  const sfCount = subformContainers.value.length;
  const parts = [`${mainCount} 个主表字段`];
  if (sfCount > 0) parts.push(`${sfCount} 个子表`);
  return parts.join('，');
});

const lastRequirementJson = computed(() => {
  for (let i = props.messages.length - 1; i >= 0; i -= 1) {
    if (props.messages[i].requirementJson) {
      return props.messages[i].requirementJson;
    }
  }
  return null;
});

const isBusy = computed(() => props.status === 'sending' || props.status === 'streaming');

const hasSubforms = computed(() => subformContainers.value.length !== 0);

const showTypingIndicator = computed(() => {
  if (!isBusy.value) return false;
  if (props.messages.length === 0) return false;
  const last = props.messages[props.messages.length - 1];
  return !last?.content;
});

const hasError = computed(() => props.status === 'error' && Boolean(props.errorMessage));
const hasMessages = computed(() => props.messages.length !== 0);

function onSend(): void {
  const text = inputText.value.trim();
  if (!text || isBusy.value) return;
  inputText.value = '';
  emit('send', text);
}

function onKeydown(e: KeyboardEvent): void {
  // jdy2-send-key-patched：回车换行；Ctrl（苹果上 ⌘）+回车发送；输入法拼字时不发
  if (e.key !== 'Enter' || e.isComposing || e.keyCode === 229) return;
  if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey) {
    e.preventDefault();
    onSend();
  }
}

function escapeHtml(text: string): string {
  return text
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function formatMessageContent(content: string): string {
  const masked = String(content ?? '').replace(
    /```json\s*\n[\s\S]*?\n\s*```/g,
    '[[结构化排版数据已生成]]',
  );
  const withBreaks = escapeHtml(masked)
    .replace(
      /\[\[结构化排版数据已生成\]\]/g,
      '<div class="chat-json-block">[结构化排版数据已生成 ✅]</div>',
    )
    .replace(/\n/g, '<br>');
  return DOMPurify.sanitize(withBreaks, {
    ALLOWED_TAGS: ['br', 'div'],
    ALLOWED_ATTR: ['class'],
  });
}

function onUseRequirement(): void {
  if (lastRequirementJson.value) {
    emit('use-requirement', lastRequirementJson.value);
  }
}

function onGenerateDirect(): void {
  if (lastRequirementJson.value) {
    emit('generate-direct', lastRequirementJson.value);
  }
}

const quickPrompts = ['帮我做个打印模板', '生成一个简洁的模板，只要关键字段', '需要签字区和备注区'];

function onQuickPrompt(text: string): void {
  if (isBusy.value) return;
  emit('send', text);
}

function onRetry(): void {
  const lastUserMsg = props.messages.filter((m) => m.role === 'user').pop();
  if (lastUserMsg?.content) {
    emit('send', lastUserMsg.content);
  }
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="AI 智能排版助手"
    width="780px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
    :close-on-press-escape="!isBusy"
    :show-close="!isBusy"
    class="ai-chat-dialog"
  >
    <div class="chat-layout">
      <!-- Context info bar -->
      <div class="chat-context-bar">
        <ElIcon><ChatDotSquare /></ElIcon>
        <span>
          当前表单：
          <strong>{{ formTitle || '未命名表单' }}</strong>
        </span>
        <ElTag size="small" type="info">{{ fieldSummary }}</ElTag>
        <div v-if="hasSubforms" class="context-subforms">
          <ElTag v-for="sf in subformContainers" :key="sf.id" size="small">
            {{ sf.label }}（{{ getSubformChildren(sf.id).length }} 字段）
          </ElTag>
        </div>
      </div>

      <!-- Message area -->
      <div ref="chatContainer" class="chat-messages">
        <!-- Welcome message when empty -->
        <div v-if="!hasMessages" class="chat-welcome">
          <div class="welcome-icon">🤖</div>
          <div class="welcome-title">你好！我是打印模板排版助手</div>
          <div class="welcome-desc">
            告诉我你想要什么样的打印模板，我会为你规划排版方案。
            <br />
            确认方案后，系统会自动生成模板。
          </div>
          <div class="quick-prompts">
            <button
              v-for="(prompt, idx) in quickPrompts"
              :key="idx"
              class="quick-prompt-btn"
              :disabled="isBusy"
              @click="onQuickPrompt(prompt)"
            >
              {{ prompt }}
            </button>
          </div>
        </div>

        <!-- Messages -->
        <div
          v-for="(msg, idx) in messages"
          :key="idx"
          class="chat-message"
          :class="`chat-message--${msg.role}`"
        >
          <div class="chat-avatar">
            {{ msg.role === 'user' ? '👤' : '🤖' }}
          </div>
          <div class="chat-bubble">
            <!-- eslint-disable-next-line vue/no-v-html -->
            <div class="chat-text" v-html="formatMessageContent(msg.content)" />
            <!-- Requirement JSON action buttons -->
            <div v-if="msg.requirementJson" class="chat-action-bar">
              <ElAlert
                title="排版方案已确认，可以生成模板了"
                type="success"
                :closable="false"
                show-icon
                class="req-alert"
              />
              <div class="req-actions">
                <ElButton type="primary" @click="onGenerateDirect">
                  <ElIcon class="mr-4px"><Check /></ElIcon>
                  生成模板
                </ElButton>
              </div>
            </div>
          </div>
        </div>

        <!-- Streaming indicator -->
        <div v-if="showTypingIndicator" class="chat-message chat-message--assistant">
          <div class="chat-avatar">🤖</div>
          <div class="chat-bubble">
            <div class="chat-typing">
              <span class="typing-dot" />
              <span class="typing-dot" />
              <span class="typing-dot" />
            </div>
          </div>
        </div>

        <!-- Error message -->
        <div v-if="hasError" class="chat-error">
          <ElAlert :title="errorMessage" type="error" :closable="false" show-icon />
          <ElButton size="small" class="retry-btn" @click="onRetry">
            <ElIcon><RefreshRight /></ElIcon>
            重试
          </ElButton>
        </div>
      </div>

      <!-- Input area -->
      <div class="chat-input-area">
        <ElInput
          v-model="inputText"
          type="textarea"
          :rows="2"
          :disabled="isBusy"
          placeholder="输入你的需求，如：帮我做个打印模板"
          resize="none"
          @keydown="onKeydown"
        />
        <!-- jdy2-send-key-hint -->
        <div style="font-size: 12px; color: #a8abb2; text-align: right">{{ isMacLike ? '回车换行，⌘/Ctrl+回车发送' : '回车换行，Ctrl+回车发送' }}</div>
        <div class="chat-input-actions">
          <span v-if="isBusy" class="streaming-hint">
            <ElIcon class="spin-icon"><LoadingIcon /></ElIcon>
            AI 正在思考...
          </span>
          <span v-if="lastRequirementJson && !isBusy" class="generate-hint">
            方案已就绪，点击右侧「生成模板」或继续对话修改
          </span>
          <div class="input-buttons">
            <ElButton
              v-if="lastRequirementJson && !isBusy"
              type="primary"
              size="small"
              @click="onGenerateDirect"
            >
              <ElIcon class="mr-4px"><Check /></ElIcon>
              生成模板
            </ElButton>
            <ElButton
              :icon="Promotion"
              type="primary"
              :disabled="!inputText.trim() || isBusy"
              circle
              size="small"
              @click="onSend"
            />
          </div>
        </div>
      </div>
    </div>

    <template #footer>
      <div class="chat-footer">
        <ElButton v-if="hasMessages" text type="info" @click="emit('reset')">
          <ElIcon class="mr-4px"><RefreshRight /></ElIcon>
          重新开始
        </ElButton>
        <ElButton @click="visible = false">关闭</ElButton>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.chat-layout {
  display: flex;
  flex-direction: column;
  height: 520px;
}

.chat-context-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  background: #f0f7ff;
  border-radius: 6px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  margin-bottom: 8px;
  flex-wrap: wrap;
  flex-shrink: 0;
}

.context-subforms {
  display: flex;
  gap: 4px;
  margin-left: 4px;
}

.chat-messages {
  flex: 1;
  overflow-y: auto;
  padding: 8px 4px;
  min-height: 0;
}

.chat-welcome {
  text-align: center;
  padding: 40px 20px 20px;

  .welcome-icon {
    font-size: 40px;
    margin-bottom: 12px;
  }
  .welcome-title {
    font-size: 18px;
    font-weight: 600;
    color: var(--el-text-color-primary);
    margin-bottom: 8px;
  }
  .welcome-desc {
    font-size: 14px;
    color: var(--el-text-color-secondary);
    line-height: 1.6;
  }
}

.quick-prompts {
  display: flex;
  gap: 8px;
  justify-content: center;
  flex-wrap: wrap;
  margin-top: 20px;
}

.quick-prompt-btn {
  padding: 8px 16px;
  border: 1px solid var(--el-border-color);
  border-radius: 18px;
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  font-size: 13px;
  cursor: pointer;
  transition: all 0.2s;

  &:hover:not(:disabled) {
    border-color: var(--el-color-primary);
    color: var(--el-color-primary);
    background: #f0f7ff;
  }

  &:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }
}

.chat-message {
  display: flex;
  gap: 8px;
  margin-bottom: 12px;
  align-items: flex-start;

  &--user {
    flex-direction: row-reverse;

    .chat-bubble {
      background: var(--el-color-primary);
      color: #fff;
      border-radius: 12px 2px 12px 12px;
    }

    .chat-text :deep(.chat-json-block) {
      background: rgba(255, 255, 255, 0.2);
      color: #fff;
    }
  }

  &--assistant {
    .chat-bubble {
      background: #f5f7fa;
      color: var(--el-text-color-primary);
      border-radius: 2px 12px 12px 12px;
    }
  }
}

.chat-avatar {
  width: 32px;
  height: 32px;
  border-radius: 50%;
  background: #f0f2f5;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
  flex-shrink: 0;
}

.chat-bubble {
  max-width: 75%;
  padding: 10px 14px;
  font-size: 14px;
  line-height: 1.6;
  word-break: break-word;
}

.chat-text {
  :deep(.chat-json-block) {
    display: inline-block;
    margin: 6px 0;
    padding: 6px 12px;
    background: #f0f9eb;
    border-radius: 4px;
    font-size: 12px;
    color: #67c23a;
    font-weight: 600;
  }
}

.chat-action-bar {
  margin-top: 10px;
}

.req-alert {
  margin-bottom: 8px;
}

.req-actions {
  display: flex;
  gap: 8px;
}

.chat-typing {
  display: flex;
  gap: 4px;
  padding: 4px 0;
}

.typing-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--el-text-color-placeholder);
  animation: typing-bounce 1.4s ease-in-out infinite;

  &:nth-child(2) {
    animation-delay: 0.2s;
  }
  &:nth-child(3) {
    animation-delay: 0.4s;
  }
}

@keyframes typing-bounce {
  0%,
  80%,
  100% {
    transform: translateY(0);
  }
  40% {
    transform: translateY(-6px);
  }
}

.chat-error {
  padding: 8px 40px;
  display: flex;
  align-items: center;
  gap: 8px;
}

.retry-btn {
  flex-shrink: 0;
}

.chat-input-area {
  flex-shrink: 0;
  border-top: 1px solid var(--el-border-color-lighter);
  padding-top: 8px;
}

.chat-input-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 6px;
}

.streaming-hint {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 12px;
  color: var(--el-color-primary);
}

.generate-hint {
  font-size: 12px;
  color: var(--el-color-success);
}

.input-buttons {
  display: flex;
  gap: 6px;
  align-items: center;
}

.spin-icon {
  animation: spin 1.2s linear infinite;
}

@keyframes spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}

.chat-footer {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}

.mr-4px {
  margin-right: 4px;
}
</style>
