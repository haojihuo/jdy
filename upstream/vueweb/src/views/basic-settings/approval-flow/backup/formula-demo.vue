<!--
  【备份文件 · 不参与路由】
  原 basic-settings/approval-flow/index.vue 的「公式弹框复用验证（本地 mock，非真实审批逻辑）」demo。
  审批流设置页改版后从主页面移出，此处留档以便日后复用公式弹框验证逻辑。
  位于 backup/ 子目录且非 index.vue，不会被 elegant-router 生成路由。
-->
<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import FormulaSettingsDialog from '@/features/formula-editor/components/formula-settings-dialog.vue';
import { useFormulaEditor } from '@/features/formula-editor/composables/use-formula-editor';
import type { ApplyFormulaPayload } from '@/features/formula-editor/types';
import {
  type RuntimeFormulaField,
  buildLabelToModelKeyMap,
  evaluateFormula,
} from '@/features/formula-editor/runtime';

defineOptions({ name: 'BasicSettingsApprovalFlowFormulaDemoBackup' });

/** 本地 mock：与下方表单字段一致，供公式弹框插入 `{标签}` */
const approvalFormulaFields = [
  { id: 'amount', label: '金额', type: 'number' },
  { id: 'count', label: '数量', type: 'number' },
  { id: 'userName', label: '申请人', type: 'input_text' },
  { id: 'deptName', label: '部门', type: 'input_text' },
] as const;

const approvalDemoForm = reactive<{
  amount: number | undefined;
  count: number | undefined;
  userName: string;
  deptName: string;
}>({
  amount: undefined,
  count: undefined,
  userName: '',
  deptName: '',
});

const approvalFormulaText = ref('');

/** 与上方表单 id 一致，供运行时按 `{标签}` 解析 */
const approvalFormulaRuntimeFields: RuntimeFormulaField[] = approvalFormulaFields.map((f) => ({
  key: f.id,
  label: f.label,
  type: f.type,
}));

const approvalFormulaComputedDisplay = computed(() => {
  const formula = approvalFormulaText.value.trim();
  if (!formula) return '（未配置公式）';
  const model = approvalDemoForm as unknown as Record<string, unknown>;
  const labelMap = buildLabelToModelKeyMap(approvalFormulaRuntimeFields);
  const res = evaluateFormula(formula, model, labelMap);
  if (!res.ok) return `（无法计算：${res.error ?? 'UNKNOWN'}）`;
  if (res.value === null) return '（依赖为空或非数字）';
  return String(res.value);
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
} = useFormulaEditor({
  supportsFormula: () => true,
  onApply: (payload: ApplyFormulaPayload) => {
    approvalFormulaText.value = payload.formulaText;
  },
});

function openApprovalFormulaDemo(): void {
  openFormulaDialog({
    target: { id: 'approval_demo', label: '审批流公式', type: 'input_text' },
    initialFormulaText: approvalFormulaText.value,
    initialFormulaMode: 'auto',
    getColumnSources: () => [{ id: 'approval', name: '审批流字段' }],
    getFieldsForSource: () =>
      approvalFormulaFields.map((f) => ({ id: f.id, label: f.label, type: f.type })),
  });
}
</script>

<template>
  <div class="approval-flow-page">
    <ElCard class="approval-flow-page__demo" shadow="never">
      <template #header>公式弹框复用验证（本地 mock，非真实审批逻辑）</template>
      <ElForm :model="approvalDemoForm" label-position="top" class="approval-flow-page__form">
        <div class="approval-flow-page__form-grid">
          <ElFormItem label="金额" prop="amount">
            <ElInputNumber
              v-model="approvalDemoForm.amount"
              class="min-w-0 w-full"
              :controls="false"
              placeholder="请输入金额"
            />
          </ElFormItem>
          <ElFormItem label="数量" prop="count">
            <ElInputNumber
              v-model="approvalDemoForm.count"
              class="min-w-0 w-full"
              :controls="false"
              placeholder="请输入数量"
            />
          </ElFormItem>
          <ElFormItem label="申请人" prop="userName">
            <ElInput v-model="approvalDemoForm.userName" clearable placeholder="请输入申请人" />
          </ElFormItem>
          <ElFormItem label="部门" prop="deptName">
            <ElInput v-model="approvalDemoForm.deptName" clearable placeholder="请输入部门" />
          </ElFormItem>
        </div>
      </ElForm>
      <ElButton type="primary" @click="openApprovalFormulaDemo">打开公式设置</ElButton>
      <p class="approval-flow-page__demo-label">当前公式结果：</p>
      <pre class="approval-flow-page__demo-result">{{ approvalFormulaText || '（未配置）' }}</pre>
      <p class="approval-flow-page__demo-label">当前计算结果：</p>
      <pre class="approval-flow-page__demo-result">{{ approvalFormulaComputedDisplay }}</pre>
    </ElCard>

    <FormulaSettingsDialog
      v-model="formulaDialogVisible"
      v-model:formula-text-draft="formulaTextDraft"
      v-model:formula-field-search="formulaFieldSearch"
      v-model:formula-source-search="formulaSourceSearch"
      :formula-target-field-label="formulaTargetField?.label || ''"
      :formula-line-count="formulaLineCount"
      :formula-highlight-html="formulaHighlightHtml"
      :formula-operator-tokens="formulaOperatorTokens"
      :formula-source-picker-open="formulaSourcePickerOpen"
      :formula-active-source="formulaActiveSource"
      :visible-formula-sources="visibleFormulaSources"
      :formula-field-candidates="formulaFieldCandidates"
      :formula-function-groups="formulaFunctionGroups"
      :formula-selected-function="formulaSelectedFunction"
      :formula-active-function-help="formulaActiveFunction.help"
      :formula-fn-type-label="formulaFnTypeLabel"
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
      @cancel="cancelFormulaEditor"
    />
  </div>
</template>

<style scoped lang="scss">
.approval-flow-page {
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding: 12px;
}

.approval-flow-page__demo {
  max-width: 720px;
}

.approval-flow-page__form {
  margin-bottom: 8px;
}

.approval-flow-page__form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0 16px;
}

@media (max-width: 520px) {
  .approval-flow-page__form-grid {
    grid-template-columns: 1fr;
  }
}

.approval-flow-page__demo-label {
  margin: 16px 0 8px;
  font-size: 14px;
  color: var(--el-text-color-regular);
}

.approval-flow-page__demo-result {
  margin: 0;
  padding: 12px;
  font-size: 13px;
  line-height: 1.6;
  white-space: pre-wrap;
  word-break: break-word;
  background: var(--el-fill-color-light);
  border-radius: 6px;
  border: 1px solid var(--el-border-color-lighter);
  min-height: 48px;
}
</style>
