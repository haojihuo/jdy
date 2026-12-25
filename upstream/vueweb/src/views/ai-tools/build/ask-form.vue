<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElInput } from 'element-plus';
import type { ExtAsk, ExtTarget } from '@/service/api/ext-build';
import FormPicker from './form-picker.vue';

/** 还没回答的问题（一次最多两个）。只有一个时点了就发；两个都选好再一起发 */
defineOptions({ name: 'ExtAskForm' });

const props = defineProps<{ asks: ExtAsk[]; busy: boolean }>();
const emit = defineEmits<{ (e: 'answer', v: { answers: Record<string, string>; target?: ExtTarget; label: string }): void }>();

const FORM = 'form';
const picked = ref<Record<string, string>>({});
/** 可以自己写的：写了就不算点了选项 */
const typed = ref<Record<string, string>>({});
const target = ref<ExtTarget | null>(null);
const pickingForm = ref(false);

watch(
  () => props.asks.map((a) => a.key).join(),
  () => {
    picked.value = {};
    typed.value = {};
    target.value = null;
    pickingForm.value = false;
  },
);

const complete = computed(() => props.asks.every((a) => picked.value[a.key]));
const single = computed(() => props.asks.length === 1);

function labelOf(ask: ExtAsk): string {
  const v = picked.value[ask.key];
  if (ask.key === 'target' && v === FORM) return `填到「${target.value?.form_name ?? ''}」`;
  return ask.options.find((o) => o.value === v)?.label ?? v;
}

function submit() {
  if (props.busy || !complete.value) return;
  emit('answer', {
    answers: { ...picked.value },
    target: picked.value.target === FORM && target.value ? target.value : undefined,
    label: props.asks.map(labelOf).join('；'),
  });
}

function choose(ask: ExtAsk, value: string) {
  if (props.busy) return;
  picked.value = { ...picked.value, [ask.key]: value };
  typed.value = { ...typed.value, [ask.key]: '' };
  if (ask.key === 'target') pickingForm.value = false;
  if (single.value) submit();
}

function onForm(t: ExtTarget | null) {
  target.value = t;
  const next = { ...picked.value };
  if (t) next.target = FORM;
  else delete next.target;
  picked.value = next;
}

function onType(key: string, value: string) {
  typed.value = { ...typed.value, [key]: value };
  picked.value = { ...picked.value, [key]: value.trim() };
}

function openForms() {
  pickingForm.value = !pickingForm.value;
  if (pickingForm.value && picked.value.target !== FORM) onForm(null);
}
</script>

<template>
  <div class="af">
    <fieldset v-for="(ask, i) in asks" :key="ask.key" class="af-ask" :disabled="busy">
      <legend>{{ asks.length > 1 ? `${i + 1}. ` : '' }}{{ ask.title }}</legend>
      <div class="af-opts">
        <button v-if="ask.key === 'target'" type="button" class="af-opt" :class="{ 'is-on': picked.target === FORM }" :aria-expanded="pickingForm" @click="openForms">
          {{ picked.target === FORM && target ? `✓ ${target.form_name}` : '选一张表' }}
        </button>
        <button v-for="o in ask.options" :key="o.value" type="button" class="af-opt" :class="{ 'is-on': picked[ask.key] === o.value }" :aria-pressed="picked[ask.key] === o.value" @click="choose(ask, o.value)">
          {{ picked[ask.key] === o.value ? '✓ ' : '' }}{{ o.label }}{{ o.recommended ? '（推荐）' : '' }}
        </button>
      </div>
      <FormPicker v-if="ask.key === 'target' && pickingForm" :disabled="busy" class="af-form" @pick="onForm" />
      <p v-for="o in ask.options.filter((x) => x.hint)" :key="`h${o.value}`" class="af-hint">{{ o.label }}：{{ o.hint }}</p>
      <ElInput
        v-if="ask.allow_text"
        :model-value="typed[ask.key] ?? ''"
        type="textarea"
        :autosize="{ minRows: 1, maxRows: 4 }"
        maxlength="500"
        :disabled="busy"
        :placeholder="ask.options.length ? '也可以自己写' : '写在这里'"
        :aria-label="ask.title"
        @update:model-value="(v: string) => onType(ask.key, v)"
      />
    </fieldset>
    <ElButton v-if="!single || (picked.target === FORM && target) || asks[0].allow_text" type="primary" size="small" :disabled="!complete" :loading="busy" @click="submit">就这样</ElButton>
  </div>
</template>

<style scoped lang="scss">
.af {
  display: grid;
  gap: 10px;
  justify-items: start;
  margin-top: 6px;
}

.af-ask {
  width: 100%;
  min-width: 0;
  padding: 0;
  margin: 0;
  border: none;

  legend {
    padding: 0;
    font-weight: 600;
    color: var(--at-ink);
  }
}

.af-opts {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;
}

.af-opt {
  min-height: 30px;
  padding: 4px 12px;
  font: inherit;
  font-size: 13px;
  color: var(--at-ink);
  text-align: left;
  cursor: pointer;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: 15px;

  &:hover:not(:disabled) {
    border-color: var(--at-blue-line);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: 1px;
  }

  &.is-on {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
    border-color: var(--at-blue);
  }
}

.af-form {
  margin-top: 8px;
}

.af-hint {
  margin: 4px 0 0;
  font-size: 12px;
  color: var(--at-muted);
}
</style>
