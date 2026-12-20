<script setup lang="ts">
/* eslint-disable vue/no-mutating-props */
import { computed } from 'vue';
import type { FieldSchema } from '../../../types/schema';
import { fieldTypeSupportsFormula } from '../property-registry';
import PropFormula from '../specific/prop-formula.vue';
import PropMaxLength from '../specific/prop-max-length.vue';
import PropOptionsEditor from '../specific/prop-options-editor.vue';
import PropPlaceholder from '../specific/prop-placeholder.vue';
import PropTabsConfig from '../specific/prop-tabs-config.vue';
import PropTextareaRows from '../specific/prop-textarea-rows.vue';

defineOptions({ name: 'TypeSpecificPropertiesPanel' });

type OptionItem = { label: string; value?: string; color?: string };
type TabItem = { id: string; label: string };

const props = defineProps<{
  field: FieldSchema;
}>();

const emit = defineEmits<{
  openFormula: [];
}>();

const isFormulaEnabled = computed(() => fieldTypeSupportsFormula(props.field.type));
const formulaText = computed(() => String(props.field.specialSettings.formulaText ?? ''));

const placeholder = computed({
  get: () => String(props.field.specialSettings.placeholder ?? ''),
  set: (value: string) => {
    props.field.specialSettings.placeholder = value;
  },
});
const maxLength = computed({
  get: () => Number(props.field.specialSettings.maxLength ?? 50),
  set: (value: number | undefined) => {
    props.field.specialSettings.maxLength = Number(value ?? 50);
  },
});
const textareaRows = computed({
  get: () => Number(props.field.specialSettings.rows ?? 4),
  set: (value: number | undefined) => {
    props.field.specialSettings.rows = Number(value ?? 4);
  },
});
const options = computed({
  get: () => {
    const raw = props.field.specialSettings.options as OptionItem[] | undefined;
    return Array.isArray(raw) ? raw : [];
  },
  set: (value: OptionItem[]) => {
    props.field.specialSettings.options = value;
  },
});
const tabsLabels = computed({
  get: () => {
    const tabs = props.field.specialSettings.tabs as TabItem[] | undefined;
    return Array.isArray(tabs) ? tabs.map((tab) => tab.label).join('\n') : '';
  },
  set: (value: string) => {
    const lines = String(value || '')
      .split('\n')
      .map((item) => item.trim())
      .filter(Boolean);
    props.field.specialSettings.tabs = lines.map((label, index) => ({
      id: `tab_${index + 1}`,
      label,
    }));
  },
});

function addOption(): void {
  const list = options.value;
  list.push({ label: `选项${list.length + 1}`, color: '#3b82f6' });
  options.value = list;
}

function removeOption(index: number): void {
  const list = options.value;
  list.splice(index, 1);
  options.value = list;
}
</script>

<template>
  <PropPlaceholder v-model="placeholder" />

  <PropFormula v-if="isFormulaEnabled" :value="formulaText" @open="emit('openFormula')" />

  <PropMaxLength v-if="props.field.type === 'input_text'" v-model="maxLength" />

  <PropTextareaRows v-if="props.field.type === 'textarea'" v-model="textareaRows" />

  <PropOptionsEditor
    v-if="['select', 'multi_select', 'radio', 'checkbox'].includes(props.field.type)"
    v-model="options"
    @add="addOption"
    @remove="removeOption"
  />

  <PropTabsConfig v-if="props.field.type === 'tabs'" v-model="tabsLabels" />
</template>
