<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  type FormulaFunctionDef,
  describeUnsupportedDataFactoryFunctions,
} from '../../../constants/formulaFunctionCatalog';
import type { MultiJoinAggFunc, MultiJoinMeasure } from '../../../utils/multiJoinNodeConfig';
import { MULTI_JOIN_FUNCS, measureFromDialogDraft } from '../../../utils/multiJoinNodeConfig';
import FormulaEditor from '../../designer/formula/FormulaEditor.vue';
import FunctionTree from '../../designer/formula/FunctionTree.vue';
import FunctionDoc from '../../designer/formula/FunctionDoc.vue';
import type { MultiJoinSourceRow } from './MultiJoinConfigPanel.vue';

export type MultiJoinMeasureDialogLabels = {
  createTitle: string;
  editTitle: string;
  name: string;
  namePh: string;
  formula: string;
  copy: string;
  close: string;
  cancel: string;
  save: string;
  needNameExpr: string;
  aggVars: string;
  measures: string;
  search: string;
  emptyFields: string;
  emptyMeasures: string;
  aggSum: string;
  aggCount: string;
  aggMax: string;
  aggMin: string;
};

const props = defineProps<{
  open: boolean;
  mode: 'create' | 'edit';
  initial: MultiJoinMeasure | null;
  sources: MultiJoinSourceRow[];
  priorMeasures: MultiJoinMeasure[];
  sourceNames: string[];
  initialExpression: string;
  labels: MultiJoinMeasureDialogLabels;
}>();

const emit = defineEmits<{
  'update:open': [v: boolean];
  save: [v: MultiJoinMeasure];
}>();

const draft = ref({ name: '', expression: '' });
const editorRef = ref<InstanceType<typeof FormulaEditor> | null>(null);
const selectedFn = ref<FormulaFunctionDef | null>(null);
const selectedAgg = ref<MultiJoinAggFunc>('sum');
const searchQ = ref('');

const titleText = computed(() =>
  props.mode === 'edit' ? props.labels.editTitle : props.labels.createTitle,
);

const aggOptions = computed(() =>
  MULTI_JOIN_FUNCS.map((fn) => ({
    value: fn,
    label:
      fn === 'sum'
        ? props.labels.aggSum
        : fn === 'count'
          ? props.labels.aggCount
          : fn === 'max'
            ? props.labels.aggMax
            : props.labels.aggMin,
  })),
);

const filteredSources = computed(() => {
  const q = searchQ.value.trim().toLowerCase();
  return props.sources.map((src) => ({
    ...src,
    columns: q
      ? src.columns.filter((c) => {
          const label = (src.columnLabels?.[c] ?? c).toLowerCase();
          return (
            c.toLowerCase().includes(q) || label.includes(q) || src.name.toLowerCase().includes(q)
          );
        })
      : src.columns,
  }));
});

function columnLabel(src: { columnLabels?: Record<string, string> }, col: string): string {
  const hit = src.columnLabels?.[col];
  return typeof hit === 'string' && hit.trim() !== '' ? hit.trim() : col;
}

const filteredPrior = computed(() => {
  const q = searchQ.value.trim().toLowerCase();
  const list = props.priorMeasures.filter((m) => String(m.output_field ?? '').trim() !== '');
  if (!q) return list;
  return list.filter((m) => m.output_field.toLowerCase().includes(q));
});

watch(
  () => [props.open, props.mode, props.initial, props.initialExpression] as const,
  ([open]) => {
    if (!open) return;
    if (props.mode === 'edit' && props.initial) {
      draft.value = {
        name: props.initial.output_field,
        expression: props.initialExpression || props.initial.expression || '',
      };
    } else {
      draft.value = { name: '', expression: '' };
    }
    selectedFn.value = null;
    selectedAgg.value = 'sum';
    searchQ.value = '';
  },
);

function insertSnippet(sn: string): void {
  editorRef.value?.insert(sn);
}

function insertAggField(table: string, field: string): void {
  const agg = selectedAgg.value.toUpperCase();
  insertSnippet(`[${agg}(${table}.${field})]`);
}

function insertMeasure(name: string): void {
  insertSnippet(`[${name}]`);
}

function onSelectFn(fn: FormulaFunctionDef): void {
  selectedFn.value = fn;
}

async function copyExpression(): Promise<void> {
  const t = draft.value.expression;
  try {
    await navigator.clipboard.writeText(t);
  } catch {
    await ElMessageBox.prompt(props.labels.copy, '复制公式', {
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
    ElMessage.warning(props.labels.needNameExpr);
    return;
  }
  // jdy2-g6: 后端算不了的函数不让存，免得结果静默变 0
  const unsupported = describeUnsupportedDataFactoryFunctions(expression);
  if (unsupported) {
    ElMessage.error(unsupported);
    return;
  }
  const existingId = props.mode === 'edit' ? props.initial?.id : undefined;
  emit('save', measureFromDialogDraft(name, expression, props.sourceNames, existingId));
  emit('update:open', false);
}
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="mjd-overlay" role="presentation">
      <div class="mjd-backdrop" aria-hidden="true" @click="close" />
      <div class="mjd" role="dialog" aria-labelledby="mjd-title" @click.stop>
        <header class="mjd__header">
          <h2 id="mjd-title" class="mjd__title">{{ titleText }}</h2>
          <button type="button" class="mjd__close" :aria-label="labels.close" @click="close">
            x
          </button>
        </header>

        <div class="mjd__body">
          <section class="mjd__top">
            <label class="mjd__field">
              <span class="mjd__label">{{ labels.name }}</span>
              <input
                v-model="draft.name"
                class="mjd__input"
                type="text"
                maxlength="128"
                :placeholder="labels.namePh"
              />
            </label>
            <div class="mjd__formula-block">
              <div class="mjd__formula-bar">
                <span class="mjd__formula-eq">{{ labels.formula }}</span>
                <button
                  type="button"
                  class="mjd__icon-btn"
                  :title="labels.copy"
                  :aria-label="labels.copy"
                  @click="copyExpression"
                >
                  <svg class="mjd__icon-svg" viewBox="0 0 24 24" aria-hidden="true">
                    <path
                      fill="currentColor"
                      d="M16 1H4c-1.1 0-2 .9-2 2v12h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"
                    />
                  </svg>
                </button>
              </div>
              <FormulaEditor ref="editorRef" v-model="draft.expression" />
            </div>
          </section>

          <section class="mjd__cols">
            <div class="mjd__col mjd-vars">
              <div class="mjd-vars__head">{{ labels.aggVars }}</div>
              <div class="mjd-vars__agg">
                <select v-model="selectedAgg" class="mjd-vars__select">
                  <option v-for="opt in aggOptions" :key="opt.value" :value="opt.value">
                    {{ opt.label }}
                  </option>
                </select>
                <input
                  v-model="searchQ"
                  type="search"
                  class="mjd-vars__search"
                  :placeholder="labels.search"
                  autocomplete="off"
                />
              </div>
              <div class="mjd-vars__scroll">
                <div v-for="src in filteredSources" :key="src.name" class="mjd-vars__group">
                  <div class="mjd-vars__group-title">{{ src.name }}</div>
                  <ul class="mjd-vars__list">
                    <li v-if="src.columns.length === 0" class="mjd-vars__empty">
                      {{ labels.emptyFields }}
                    </li>
                    <li v-for="col in src.columns" :key="src.name + '.' + col">
                      <button
                        type="button"
                        class="mjd-vars__btn"
                        @mousedown.prevent
                        @click="insertAggField(src.name, col)"
                      >
                        {{ columnLabel(src, col) }}
                      </button>
                    </li>
                  </ul>
                </div>
                <div class="mjd-vars__group">
                  <div class="mjd-vars__group-title">{{ labels.measures }}</div>
                  <ul class="mjd-vars__list">
                    <li v-if="filteredPrior.length === 0" class="mjd-vars__empty">
                      {{ labels.emptyMeasures }}
                    </li>
                    <li v-for="m in filteredPrior" :key="m.id">
                      <button
                        type="button"
                        class="mjd-vars__btn"
                        @mousedown.prevent
                        @click="insertMeasure(m.output_field)"
                      >
                        {{ m.output_field }}
                      </button>
                    </li>
                  </ul>
                </div>
              </div>
            </div>
            <FunctionTree class="mjd__col" @select="onSelectFn" @insert="insertSnippet" />
            <FunctionDoc class="mjd__col" :selected="selectedFn" />
          </section>
        </div>

        <footer class="mjd__footer">
          <button type="button" class="mjd__btn" @click="close">{{ labels.cancel }}</button>
          <button type="button" class="mjd__btn mjd__btn--primary" @click="confirm">
            {{ labels.save }}
          </button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.mjd-overlay {
  position: fixed;
  inset: 0;
  z-index: 5030;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px 16px;
  box-sizing: border-box;
}
.mjd-backdrop {
  position: absolute;
  inset: 0;
  background: rgba(15, 23, 42, 0.52);
}
.mjd {
  position: relative;
  z-index: 1;
  width: 100%;
  max-width: min(1100px, 100%);
  max-height: calc(100vh - 32px);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  background: #fff;
  border: 1px solid rgba(148, 163, 184, 0.35);
  border-radius: 16px;
  box-shadow: 0 28px 80px rgba(15, 23, 42, 0.22);
}
.mjd__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 20px;
  border-bottom: 1px solid #e2e8f0;
  flex-shrink: 0;
}
.mjd__title {
  margin: 0;
  font-size: 18px;
  font-weight: 600;
  color: #0f172a;
}
.mjd__close {
  width: 38px;
  height: 38px;
  border: 0;
  border-radius: 12px;
  background: transparent;
  color: #94a3b8;
  font-size: 20px;
  cursor: pointer;
}
.mjd__close:hover {
  background: #f1f5f9;
  color: #475569;
}
.mjd__body {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding: 18px 20px 20px;
  overflow: hidden;
}
.mjd__top {
  flex-shrink: 0;
}
.mjd__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  margin-bottom: 12px;
}
.mjd__label {
  font-size: 12px;
  font-weight: 600;
  color: #64748b;
}
.mjd__input {
  padding: 10px 12px;
  border-radius: 10px;
  border: 1px solid #d1dae4;
  font-size: 13px;
  color: #0f172a;
}
.mjd__input:focus {
  outline: none;
  border-color: #3b82f6;
  box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.16);
}
.mjd__formula-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}
.mjd__formula-eq {
  font-size: 14px;
  font-weight: 600;
  color: #303133;
}
.mjd__icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border: 1px solid #dcdfe6;
  border-radius: 6px;
  background: #fff;
  color: #606266;
  cursor: pointer;
}
.mjd__icon-svg {
  width: 18px;
  height: 18px;
}
.mjd__cols {
  flex: 1;
  min-height: min(420px, 46vh);
  display: grid;
  grid-template-columns: minmax(200px, 1fr) minmax(200px, 0.95fr) minmax(240px, 1.12fr);
  gap: 14px;
  min-width: 0;
}
.mjd__col {
  min-height: 0;
  height: 100%;
  display: flex;
  flex-direction: column;
}
.mjd-vars {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #fff;
  overflow: hidden;
}
.mjd-vars__head {
  padding: 11px 14px;
  font-size: 12px;
  font-weight: 600;
  color: #334155;
  border-bottom: 1px solid #eef2f7;
  flex-shrink: 0;
}
.mjd-vars__agg {
  display: flex;
  gap: 6px;
  padding: 8px 10px;
  flex-shrink: 0;
}
.mjd-vars__select,
.mjd-vars__search {
  height: 30px;
  border: 1px solid #d1dae4;
  border-radius: 8px;
  font-size: 12px;
  padding: 0 8px;
}
.mjd-vars__select {
  flex: 0 0 88px;
}
.mjd-vars__search {
  flex: 1;
  min-width: 0;
}
.mjd-vars__scroll {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 0 8px 10px;
}
.mjd-vars__group {
  margin-bottom: 10px;
}
.mjd-vars__group-title {
  font-size: 11px;
  font-weight: 600;
  color: #64748b;
  padding: 6px 4px 4px;
}
.mjd-vars__list {
  list-style: none;
  margin: 0;
  padding: 0;
}
.mjd-vars__btn {
  width: 100%;
  text-align: left;
  border: 0;
  border-radius: 8px;
  background: #f8fafc;
  padding: 7px 10px;
  margin-bottom: 4px;
  font-size: 12px;
  color: #1e293b;
  cursor: pointer;
}
.mjd-vars__btn:hover {
  background: #eff6ff;
  color: #1d4ed8;
}
.mjd-vars__empty {
  padding: 8px 6px;
  font-size: 12px;
  color: #94a3b8;
}
.mjd__footer {
  display: flex;
  justify-content: flex-end;
  gap: 12px;
  padding: 14px 20px 16px;
  border-top: 1px solid #e2e8f0;
  flex-shrink: 0;
}
.mjd__btn {
  padding: 9px 20px;
  border-radius: 10px;
  font-size: 13px;
  cursor: pointer;
  border: 1px solid #d1d9e6;
  background: #fff;
  color: #475569;
}
.mjd__btn--primary {
  background: #2563eb;
  border-color: #1d4ed8;
  color: #fff;
}
</style>
