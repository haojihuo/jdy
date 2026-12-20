<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import { ElButton, ElRadio, ElRadioGroup } from 'element-plus';
import type { AiStudioProposalQuestion } from '@/service/api/ai-studio';

defineOptions({ name: 'AiStudioQuestionCard' });

const props = defineProps<{
  questions: AiStudioProposalQuestion[];
  busy: boolean;
}>();

const emit = defineEmits<{
  (e: 'submit', answers: Record<string, string>): void;
}>();

/**
 * 每题默认落在 AI 推荐的选项上。
 *
 * 这些问题是 AI 拿不准才问的，但多数客户对「过程控制人要不要审批工单」同样没有
 * 强烈意见 —— 推荐项就是他要的答案，一路点「按这些答案继续」比逐题作答自然得多。
 */
const answers = reactive<Record<string, string>>({});

watch(
  () => props.questions,
  (next) => {
    Object.keys(answers).forEach((key) => {
      delete answers[key];
    });
    next.forEach((q) => {
      answers[q.id] = q.recommended || q.options[0] || '';
    });
  },
  { immediate: true },
);

const complete = computed(() => props.questions.every((q) => (answers[q.id] ?? '') !== ''));

function submit() {
  if (!complete.value) return;
  emit('submit', { ...answers });
}
</script>

<template>
  <div class="questions">
    <div class="questions__lead">
      有 {{ questions.length }} 处想和你确认，<span class="hint">已按推荐选好，不改也可以直接继续</span>
    </div>

    <div v-for="(q, index) in questions" :key="q.id" class="questions__q">
      <div class="questions__title">{{ index + 1 }}. {{ q.text }}</div>
      <ElRadioGroup v-model="answers[q.id]" class="choices" :disabled="busy">
        <ElRadio v-for="opt in q.options" :key="opt" :value="opt">
          {{ opt }}<span v-if="opt === q.recommended" class="rec">推荐</span>
        </ElRadio>
      </ElRadioGroup>
    </div>

    <ElButton size="small" :disabled="busy || !complete" @click="submit">按这些答案调整方案</ElButton>
  </div>
</template>

<style scoped lang="scss">
.questions {
  padding-top: 10px;
  border-top: 1px solid var(--el-border-color-lighter);
}

.questions__lead,
.questions__title {
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.questions__lead .hint {
  font-weight: 400;
}

.questions__q {
  margin: 8px 0 10px;
}

.choices {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;

  :deep(.el-checkbox),
  :deep(.el-radio) {
    height: auto;
    align-items: flex-start;
    margin-right: 0;
    padding: 3px 0;
    white-space: normal;
  }

  :deep(.el-checkbox__input),
  :deep(.el-radio__input) {
    margin-top: 3px;
  }

  :deep(.el-checkbox__label),
  :deep(.el-radio__label) {
    font-size: 13px;
    line-height: 1.55;
    color: var(--el-text-color-primary);
  }
}

.hint {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.rec {
  margin-left: 6px;
  font-size: 12px;
  color: var(--el-color-primary);
}
</style>
