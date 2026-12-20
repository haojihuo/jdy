<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElCheckboxGroup, ElInput } from 'element-plus';
import type { AiClarifyView, AiQuestion } from '@/service/api/ai-generator';
import type { AiStudioClarifyRounds } from '@/service/api/ai-studio';
import CardShell from './chat/card-shell.vue';

defineOptions({ name: 'AiStudioClarifyCard' });

const props = defineProps<{
  clarify: AiClarifyView;
  /** 追问到第几轮了。没有专家时 can_ask_again 恒为 false */
  rounds: AiStudioClarifyRounds;
  /** 有专家才有推荐答案可采用 */
  hasExpert: boolean;
  busy: boolean;
}>();

const emit = defineEmits<{
  (
    e: 'confirm',
    payload: { selected_module_keys: string[]; answers: Record<string, string[]> },
  ): void;
  (e: 'adopt'): void;
  (e: 'askAgain'): void;
}>();

/** 用户自己填的做法在答案里的写法。和后端 ClarifyService::CUSTOM_PREFIX 一致 */
const CUSTOM_PREFIX = 'custom:';
const CUSTOM_MAX = 100;

const selectedModules = ref<string[]>([]);
/** 每题勾了哪些选项 key（不含自填） */
const answers = reactive<Record<string, string[]>>({});
/** 每题的「其他（自己填）」 */
const custom = reactive<Record<string, { on: boolean; text: string }>>({});

/**
 * 复核之后追加的追问：只显示这几道题，模块、摘要、推荐按钮都不再出现 ——
 * 用户已经确认过一遍了，再让他从头看一遍等于说「刚才那些白点了」。
 */
const followUp = computed(() => (props.clarify.follow_up_keys?.length ?? 0) > 0);

const questions = computed<AiQuestion[]>(() => {
  if (!followUp.value) return props.clarify.questions;
  const keys = new Set(props.clarify.follow_up_keys ?? []);
  return props.clarify.questions.filter((q) => keys.has(q.key));
});

/**
 * 每次 AI 重新拆解需求都要重新回显：模块和问题都可能整套换掉，
 * 沿用上一轮的勾选会留下已经不存在的模块 key。
 */
watch(
  () => props.clarify,
  (next) => {
    selectedModules.value = next.selected_module_keys.length
      ? [...next.selected_module_keys]
      : next.modules.filter((m) => m.recommended || m.selected).map((m) => m.key);

    // 整份换掉而不是逐个 delete：上一轮的问题可能一个都不剩
    Object.keys(answers).forEach((key) => {
      answers[key] = [];
    });
    Object.keys(custom).forEach((key) => {
      custom[key] = { on: false, text: '' };
    });

    next.questions.forEach((question) => {
      const saved = next.answers[question.key] ?? [];
      const savedCustom = saved.find((v) => v.startsWith(CUSTOM_PREFIX));
      custom[question.key] = {
        on: savedCustom !== undefined,
        text: savedCustom ? savedCustom.slice(CUSTOM_PREFIX.length) : '',
      };

      const picked = saved.filter((v) => !v.startsWith(CUSTOM_PREFIX));
      if (picked.length || savedCustom) {
        answers[question.key] = picked;
        return;
      }

      // 追问题不预填推荐：这几题就是因为推荐答案拿不准才问的
      if (question.follow_up) {
        answers[question.key] = [];
        return;
      }

      const recommended = question.options.filter((o) => o.recommended).map((o) => o.key);
      answers[question.key] = question.type === 'single' ? recommended.slice(0, 1) : recommended;
    });
  },
  { immediate: true, deep: false },
);

function customText(key: string) {
  return (custom[key]?.text ?? '').trim().slice(0, CUSTOM_MAX);
}

/** 这一题算答了没有：勾了选项，或者自填里有字 */
function answered(key: string) {
  return (answers[key] ?? []).length > 0 || (custom[key]?.on && customText(key) !== '');
}

/** 必答题没答完就别让他往下走，否则 AI 只能靠猜 */
const unanswered = computed(() => questions.value.filter((q) => q.required && !answered(q.key)));

/** 勾了「其他」却一个字没写：这一项不算数，提醒一下 */
const emptyCustom = computed(() =>
  questions.value.filter((q) => custom[q.key]?.on && customText(q.key) === ''),
);

const canConfirm = computed(
  () =>
    !props.busy &&
    (followUp.value || selectedModules.value.length > 0) &&
    unanswered.value.length === 0 &&
    emptyCustom.value.length === 0,
);

/** 专家给了推荐才值得摆出「全部采用」，否则那个按钮点了什么也不会变 */
const hasRecommendations = computed(() =>
  props.clarify.questions.some((q) => q.options.some((o) => o.recommended)),
);

const roundText = computed(() => `第 ${props.rounds.round} 轮，最多 ${props.rounds.max_rounds} 轮`);

/** 单选题也允许多勾：业务上「先签合同」和「先打款」可能都存在 */
function typeHint(question: AiQuestion) {
  return question.type === 'single' ? '一般选一项' : '可多选';
}

function onToggleCustom(key: string, on: boolean) {
  custom[key] = { on, text: custom[key]?.text ?? '' };
}

/** 一题的最终答案：选项 key + 自填（有字才算） */
function answerOf(key: string): string[] {
  const picked = [...(answers[key] ?? [])];
  if (custom[key]?.on && customText(key) !== '') {
    picked.push(CUSTOM_PREFIX + customText(key));
  }
  return picked;
}

function confirm() {
  if (!canConfirm.value) return;

  // 服务端是整份覆盖答案的：追问那一轮只改了几题，其余题要把已有答案原样带回去
  const merged: Record<string, string[]> = {};
  props.clarify.questions.forEach((q) => {
    merged[q.key] = followUp.value && !(props.clarify.follow_up_keys ?? []).includes(q.key)
      ? [...(props.clarify.answers[q.key] ?? [])]
      : answerOf(q.key);
  });

  emit('confirm', {
    selected_module_keys: followUp.value
      ? [...props.clarify.selected_module_keys]
      : [...selectedModules.value],
    answers: merged,
  });
}
</script>

<template>
  <CardShell :title="followUp ? '还有几处想和你确认' : '我这样理解你的需求'" :meta="rounds.round > 1 ? roundText : ''">
    <p class="clarify__lead">
      {{ followUp ? '模块就按刚才选的来。下面几题答完，我就开始规划目录。' : clarify.summary }}
    </p>

    <!-- 推荐答案摆在最上面：多数客户对专业问题没有意见，专家的推荐就是他要的答案 -->
    <div v-if="!followUp && hasExpert && hasRecommendations" class="clarify__adopt">
      <ElButton size="small" :disabled="busy" @click="emit('adopt')">全部按推荐来</ElButton>
      <span class="hint">不想逐题看，点这里直接往下走</span>
    </div>

    <div v-if="!followUp" class="clarify__q">
      <div class="clarify__title">
        要做哪些模块
        <span class="hint">已选 {{ selectedModules.length }} / {{ clarify.modules.length }}</span>
      </div>
      <ElCheckboxGroup v-model="selectedModules" class="choices">
        <ElCheckbox v-for="module in clarify.modules" :key="module.key" :value="module.key">
          {{ module.name }}
          <span v-if="module.description" class="hint">{{ module.description }}</span>
        </ElCheckbox>
      </ElCheckboxGroup>
    </div>

    <div v-for="(question, index) in questions" :key="question.key" class="clarify__q">
      <div class="clarify__title">
        {{ index + 1 }}. {{ question.title }}
        <span class="hint">{{ question.required ? '必答，' : '' }}{{ typeHint(question) }}</span>
      </div>
      <div v-if="question.why" class="hint clarify__why">{{ question.why }}</div>

      <ElCheckboxGroup v-model="answers[question.key]" class="choices">
        <ElCheckbox v-for="option in question.options" :key="option.key" :value="option.key">
          {{ option.label }}<span v-if="option.recommended" class="rec">推荐</span>
        </ElCheckbox>
      </ElCheckboxGroup>

      <!-- 选项里没有他的做法时，让他自己说。勾上才展开输入框 -->
      <div class="choices">
        <ElCheckbox
          :model-value="custom[question.key]?.on ?? false"
          @update:model-value="(v) => onToggleCustom(question.key, v === true)"
        >
          其他，我自己写
        </ElCheckbox>
      </div>
      <ElInput
        v-if="custom[question.key]?.on"
        v-model="custom[question.key].text"
        class="clarify__custom"
        size="small"
        :maxlength="CUSTOM_MAX"
        show-word-limit
        placeholder="用一句话说说你们的做法"
      />
    </div>

    <template #footer>
      <ElButton type="primary" size="small" :disabled="!canConfirm" @click="confirm">
        {{ followUp ? '答好了，继续' : '就这样，规划目录' }}
      </ElButton>
      <!-- 再问一轮就多等一次，值不值由用户决定，不自动进行 -->
      <ElButton v-if="!followUp && rounds.can_ask_again" size="small" :disabled="busy" @click="emit('askAgain')">
        再问细一点
      </ElButton>
      <span v-if="unanswered.length" class="clarify__warn">还有 {{ unanswered.length }} 道必答题没选</span>
      <span v-else-if="emptyCustom.length" class="clarify__warn">「其他」里还没写内容</span>
    </template>
  </CardShell>
</template>

<style scoped lang="scss">
.clarify__lead {
  margin: 0;
}

.clarify__adopt {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 10px;
  margin-top: 10px;
}

.clarify__q {
  margin-top: 14px;
}

.clarify__title {
  margin-bottom: 2px;
  font-weight: 600;
  color: var(--el-text-color-primary);

  .hint {
    margin-left: 4px;
    font-weight: 400;
  }
}

.clarify__why {
  margin-bottom: 2px;
}

.clarify__custom {
  margin: 2px 0 0 22px;
  width: calc(100% - 22px);
}

.clarify__warn {
  font-size: 12px;
  color: var(--el-color-warning-dark-2);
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
