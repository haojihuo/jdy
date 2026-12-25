<script setup lang="ts">
import { computed } from 'vue';
import PropCurrentWidget from '../common/prop-current-widget.vue';
import type { FieldSchema } from '../../../types/schema';
import {
  type FieldPropertyConfig,
  type FieldPropertyItem,
  resolveFieldPropertyConfig,
} from '../property-registry';
import { fieldTypeSupportsDefaultValue } from '../../../utils/default-value-utils';
import { renameChoiceOptionLabel } from '../../../utils/relation-attribute-utils';
import PropertySection from '../shared/property-section.vue';
import PropertyTip from '../shared/property-tip.vue';
import PropertyConfigItemRow from '../shared/property-config-item-row.vue';
import PropDateTimeSpecial from '../specific/prop-date-time-special.vue';
import PropDateRangeSpecial from '../specific/prop-date-range-special.vue';
import PropChoiceSpecial from '../specific/prop-choice-special.vue';
import PropMemberSpecial from '../specific/prop-member-special.vue';
import PropDepartmentSpecial from '../specific/prop-department-special.vue';
import PropSubformSpecial from '../specific/prop-subform-special.vue';
import PropAttachmentSpecial from '../specific/prop-attachment-special.vue';
import PropImageSpecial from '../specific/prop-image-special.vue';
import PropDividerSpecial from '../specific/prop-divider-special.vue';
import PropTabsSpecial from '../specific/prop-tabs-special.vue';
import PropSerialSpecial from '../specific/prop-serial-special.vue';
import PropSelectDataSpecial from '../specific/prop-selectdata-special.vue';
import PropQuerySpecial from '../specific/prop-query-special.vue';
import PropDefaultValue from '../specific/prop-default-value.vue';
import PropRelationAttribute from '../specific/prop-relation-attribute.vue';
import PropSubformWidth from '../common/prop-subform-width.vue';
import PropVoiceInput from '@/views/voice-input/designer/prop-voice-input.vue';
import { fieldSupportsVoiceInput } from '@/views/voice-input/shared/voice';
import PropAiBindings from '@/views/ai-tools/designer/prop-ai-bindings.vue';
import { fieldSupportsAiBindings } from '@/views/ai-tools/shared/binding';
import type { ComponentPropertyPanelProps } from '../property-types';
import { extName } from '@/utils/ext-name';

defineOptions({ name: 'ComponentPropertiesPanel' });

const props = defineProps<ComponentPropertyPanelProps>();

const emit = defineEmits<{
  openFormula: [];
}>();

type OptionItem = { label: string; value?: string; color?: string };
type TabItem = { id: string; label: string };

const EMPTY_PROPERTY_CONFIG: FieldPropertyConfig = { base: [], custom: [] };

const CONTAINER_FIELD_TYPES = new Set(['subform', 'tabs', 'divider']);
const LAYOUT_HIDDEN_TYPES = new Set(['tabs', 'subform', 'divider', 'query']);
const INTERACTION_HIDDEN_TYPES = new Set(['tabs', 'subform']);
const DEFAULT_VALUE_HIDDEN_TYPES = new Set([
  'subform',
  'tabs',
  'divider',
  'query',
  'rich_text',
  'serial_number',
  'select_data',
  'attachment',
  'image_upload',
  'member_picker',
  'member_multi',
  'department_picker',
  'department_multi',
]);
const HOISTED_BASIC_KEYS = new Set(['placeholder']);
const HOISTED_VALIDATION_KEYS = new Set(['maxLength']);
const DEFAULT_INTERACTION_KEYS = ['required', 'visible', 'readonly'] as const;
const BASIC_INTERACTION_KEYS = ['visible', 'readonly'] as const;

const TYPE_SECTION_TITLES: Partial<Record<string, string>> = {
  subform: '子表设置',
  tabs: '多标签设置',
  divider: '分割线样式',
  serial_number: '编号规则',
  query: '查询配置',
  select_data: '选择数据',
  rich_text: '富文本设置',
  attachment: '附件设置',
  image_upload: '图片设置',
  member_picker: '成员选择',
  member_multi: '成员多选',
  department_picker: '部门选择',
  department_multi: '部门多选',
  date_time: '日期时间',
  date_range: '日期范围',
  select: '下拉选项',
  multi_select: '多选选项',
  radio: '单选选项',
  checkbox: '复选选项',
  number: '数字格式',
};

const SPECIAL_EDITORS = new Set([
  'date-time-special',
  'date-range-special',
  'choice-special',
  'member-special',
  'department-special',
  'subform-special',
  'selectdata-special',
  'query-special',
  'attachment-special',
  'image-special',
  'divider-special',
  'serial-special',
  'tabs-special',
]);

const propertyConfig = computed<FieldPropertyConfig>(() =>
  props.selectedField
    ? resolveFieldPropertyConfig(props.selectedField.type)
    : EMPTY_PROPERTY_CONFIG,
);

const fieldType = computed(() => props.selectedField?.type ?? '');

const interactionKeys = computed(
  () => propertyConfig.value.interactionKeys ?? DEFAULT_INTERACTION_KEYS,
);

function pickFieldItemsInOrder(
  items: FieldPropertyItem[],
  keys: readonly string[],
): FieldPropertyItem[] {
  return keys
    .map((k) => items.find((i) => i.key === k))
    .filter((i): i is FieldPropertyItem => Boolean(i));
}

const primaryLabelItems = computed(() =>
  pickFieldItemsInOrder(propertyConfig.value.base, ['label']),
);

const hoistedPlaceholderItem = computed(() => {
  if (!props.selectedField || CONTAINER_FIELD_TYPES.has(fieldType.value)) return null;
  return (
    propertyConfig.value.custom.find(
      (item) => HOISTED_BASIC_KEYS.has(item.key) && item.editor === 'text',
    ) ?? null
  );
});

const descriptionItem = computed(() => {
  if (!props.selectedField || CONTAINER_FIELD_TYPES.has(fieldType.value)) return null;
  return propertyConfig.value.base.find((item) => item.key === 'description') ?? null;
});

const requiredItem = computed(() => {
  if (!props.selectedField || CONTAINER_FIELD_TYPES.has(fieldType.value)) return null;
  if (!interactionKeys.value.includes('required')) return null;
  return propertyConfig.value.base.find((item) => item.key === 'required') ?? null;
});

const basicInteractionItems = computed(() => {
  if (!props.selectedField || INTERACTION_HIDDEN_TYPES.has(fieldType.value)) return [];
  const keys = BASIC_INTERACTION_KEYS.filter((key) => interactionKeys.value.includes(key));
  return pickFieldItemsInOrder(propertyConfig.value.base, keys);
});

const showBasicInfoSection = computed(() =>
  Boolean(
    primaryLabelItems.value.length ||
      hoistedPlaceholderItem.value ||
      descriptionItem.value ||
      requiredItem.value ||
      basicInteractionItems.value.length,
  ),
);

const showLayoutSection = computed(() => {
  if (!props.selectedField) return false;
  if (props.isInsideSubform) return true;
  if (LAYOUT_HIDDEN_TYPES.has(fieldType.value)) return false;
  return true;
});

const layoutSpanItems = computed(() => {
  if (!props.selectedField || props.isInsideSubform) return [];
  return pickFieldItemsInOrder(propertyConfig.value.base, ['span']);
});

const validationItems = computed(() => {
  if (!props.selectedField || CONTAINER_FIELD_TYPES.has(fieldType.value)) return [];
  const maxLength = propertyConfig.value.custom.find((item) =>
    HOISTED_VALIDATION_KEYS.has(item.key),
  );
  return maxLength ? [maxLength] : [];
});

const displayInteractionItems = computed(() => {
  if (!props.selectedField || INTERACTION_HIDDEN_TYPES.has(fieldType.value)) return [];
  const excluded = new Set<string>(['required', ...BASIC_INTERACTION_KEYS]);
  const keys = interactionKeys.value.filter((key) => !excluded.has(key));
  return pickFieldItemsInOrder(propertyConfig.value.base, keys);
});

const showDefaultValueSection = computed(() => {
  if (!props.selectedField) return false;
  if (DEFAULT_VALUE_HIDDEN_TYPES.has(fieldType.value)) return false;
  return fieldTypeSupportsDefaultValue(fieldType.value);
});

// 字段关联（按单选选项联动显隐）：容器类字段自身不参与联动显隐
const RELATION_HIDDEN_TYPES = new Set(['subform', 'tabs', 'divider']);
const showRelationSection = computed(() => {
  if (!props.selectedField) return false;
  return !RELATION_HIDDEN_TYPES.has(fieldType.value);
});

/** 日期「类型」决定默认值选择器的格式，挂在默认值区域内、紧跟默认当前时间 */
const showDateTimeTypeInDefaultSection = computed(
  () => showDefaultValueSection.value && fieldType.value === 'date_time',
);

const typeCustomItems = computed(() =>
  propertyConfig.value.custom.filter((item) => {
    if (HOISTED_BASIC_KEYS.has(item.key) || HOISTED_VALIDATION_KEYS.has(item.key)) return false;
    if (showDateTimeTypeInDefaultSection.value && item.editor === 'date-time-special') return false;
    return true;
  }),
);

const typeSectionTitle = computed(() => {
  if (!props.selectedField) return '类型专属属性';
  return TYPE_SECTION_TITLES[fieldType.value] ?? '类型专属属性';
});

const genericTypeCustomItems = computed(() =>
  typeCustomItems.value.filter((item) => !SPECIAL_EDITORS.has(item.editor)),
);

const specialTypeCustomItems = computed(() =>
  typeCustomItems.value.filter((item) => SPECIAL_EDITORS.has(item.editor)),
);

function getValue(field: FieldSchema, path: string): unknown {
  return path.split('.').reduce<unknown>((acc, key) => {
    if (acc && typeof acc === 'object') return (acc as Record<string, unknown>)[key];
    return undefined;
  }, field);
}

function updateValue(path: string, value: unknown): void {
  if (!props.selectedField) return;
  props.updateField(props.selectedField.id, path, value);
}

function normalizeValue(item: FieldPropertyItem): unknown {
  if (!props.selectedField) return item.defaultValue;
  const current = getValue(props.selectedField, item.path);
  return current ?? item.defaultValue;
}

function addOption(item: FieldPropertyItem): void {
  const current = normalizeValue(item);
  const list = Array.isArray(current) ? [...(current as OptionItem[])] : [];
  list.push({
    label: `选项${list.length + 1}`,
    value: `value_${list.length + 1}`,
    color: '#3b82f6',
  });
  updateValue(item.path, list);
}

function removeOption(item: FieldPropertyItem, index: number): void {
  const current = normalizeValue(item);
  const list = Array.isArray(current) ? [...(current as OptionItem[])] : [];
  list.splice(index, 1);
  updateValue(item.path, list);
}

function onOptionLabelInput(item: FieldPropertyItem, index: number, label: string): void {
  const current = normalizeValue(item);
  const list = Array.isArray(current) ? [...(current as OptionItem[])] : [];
  if (!list[index]) return;
  list[index] = renameChoiceOptionLabel(list[index], label);
  updateValue(item.path, list);
}

function optionItems(item: FieldPropertyItem): OptionItem[] {
  const current = normalizeValue(item);
  return Array.isArray(current) ? (current as OptionItem[]) : [];
}

function textToTabs(value: string): TabItem[] {
  const labels = String(value || '')
    .split('\n')
    .map((item) => item.trim())
    .filter(Boolean);
  return labels.map((label, index) => ({ id: `tab_${index + 1}`, label }));
}

function onTagsInput(item: FieldPropertyItem, value: string): void {
  updateValue(
    item.path,
    String(value || '')
      .split('\n')
      .map((v) => v.trim())
      .filter(Boolean),
  );
}
</script>

<template>
  <div v-if="props.selectedField" class="component-properties-panel">
    <PropCurrentWidget :field="props.selectedField" />

    <PropertySection v-if="showBasicInfoSection" title="基础信息">
      <PropertyConfigItemRow
        v-for="item in primaryLabelItems"
        :key="`basic-label-${item.key}`"
        :item="item"
        :selected-field="props.selectedField"
        :value="normalizeValue(item)"
        :update-value="updateValue"
        @update="updateValue(item.path, $event)"
      />
      <PropertyConfigItemRow
        v-if="hoistedPlaceholderItem"
        :item="hoistedPlaceholderItem"
        :selected-field="props.selectedField"
        :value="normalizeValue(hoistedPlaceholderItem)"
        :update-value="updateValue"
        @update="updateValue(hoistedPlaceholderItem.path, $event)"
      />
      <PropertyConfigItemRow
        v-if="descriptionItem"
        :item="descriptionItem"
        :selected-field="props.selectedField"
        :value="normalizeValue(descriptionItem)"
        :update-value="updateValue"
        @update="updateValue(descriptionItem.path, $event)"
      />
      <PropertyConfigItemRow
        v-if="requiredItem"
        :item="requiredItem"
        :selected-field="props.selectedField"
        :value="normalizeValue(requiredItem)"
        :update-value="updateValue"
        @update="updateValue(requiredItem.path, $event)"
      />
      <PropertyConfigItemRow
        v-for="item in basicInteractionItems"
        :key="`basic-interaction-${item.key}`"
        :item="item"
        :selected-field="props.selectedField"
        :value="normalizeValue(item)"
        :update-value="updateValue"
        @update="updateValue(item.path, $event)"
      />
    </PropertySection>

    <PropertySection v-if="showLayoutSection" title="布局设置">
      <PropSubformWidth
        v-if="props.isInsideSubform"
        :model-value="props.selectedField.subformWidth ?? 'standard'"
        @update:model-value="updateValue('subformWidth', $event)"
      />
      <template v-else>
        <PropertyConfigItemRow
          v-for="item in layoutSpanItems"
          :key="`layout-${item.key}`"
          :item="item"
          :selected-field="props.selectedField"
          :value="normalizeValue(item)"
          :update-value="updateValue"
          @update="updateValue(item.path, $event)"
        />
      </template>
    </PropertySection>

    <PropertySection v-if="validationItems.length" title="校验规则">
      <PropertyConfigItemRow
        v-for="item in validationItems"
        :key="`validation-${item.key}`"
        :item="item"
        :selected-field="props.selectedField"
        :value="normalizeValue(item)"
        :update-value="updateValue"
        @update="updateValue(item.path, $event)"
      />
    </PropertySection>

    <PropertySection v-if="displayInteractionItems.length" title="显示与交互">
      <PropertyConfigItemRow
        v-for="item in displayInteractionItems"
        :key="`interaction-${item.key}`"
        :item="item"
        :selected-field="props.selectedField"
        :value="normalizeValue(item)"
        :update-value="updateValue"
        @update="updateValue(item.path, $event)"
      />
    </PropertySection>

    <PropertySection v-if="showDefaultValueSection" title="默认值">
      <PropDefaultValue
        :create-field-after="props.createFieldAfter"
        :field="props.selectedField"
        :all-fields="props.allFields"
        :update-value="updateValue"
        :system-id="props.designerSystemId"
        :column-id="props.designerColumnId"
      />
      <PropDateTimeSpecial
        v-if="showDateTimeTypeInDefaultSection"
        class="component-properties-panel__default-extra"
        :field="props.selectedField"
        :update-value="updateValue"
      />
    </PropertySection>

    <PropertySection v-if="fieldSupportsAiBindings(props.selectedField)" :title="extName.full">
      <PropAiBindings :field="props.selectedField" :all-fields="props.allFields" :update-value="updateValue" />
    </PropertySection>

    <PropertySection v-if="fieldSupportsVoiceInput(props.selectedField)" title="语音输入">
      <PropVoiceInput :field="props.selectedField" :update-value="updateValue" />
    </PropertySection>

    <PropertySection v-if="showRelationSection" title="字段关联">
      <PropRelationAttribute
        :field="props.selectedField"
        :all-fields="props.allFields"
        :update-value="updateValue"
      />
    </PropertySection>

    <PropertySection v-if="typeCustomItems.length" :title="typeSectionTitle">
      <template v-for="item in specialTypeCustomItems" :key="`special-${item.key}`">
        <PropDateTimeSpecial
          v-if="item.editor === 'date-time-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropDateRangeSpecial
          v-else-if="item.editor === 'date-range-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropChoiceSpecial
          v-else-if="item.editor === 'choice-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropMemberSpecial
          v-else-if="item.editor === 'member-special'"
          :field="props.selectedField"
          :all-fields="props.allFields"
          :update-value="updateValue"
        />
        <PropDepartmentSpecial
          v-else-if="item.editor === 'department-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropSubformSpecial
          v-else-if="item.editor === 'subform-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropSelectDataSpecial
          v-else-if="item.editor === 'selectdata-special'"
          :field="props.selectedField"
          :all-fields="props.allFields"
          :update-value="updateValue"
          :create-field-after="props.createFieldAfter"
          :system-id="props.designerSystemId"
          :column-id="props.designerColumnId"
        />
        <PropQuerySpecial
          v-else-if="item.editor === 'query-special'"
          :field="props.selectedField"
          :all-fields="props.allFields"
          :update-value="updateValue"
          :system-id="props.designerSystemId"
          :column-id="props.designerColumnId"
        />
        <PropAttachmentSpecial
          v-else-if="item.editor === 'attachment-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropImageSpecial
          v-else-if="item.editor === 'image-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropDividerSpecial
          v-else-if="item.editor === 'divider-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropSerialSpecial
          v-else-if="item.editor === 'serial-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
        <PropTabsSpecial
          v-else-if="item.editor === 'tabs-special'"
          :field="props.selectedField"
          :update-value="updateValue"
        />
      </template>

      <PropertyConfigItemRow
        v-for="item in genericTypeCustomItems"
        :key="`type-${item.key}`"
        :item="item"
        :selected-field="props.selectedField"
        :value="normalizeValue(item)"
        :option-items="optionItems(item)"
        :update-value="updateValue"
        @update="updateValue(item.path, $event)"
        @open-formula="emit('openFormula')"
        @add-option="addOption(item)"
        @remove-option="removeOption(item, $event)"
        @option-label-input="(idx, label) => onOptionLabelInput(item, idx, label)"
        @tabs-input="updateValue(item.path, textToTabs($event))"
        @tags-input="onTagsInput(item, $event)"
      />
    </PropertySection>
  </div>

  <PropertyTip v-else />
</template>

<style scoped lang="scss">
.component-properties-panel {
  display: flex;
  flex-direction: column;
}

.component-properties-panel__default-extra {
  margin-top: 16px;
}
</style>
