<script setup lang="ts">
import type { Question } from '../../types';

/** 多项填空：每个填空项一行「标签 + 输入框」，值为 { rowId: 文本 } */
const props = defineProps<{ q: Question; modelValue: Record<string, string> | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: Record<string, string> | undefined): void }>();

function set(rid: string, v: string) {
  const next = { ...(props.modelValue ?? {}), [rid]: v };
  if (!v) delete next[rid];
  emit('update:modelValue', Object.keys(next).length ? next : undefined);
}
</script>

<template>
  <div class="blank">
    <label v-for="(r, i) in q.rows" :key="r.id" class="blank__row" :class="{ 'is-filled': !!modelValue?.[r.id] }">
      <span class="blank__idx">{{ i + 1 }}</span>
      <span class="blank__label">{{ r.label }}</span>
      <input
        class="blank__input"
        :value="modelValue?.[r.id] ?? ''"
        :placeholder="q.props?.placeholder || '请填写'"
        maxlength="200"
        @input="set(r.id, ($event.target as HTMLInputElement).value)"
      />
    </label>
  </div>
</template>

<style scoped>
.blank {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.blank__row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 4px 4px 4px 12px;
  border: 1.5px solid var(--line);
  border-radius: var(--radius-sm);
  background: var(--card);
  transition: border-color 0.15s, box-shadow 0.15s;
}
.blank__row:focus-within {
  border-color: var(--c);
  box-shadow: 0 0 0 3px var(--c-soft);
}
.blank__row.is-filled .blank__idx {
  background: var(--c);
  color: #fff;
}
.blank__idx {
  display: flex;
  flex-shrink: 0;
  width: 20px;
  height: 20px;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: var(--c-soft);
  color: var(--c);
  font-size: 11.5px;
  font-weight: 700;
  transition: all 0.15s;
}
.blank__label {
  flex-shrink: 0;
  max-width: 40%;
  font-size: 14.5px;
  color: var(--text-2);
  word-break: break-all;
}
.blank__input {
  flex: 1;
  min-width: 0;
  padding: 10px 8px;
  border: none;
  background: transparent;
  box-shadow: none !important;
  font-size: 15.5px;
}
</style>
