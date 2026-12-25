<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'TextareaControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<string | undefined>();

const placeholder = computed(() => {
  const raw = props.field.specialSettings?.placeholder;
  return typeof raw === 'string' && raw.trim() ? raw : '请输入';
});

const rows = computed(() => {
  const raw = Number(props.field.specialSettings?.rows);
  return Number.isFinite(raw) && raw > 0 ? raw : 4;
});
</script>

<template>
  <ElInput
    v-model="model"
    type="textarea"
    :rows="rows"
    :placeholder="placeholder"
    :disabled="disabled"
  />
</template>
