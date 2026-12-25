<script setup lang="ts">
import { computed, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { formulaCycleMessage } from '@/views/form-designer/utils/field-dependencies';
import FormulaSettingsDialog from '@/features/formula-editor/components/formula-settings-dialog.vue';
import { useFormulaEditor } from '@/features/formula-editor/composables/use-formula-editor';
import type { FieldSchema } from '../../../types/schema';
import {
  buildDefaultValueFormulaCatalog,
  defaultValueFormulaFieldTypeLabel,
  defaultValueFormulaFnTypeLabel,
  formulaPlaceholderError,
} from '../../../utils/default-value-formula-catalog';
import {
  buildSubformColumnRefLabel,
  listDefaultFormulaCandidateFields,
} from '../../../utils/default-value-formula-runtime';
import { readDefaultFormulaText } from '../../../utils/default-value-utils';
import { formulaFunctionError, formulaSyntaxError } from '../../../utils/formula-syntax';

defineOptions({ name: 'DefaultValueFormulaDialog' });

const props = defineProps<{
  field: FieldSchema;
  allFields: FieldSchema[];
}>();

const visible = defineModel<boolean>({ required: true });

const emit = defineEmits<{
  confirm: [formulaText: string];
}>();

const formulaCatalog = buildDefaultValueFormulaCatalog();

const editor = useFormulaEditor({
  functionCatalog: formulaCatalog,
  fieldRefFormat: 'bracket',
  defaultOpenGroups: ['常用函数', '日期推算'],
  resolveFnTypeLabel: defaultValueFormulaFnTypeLabel,
  validateFormula: (payload) => {
    const syntaxError =
      formulaSyntaxError(payload.formulaText) ||
      formulaFunctionError(payload.formulaText) ||
      formulaPlaceholderError(
        payload.formulaText,
        listFieldOptions().map((option) => option.label),
      );
    if (syntaxError) {
      ElMessage.warning(syntaxError);
      return false;
    }
    const message = formulaCycleMessage(props.allFields, {
      id: payload.targetFieldId,
      text: payload.formulaText,
    });
    if (message) ElMessage.warning(message);
    return !message;
  },
  onApply: (payload) => {
    emit('confirm', payload.formulaText);
    visible.value = false;
  },
});

const {
  formulaOperatorTokens,
  formulaDialogVisible,
  formulaTextDraft,
  formulaFieldSearch,
  formulaSourceSearch,
  formulaSelectedFunction,
  formulaSourcePickerOpen,
  formulaTargetField,
  formulaLineCount,
  formulaHighlightHtml,
  formulaActiveSource,
  visibleFormulaSources,
  formulaFieldCandidates,
  formulaFunctionGroups,
  formulaActiveFunction,
  setFormulaTextareaRef,
  setFormulaMirrorRef,
  captureFormulaCaretBeforePanelInteract,
  syncFormulaMirrorScroll,
  onFormulaTextareaKeydown,
  onFormulaBeforeInput,
  updateFormulaSavedSelection,
  onFormulaTextareaFocus,
  onFormulaTextareaBlur,
  clearFormula,
  insertFormulaToken,
  toggleFormulaSourcePicker,
  chooseFormulaSource,
  insertFormulaFieldRef,
  toggleFormulaGroup,
  formulaFnTypeLabel,
  insertFormulaFunction,
  applyFormulaEditor,
  cancelFormulaEditor,
  open: openFormulaDialog,
} = editor;

function listFieldOptions() {
  return listDefaultFormulaCandidateFields(props.allFields, props.field.id).map((candidate) => {
    const name = String(candidate.field.label || candidate.field.id).trim() || candidate.field.id;
    const inSubform = candidate.subformLabel !== '';
    return {
      id: candidate.field.id,
      label: inSubform ? buildSubformColumnRefLabel(candidate.subformLabel, name) : name,
      type: candidate.field.type,
      // 同子表的列取当前行的值，按字段自身类型标注；
      // 其它子表的列在主表视角是多行值，只能放进聚合函数，标为数组以示区分
      typeLabel:
        inSubform && !candidate.sameSubform
          ? '数组'
          : defaultValueFormulaFieldTypeLabel(candidate.field.type),
    };
  });
}

watch(visible, (open) => {
  if (!open) {
    formulaDialogVisible.value = false;
    return;
  }
  formulaDialogVisible.value = true;
  openFormulaDialog({
    target: { id: props.field.id, label: props.field.label, type: props.field.type },
    initialFormulaText: readDefaultFormulaText(props.field.specialSettings),
    initialFormulaMode: 'auto',
    getColumnSources: () => [{ id: 'current', name: '当前表单' }],
    getFieldsForSource: () => listFieldOptions(),
  });
});

watch(formulaDialogVisible, (open) => {
  if (!open && visible.value) {
    visible.value = false;
  }
});

const formulaHelpIntro = computed(
  () => '请从左侧面板选择字段名和函数，或输入函数。公式编辑举例：SUM([基本工资], [加班工资])',
);

function fieldTypeLabel(field: { typeLabel?: string; type?: string }): string {
  return field.typeLabel || defaultValueFormulaFieldTypeLabel(String(field.type ?? ''));
}

function handleCancel(): void {
  cancelFormulaEditor();
  visible.value = false;
}
</script>

<template>
  <FormulaSettingsDialog
    v-model="formulaDialogVisible"
    v-model:formula-text-draft="formulaTextDraft"
    v-model:formula-field-search="formulaFieldSearch"
    v-model:formula-source-search="formulaSourceSearch"
    dialog-title="公式编辑"
    hide-source-picker
    :formula-target-field-label="formulaTargetField?.label || field.label"
    :formula-line-count="formulaLineCount"
    :formula-highlight-html="formulaHighlightHtml"
    :formula-operator-tokens="formulaOperatorTokens"
    :formula-source-picker-open="formulaSourcePickerOpen"
    :formula-active-source="formulaActiveSource"
    :visible-formula-sources="visibleFormulaSources"
    :formula-field-candidates="formulaFieldCandidates"
    :formula-function-groups="formulaFunctionGroups"
    :formula-selected-function="formulaSelectedFunction"
    :formula-active-function-help="formulaActiveFunction?.help || formulaHelpIntro"
    :formula-fn-type-label="formulaFnTypeLabel"
    :field-type-label="fieldTypeLabel"
    :set-formula-textarea-ref="setFormulaTextareaRef"
    :set-formula-mirror-ref="setFormulaMirrorRef"
    @capture-formula-caret-before-panel-interact="captureFormulaCaretBeforePanelInteract"
    @sync-formula-mirror-scroll="syncFormulaMirrorScroll"
    @on-formula-textarea-keydown="onFormulaTextareaKeydown"
    @on-formula-before-input="onFormulaBeforeInput"
    @update-formula-saved-selection="updateFormulaSavedSelection"
    @on-formula-textarea-focus="onFormulaTextareaFocus"
    @on-formula-textarea-blur="onFormulaTextareaBlur"
    @clear-formula="clearFormula"
    @insert-formula-token="insertFormulaToken"
    @toggle-formula-source-picker="toggleFormulaSourcePicker"
    @select-formula-source="chooseFormulaSource"
    @insert-formula-field-ref="insertFormulaFieldRef"
    @toggle-formula-group="toggleFormulaGroup"
    @insert-formula-function="insertFormulaFunction"
    @apply-formula-editor="applyFormulaEditor"
    @cancel="handleCancel"
  />
</template>
