<script setup lang="ts">
import { ref } from 'vue';
import { ElIcon, ElInput, ElTooltip } from 'element-plus';
import { Top } from '@element-plus/icons-vue';
import { sendKeyHint, trySend } from '@/utils/jdy2-send-key';

/**
 * 问数输入框（DeepSeek / ChatGPT 式圆角大框）：上面是自适应高度的文本区，下面一行放系统标签和发送 / 停止。
 * 空白欢迎页居中放一个，有对话后贴底放一个，两处共用。
 */
const props = defineProps<{
  sending: boolean;
  disabled?: boolean;
  systemName?: string;
  /** 居中欢迎页里更高一些 */
  large?: boolean;
}>();
const emit = defineEmits<{ send: []; stop: [] }>();
const question = defineModel<string>({ required: true });

const inputRef = ref<InstanceType<typeof ElInput> | null>(null);

function onKeydown(e: Event | KeyboardEvent) {
  trySend(e, () => {
    if (!props.sending) emit('send');
  });
}

defineExpose({ focus: () => inputRef.value?.focus() });
</script>

<template>
  <div class="composer" :class="{ 'is-large': large }">
    <ElInput
      ref="inputRef"
      v-model="question"
      type="textarea"
      :autosize="large ? { minRows: 2, maxRows: 8 } : { minRows: 1, maxRows: 8 }"
      resize="none"
      :disabled="sending || disabled"
      :placeholder="sending ? 'AI 正在查询和分析…' : `给 AI 问数发送消息（${sendKeyHint()}）`"
      class="composer__input"
      @keydown="onKeydown"
    />
    <div class="composer__bar">
      <span v-if="systemName" class="composer__tag">
        <icon-local-ai-sparkle class="composer__tag-icon" />
        <span class="truncate">{{ systemName }}</span>
      </span>
      <span class="flex-1" />
      <ElTooltip :content="sending ? '停止生成' : '发送'" placement="top">
        <button
          v-if="sending"
          type="button"
          class="composer__send is-stop"
          aria-label="停止生成"
          @click="emit('stop')"
        >
          <span class="composer__stop-square" />
        </button>
        <button
          v-else
          type="button"
          class="composer__send"
          aria-label="发送"
          :disabled="!question.trim() || disabled"
          @click="emit('send')"
        >
          <ElIcon :size="16"><Top /></ElIcon>
        </button>
      </ElTooltip>
    </div>
  </div>
</template>

<style scoped lang="scss">
.composer {
  width: 100%;
  padding: 12px 12px 10px 16px;
  border: 1px solid #e5e8ef;
  border-radius: 24px;
  background: #fff;
  box-shadow:
    0 0 0 1px rgb(0 0 0 / 1%),
    0 8px 28px rgb(15 23 42 / 6%);
  transition:
    border-color 0.15s,
    box-shadow 0.15s;

  &:focus-within {
    border-color: #c9d3fb;
    box-shadow:
      0 0 0 1px rgb(77 107 254 / 6%),
      0 10px 32px rgb(77 107 254 / 10%);
  }

  &.is-large {
    padding: 16px 14px 12px 18px;
  }
}

.composer__input {
  :deep(.el-textarea__inner) {
    padding: 2px 0;
    border: 0;
    box-shadow: none;
    background: transparent;
    font-size: 15px;
    line-height: 1.7;
    color: #262626;

    &::placeholder {
      color: #a3a9b6;
    }
  }

  &.is-disabled :deep(.el-textarea__inner) {
    background: transparent;
    cursor: default;
  }
}

.composer__bar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 8px;
}

.composer__tag {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  max-width: 60%;
  height: 30px;
  padding: 0 12px;
  border: 1px solid #dbe3fd;
  border-radius: 999px;
  background: #eef2ff;
  color: #4d6bfe;
  font-size: 13px;
}

.composer__tag-icon {
  flex-shrink: 0;
  font-size: 14px;
}

.composer__send {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border: 0;
  border-radius: 50%;
  background: #4d6bfe;
  color: #fff;
  cursor: pointer;
  transition:
    background 0.15s,
    transform 0.1s;

  &:hover:not(:disabled) {
    background: #3b5bf0;
  }

  &:active:not(:disabled) {
    transform: scale(0.94);
  }

  &:disabled {
    background: #c4cdf8;
    cursor: not-allowed;
  }

  &.is-stop {
    background: #262626;

    &:hover {
      background: #000;
    }
  }
}

.composer__stop-square {
  width: 11px;
  height: 11px;
  border-radius: 2px;
  background: #fff;
}
</style>
