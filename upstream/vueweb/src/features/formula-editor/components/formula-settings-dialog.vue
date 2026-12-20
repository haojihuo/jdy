<script setup lang="ts">
/* eslint-disable vue/no-v-html */
import type { ComponentPublicInstance } from 'vue';

defineOptions({ name: 'FormulaSettingsDialog' });

type FormulaSourceItem = { id: string; name: string };
type FormulaFieldItem = { id: string; label: string; type?: string; typeLabel?: string };
type FormulaFunctionItem = { name: string };
type FormulaFunctionGroup = {
  groupName: string;
  open: boolean;
  items: FormulaFunctionItem[];
};

const visible = defineModel<boolean>({ required: true });
const formulaTextDraft = defineModel<string>('formulaTextDraft', { required: true });
const formulaFieldSearch = defineModel<string>('formulaFieldSearch', { required: true });
const formulaSourceSearch = defineModel<string>('formulaSourceSearch', { required: true });
type FormulaRefTarget = Element | ComponentPublicInstance | null;

defineProps<{
  formulaTargetFieldLabel: string;
  formulaLineCount: number;
  formulaHighlightHtml: string;
  formulaOperatorTokens: string[];
  formulaSourcePickerOpen: boolean;
  formulaActiveSource: FormulaSourceItem;
  visibleFormulaSources: FormulaSourceItem[];
  formulaFieldCandidates: FormulaFieldItem[];
  formulaFunctionGroups: FormulaFunctionGroup[];
  formulaSelectedFunction: string;
  formulaActiveFunctionHelp: string;
  formulaFnTypeLabel: (groupName: string) => string;
  setFormulaTextareaRef: (el: FormulaRefTarget) => void;
  setFormulaMirrorRef: (el: FormulaRefTarget) => void;
  hideSourcePicker?: boolean;
  dialogTitle?: string;
  fieldTypeLabel?: (field: FormulaFieldItem) => string;
}>();

const emit = defineEmits<{
  captureFormulaCaretBeforePanelInteract: [event: MouseEvent];
  syncFormulaMirrorScroll: [];
  onFormulaTextareaKeydown: [event: KeyboardEvent];
  onFormulaBeforeInput: [event: Event];
  updateFormulaSavedSelection: [];
  onFormulaTextareaFocus: [];
  onFormulaTextareaBlur: [];
  clearFormula: [];
  insertFormulaToken: [token: string];
  toggleFormulaSourcePicker: [];
  selectFormulaSource: [sourceId: string];
  insertFormulaFieldRef: [fieldLabel: string];
  toggleFormulaGroup: [groupName: string];
  insertFormulaFunction: [functionName: string];
  applyFormulaEditor: [];
  cancel: [];
}>();
</script>

<template>
  <ElDialog
    v-model="visible"
    :title="dialogTitle || '公式设置'"
    width="980px"
    class="formula-dialog"
    destroy-on-close
  >
    <div
      class="formula-layout"
      @mousedown.capture="emit('captureFormulaCaretBeforePanelInteract', $event)"
    >
      <div class="formula-editor-shell">
        <div class="formula-editor-title">
          <span>{{ formulaTargetFieldLabel || '字段' }} =</span>
          <button class="formula-clear-btn" type="button" @click="emit('clearFormula')">
            清除
          </button>
        </div>
        <div class="formula-textarea-wrap">
          <div class="formula-line-gutter">
            <span v-for="n in formulaLineCount" :key="n" class="formula-line-num">{{ n }}</span>
          </div>
          <div class="formula-editor-main">
            <!-- eslint-disable-next-line vue/no-v-html -->
            <pre
              :ref="setFormulaMirrorRef"
              class="formula-highlight"
              aria-hidden="true"
              v-html="formulaHighlightHtml"
            />
            <textarea
              :ref="setFormulaTextareaRef"
              v-model="formulaTextDraft"
              class="formula-textarea formula-textarea--overlay"
              spellcheck="false"
              autocomplete="off"
              autocapitalize="off"
              @scroll="emit('syncFormulaMirrorScroll')"
              @keydown="emit('onFormulaTextareaKeydown', $event)"
              @beforeinput="emit('onFormulaBeforeInput', $event)"
              @click="emit('updateFormulaSavedSelection')"
              @mouseup="emit('updateFormulaSavedSelection')"
              @select="emit('updateFormulaSavedSelection')"
              @keyup="emit('updateFormulaSavedSelection')"
              @input="emit('updateFormulaSavedSelection')"
              @focus="emit('onFormulaTextareaFocus')"
              @blur="emit('onFormulaTextareaBlur')"
            />
          </div>
        </div>
        <div class="formula-ops">
          <button
            v-for="op in formulaOperatorTokens"
            :key="op"
            class="formula-op-btn"
            type="button"
            @click="emit('insertFormulaToken', op)"
          >
            {{ op }}
          </button>
        </div>
      </div>

      <div class="formula-grid">
        <div class="formula-col">
          <div class="formula-col-head" :class="{ 'formula-col-head--split': !hideSourcePicker }">
            <span>{{ hideSourcePicker ? '当前表单字段' : '当前栏目' }}</span>
            <button
              v-if="!hideSourcePicker"
              class="formula-source-switch"
              type="button"
              @click="emit('toggleFormulaSourcePicker')"
            >
              切换
            </button>
          </div>
          <div v-if="!hideSourcePicker" class="formula-source-wrap">
            <div class="formula-source-name-row">
              <span class="formula-source-name">{{ formulaActiveSource.name }}</span>
            </div>
            <div v-show="formulaSourcePickerOpen" class="formula-source-picker">
              <input
                v-model="formulaSourceSearch"
                class="formula-source-search"
                placeholder="搜索栏目"
              />
              <div class="formula-source-picker-title">所有表单</div>
              <div class="formula-source-options">
                <button
                  v-for="source in visibleFormulaSources"
                  :key="source.id"
                  class="formula-source-option"
                  :class="{ active: source.id === formulaActiveSource.id }"
                  type="button"
                  @click="emit('selectFormulaSource', source.id)"
                >
                  {{ source.name }}
                </button>
                <div v-if="!visibleFormulaSources.length" class="formula-help">没有匹配的栏目</div>
              </div>
            </div>
          </div>
          <input v-model="formulaFieldSearch" class="formula-search" placeholder="搜索字段" />
          <div class="formula-scroll">
            <button
              v-for="field in formulaFieldCandidates"
              :key="field.id"
              class="formula-item-btn formula-item-btn--field"
              type="button"
              @click="emit('insertFormulaFieldRef', field.label)"
            >
              <span>{{ field.label }}</span>
              <span v-if="fieldTypeLabel?.(field)" class="formula-fn-tag formula-fn-tag--field">
                {{ fieldTypeLabel(field) }}
              </span>
            </button>
            <div v-if="!formulaFieldCandidates.length" class="formula-help">没有匹配的字段</div>
          </div>
        </div>

        <div class="formula-col">
          <div class="formula-col-head">函数列表</div>
          <div class="formula-scroll formula-scroll--fn">
            <div
              v-for="group in formulaFunctionGroups"
              :key="group.groupName"
              class="formula-group"
            >
              <button
                class="formula-group-head"
                :class="{ active: group.open }"
                type="button"
                @click="emit('toggleFormulaGroup', group.groupName)"
              >
                <span>{{ group.groupName }}</span>
                <span>{{ group.open ? '⌄' : '›' }}</span>
              </button>
              <div v-if="group.open" class="formula-group-items">
                <button
                  v-for="fn in group.items"
                  :key="fn.name"
                  class="formula-item-btn formula-item-btn--fn"
                  :class="{ active: formulaSelectedFunction === fn.name }"
                  type="button"
                  @click="emit('insertFormulaFunction', fn.name)"
                >
                  <span>{{ fn.name }}</span>
                </button>
              </div>
            </div>
          </div>
        </div>

        <div class="formula-col">
          <div class="formula-col-head">函数说明</div>
          <div class="formula-help">
            <p v-if="formulaTargetFieldLabel" class="formula-help-intro">
              <template v-if="hideSourcePicker">
                请为
                <strong>{{ formulaTargetFieldLabel }}</strong>
                设置默认值公式。
              </template>
              <template v-else>
                请为
                <strong>{{ formulaTargetFieldLabel }}</strong>
                设置计算公式。
              </template>
            </p>
            <p v-else class="formula-help-intro">请选择组件名和函数</p>
            <p class="formula-help-desc">{{ formulaActiveFunctionHelp }}</p>
          </div>
        </div>
      </div>
    </div>
    <template #footer>
      <ElButton type="primary" @click="emit('applyFormulaEditor')">确定</ElButton>
      <ElButton @click="emit('cancel')">取消</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.formula-layout {
  display: flex;
  flex-direction: column;
  gap: 8px;
  height: 600px;
  min-height: 600px;
  background: #f7f7f8;
  border: 1px solid #e4e7ed;
  border-radius: 6px;
  padding: 10px;
}
.formula-editor-shell {
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  background: #fff;
  padding: 8px;
}
.formula-editor-title {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
  color: #606266;
  font-weight: 600;
  font-size: 14px;
}
.formula-clear-btn {
  border: 1px solid #f56c6c;
  background: #fff;
  color: #f56c6c;
  border-radius: 2px;
  padding: 2px 12px;
  font-size: 12px;
  cursor: pointer;
  line-height: 1.5;
}
.formula-clear-btn:hover {
  background: #fef0f0;
}
.formula-textarea-wrap {
  border: 1px solid #dcdfe6;
  border-radius: 2px;
  background: #f5fbff;
  display: grid;
  grid-template-columns: 36px minmax(0, 1fr);
  min-height: 138px;
}
.formula-line-gutter {
  border-right: 1px solid #ebeef5;
  background: #eef3f8;
  color: #909399;
  font-family: Consolas, Monaco, 'Courier New', monospace;
  font-size: 12px;
  display: flex;
  flex-direction: column;
  align-items: center;
  padding-top: 8px;
  user-select: none;
}
.formula-line-num {
  line-height: calc(13px * 1.7);
  min-height: calc(13px * 1.7);
  width: 100%;
  text-align: center;
}
.formula-editor-main {
  position: relative;
  min-height: 136px;
  max-height: 280px;
  overflow: hidden;
}
.formula-highlight {
  position: absolute;
  inset: 0;
  margin: 0;
  padding: 8px 10px;
  overflow: hidden;
  white-space: pre-wrap;
  word-break: break-word;
  font-size: 13px;
  line-height: 1.7;
  font-family: Consolas, Monaco, 'Courier New', monospace;
  color: #606266;
  pointer-events: none;
  z-index: 0;
  box-sizing: border-box;
}
.formula-highlight :deep(.formula-token) {
  border-radius: 2px;
  padding: 0;
  box-decoration-break: clone;
  -webkit-box-decoration-break: clone;
}
.formula-highlight :deep(.formula-token--fn) {
  background: #fce4ec;
  color: #606266;
}
.formula-highlight :deep(.formula-token--field) {
  background: #fff3c4;
  color: #606266;
}
.formula-textarea {
  width: 100%;
  min-height: 136px;
  max-height: 280px;
  resize: none;
  border: none;
  background: transparent;
  padding: 8px 10px;
  font-size: 13px;
  line-height: 1.7;
  outline: none;
  font-family: Consolas, Monaco, 'Courier New', monospace;
  color: #606266;
  box-sizing: border-box;
}
.formula-textarea--overlay {
  position: relative;
  z-index: 1;
  overflow: auto;
  color: transparent !important;
  caret-color: #409eff;
  -webkit-text-fill-color: transparent;
}
.formula-textarea--overlay::selection {
  background: rgba(64, 158, 255, 0.22);
}
.formula-textarea:focus {
  box-shadow: none;
}
.formula-ops {
  margin-top: 8px;
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  padding-left: 2px;
}
.formula-op-btn {
  width: 38px;
  height: 30px;
  border: 1px solid #dcdfe6;
  background: #fff;
  border-radius: 4px;
  padding: 0;
  cursor: pointer;
  color: #606266;
  font-size: 14px;
}
.formula-op-btn:hover {
  border-color: #c0c4cc;
  color: #409eff;
}
.formula-grid {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr;
  gap: 0;
  min-height: 0;
  flex: 1;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  background: #fff;
  overflow: hidden;
}
.formula-col {
  border-right: 1px solid #e4e7ed;
  background: #fff;
  display: flex;
  flex-direction: column;
  min-height: 0;
}
.formula-col:last-child {
  border-right: none;
}
.formula-col-head {
  padding: 7px 10px;
  border-bottom: 1px solid #e4e7ed;
  font-size: 13px;
  font-weight: 600;
  color: #606266;
  background: #fafafa;
}
.formula-col-head--split {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.formula-source-wrap {
  position: relative;
  padding: 0;
  border-bottom: 1px solid #ebeef5;
}
.formula-source-name-row {
  padding: 6px 10px 4px;
}
.formula-source-name {
  font-size: 12px;
  color: #606266;
}
.formula-source-switch {
  border: none;
  background: transparent;
  color: #409eff;
  cursor: pointer;
  padding: 0;
  font-size: 12px;
}
.formula-source-picker {
  position: absolute;
  left: 10px;
  right: 10px;
  top: 30px;
  z-index: 5;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  background: #fff;
  box-shadow: 0 2px 8px rgb(0 0 0 / 12%);
  padding: 6px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.formula-source-search,
.formula-search {
  margin: 6px 10px 0;
  border: 1px solid #dcdfe6;
  border-radius: 2px;
  padding: 5px 8px;
  outline: none;
  font-size: 12px;
}
.formula-source-picker-title {
  font-size: 12px;
  color: #909399;
}
.formula-source-options {
  max-height: 150px;
  overflow: auto;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.formula-source-option {
  border: 1px solid transparent;
  background: #fff;
  border-radius: 2px;
  text-align: left;
  padding: 5px 8px;
  cursor: pointer;
  color: #606266;
  font-size: 12px;
}
.formula-source-option.active {
  border-color: #c6e2ff;
  background: #ecf5ff;
  color: #409eff;
}
.formula-scroll {
  flex: 1;
  min-height: 0;
  overflow: auto;
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 6px 8px 8px;
}
.formula-scroll--fn {
  max-height: 320px;
}
.formula-item-btn {
  border: 1px solid transparent;
  background: #fff;
  border-radius: 2px;
  padding: 5px 8px;
  text-align: left;
  cursor: pointer;
  color: #606266;
  font-size: 12px;
  line-height: 1.3;
}
.formula-item-btn.active,
.formula-item-btn:hover {
  border-color: #c6e2ff;
  background: #ecf5ff;
  color: #409eff;
}
.formula-item-btn--fn,
.formula-item-btn--field {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.formula-fn-tag--field {
  color: #e6a23c;
  background: #fdf6ec;
  border-color: #faecd8;
}
.formula-fn-tag {
  font-size: 11px;
  color: #409eff;
  background: #ecf5ff;
  border: 1px solid #d9ecff;
  border-radius: 10px;
  padding: 1px 6px;
  white-space: nowrap;
}
.formula-group {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.formula-group-head {
  border: 1px solid transparent;
  background: #fff;
  border-radius: 2px;
  padding: 5px 8px;
  text-align: left;
  display: flex;
  align-items: center;
  justify-content: space-between;
  cursor: pointer;
  color: #606266;
  font-size: 12px;
}
.formula-group-head.active {
  border-color: #dcdfe6;
  background: #f5f7fa;
}
.formula-group-items {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.formula-help {
  flex: 1;
  min-height: 0;
  overflow: auto;
  padding: 12px 14px;
  text-align: center;
}
.formula-help-intro {
  margin: 0 0 10px;
  font-size: 12px;
  color: #909399;
  line-height: 1.6;
}
.formula-help-intro strong {
  color: #606266;
  font-weight: 600;
}
.formula-help-desc {
  margin: 0;
  font-size: 12px;
  color: #909399;
  line-height: 1.75;
  text-align: left;
}
:deep(.el-dialog) {
  border-radius: 6px;
  margin-top: 5vh !important;
}
:deep(.formula-dialog .el-dialog__header) {
  padding: 12px 16px;
  border-bottom: 1px solid #e4e7ed;
}
:deep(.formula-dialog .el-dialog__body) {
  padding: 12px 16px 10px;
}
:deep(.formula-dialog .el-dialog__footer) {
  padding: 10px 16px 14px;
  border-top: 1px solid #e4e7ed;
  text-align: right;
}
:deep(.formula-dialog .el-dialog__footer .el-button + .el-button) {
  margin-left: 10px;
}
</style>
