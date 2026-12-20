<script setup lang="ts">
import { computed, ref } from 'vue';
import type { Question } from '../../types';

/** 下拉题：原生 select 在手机上有系统选择器，体验最好；外面套一层样式 */
const props = defineProps<{ q: Question; modelValue: string | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: string | undefined): void }>();

const label = computed(() => props.q.options?.find((o) => o.id === props.modelValue)?.label ?? '');
const focused = ref(false);
</script>

<template>
  <label class="sel" :class="{ 'is-focus': focused, 'has-val': !!modelValue }">
    <span class="sel__text">{{ label || '请选择' }}</span>
    <svg class="sel__arrow" viewBox="0 0 16 16" width="16" height="16"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" /></svg>
    <select
      class="sel__native"
      :value="modelValue ?? ''"
      @focus="focused = true"
      @blur="focused = false"
      @change="emit('update:modelValue', ($event.target as HTMLSelectElement).value || undefined)"
    >
      <option value="">请选择</option>
      <option v-for="o in q.options" :key="o.id" :value="o.id">{{ o.label }}</option>
    </select>
  </label>
</template>

<style scoped>
.sel {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 48px;
  padding: 0 14px;
  border: 1.5px solid var(--line-2);
  border-radius: var(--radius-sm);
  background: var(--card);
  color: var(--text-3);
  transition: border-color 0.15s, box-shadow 0.15s;
}
.sel.has-val {
  color: var(--text);
}
.sel.is-focus {
  border-color: var(--c);
  box-shadow: 0 0 0 3px var(--c-soft);
}
.sel__arrow {
  flex-shrink: 0;
  color: var(--text-3);
}
.sel__native {
  position: absolute;
  inset: 0;
  width: 100%;
  opacity: 0;
  font-size: 16px;
}
</style>
