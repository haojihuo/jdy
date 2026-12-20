<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/** 数字题：− [ 输入 ] + 步进器，带单位；值以字符串保存，允许输入中间态（如「1.」） */
const props = defineProps<{ q: Question; modelValue: string | number | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: string | undefined): void }>();

const p = computed(() => props.q.props ?? {});
const step = computed(() => Number(p.value.step) > 0 ? Number(p.value.step) : 1);
const decimals = computed(() => Math.max(0, Math.min(4, Number(p.value.decimals) || 0)));
const min = computed<number | null>(() => (p.value.min === null || p.value.min === undefined || p.value.min === '' ? null : Number(p.value.min)));
const max = computed<number | null>(() => (p.value.max === null || p.value.max === undefined || p.value.max === '' ? null : Number(p.value.max)));
const text = computed(() => (props.modelValue === undefined || props.modelValue === null ? '' : String(props.modelValue)));
const num = computed(() => (text.value.trim() === '' || Number.isNaN(Number(text.value)) ? null : Number(text.value)));

const range = computed(() => {
  if (min.value !== null && max.value !== null) return `${min.value} ~ ${max.value}${p.value.unit ?? ''}`;
  if (min.value !== null) return `不小于 ${min.value}${p.value.unit ?? ''}`;
  if (max.value !== null) return `不大于 ${max.value}${p.value.unit ?? ''}`;
  return '';
});

function clamp(n: number) {
  let v = n;
  if (min.value !== null) v = Math.max(min.value, v);
  if (max.value !== null) v = Math.min(max.value, v);
  return Number(v.toFixed(Math.max(decimals.value, (String(step.value).split('.')[1] ?? '').length)));
}

function bump(dir: 1 | -1) {
  const base = num.value ?? (dir > 0 ? (min.value ?? 0) - step.value : (max.value ?? 0) + step.value);
  emit('update:modelValue', String(clamp(base + dir * step.value)));
}

function onInput(e: Event) {
  const v = (e.target as HTMLInputElement).value.replace(/[^\d.\-]/g, '');
  emit('update:modelValue', v === '' ? undefined : v);
}

function onBlur() {
  if (num.value !== null) emit('update:modelValue', String(Number(num.value.toFixed(decimals.value))));
}
</script>

<template>
  <div class="num">
    <div class="num__box">
      <button type="button" class="num__btn" :disabled="num !== null && min !== null && num <= min" aria-label="减少" @click="bump(-1)">
        <svg viewBox="0 0 20 20" width="18" height="18"><path d="M5 10h10" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" /></svg>
      </button>
      <div class="num__field">
        <input
          class="num__input"
          :value="text"
          :inputmode="decimals > 0 || step % 1 !== 0 ? 'decimal' : 'numeric'"
          :placeholder="q.props?.placeholder || '0'"
          maxlength="20"
          @input="onInput"
          @blur="onBlur"
        />
        <span v-if="q.props?.unit" class="num__unit">{{ q.props.unit }}</span>
      </div>
      <button type="button" class="num__btn" :disabled="num !== null && max !== null && num >= max" aria-label="增加" @click="bump(1)">
        <svg viewBox="0 0 20 20" width="18" height="18"><path d="M5 10h10M10 5v10" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" /></svg>
      </button>
    </div>
    <p v-if="range" class="num__range">范围 {{ range }}</p>
  </div>
</template>

<style scoped>
.num__box {
  display: flex;
  align-items: stretch;
  gap: 10px;
}
.num__btn {
  display: flex;
  flex-shrink: 0;
  width: 52px;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-sm);
  background: var(--c-soft);
  color: var(--c);
  transition: transform 0.1s, opacity 0.15s;
}
.num__btn:active {
  transform: scale(0.94);
}
.num__btn:disabled {
  opacity: 0.4;
}
.num__field {
  position: relative;
  flex: 1;
}
.num__input {
  height: 52px;
  text-align: center;
  font-size: 22px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}
.num__unit {
  position: absolute;
  right: 14px;
  top: 50%;
  transform: translateY(-50%);
  font-size: 14px;
  color: var(--text-3);
  pointer-events: none;
}
.num__range {
  margin: 8px 0 0;
  font-size: 12.5px;
  color: var(--text-3);
  text-align: center;
}
</style>
