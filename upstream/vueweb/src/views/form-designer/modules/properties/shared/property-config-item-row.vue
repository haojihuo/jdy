<script setup lang="ts">
import { ElButton } from 'element-plus';
import { FIELD_TITLE_MAX_LENGTH } from '../../../utils/field-title-validation';
import type { FieldPropertyItem } from '../property-registry';
import PropFormula from '../specific/prop-formula.vue';
import PropNumberFormat from '../specific/prop-number-format.vue';
import type { FieldSchema } from '../../../types/schema';
import PropertyRow from './property-row.vue';
import PropertyTextInput from './property-text-input.vue';
import PropertySwitch from './property-switch.vue';
import PropertySegment from './property-segment.vue';
import PropertyNumberInput from './property-number-input.vue';

defineOptions({ name: 'PropertyConfigItemRow' });

type OptionItem = { label: string; value?: string; color?: string };
type TabItem = { id: string; label: string };

const props = defineProps<{
  item: FieldPropertyItem;
  selectedField: FieldSchema;
  value: unknown;
  optionItems?: OptionItem[];
  updateValue?: (path: string, value: unknown) => void;
}>();

const emit = defineEmits<{
  update: [value: unknown];
  openFormula: [];
  addOption: [];
  removeOption: [index: number];
  optionLabelInput: [index: number, label: string];
  tabsInput: [value: string];
  tagsInput: [value: string];
}>();

function tabsToText(value: unknown): string {
  if (!Array.isArray(value)) return '';
  return (value as TabItem[]).map((item) => item.label).join('\n');
}

function tagsToText(value: unknown): string {
  return Array.isArray(value) ? (value as string[]).join('\n') : '';
}

const switchVariant = props.item.editor === 'switch';
</script>

<template>
  <PropertyRow
    :label="item.label"
    :variant="switchVariant ? 'card' : 'plain'"
    :layout="switchVariant ? 'inline' : 'stacked'"
  >
    <PropertyTextInput
      v-if="item.editor === 'text'"
      :maxlength="item.path === 'label' ? FIELD_TITLE_MAX_LENGTH : undefined"
      :show-word-limit="item.path === 'label'"
      :model-value="String(value ?? '')"
      :placeholder="item.placeholder"
      @update:model-value="emit('update', $event)"
    />
    <PropertyTextInput
      v-else-if="item.editor === 'textarea'"
      type="textarea"
      :rows="3"
      :model-value="String(value ?? '')"
      :placeholder="item.placeholder"
      @update:model-value="emit('update', $event)"
    />
    <PropertySwitch
      v-else-if="item.editor === 'switch'"
      :model-value="Boolean(value)"
      @update:model-value="emit('update', $event)"
    />
    <PropertyNumberInput
      v-else-if="item.editor === 'number'"
      :model-value="Number(value ?? item.defaultValue ?? 0)"
      :min="item.min"
      :max="item.max"
      :step="item.step"
      @update:model-value="emit('update', $event)"
    />
    <PropertySegment
      v-else-if="item.editor === 'segment'"
      :model-value="String(value ?? '')"
      :options="item.options || []"
      @update:model-value="emit('update', $event)"
    />
    <PropNumberFormat
      v-else-if="item.editor === 'number-format' && updateValue"
      :field="selectedField"
      :update-value="updateValue"
    />
    <PropFormula
      v-else-if="item.editor === 'formula'"
      :value="String(value ?? '')"
      @open="emit('openFormula')"
    />
    <div v-else-if="item.editor === 'options'" class="option-list">
      <div v-for="(opt, idx) in optionItems || []" :key="idx" class="option-row">
        <PropertyTextInput
          :model-value="String(opt.label || '')"
          placeholder="显示文本"
          @update:model-value="emit('optionLabelInput', idx, $event)"
        />
        <ElButton text type="danger" @click="emit('removeOption', idx)">删</ElButton>
      </div>
      <ElButton class="mt-6px" size="small" @click="emit('addOption')">添加选项</ElButton>
    </div>
    <PropertyTextInput
      v-else-if="item.editor === 'tabs'"
      type="textarea"
      :rows="3"
      :model-value="tabsToText(value)"
      placeholder="每行一个标签，例如：标签页1"
      @update:model-value="emit('tabsInput', $event)"
    />
    <PropertyTextInput
      v-else-if="item.editor === 'multiline-tags'"
      type="textarea"
      :rows="3"
      :model-value="tagsToText(value)"
      placeholder="每行一个字段"
      @update:model-value="emit('tagsInput', $event)"
    />
  </PropertyRow>
</template>

<style scoped lang="scss">
.option-list {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: var(--fd-space-xs, 6px);
}

.option-row {
  display: grid;
  grid-template-columns: 1fr auto;
  gap: var(--fd-space-xs, 6px);
  align-items: center;
}
</style>
