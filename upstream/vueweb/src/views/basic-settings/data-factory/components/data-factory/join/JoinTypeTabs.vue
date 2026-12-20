<script setup lang="ts">
import type { JoinTypeKey } from './joinExamples';

const props = defineProps<{
  /** 当前关联类型，与节点 config.join_type 一致 */
  modelValue: JoinTypeKey;
}>();

const emit = defineEmits<{
  'update:modelValue': [value: JoinTypeKey];
}>();

function pick(v: JoinTypeKey): void {
  if (props.modelValue === v) return;
  emit('update:modelValue', v);
}
</script>

<template>
  <div class="jtt" role="radiogroup" aria-label="关联类型">
    <button
      type="button"
      class="jtt__btn"
      :class="{ 'jtt__btn--active': modelValue === 'left' }"
      role="radio"
      :aria-checked="modelValue === 'left'"
      @click="pick('left')"
    >
      左关联
    </button>
    <button
      type="button"
      class="jtt__btn"
      :class="{ 'jtt__btn--active': modelValue === 'inner' }"
      role="radio"
      :aria-checked="modelValue === 'inner'"
      @click="pick('inner')"
    >
      内关联
    </button>
    <button
      type="button"
      class="jtt__btn"
      :class="{ 'jtt__btn--active': modelValue === 'right' }"
      role="radio"
      :aria-checked="modelValue === 'right'"
      @click="pick('right')"
    >
      右关联
    </button>
  </div>
</template>

<style scoped>
.jtt {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 0;
  border-radius: 8px;
  overflow: hidden;
  border: 1px solid var(--df-border-color, #e5e7eb);
}
.jtt__btn {
  padding: 8px 16px;
  font-size: 13px;
  border: none;
  border-right: 1px solid var(--df-border-color, #e5e7eb);
  background: #fff;
  color: var(--df-text-primary, #111827);
  cursor: pointer;
  transition:
    background 0.15s ease,
    color 0.15s ease;
}
.jtt__btn:last-child {
  border-right: none;
}
.jtt__btn:hover {
  background: color-mix(in srgb, var(--df-primary-color, #3b82f6) 8%, #fff);
}
.jtt__btn--active {
  background: var(--df-primary-color, #3b82f6);
  color: #fff;
}
.jtt__btn--active:hover {
  background: var(--df-primary-hover, #2563eb);
  color: #fff;
}
</style>
