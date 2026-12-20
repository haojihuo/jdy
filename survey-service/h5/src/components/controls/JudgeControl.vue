<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/** 判断题：左右两块大按钮（第一项 ✓、第二项 ✗），点已选项可取消 */
const props = defineProps<{ q: Question; modelValue: string | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: string | undefined): void }>();

const options = computed(() => (props.q.options ?? []).slice(0, 2));

function pick(id: string) {
  emit('update:modelValue', props.modelValue === id ? undefined : id);
}
</script>

<template>
  <div class="judge">
    <button
      v-for="(o, i) in options"
      :key="o.id"
      type="button"
      class="judge__item"
      :class="[i === 0 ? 'judge__item--yes' : 'judge__item--no', { 'is-on': modelValue === o.id }]"
      @click="pick(o.id)"
    >
      <span class="judge__icon">
        <svg v-if="i === 0" viewBox="0 0 24 24" width="26" height="26"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
        <svg v-else viewBox="0 0 24 24" width="24" height="24"><path d="M6.5 6.5l11 11M17.5 6.5l-11 11" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" /></svg>
      </span>
      <span class="judge__label">{{ o.label }}</span>
    </button>
  </div>
</template>

<style scoped>
.judge {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}
.judge__item {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  padding: 18px 10px 14px;
  border: 1.5px solid var(--line);
  border-radius: var(--radius);
  background: var(--card);
  transition: border-color 0.15s, background 0.15s, transform 0.1s, box-shadow 0.15s;
}
.judge__item:active {
  transform: scale(0.97);
}
.judge__icon {
  display: flex;
  width: 48px;
  height: 48px;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  transition: all 0.2s;
}
.judge__item--yes .judge__icon {
  background: color-mix(in srgb, var(--success) 12%, transparent);
  color: var(--success);
}
.judge__item--no .judge__icon {
  background: color-mix(in srgb, var(--danger) 12%, transparent);
  color: var(--danger);
}
.judge__label {
  font-size: 15.5px;
  font-weight: 600;
}
.judge__item.is-on {
  border-color: var(--c);
  background: var(--c-soft);
  box-shadow: 0 6px 18px color-mix(in srgb, var(--c) 18%, transparent);
}
.judge__item.is-on .judge__icon {
  background: var(--c);
  color: #fff;
  animation: pop 0.35s ease both;
}
.judge__item.is-on .judge__label {
  color: var(--c);
}
</style>
