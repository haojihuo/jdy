<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/** 日期 / 日期时间：原生选择器（手机上为系统滚轮） */
const props = defineProps<{ q: Question; modelValue: string | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: string | undefined): void }>();

const withTime = computed(() => Boolean(props.q.props?.withTime));
/** 后端存 'YYYY-MM-DD HH:mm'，input[datetime-local] 用 'YYYY-MM-DDTHH:mm' */
const nativeValue = computed(() => (props.modelValue ?? '').replace(' ', 'T'));

function onChange(e: Event) {
  const v = (e.target as HTMLInputElement).value;
  emit('update:modelValue', v ? v.replace('T', ' ') : undefined);
}
</script>

<template>
  <label class="date" :class="{ 'has-val': !!modelValue }">
    <svg viewBox="0 0 24 24" width="20" height="20" class="date__icon"><rect x="3" y="5" width="18" height="16" rx="3" fill="none" stroke="currentColor" stroke-width="1.8" /><path d="M3 10h18M8 3v4M16 3v4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg>
    <span class="date__text">{{ modelValue || (withTime ? '选择日期和时间' : '选择日期') }}</span>
    <input class="date__native" :type="withTime ? 'datetime-local' : 'date'" :value="nativeValue" @change="onChange" @input="onChange" />
  </label>
</template>

<style scoped>
.date {
  position: relative;
  display: flex;
  align-items: center;
  gap: 10px;
  min-height: 48px;
  padding: 0 14px;
  border: 1.5px solid var(--line-2);
  border-radius: var(--radius-sm);
  background: var(--card);
  color: var(--text-3);
}
.date.has-val {
  color: var(--text);
}
.date__icon {
  flex-shrink: 0;
  color: var(--c);
}
.date__native {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  opacity: 0;
}
</style>
