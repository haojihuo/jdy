<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import FieldTypeBadge from '../../common/FieldTypeBadge.vue';
import type {
  CleanFormulaField,
  CleanNodeConfig,
  CleanSelectedField,
} from '../../../types/cleanNode';
import { CLEAN_FIELD_TYPE_OPTIONS } from '../../../types/cleanNode';
import { type PreviewColumnLabels, displayColumnLabel } from '../../../utils/previewShape';
import {
  type CleanTableItem,
  listCleanTableItems,
  nextCleanSortOrder,
  rewriteCleanSortOrders,
} from '../../../utils/cleanNodePreview';
import CleanFormulaFieldDialog from '../formula/CleanFormulaFieldDialog.vue';
import FilterDialog from './FilterDialog.vue';
import type { FilterFieldOption } from './FilterCondition.vue';

const props = defineProps<{
  modelValue: CleanNodeConfig;
  /** 上游预览列名（用于清洗字段表原列展示等） */
  upstreamColumns: string[];
  /** 上游列 key → 展示名；带子表时 origin 列显示中文 */
  upstreamLabels?: PreviewColumnLabels;
  /** 当前画布节点 id，用于公式弹窗拉取上游输出 schema */
  canvasNodeId: string;
  /** 画布校验错误（右上角图标点击展开，避免遮挡公式行操作按钮） */
  validationMessages?: string[];
  /** clean=清洗（含筛选）；field=列设置（无行筛选，支持排名/累加） */
  variant?: 'clean' | 'field';
}>();

const variant = computed(() => props.variant ?? 'clean');
const isFieldVariant = computed(() => variant.value === 'field');

const emit = defineEmits<{
  'update:modelValue': [v: CleanNodeConfig];
}>();

const fieldSearch = ref('');
const showFormulaDialog = ref(false);
const formulaDialogMode = ref<'create' | 'edit'>('create');
const formulaEditIndex = ref<number | null>(null);
const formulaInitial = ref<CleanFormulaField | null>(null);
const showFilterModal = ref(false);
/** 校验错误气泡：默认收起，仅显示右上角警示图标 */
const validationFabOpen = ref(false);

watch(
  () => props.validationMessages,
  () => {
    validationFabOpen.value = false;
  },
  { deep: true },
);

function openCreateFormula(): void {
  showFilterModal.value = false;
  formulaDialogMode.value = 'create';
  formulaEditIndex.value = null;
  formulaInitial.value = null;
  showFormulaDialog.value = true;
}

function openEditFormula(i: number): void {
  showFilterModal.value = false;
  const row = props.modelValue.formula_fields[i];
  if (!row) return;
  formulaDialogMode.value = 'edit';
  formulaEditIndex.value = i;
  formulaInitial.value = { ...row };
  showFormulaDialog.value = true;
}

function onFormulaSaved(row: CleanFormulaField): void {
  if (formulaEditIndex.value !== null) {
    const next = [...props.modelValue.formula_fields];
    const prev = next[formulaEditIndex.value];
    next[formulaEditIndex.value] = {
      ...row,
      sort_order: prev?.sort_order ?? nextCleanSortOrder(props.modelValue),
    };
    emitPatch({ formula_fields: next });
  } else {
    emitPatch({
      formula_fields: [
        ...props.modelValue.formula_fields,
        { ...row, sort_order: nextCleanSortOrder(props.modelValue) },
      ],
    });
  }
  formulaEditIndex.value = null;
  formulaInitial.value = null;
}

function openFilterModal(): void {
  showFormulaDialog.value = false;
  showFilterModal.value = true;
}

const filterFieldOptions = computed<FilterFieldOption[]>(() => {
  const rows = props.modelValue.selected_fields.filter((r) => r.enabled);
  if (rows.length > 0) {
    return rows.map((r) => {
      const value = (r.source_column || r.field_code || r.name).trim() || r.name;
      const src = String(r.source_column || r.field_code || r.name).trim();
      const renamed = r.name !== src && r.name !== String(r.field_code ?? '').trim();
      return {
        value,
        label: renamed ? r.name : displayColumnLabel(src, props.upstreamLabels) || r.name,
      };
    });
  }
  return props.upstreamColumns.map((c) => ({
    value: c,
    label: displayColumnLabel(c, props.upstreamLabels),
  }));
});

function emitPatch(patch: Partial<CleanNodeConfig>): void {
  emit('update:modelValue', {
    selected_fields: patch.selected_fields ?? props.modelValue.selected_fields,
    formula_fields: patch.formula_fields ?? props.modelValue.formula_fields,
    filters: patch.filters ?? props.modelValue.filters,
  });
}

const filteredFields = computed(() => {
  const q = fieldSearch.value.trim().toLowerCase();
  const rows = props.modelValue.selected_fields;
  if (!q) return rows;
  return rows.filter((r) => {
    const origin = displayColumnLabel(r.source_column, props.upstreamLabels);
    return (
      r.name.toLowerCase().includes(q) ||
      r.field_code.toLowerCase().includes(q) ||
      r.source_column.toLowerCase().includes(q) ||
      origin.toLowerCase().includes(q)
    );
  });
});

const unifiedRows = computed(() => {
  const items = listCleanTableItems(props.modelValue);
  const q = fieldSearch.value.trim().toLowerCase();
  if (!q) return items;
  return items.filter((it) => {
    if (it.kind === 'source') {
      const r = it.field;
      const origin = displayColumnLabel(r.source_column, props.upstreamLabels);
      return (
        r.name.toLowerCase().includes(q) ||
        r.field_code.toLowerCase().includes(q) ||
        r.source_column.toLowerCase().includes(q) ||
        origin.toLowerCase().includes(q)
      );
    }
    const f = it.field;
    return (
      f.name.toLowerCase().includes(q) ||
      (f.expression ?? '').toLowerCase().includes(q) ||
      (f.source_field ?? '').toLowerCase().includes(q)
    );
  });
});

const canDragRows = computed(() => isFieldVariant.value && fieldSearch.value.trim() === '');
const dragFrom = ref(-1);
const dragOver = ref(-1);

const allEnabled = computed({
  get() {
    const rows = props.modelValue.selected_fields;
    if (rows.length === 0) return false;
    return rows.every((r) => r.enabled);
  },
  set(on: boolean) {
    emitPatch({
      selected_fields: props.modelValue.selected_fields.map((r) => ({ ...r, enabled: on })),
    });
  },
});

function toggleRow(i: number, enabled: boolean): void {
  const rows = [...props.modelValue.selected_fields];
  const idx = props.modelValue.selected_fields.indexOf(filteredFields.value[i]!);
  if (idx < 0) return;
  rows[idx] = { ...rows[idx]!, enabled };
  emitPatch({ selected_fields: rows });
}

function updateRow(idxInFiltered: number, patch: Partial<CleanSelectedField>): void {
  const rows = [...props.modelValue.selected_fields];
  const target = filteredFields.value[idxInFiltered];
  const idx = target ? rows.indexOf(target) : -1;
  if (idx < 0) return;
  rows[idx] = { ...rows[idx]!, ...patch };
  emitPatch({ selected_fields: rows });
}

function toggleSource(sourceIndex: number, enabled: boolean): void {
  const rows = [...props.modelValue.selected_fields];
  if (!rows[sourceIndex]) return;
  rows[sourceIndex] = { ...rows[sourceIndex]!, enabled };
  emitPatch({ selected_fields: rows });
}

function updateSource(sourceIndex: number, patch: Partial<CleanSelectedField>): void {
  const rows = [...props.modelValue.selected_fields];
  if (!rows[sourceIndex]) return;
  rows[sourceIndex] = { ...rows[sourceIndex]!, ...patch };
  emitPatch({ selected_fields: rows });
}

function removeFormula(i: number): void {
  const next = props.modelValue.formula_fields.filter((_, j) => j !== i);
  emitPatch({ formula_fields: next });
}

function formulaKindLabel(f: CleanFormulaField): string {
  const k = f.calc_kind ?? 'formula';
  if (k === 'rank') return '排名';
  if (k === 'cumulative') return '累加汇总';
  return '公式';
}

function formulaOriginText(f: CleanFormulaField): string {
  const k = f.calc_kind ?? 'formula';
  if (k !== 'formula') return (f.source_field || f.expression || '').trim() || '计算字段';
  return (f.expression || '').trim() || '计算字段';
}

function rowKey(it: CleanTableItem): string {
  if (it.kind === 'source')
    return `s_${it.sourceIndex}_${it.field.field_code}_${it.field.source_column}`;
  return `f_${it.formulaIndex}_${it.field.name}`;
}

function onRowDragStart(index: number, ev: DragEvent): void {
  if (!canDragRows.value) {
    ev.preventDefault();
    return;
  }
  dragFrom.value = index;
  ev.dataTransfer?.setData('text/plain', String(index));
  if (ev.dataTransfer) ev.dataTransfer.effectAllowed = 'move';
}

function onRowDragOver(index: number, ev: DragEvent): void {
  if (!canDragRows.value) return;
  ev.preventDefault();
  dragOver.value = index;
}

function onRowDrop(index: number, ev: DragEvent): void {
  ev.preventDefault();
  const from = dragFrom.value;
  dragFrom.value = -1;
  dragOver.value = -1;
  if (!canDragRows.value || from < 0 || from === index) return;
  const items = [...listCleanTableItems(props.modelValue)];
  const [moved] = items.splice(from, 1);
  if (!moved) return;
  items.splice(index, 0, moved);
  emitPatch(rewriteCleanSortOrders(items));
}

function onRowDragEnd(): void {
  dragFrom.value = -1;
  dragOver.value = -1;
}

defineExpose({
  openFilterDialog: openFilterModal,
  /** 打开「创建计算字段」弹窗（可由外部调用） */
  openFormulaFieldDialog: openCreateFormula,
});
</script>

<template>
  <div class="clean-config">
    <!-- 校验错误：右上角图标 + 点击展开，不占用公式列表底部空间 -->
    <div v-if="(validationMessages?.length ?? 0) > 0" class="clean-val-fab">
      <button
        type="button"
        class="clean-val-fab__btn"
        :aria-expanded="validationFabOpen"
        aria-label="查看校验错误"
        title="校验错误"
        @click="validationFabOpen = !validationFabOpen"
      >
        <span class="clean-val-fab__glyph" aria-hidden="true">!</span>
        <span class="clean-val-fab__badge">{{ (validationMessages ?? []).length }}</span>
      </button>
      <div
        v-show="validationFabOpen"
        class="clean-val-fab__panel"
        role="region"
        aria-label="错误详情"
      >
        <ul class="clean-val-fab__list">
          <li v-for="(msg, idx) in validationMessages ?? []" :key="idx" class="clean-val-fab__item">
            <span class="clean-val-fab__icon" aria-hidden="true">!</span>
            <span>{{ msg }}</span>
          </li>
        </ul>
      </div>
    </div>
    <div class="clean-toolbar">
      <button type="button" class="clean-toolbar__btn" @click="openCreateFormula">
        {{ isFieldVariant ? '添加计算字段' : '创建公式字段' }}
      </button>
      <button
        v-if="!isFieldVariant"
        type="button"
        class="clean-toolbar__btn"
        @click="openFilterModal"
      >
        筛选
      </button>
      <input
        v-model="fieldSearch"
        type="search"
        class="clean-toolbar__search"
        placeholder="搜索字段…"
        autocomplete="off"
      />
    </div>

    <CleanFormulaFieldDialog
      :open="showFormulaDialog"
      :node-id="canvasNodeId"
      :mode="formulaDialogMode"
      :initial="formulaInitial"
      :formula-fields="modelValue.formula_fields"
      :editing-formula-index="formulaEditIndex"
      @update:open="(v) => (showFormulaDialog = v)"
      @save="onFormulaSaved"
    />

    <FilterDialog
      :open="showFilterModal"
      :filters="modelValue.filters"
      :field-options="filterFieldOptions"
      @update:open="(v) => (showFilterModal = v)"
      @save="(f) => emitPatch({ filters: f })"
    />

    <div class="clean-table-wrap">
      <table class="clean-table">
        <thead>
          <tr>
            <th v-if="isFieldVariant" class="clean-table__grip"></th>
            <th class="clean-table__check">
              <input v-model="allEnabled" type="checkbox" title="全选启用" />
            </th>
            <th>类型</th>
            <th>字段名称</th>
            <th>原字段名称</th>
            <th v-if="isFieldVariant" class="clean-table__ops"></th>
          </tr>
        </thead>
        <tbody v-if="!isFieldVariant">
          <tr v-if="filteredFields.length === 0">
            <td colspan="4" class="clean-table__empty">
              暂无字段。请确认上游节点已连接且预览数据已加载。
            </td>
          </tr>
          <tr v-for="(row, i) in filteredFields" :key="row.field_code + '_' + row.source_column">
            <td class="clean-table__check">
              <input
                :checked="row.enabled"
                type="checkbox"
                @change="toggleRow(i, ($event.target as HTMLInputElement).checked)"
              />
            </td>
            <td>
              <select
                class="clean-select clean-select--type"
                :value="row.type"
                @change="updateRow(i, { type: ($event.target as HTMLSelectElement).value })"
              >
                <option v-for="opt in CLEAN_FIELD_TYPE_OPTIONS" :key="opt.value" :value="opt.value">
                  {{ opt.label }}
                </option>
              </select>
            </td>
            <td>
              <input
                class="clean-input"
                :value="row.name"
                maxlength="128"
                @input="updateRow(i, { name: ($event.target as HTMLInputElement).value })"
              />
            </td>
            <td>
              <span class="clean-origin" :title="row.source_column">
                {{ displayColumnLabel(row.source_column, upstreamLabels) }}
              </span>
            </td>
          </tr>
        </tbody>
        <tbody v-else>
          <tr v-if="unifiedRows.length === 0">
            <td colspan="6" class="clean-table__empty">
              暂无字段。请确认上游节点已连接且预览数据已加载。
            </td>
          </tr>
          <tr
            v-for="(it, i) in unifiedRows"
            :key="rowKey(it)"
            class="clean-table__row"
            :class="{
              'clean-table__row--dragging': dragFrom === i,
              'clean-table__row--over': dragOver === i && dragFrom !== i,
            }"
            @dragover="onRowDragOver(i, $event)"
            @drop="onRowDrop(i, $event)"
            @dragend="onRowDragEnd"
          >
            <td class="clean-table__grip">
              <span
                class="clean-grip"
                :class="{ 'clean-grip--off': !canDragRows }"
                title="拖拽排序"
                :draggable="canDragRows"
                @dragstart.stop="onRowDragStart(i, $event)"
              >
                ☰
              </span>
            </td>
            <td class="clean-table__check">
              <input
                v-if="it.kind === 'source'"
                :checked="it.field.enabled"
                type="checkbox"
                @change="toggleSource(it.sourceIndex, ($event.target as HTMLInputElement).checked)"
              />
              <span v-else class="clean-na">—</span>
            </td>
            <td>
              <select
                v-if="it.kind === 'source'"
                class="clean-select clean-select--type"
                :value="it.field.type"
                @change="
                  updateSource(it.sourceIndex, { type: ($event.target as HTMLSelectElement).value })
                "
              >
                <option v-for="opt in CLEAN_FIELD_TYPE_OPTIONS" :key="opt.value" :value="opt.value">
                  {{ opt.label }}
                </option>
              </select>
              <span v-else class="clean-formula-item__kind">{{ formulaKindLabel(it.field) }}</span>
            </td>
            <td>
              <input
                v-if="it.kind === 'source'"
                class="clean-input"
                :value="it.field.name"
                maxlength="128"
                @input="
                  updateSource(it.sourceIndex, { name: ($event.target as HTMLInputElement).value })
                "
              />
              <span v-else class="clean-formula-item__name">{{ it.field.name }}</span>
            </td>
            <td>
              <span
                v-if="it.kind === 'source'"
                class="clean-origin"
                :title="it.field.source_column"
              >
                {{ displayColumnLabel(it.field.source_column, upstreamLabels) }}
              </span>
              <code v-else class="clean-formula-item__expr" :title="formulaOriginText(it.field)">
                {{ formulaOriginText(it.field) }}
              </code>
            </td>
            <td class="clean-table__ops">
              <template v-if="it.kind === 'formula'">
                <button
                  type="button"
                  class="clean-toolbar__btn clean-toolbar__btn--ghost"
                  title="编辑"
                  @click="openEditFormula(it.formulaIndex)"
                >
                  编辑
                </button>
                <button
                  type="button"
                  class="clean-icon-btn"
                  title="删除"
                  @click="removeFormula(it.formulaIndex)"
                >
                  ×
                </button>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <section
      v-if="!isFieldVariant && modelValue.formula_fields.length > 0"
      class="clean-formula-list"
    >
      <p class="clean-panel__title">已添加的公式字段</p>
      <ul>
        <li
          v-for="(f, i) in modelValue.formula_fields"
          :key="f.name + '_' + i"
          class="clean-formula-item"
        >
          <span v-if="isFieldVariant" class="clean-formula-item__kind">
            {{ formulaKindLabel(f) }}
          </span>
          <FieldTypeBadge :field-type="f.type" />
          <span class="clean-formula-item__name">{{ f.name }}</span>
          <code class="clean-formula-item__expr">
            <template v-if="(f.calc_kind ?? 'formula') !== 'formula'">
              {{ f.source_field || f.expression }}
            </template>
            <template v-else>{{ f.expression }}</template>
          </code>
          <button
            type="button"
            class="clean-toolbar__btn clean-toolbar__btn--ghost"
            title="编辑"
            @click="openEditFormula(i)"
          >
            编辑
          </button>
          <button type="button" class="clean-icon-btn" title="删除" @click="removeFormula(i)">
            ×
          </button>
        </li>
      </ul>
    </section>
  </div>
</template>

<style scoped>
.clean-config {
  display: flex;
  flex-direction: column;
  gap: 12px;
  font-size: 13px;
  color: #334155;
  position: relative;
}

/** 清洗配置：画布校验错误，右上角图标 + 下拉详情 */
.clean-val-fab {
  position: absolute;
  top: 0;
  right: 0;
  z-index: 4;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6px;
  pointer-events: none;
}

.clean-val-fab > * {
  pointer-events: auto;
}

.clean-val-fab__btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  min-width: 28px;
  height: 28px;
  padding: 0 8px;
  border-radius: 999px;
  border: 1px solid #fecaca;
  background: #fff1f2;
  color: #b91c1c;
  cursor: pointer;
  box-shadow: 0 1px 3px rgba(220, 38, 38, 0.12);
}

.clean-val-fab__btn:hover {
  background: #ffe4e6;
  border-color: #f87171;
}

.clean-val-fab__glyph {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  border-radius: 999px;
  border: 1px solid #f87171;
  font-size: 11px;
  font-weight: 800;
  line-height: 1;
}

.clean-val-fab__badge {
  font-size: 11px;
  font-weight: 700;
}

.clean-val-fab__panel {
  min-width: 220px;
  max-width: min(320px, 92vw);
  border: 1px solid #fecaca;
  border-radius: 8px;
  background: #fff7f7;
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12);
}

.clean-val-fab__list {
  margin: 0;
  padding: 8px 10px 10px;
  list-style: none;
}

.clean-val-fab__item {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  font-size: 12px;
  color: #991b1b;
  line-height: 1.45;
}

.clean-val-fab__item + .clean-val-fab__item {
  margin-top: 6px;
}

.clean-config:has(.clean-val-fab) {
  padding-top: 32px;
}

.clean-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.clean-toolbar__btn {
  padding: 6px 12px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #fff;
  cursor: pointer;
  color: #0f172a;
  font-size: 13px;
}

.clean-toolbar__btn:hover {
  border-color: #94a3b8;
  background: #f8fafc;
}

.clean-toolbar__btn--ghost {
  border-style: dashed;
}

.clean-toolbar__search {
  flex: 1;
  min-width: 140px;
  padding: 6px 10px;
  border-radius: 8px;
  border: 1px solid #e2e8f0;
  font-size: 13px;
}

.clean-panel {
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 12px;
  background: #f8fafc;
}

.clean-modal-overlay {
  position: fixed;
  inset: 0;
  z-index: 5020;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
  box-sizing: border-box;
}

.clean-modal-backdrop {
  position: absolute;
  inset: 0;
  background: rgba(15, 23, 42, 0.45);
}

.clean-modal {
  position: relative;
  z-index: 1;
  width: 100%;
  max-width: 560px;
  max-height: min(90vh, 720px);
  overflow: auto;
  background: #fff;
  border-radius: 12px;
  box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.22);
  border: 1px solid #e2e8f0;
}

.clean-modal--wide {
  max-width: min(720px, 100%);
}

.clean-modal__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 16px 12px;
  border-bottom: 1px solid #e2e8f0;
  position: sticky;
  top: 0;
  background: #fff;
  z-index: 2;
}

.clean-modal__title {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  color: #0f172a;
}

.clean-modal__close {
  flex-shrink: 0;
  width: 36px;
  height: 36px;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: #64748b;
  font-size: 22px;
  line-height: 1;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
}

.clean-modal__close:hover {
  background: #f1f5f9;
  color: #0f172a;
}

.clean-modal__body {
  padding: 14px 16px 16px;
}

.clean-panel__hint--modal {
  margin-top: 0;
}

.clean-filter-head--modal {
  margin-bottom: 10px;
}

.clean-panel__actions--modal-footer {
  margin-top: 16px;
  padding-top: 12px;
  border-top: 1px solid #f1f5f9;
  justify-content: flex-end;
}

.clean-panel__title {
  margin: 0 0 8px;
  font-size: 14px;
  font-weight: 600;
  color: #0f172a;
}

.clean-panel__hint {
  margin: 0 0 10px;
  font-size: 12px;
  color: #64748b;
  line-height: 1.5;
}

.clean-panel__hint code {
  font-size: 11px;
  background: #fff;
  padding: 1px 4px;
  border-radius: 4px;
  border: 1px solid #e2e8f0;
}

.clean-formula-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  margin-bottom: 10px;
}

.clean-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.clean-field--block {
  margin-bottom: 8px;
}

.clean-field__label {
  font-size: 11px;
  font-weight: 500;
  color: #64748b;
}

.clean-input,
.clean-select,
.clean-textarea {
  width: 100%;
  box-sizing: border-box;
  padding: 7px 10px;
  border-radius: 8px;
  border: 1px solid #e2e8f0;
  font-size: 13px;
  background: #fff;
  color: #1e293b;
}

.clean-textarea {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12px;
  resize: vertical;
}

.clean-select--narrow {
  width: auto;
  min-width: 88px;
}

.clean-select--type {
  min-width: 100px;
}

.clean-chips {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-bottom: 8px;
}

.clean-chips__label {
  font-size: 11px;
  color: #64748b;
  width: 100%;
}

.clean-chip {
  font-size: 11px;
  padding: 4px 8px;
  border-radius: 6px;
  border: 1px solid #cbd5e1;
  background: #fff;
  cursor: pointer;
  color: #475569;
  max-width: 100%;
  text-align: left;
}

.clean-chip:hover {
  border-color: #1677ff;
  color: #1677ff;
}

.clean-chip--field {
  border-style: dashed;
}

.clean-panel__actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  margin-top: 8px;
}

.clean-btn {
  padding: 6px 14px;
  border-radius: 8px;
  font-size: 13px;
  cursor: pointer;
  border: 1px solid #cbd5e1;
  background: #fff;
}

.clean-btn--primary {
  background: #1677ff;
  border-color: #1677ff;
  color: #fff;
}

.clean-btn--primary:hover {
  background: #0958d9;
}

.clean-btn--ghost:hover {
  background: #f1f5f9;
}

.clean-filter-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 8px;
}

.clean-inline {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  color: #475569;
}

.clean-filter-table {
  width: 100%;
  border-collapse: collapse;
  margin-bottom: 8px;
  font-size: 12px;
}

.clean-filter-table th,
.clean-filter-table td {
  border: 1px solid #e2e8f0;
  padding: 6px;
  vertical-align: middle;
  background: #fff;
}

.clean-filter-table th {
  background: #f1f5f9;
  text-align: left;
  font-weight: 600;
  color: #475569;
}

.clean-na {
  color: #94a3b8;
}

.clean-table-wrap {
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}

.clean-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.clean-table th,
.clean-table td {
  border-bottom: 1px solid #f1f5f9;
  padding: 8px 10px;
  text-align: left;
}

.clean-table th {
  background: #f8fafc;
  font-weight: 600;
  color: #475569;
  font-size: 12px;
}

.clean-table__check {
  width: 44px;
  text-align: center;
}

.clean-table__empty {
  text-align: center;
  color: #94a3b8;
  padding: 20px !important;
}

.clean-origin {
  color: #64748b;
  font-size: 12px;
  display: inline-block;
  max-width: 220px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}

.clean-icon-btn {
  border: none;
  background: transparent;
  color: #94a3b8;
  cursor: pointer;
  font-size: 18px;
  line-height: 1;
  padding: 2px 6px;
}

.clean-icon-btn:hover {
  color: #b91c1c;
}

.clean-formula-list ul {
  list-style: none;
  margin: 0;
  padding: 0;
}

.clean-formula-item {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  padding: 8px 10px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  margin-bottom: 8px;
  background: #fff;
}

.clean-formula-item__name {
  font-weight: 600;
  color: #0f172a;
}

.clean-formula-item__expr {
  flex: 1;
  min-width: 120px;
  font-size: 11px;
  color: #475569;
  background: #f8fafc;
  padding: 4px 6px;
  border-radius: 4px;
  word-break: break-all;
}

.clean-formula-item__kind {
  font-size: 11px;
  color: #0369a1;
  background: #e0f2fe;
  padding: 2px 6px;
  border-radius: 4px;
}

.clean-table__grip {
  width: 28px;
  text-align: center;
}
.clean-grip {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 22px;
  color: #94a3b8;
  cursor: grab;
  user-select: none;
  letter-spacing: -1px;
  font-size: 12px;
}
.clean-grip--off {
  cursor: not-allowed;
  opacity: 0.35;
}
.clean-table__row {
  transition:
    background 0.15s,
    opacity 0.15s,
    box-shadow 0.15s;
}
.clean-table__row--dragging {
  opacity: 0.45;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.12);
}
.clean-table__row--over td {
  box-shadow: inset 0 2px 0 #3b82f6;
}
.clean-table__ops {
  width: 88px;
  white-space: nowrap;
  text-align: right;
}
</style>
