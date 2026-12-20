<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/** 单行 / 多行文本；按 format 切换软键盘类型 */
const props = defineProps<{ q: Question; modelValue: string | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: string | undefined): void }>();

const inputMode = computed(() => {
  switch (props.q.props?.format) {
    case 'number':
      return 'decimal';
    case 'phone':
      return 'tel';
    case 'email':
      return 'email';
    default:
      return 'text';
  }
});
const inputType = computed(() => (props.q.props?.format === 'email' ? 'email' : props.q.props?.format === 'phone' ? 'tel' : 'text'));
const maxLength = computed(() => (Number(props.q.props?.maxLength) > 0 ? Number(props.q.props.maxLength) : props.q.type === 'text' ? 1000 : 5000));
const len = computed(() => [...(props.modelValue ?? '')].length);

function onInput(e: Event) {
  const v = (e.target as HTMLInputElement | HTMLTextAreaElement).value;
  emit('update:modelValue', v === '' ? undefined : v);
}
</script>

<template>
  <div class="txt">
    <textarea v-if="q.type === 'textarea'" :value="modelValue ?? ''" :placeholder="q.props?.placeholder || '请输入'" :maxlength="maxLength" rows="4" @input="onInput" />
    <input v-else :type="inputType" :inputmode="inputMode" :value="modelValue ?? ''" :placeholder="q.props?.placeholder || '请输入'" :maxlength="maxLength" @input="onInput" />
    <div v-if="Number(q.props?.maxLength) > 0" class="txt__count">{{ len }} / {{ q.props.maxLength }}</div>
  </div>
</template>

<style scoped>
.txt {
  position: relative;
}
.txt__count {
  margin-top: 4px;
  text-align: right;
  font-size: 12px;
  color: var(--text-3);
}
</style>
