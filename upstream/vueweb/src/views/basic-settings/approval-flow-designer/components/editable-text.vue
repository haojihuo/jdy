<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import { EditPen } from '@element-plus/icons-vue';

const props = defineProps<{ modelValue: string; placeholder?: string }>();
const emit = defineEmits<{ 'update:modelValue': [string] }>();

const editing = ref(false);
const draft = ref(props.modelValue);
const inputRef = ref<HTMLInputElement | null>(null);

watch(
  () => props.modelValue,
  (v) => {
    if (!editing.value) draft.value = v;
  },
);

async function start(e?: Event): Promise<void> {
  e?.stopPropagation();
  draft.value = props.modelValue;
  editing.value = true;
  await nextTick();
  inputRef.value?.focus();
  inputRef.value?.select();
}

function commit(): void {
  const v = draft.value.trim();
  if (v) emit('update:modelValue', v);
  else draft.value = props.modelValue;
  editing.value = false;
}

function cancel(): void {
  draft.value = props.modelValue;
  editing.value = false;
}
</script>

<template>
  <span class="editable-text" @dblclick="start">
    <template v-if="!editing">
      <span class="editable-text__label">{{ modelValue || placeholder }}</span>
      <ElIcon class="editable-text__pen" data-ai="approval.rename" title="重命名" @click.stop="start"><EditPen /></ElIcon>
    </template>
    <input
      v-else
      ref="inputRef"
      v-model="draft"
      class="editable-text__input"
      @click.stop
      @keydown.enter.prevent="commit"
      @keydown.esc.prevent="cancel"
      @blur="commit"
    />
  </span>
</template>

<style scoped lang="scss">
.editable-text {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  min-width: 0;
  max-width: 100%;
  font: inherit;
  color: inherit;

  &:hover .editable-text__pen {
    opacity: 0.85;
  }
}

.editable-text__label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.editable-text__pen {
  flex-shrink: 0;
  cursor: pointer;
  opacity: 0;
  font-size: 0.9em;
  transition: opacity 0.15s;

  &:hover {
    opacity: 1 !important;
  }
}

.editable-text__input {
  min-width: 0;
  max-width: 100%;
  padding: 0;
  font: inherit;
  color: inherit;
  background: transparent;
  border: none;
  border-bottom: 1px solid currentColor;
  outline: none;
}
</style>
