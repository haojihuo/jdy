<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElDatePicker, ElInput, ElInputNumber, ElOption, ElSelect } from 'element-plus';
import type { FieldSchema } from '../../../types/schema';
import {
  getDateTimeDefaultPlaceholder,
  normalizeDateTypeFormat,
} from '../../../utils/date-display';
import {
  type DefaultLinkageConfig,
  type DefaultValueMode,
  defaultFormulaSummary,
  defaultLinkageSummary,
  readDefaultFormulaText,
  readFieldDefaultLinkage,
  readFieldDefaultMode,
  sanitizeChoiceCustomDefault,
} from '../../../utils/default-value-utils';
import { getRadioNormalizedOptions } from '../../../utils/relation-attribute-utils';
import PropertyRow from '../shared/property-row.vue';
import PropertySwitch from '../shared/property-switch.vue';
import DefaultValueFormulaDialog from './default-value-formula-dialog.vue';
import DefaultValueLinkageDialog from './default-value-linkage-dialog.vue';
import FormulaAssistDialog from '@/views/formula-assist/formula-assist-dialog.vue';
import { supportsFormulaAssist } from '@/views/formula-assist/samples';
import type { CreateFieldAfterFn } from '../property-types';

defineOptions({ name: 'PropDefaultValue' });

const props = defineProps<{
  field: FieldSchema;
  allFields: FieldSchema[];
  updateValue: (path: string, value: unknown) => void;
  systemId?: number;
  createFieldAfter?: CreateFieldAfterFn;
  columnId?: number;
}>();

const modeOptions: Array<{ label: string; value: DefaultValueMode }> = [
  { label: '自定义', value: 'custom' },
  { label: '数据联动', value: 'linkage' },
  { label: '公式编辑', value: 'formula' },
];

const linkageDialogOpen = ref(false);
const formulaDialogOpen = ref(false);
const assistOpen = ref(false);

const mode = computed<DefaultValueMode>({
  get: () => {
    const resolved = readFieldDefaultMode(props.field);
    return resolved === 'none' ? 'custom' : resolved;
  },
  set: (next) => {
    props.updateValue('specialSettings.defaultMode', next);
    // 切到非公式模式必须清掉遗留的 formulaText，否则它会被继续识别为公式而顶掉本次选择
    if (next === 'custom') {
      props.updateValue('specialSettings.defaultLinkage', null);
      props.updateValue('specialSettings.defaultFormulaText', '');
      props.updateValue('specialSettings.formulaText', '');
    } else if (next === 'linkage') {
      props.updateValue('specialSettings.defaultValue', '');
      props.updateValue('specialSettings.defaultFormulaText', '');
      props.updateValue('specialSettings.formulaText', '');
    } else if (next === 'formula') {
      props.updateValue('specialSettings.defaultValue', '');
      props.updateValue('specialSettings.defaultLinkage', null);
    }
    // 默认当前时间归属自定义模式，离开时一并关闭
    if (next !== 'custom' && props.field.specialSettings.defaultCurrentTime) {
      props.updateValue('specialSettings.defaultCurrentTime', false);
    }
  },
});

const customValue = computed({
  get: () => props.field.specialSettings.defaultValue,
  set: (value: unknown) => props.updateValue('specialSettings.defaultValue', value),
});

const linkageConfig = computed(() => readFieldDefaultLinkage(props.field));

const linkageSummary = computed(() => defaultLinkageSummary(linkageConfig.value));

const formulaSummary = computed(() =>
  defaultFormulaSummary(readDefaultFormulaText(props.field.specialSettings)),
);

const showTextInput = computed(
  () => props.field.type === 'input_text' || props.field.type === 'textarea',
);

const showDatePicker = computed(() => props.field.type === 'date_time');

/** 与运行态日期控件同一套 type/format 映射，默认值存储格式即控件 value-format */
const datePickerFormat = computed(() =>
  normalizeDateTypeFormat(String(props.field.specialSettings.format ?? '')),
);

const datePickerType = computed(() => {
  const fmt = datePickerFormat.value;
  if (fmt === 'YYYY-MM') return 'month';
  if (fmt === 'YYYY-MM-DD') return 'date';
  return 'datetime';
});

const defaultCurrentTime = computed({
  get: () => Boolean(props.field.specialSettings.defaultCurrentTime),
  set: (value: boolean) => {
    props.updateValue('specialSettings.defaultCurrentTime', value);
    // 开启后以当前时间为准，指定日期不再生效，清掉避免两处并存
    if (value) props.updateValue('specialSettings.defaultValue', '');
  },
});

const datePlaceholder = computed(() => {
  if (defaultCurrentTime.value) return '使用当前时间';
  return getDateTimeDefaultPlaceholder(datePickerFormat.value);
});

const showNumberInput = computed(() => props.field.type === 'number');

const choiceOptions = computed(() => getRadioNormalizedOptions(props.field));

/** 面板只展示仍有效的默认项。不在这里写配置；保存和完整 Schema 应用时会统一清理。 */
const choiceDefaultModel = computed((): string | string[] => {
  const sanitized = sanitizeChoiceCustomDefault(
    props.field.type,
    props.field.specialSettings.options,
    props.field.specialSettings.defaultValue,
  );
  if (props.field.type === 'checkbox' || props.field.type === 'multi_select') {
    return Array.isArray(sanitized) ? sanitized.map(String) : [];
  }
  return typeof sanitized === 'string' ? sanitized : String(sanitized ?? '');
});

const showChoiceSelect = computed(
  () =>
    props.field.type === 'radio' ||
    props.field.type === 'select' ||
    props.field.type === 'checkbox' ||
    props.field.type === 'multi_select',
);

function onLinkageConfirm(config: DefaultLinkageConfig): void {
  props.updateValue('specialSettings.defaultLinkage', config);
  props.updateValue('specialSettings.defaultMode', 'linkage');
}

function onFormulaConfirm(formulaText: string): void {
  props.updateValue('specialSettings.defaultFormulaText', formulaText);
  props.updateValue('specialSettings.defaultMode', 'formula');
  // 存储收敛到 defaultFormulaText，遗留字段清空避免两处并存
  props.updateValue('specialSettings.formulaText', '');
}

function onAssistConfirm(formulaText: string): void {
  if (mode.value !== 'formula') mode.value = 'formula';
  onFormulaConfirm(formulaText);
}
</script>

<template>
  <div class="prop-default-value">
    <PropertyRow label="默认值" layout="stacked">
      <ElSelect v-model="mode" class="prop-default-value__mode">
        <ElOption
          v-for="item in modeOptions"
          :key="item.value"
          :label="item.label"
          :value="item.value"
        />
      </ElSelect>
    </PropertyRow>

    <div v-if="supportsFormulaAssist(field)">
    <ElButton
      class="prop-default-value__action-btn prop-default-value__assist"
      type="primary"
      plain
      @click="assistOpen = true"
    >
      用一句话设置
    </ElButton>
    </div>

    <template v-if="mode === 'custom'">
      <PropertyRow v-if="showTextInput" label="" layout="stacked">
        <ElInput
          :model-value="String(customValue ?? '')"
          clearable
          placeholder="请输入默认值"
          @update:model-value="customValue = $event"
        />
      </PropertyRow>

      <template v-else-if="showDatePicker">
        <PropertyRow label="" layout="stacked">
          <ElDatePicker
            :model-value="defaultCurrentTime ? '' : String(customValue ?? '')"
            class="prop-default-value__date"
            :type="datePickerType"
            :format="datePickerFormat"
            :value-format="datePickerFormat"
            :disabled="defaultCurrentTime"
            :placeholder="datePlaceholder"
            clearable
            @update:model-value="customValue = $event ?? ''"
          />
        </PropertyRow>
        <div class="prop-default-value__switch-row">
          <span class="prop-default-value__switch-label">默认当前时间</span>
          <PropertySwitch v-model="defaultCurrentTime" />
        </div>
        <div class="prop-default-value__summary">开启后，进入表单时会自动带出当前系统时间。</div>
      </template>

      <PropertyRow v-else-if="showNumberInput" label="" layout="stacked">
        <ElInputNumber
          :model-value="
            customValue === '' || customValue === null || customValue === undefined
              ? undefined
              : Number(customValue)
          "
          class="prop-default-value__number"
          controls-position="right"
          placeholder="请输入默认值"
          @update:model-value="customValue = $event ?? ''"
        />
      </PropertyRow>

      <PropertyRow v-else-if="showChoiceSelect" label="" layout="stacked">
        <ElSelect
          :model-value="choiceDefaultModel"
          :multiple="props.field.type === 'checkbox' || props.field.type === 'multi_select'"
          clearable
          filterable
          placeholder="请选择默认值"
          data-ai="default.choice"
          @update:model-value="customValue = $event"
        >
          <ElOption
            v-for="item in choiceOptions"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </ElSelect>
      </PropertyRow>
    </template>

    <template v-else-if="mode === 'linkage'">
      <ElButton class="prop-default-value__action-btn" @click="linkageDialogOpen = true">
        数据联动设置
      </ElButton>
      <div class="prop-default-value__summary">{{ linkageSummary }}</div>
    </template>

    <template v-else-if="mode === 'formula'">
      <ElButton class="prop-default-value__action-btn" @click="formulaDialogOpen = true">
        公式编辑
      </ElButton>
      <div class="prop-default-value__summary">{{ formulaSummary }}</div>
    </template>

    <DefaultValueLinkageDialog
      v-model="linkageDialogOpen"
      :field="field"
      :all-fields="allFields"
      :system-id="systemId"
      :column-id="columnId"
      @confirm="onLinkageConfirm"
    />

    <FormulaAssistDialog
      v-if="supportsFormulaAssist(field)"
      v-model="assistOpen"
      :field="field"
      :all-fields="allFields"
      :create-field-after="createFieldAfter"
      @confirm="onAssistConfirm"
    />

    <DefaultValueFormulaDialog
      v-model="formulaDialogOpen"
      :field="field"
      :all-fields="allFields"
      @confirm="onFormulaConfirm"
    />
  </div>
</template>

<style scoped lang="scss">
.prop-default-value {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.prop-default-value__mode {
  width: 100%;
}

.prop-default-value__number {
  width: 100%;
}

.prop-default-value :deep(.prop-default-value__date),
.prop-default-value :deep(.prop-default-value__date .el-date-editor) {
  box-sizing: border-box;
  width: 100%;
  --el-date-editor-width: 100%;
}

.prop-default-value__switch-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.prop-default-value__switch-label {
  font-size: 13px;
  color: #303133;
}

.prop-default-value__action-btn {
  width: 100%;
}

.prop-default-value__summary {
  font-size: 12px;
  color: #909399;
  line-height: 1.5;
  word-break: break-all;
}
</style>
