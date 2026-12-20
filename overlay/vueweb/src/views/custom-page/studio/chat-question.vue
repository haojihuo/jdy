<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { ElButton, ElInput, ElMessage } from 'element-plus';
import { sendKeyHint, trySend } from '@/utils/jdy2-send-key';
import { type AssistantQuestionEvent, assistantKey } from './use-assistant';

/**
 * 助手拿不准的时候问的一个问题：选项是卡片，点一个就答了；也可以不选、自己写。
 * 答过的留着答案；任务停了、没来得及答的置灰。
 */
defineOptions({ name: 'CustomPageChatQuestion' });

const props = defineProps<{ question: AssistantQuestionEvent }>();

const assistant = inject(assistantKey)!;
const text = ref('');
const sending = ref('');

const answered = computed(() => props.question.answered);
const isVoid = computed(() => answered.value?.void === true);
const open = computed(() => answered.value === null);
const canType = computed(() => props.question.allow_text || !props.question.options.length);
const answerText = computed(() => {
  const a = answered.value;
  if (!a || a.void) return '';
  const option = props.question.options.find((item) => item.id === a.option_id);
  return [option?.label, a.text].filter(Boolean).join('；') || '（已回答）';
});

async function pick(optionId: string) {
  if (sending.value || !open.value) return;
  sending.value = optionId;
  const extra = text.value.trim();
  const result = await assistant.answer(props.question.id, { option_id: optionId, ...(extra ? { text: extra } : {}) });
  sending.value = '';
  if (!result.ok) ElMessage.error(result.message);
}

async function submitText() {
  const value = text.value.trim();
  if (!value || sending.value || !open.value) return;
  sending.value = '__text';
  const result = await assistant.answer(props.question.id, { text: value });
  sending.value = '';
  if (!result.ok) ElMessage.error(result.message);
  else text.value = '';
}
</script>

<template>
  <div class="pg-ask" :class="{ 'is-open': open, 'is-void': isVoid }">
    <p class="pg-ask__text">{{ question.text }}</p>

    <template v-if="open">
      <div v-if="question.options.length" class="pg-ask__options" role="group" aria-label="选一个">
        <button
          v-for="option in question.options"
          :key="option.id"
          type="button"
          class="pg-ask__option"
          :class="{ 'is-sending': sending === option.id }"
          :disabled="sending !== ''"
          @click="pick(option.id)"
        >
          {{ option.label }}
        </button>
      </div>
      <div v-if="canType" class="pg-ask__free">
        <ElInput
          v-model="text"
          type="textarea"
          :autosize="{ minRows: 1, maxRows: 4 }"
          maxlength="1000"
          :placeholder="(question.options.length ? '都不合适？自己写' : '写下你的回答') + '（' + sendKeyHint() + '）'"
          aria-label="自己写回答"
          :disabled="sending !== ''"
          @keydown="(e: Event) => trySend(e, submitText)"
        />
        <ElButton size="small" :loading="sending === '__text'" :disabled="!text.trim() || (sending !== '' && sending !== '__text')" @click="submitText">
          回答
        </ElButton>
      </div>
    </template>

    <p v-else-if="isVoid" class="pg-ask__answer">没有回答（任务停了）</p>
    <p v-else class="pg-ask__answer">
      <span class="pg-ask__answer-label">你的回答</span>
      {{ answerText }}
    </p>
  </div>
</template>

<style lang="scss">
.pg-ask {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px 14px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);

  &.is-open {
    border-color: var(--at-blue-line);
  }

  &.is-void {
    opacity: 0.62;
  }
}

.pg-ask__text {
  margin: 0;
  font-size: 14px;
  font-weight: 500;
  line-height: 1.6;
  color: var(--at-ink);
  white-space: pre-line;
  overflow-wrap: anywhere;
}

.pg-ask__options {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.pg-ask__option {
  width: 100%;
  min-height: 40px;
  padding: 8px 12px;
  font: inherit;
  font-size: 14px;
  line-height: 1.5;
  color: var(--at-text);
  text-align: left;
  cursor: pointer;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
  transition:
    color 0.15s,
    background-color 0.15s,
    border-color 0.15s;
  overflow-wrap: anywhere;

  &:hover:not(:disabled) {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
    border-color: var(--at-blue-line);
  }

  &:disabled {
    cursor: default;
    opacity: 0.6;
  }

  &.is-sending {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
    border-color: var(--at-blue-line);
    opacity: 1;
  }
}

.pg-ask__free {
  display: flex;
  gap: 8px;
  align-items: flex-end;
}

.pg-ask__answer {
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-text);
  overflow-wrap: anywhere;
}

.pg-ask__answer-label {
  margin-right: 8px;
  color: var(--at-faint);
}
</style>
