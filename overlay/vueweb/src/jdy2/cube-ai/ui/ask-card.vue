<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import type { AiClarifyView, AiQuestion } from '@/service/api/ai-generator';

/**
 * 开工前的提问：一次只问一件，点一下就答完。
 * 每题都有推荐答案和「先留空」；想快一点可以全部按推荐来。
 */
defineOptions({ name: 'CubeAiAskCard' });

const props = defineProps<{ clarify: AiClarifyView; busy: boolean }>();
const emit = defineEmits<{
  confirm: [payload: { selected_module_keys: string[]; answers: Record<string, string[]> }];
  adopt: [];
}>();

/** 和后端约好的：自己写的答案带这个前缀 */
const CUSTOM = 'custom:';
const BLANK = `${CUSTOM}还没想好，先留空`;

const followUp = computed(() => (props.clarify.follow_up_keys?.length ?? 0) > 0);
const questions = computed<AiQuestion[]>(() => {
  const keys = new Set(props.clarify.follow_up_keys ?? []);
  return followUp.value ? props.clarify.questions.filter((q) => keys.has(q.key)) : props.clarify.questions;
});

const answers = reactive<Record<string, string[]>>({});
const modules = ref<string[]>([]);
const step = ref(0);
const editingModules = ref(false);
const typing = ref(false);
const own = ref('');

watch(
  () => props.clarify,
  (next) => {
    Object.keys(answers).forEach((k) => Reflect.deleteProperty(answers, k));
    modules.value = next.selected_module_keys.length
      ? [...next.selected_module_keys]
      : next.modules.filter((m) => m.recommended || m.selected).map((m) => m.key);
    step.value = 0;
    typing.value = false;
    own.value = '';
  },
  { immediate: true },
);

const current = computed(() => questions.value[step.value] ?? null);
const multiple = computed(() => current.value?.type === 'multiple');
const moduleNames = computed(() =>
  props.clarify.modules.filter((m) => modules.value.includes(m.key)).map((m) => m.name),
);

function label(q: AiQuestion) {
  return (answers[q.key] ?? [])
    .map((v) => (v === BLANK ? '先留空' : v.startsWith(CUSTOM) ? v.slice(CUSTOM.length) : q.options.find((o) => o.key === v)?.label))
    .filter(Boolean)
    .join('、');
}

function finish() {
  const merged: Record<string, string[]> = {};
  props.clarify.questions.forEach((q) => {
    merged[q.key] = answers[q.key] ?? [...(props.clarify.answers[q.key] ?? [])];
  });
  emit('confirm', { selected_module_keys: [...modules.value], answers: merged });
}

function next() {
  typing.value = false;
  own.value = '';
  step.value += 1;
  if (step.value >= questions.value.length) finish();
}

function choose(value: string) {
  const q = current.value;
  if (!q || props.busy) return;
  if (multiple.value && value !== BLANK) {
    const picked = (answers[q.key] ?? []).filter((v) => v !== BLANK);
    answers[q.key] = picked.includes(value) ? picked.filter((v) => v !== value) : [...picked, value];
    return;
  }
  answers[q.key] = [value];
  next();
}

function submitOwn() {
  const q = current.value;
  const text = own.value.trim().slice(0, 100);
  if (!q || !text || props.busy) return;
  answers[q.key] = multiple.value ? [...(answers[q.key] ?? []).filter((v) => v !== BLANK), CUSTOM + text] : [CUSTOM + text];
  next();
}

function back() {
  step.value = Math.max(0, step.value - 1);
  typing.value = false;
}

function toggleModule(key: string) {
  modules.value = modules.value.includes(key) ? modules.value.filter((k) => k !== key) : [...modules.value, key];
}
</script>

<template>
  <div class="cai-m">
    <template v-if="step === 0 && !followUp">
      <div v-if="clarify.summary">{{ clarify.summary }}</div>
      <div v-if="clarify.modules.length" class="cai-meta">
        打算做：{{ moduleNames.join('、') || '还没选' }}
        <button type="button" class="cai-link" :aria-expanded="editingModules" @click="editingModules = !editingModules">
          {{ editingModules ? '选好了' : '改一改' }}
        </button>
      </div>
      <div v-if="editingModules" class="cai-chips">
        <button
          v-for="m in clarify.modules"
          :key="m.key"
          type="button"
          class="cai-chip"
          :class="{ 'is-on': modules.includes(m.key) }"
          :aria-pressed="modules.includes(m.key)"
          @click="toggleModule(m.key)"
        >
          {{ m.name }}<small v-if="m.description">{{ m.description }}</small>
        </button>
      </div>
    </template>

    <div v-for="q in questions.slice(0, step)" :key="q.key" class="cai-meta">{{ q.title }} 你选了：{{ label(q) }}</div>

    <div v-if="current" class="cai-ask">
      <div class="cai-ask__title">
        {{ questions.length === 1 ? '只问一件事：' : `第 ${step + 1} 问，共 ${questions.length} 问：` }}{{ current.title }}
      </div>
      <div v-if="current.why" class="cai-meta">{{ current.why }}</div>
      <div class="cai-chips" role="group" :aria-label="current.title">
        <button
          v-for="o in current.options"
          :key="o.key"
          type="button"
          class="cai-chip"
          :class="{ 'is-on': (answers[current.key] ?? []).includes(o.key) }"
          :aria-pressed="multiple ? (answers[current.key] ?? []).includes(o.key) : undefined"
          :disabled="busy"
          @click="choose(o.key)"
        >
          {{ o.label }}<em v-if="o.recommended">推荐</em>
        </button>
        <button type="button" class="cai-chip" :disabled="busy" @click="choose(BLANK)">我还没想好，先留空</button>
        <form v-if="typing" class="cai-own" @submit.prevent="submitOwn">
          <input v-model="own" maxlength="100" placeholder="用一句话说说你们的做法" aria-label="自己写答案" />
          <button type="submit" class="cai-btn is-sm is-ai" :disabled="!own.trim() || busy">好了</button>
        </form>
        <button v-else type="button" class="cai-chip" :disabled="busy" @click="typing = true">都不是，我自己写</button>
      </div>
    </div>
    <div v-else-if="!questions.length" class="cai-meta">没有要问的了，点下面的按钮，我来列清单。</div>

    <div class="cai-acts">
      <button v-if="multiple && current" type="button" class="cai-btn is-sm is-ai" :disabled="busy || !(answers[current.key] ?? []).length" @click="next">
        选好了
      </button>
      <button v-if="!questions.length" type="button" class="cai-btn is-sm is-ai" :disabled="busy || !modules.length" @click="finish">列清单</button>
      <button v-if="current && !followUp && step === 0" type="button" class="cai-btn is-sm" :disabled="busy" @click="emit('adopt')">都按推荐来</button>
      <button v-if="step > 0" type="button" class="cai-btn is-sm is-txt" :disabled="busy" @click="back">上一题</button>
    </div>
  </div>
</template>
