<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { useFlowDesignerStore } from '../../../stores/flowDesigner';
import type { CleanFormulaField } from '../../../types/cleanNode';
import { mergeUpstreamAndFormulaFieldSchemas } from '../../../utils/cleanUpstreamFieldSchema';
import type { FieldSchema } from '../../../types/fieldSchema';
import {
  type FormulaFunctionDef,
  describeUnsupportedDataFactoryFunctions,
} from '../../../constants/formulaFunctionCatalog';
import {
  formulaReferenceIssuesForExpression,
  rewriteFormulaBracketsForDisplay,
} from '../../../utils/previewColumnTokens';
import FormulaEditor from './FormulaEditor.vue';
import VariablePanel from './VariablePanel.vue';
import FunctionTree from './FunctionTree.vue';
import FunctionDoc from './FunctionDoc.vue';

/**
 * 公式结果类型（三档：文本/数字/日期；持久化仍用后端 cast 识别的 type 字符串）。
 * - 数字类型 → decimal（含原 integer/boolean 在回显时并入此项，保存为 decimal）
 * - 文本类型 → string
 * - 日期时间类型 → datetime（含原 date 回显并入此项）
 */
const FORMULA_TYPE_OPTIONS = [
  { value: 'decimal', label: '数字类型' },
  { value: 'string', label: '文本类型' },
  { value: 'datetime', label: '日期时间类型' },
] as const;

/** 将历史或后端 type 归一到下拉三档之一，便于回显 */
function normalizeFormulaTypeForSelect(t: string | undefined): string {
  const x = (t ?? 'decimal').toLowerCase();
  if (x === 'string') return 'string';
  if (x === 'date' || x === 'datetime') return 'datetime';
  return 'decimal';
}

const props = defineProps<{
  open: boolean;
  /** 当前画布节点 id，用于 {@link useFlowDesignerStore#getNodeOutputSchema} */
  nodeId: string;
  mode: 'create' | 'edit';
  initial?: CleanFormulaField | null;
  /** 当前节点已保存的公式字段（创建时全部可引用；编辑时仅其之前的项） */
  formulaFields?: CleanFormulaField[];
  /** 编辑中的公式下标；create 时为 null */
  editingFormulaIndex?: number | null;
}>();

const emit = defineEmits<{
  'update:open': [v: boolean];
  save: [v: CleanFormulaField];
}>();

const store = useFlowDesignerStore();

/** 左侧变量：上游输出 + 本节点已添加公式字段（实时随 formulaFields 刷新） */
const variableFields = computed<FieldSchema[]>(() => {
  const upstream = store.getNodeOutputSchema(props.nodeId);
  const formulas = props.formulaFields ?? [];
  const excludeIdx = props.mode === 'edit' ? props.editingFormulaIndex : null;
  return mergeUpstreamAndFormulaFieldSchemas(upstream, formulas, excludeIdx ?? undefined);
});

/** preview key → 中文展示名，供公式编辑器 chip 显示；不改变 FieldSchema.name */
const tokenLabels = computed<Record<string, string>>(() => {
  const out: Record<string, string> = {};
  for (const f of variableFields.value) {
    const key = String(f.name ?? '').trim();
    if (!key) continue;
    out[key] = String(f.label || f.name).trim() || key;
  }
  return out;
});

const draft = ref({
  name: '',
  /** 仅使用与 {@link FORMULA_TYPE_OPTIONS} 对应的 value */
  type: 'decimal' as string,
  expression: '',
  remark: '',
});

const editorRef = ref<InstanceType<typeof FormulaEditor> | null>(null);
const selectedFn = ref<FormulaFunctionDef | null>(null);
/** 备注区折叠（图二：点「备注」图标展开） */
const remarkExpanded = ref(false);

watch(
  () => [props.open, props.mode, props.initial] as const,
  ([open]) => {
    if (!open) return;
    if (props.mode === 'edit' && props.initial) {
      draft.value = {
        name: props.initial.name,
        type: normalizeFormulaTypeForSelect(props.initial.type),
        expression: props.initial.expression,
        remark: props.initial.remark ?? '',
      };
    } else {
      draft.value = { name: '', type: 'decimal', expression: '', remark: '' };
    }
    selectedFn.value = null;
    remarkExpanded.value = (draft.value.remark ?? '').trim() !== '';
  },
);

function insertFieldToken(f: FieldSchema): void {
  editorRef.value?.insert(`[${f.name}]`);
}

function insertSnippet(sn: string): void {
  editorRef.value?.insert(sn);
}

function onSelectFn(fn: FormulaFunctionDef): void {
  selectedFn.value = fn;
}

async function copyExpression(): Promise<void> {
  const persist = draft.value.expression;
  const t =
    editorRef.value?.getDisplayExpression?.() ??
    rewriteFormulaBracketsForDisplay(persist, tokenLabels.value);
  try {
    await navigator.clipboard.writeText(t);
  } catch {
    await ElMessageBox.prompt('复制公式到剪贴板（Ctrl+C）', '复制公式', {
      inputValue: t,
      inputType: 'textarea',
      confirmButtonText: '关闭',
      showCancelButton: false,
    }).catch(() => undefined);
  }
}

function close(): void {
  emit('update:open', false);
}

function confirm(): void {
  const name = draft.value.name.trim();
  const expression = draft.value.expression.trim();
  if (!name || !expression) {
    ElMessage.warning('请填写字段名称与公式');
    return;
  }
  // jdy2-g6: 后端算不了的函数不让存，免得结果静默变 0
  const unsupported = describeUnsupportedDataFactoryFunctions(expression);
  if (unsupported) {
    ElMessage.error(unsupported);
    return;
  }
  const referenceErrors = formulaReferenceIssuesForExpression(
    expression,
    Object.keys(tokenLabels.value),
    tokenLabels.value,
    '',
    props.nodeId,
    name,
  );
  if (referenceErrors.length > 0) {
    ElMessage.warning(referenceErrors[0]!.message);
  }
  const out: CleanFormulaField = {
    name,
    type: draft.value.type || 'string',
    expression,
  };
  const remark = draft.value.remark.trim();
  if (remark !== '') out.remark = remark;
  if (
    out.type === 'string' &&
    !/\[[^\]]+\]/.test(expression) &&
    !/[A-Za-z_\u4E00-\u9FFF][\w\u4E00-\u9FFF]*\s*\(/u.test(expression)
  ) {
    out.default_value = expression;
  }
  emit('save', out);
  emit('update:open', false);
}

const titleText = computed(() => (props.mode === 'edit' ? '编辑计算字段' : '创建计算字段'));
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="cfd-overlay" role="presentation">
      <div class="cfd-backdrop" aria-hidden="true" @click="close" />
      <div class="cfd" role="dialog" aria-labelledby="cfd-title" @click.stop>
        <header class="cfd__header">
          <h2 id="cfd-title" class="cfd__title">{{ titleText }}</h2>
          <button type="button" class="cfd__close" aria-label="关闭" @click="close">×</button>
        </header>

        <div class="cfd__body">
          <section class="cfd__top">
            <div class="cfd__grid2">
              <label class="cfd__field">
                <span class="cfd__label">字段名称</span>
                <input
                  v-model="draft.name"
                  class="cfd__input"
                  type="text"
                  maxlength="128"
                  placeholder="例如：当月税前加减项"
                />
              </label>
              <label class="cfd__field">
                <span class="cfd__label">数据类型</span>
                <select v-model="draft.type" class="cfd__select" aria-label="数据类型">
                  <option v-for="opt in FORMULA_TYPE_OPTIONS" :key="opt.value" :value="opt.value">
                    {{ opt.label }}
                  </option>
                </select>
              </label>
            </div>

            <div class="cfd__formula-block">
              <div class="cfd__formula-bar">
                <span class="cfd__formula-eq">公式 =</span>
                <div class="cfd__formula-tools">
                  <button
                    type="button"
                    class="cfd__icon-btn"
                    title="复制"
                    aria-label="复制公式"
                    @click="copyExpression"
                  >
                    <svg class="cfd__icon-svg" viewBox="0 0 24 24" aria-hidden="true">
                      <path
                        fill="currentColor"
                        d="M16 1H4c-1.1 0-2 .9-2 2v12h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"
                      />
                    </svg>
                  </button>
                  <button
                    type="button"
                    class="cfd__icon-btn"
                    :class="{ 'cfd__icon-btn--on': remarkExpanded }"
                    title="备注（可选）"
                    aria-label="展开或收起备注"
                    @click="remarkExpanded = !remarkExpanded"
                  >
                    <svg class="cfd__icon-svg" viewBox="0 0 24 24" aria-hidden="true">
                      <path
                        fill="currentColor"
                        d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H5.17L4 17.17V4h16v12zM7 9h10v2H7V9zm0-3h10v2H7V6zm0 6h7v2H7v-2z"
                      />
                    </svg>
                  </button>
                </div>
              </div>
              <FormulaEditor
                ref="editorRef"
                v-model="draft.expression"
                :token-labels="tokenLabels"
              />
              <div v-show="remarkExpanded" class="cfd__remark-inline">
                <span class="cfd__label">备注（可选）</span>
                <input
                  v-model="draft.remark"
                  class="cfd__input"
                  type="text"
                  maxlength="256"
                  placeholder="仅说明用途，不参与计算"
                />
              </div>
            </div>
          </section>

          <section class="cfd__cols">
            <VariablePanel class="cfd__col" :fields="variableFields" @pick="insertFieldToken" />
            <FunctionTree class="cfd__col" @select="onSelectFn" @insert="insertSnippet" />
            <FunctionDoc class="cfd__col" :selected="selectedFn" />
          </section>
        </div>

        <footer class="cfd__footer">
          <button type="button" class="cfd__btn cfd__btn--ghost" @click="close">取消</button>
          <button type="button" class="cfd__btn cfd__btn--primary" @click="confirm">保存</button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.cfd-overlay {
  position: fixed;
  inset: 0;
  z-index: 5030;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px 16px;
  box-sizing: border-box;
}
.cfd-backdrop {
  position: absolute;
  inset: 0;
  background: rgba(15, 23, 42, 0.52);
  backdrop-filter: blur(4px);
}
.cfd {
  position: relative;
  z-index: 1;
  width: 100%;
  max-width: min(1100px, 100%);
  max-height: calc(100vh - 32px);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  background: linear-gradient(180deg, #fafbff 0%, #ffffff 48px);
  border: 1px solid rgba(148, 163, 184, 0.35);
  border-radius: 16px;
  box-shadow:
    0 0 0 1px rgba(255, 255, 255, 0.6) inset,
    0 28px 80px rgba(15, 23, 42, 0.22);
}
.cfd__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 20px;
  border-bottom: 1px solid rgba(226, 232, 240, 0.9);
  flex-shrink: 0;
  background: linear-gradient(180deg, #ffffff, #f8fafc);
}
.cfd__title {
  margin: 0;
  font-size: 18px;
  font-weight: 600;
  letter-spacing: -0.02em;
  color: #0f172a;
}
.cfd__close {
  width: 38px;
  height: 38px;
  border: 1px solid transparent;
  border-radius: 12px;
  background: transparent;
  color: #94a3b8;
  font-size: 22px;
  line-height: 1;
  cursor: pointer;
  transition:
    background 0.15s,
    color 0.15s,
    border-color 0.15s;
}
.cfd__close:hover {
  background: #f1f5f9;
  border-color: #e2e8f0;
  color: #475569;
}
.cfd__body {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding: 18px 20px 20px;
  overflow: hidden;
}
.cfd__top {
  flex-shrink: 0;
}
.cfd__grid2 {
  display: grid;
  grid-template-columns: 1fr minmax(160px, 220px);
  gap: 14px;
  margin-bottom: 16px;
}
.cfd__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}
.cfd__label {
  font-size: 12px;
  font-weight: 600;
  color: #64748b;
  letter-spacing: 0.02em;
}
.cfd__input,
.cfd__select {
  padding: 10px 12px;
  border-radius: 10px;
  border: 1px solid #d1dae4;
  font-size: 13px;
  color: #0f172a;
  background: #fff;
  transition:
    border-color 0.15s,
    box-shadow 0.15s;
}
.cfd__input:hover,
.cfd__select:hover {
  border-color: #c4cedd;
}
.cfd__input:focus,
.cfd__select:focus {
  outline: none;
  border-color: #3b82f6;
  box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.16);
}
.cfd__formula-block {
  margin-top: 2px;
}
.cfd__formula-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
  padding-bottom: 8px;
  border-bottom: 1px solid #ebeef5;
}
.cfd__formula-eq {
  font-size: 14px;
  font-weight: 600;
  color: #303133;
  letter-spacing: 0.02em;
}
.cfd__formula-tools {
  display: flex;
  align-items: center;
  gap: 4px;
}
.cfd__icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  padding: 0;
  border: 1px solid #dcdfe6;
  border-radius: 6px;
  background: #fff;
  color: #606266;
  cursor: pointer;
  transition:
    color 0.15s,
    border-color 0.15s,
    background 0.15s;
}
.cfd__icon-btn:hover {
  color: #409eff;
  border-color: #c6e2ff;
  background: #ecf5ff;
}
.cfd__icon-btn--on {
  color: #409eff;
  border-color: #b3d8ff;
  background: #ecf5ff;
}
.cfd__icon-svg {
  width: 18px;
  height: 18px;
}
.cfd__remark-inline {
  margin-top: 12px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.cfd__cols {
  flex: 1;
  min-height: min(420px, 46vh);
  display: grid;
  grid-template-columns: minmax(200px, 1fr) minmax(200px, 0.95fr) minmax(240px, 1.12fr);
  gap: 14px;
  align-items: stretch;
  min-width: 0;
}
.cfd__col {
  min-height: 0;
  height: 100%;
  display: flex;
  flex-direction: column;
}
@media (max-width: 900px) {
  .cfd__body {
    overflow-y: auto;
  }
  .cfd__cols {
    grid-template-columns: 1fr;
    min-height: 0;
    flex: none;
  }
  .cfd__col {
    min-height: 220px;
    max-height: 320px;
  }
}
.cfd__footer {
  display: flex;
  justify-content: flex-end;
  gap: 12px;
  padding: 14px 20px 16px;
  border-top: 1px solid rgba(226, 232, 240, 0.95);
  flex-shrink: 0;
  background: linear-gradient(180deg, #f8fafc, #ffffff);
  box-shadow: 0 -8px 24px rgba(15, 23, 42, 0.04);
}
.cfd__btn {
  padding: 9px 20px;
  border-radius: 10px;
  font-size: 13px;
  font-weight: 500;
  cursor: pointer;
  border: 1px solid #d1d9e6;
  background: #fff;
  color: #475569;
  transition:
    background 0.15s,
    border-color 0.15s;
}
.cfd__btn--primary {
  background: linear-gradient(180deg, #3b82f6, #2563eb);
  border-color: #1d4ed8;
  color: #fff;
  box-shadow: 0 1px 2px rgba(37, 99, 235, 0.25);
}
.cfd__btn--primary:hover {
  background: linear-gradient(180deg, #2563eb, #1d4ed8);
}
.cfd__btn--ghost:hover {
  background: #f8fafc;
  border-color: #cbd5e1;
}
</style>
