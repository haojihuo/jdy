<script setup lang="ts">
import { computed } from 'vue';
import {
  type DisplayPathPreviewGroup,
  buildPreviewGroupsFromDisplayPaths,
  buildSelectDataSubformDisplayColumns,
  collectSelectDataDisplaySnapshots,
  collectSelectDataSubformDisplayRows,
  formatSelectDataPathDisplayText,
  formatSelectDataSubformCellText,
  hasSelectDataDisplaySelection,
  resolveSelectDataEmptyText,
} from '../../utils/select-data-display-utils';

defineOptions({ name: 'SelectDataFieldView' });

const props = withDefaults(
  defineProps<{
    specialSettings?: Record<string, unknown>;
    modelValue?: unknown;
    readonly?: boolean;
    emptyText?: string;
    /** 仅展示已选内容，不渲染「选择数据」按钮（列表明细弹窗等） */
    displayOnly?: boolean;
    /** 设计器画布 / 栏目 runtime 预览 / 列表明细弹窗 */
    variant?: 'default' | 'runtime-bare' | 'dialog-panel';
    /**
     * 子表单元格布局：
     * - stacked：主表默认布局，按钮 + 展示字段竖排
     * - trigger：值由子表各展示字段列自行渲染，单元格内只留触发按钮
     * - columns：单元格内按展示字段横向分格，与子表表头逐列对齐
     */
    subformCellLayout?: 'stacked' | 'trigger' | 'columns';
    /** columns 布局下单个展示字段格的宽度，需与子表表头列宽一致 */
    subformColumnWidth?: number;
  }>(),
  {
    specialSettings: () => ({}),
    modelValue: null,
    readonly: false,
    emptyText: '暂无内容',
    displayOnly: false,
    variant: 'default',
    subformCellLayout: 'stacked',
    subformColumnWidth: 148,
  },
);

const emit = defineEmits<{
  pick: [];
}>();

const buttonLabel = computed(() => {
  const custom = String(props.specialSettings?.buttonText ?? '').trim();
  return custom || '选择数据';
});

const formDisplayGroups = computed<DisplayPathPreviewGroup[]>(() => {
  const raw = props.specialSettings?.formDisplayFields;
  const paths = Array.isArray(raw) ? (raw as string[]).filter((v) => String(v).trim()) : [];
  return buildPreviewGroupsFromDisplayPaths(paths);
});

/** 子表内的选择数据按展示字段占列，单元格不再竖排展示字段 */
const isSubformCellLayout = computed(() => props.subformCellLayout !== 'stacked');

const subformCellColumns = computed(() =>
  props.subformCellLayout === 'columns'
    ? buildSelectDataSubformDisplayColumns('cell', props.specialSettings)
    : [],
);

const subformCellValueStyle = computed(() => ({
  width: `${props.subformColumnWidth}px`,
  minWidth: `${props.subformColumnWidth}px`,
}));

const sourceHint = computed(() => {
  const name = String(props.specialSettings?.sourceFormName ?? '').trim();
  if (!name || name === '请选择数据源表单') return '';
  return name;
});

const effectiveEmptyText = computed(() =>
  resolveSelectDataEmptyText(props.specialSettings, props.emptyText),
);

const displaySnapshots = computed(() => collectSelectDataDisplaySnapshots(props.modelValue));

const hasSelection = computed(() => hasSelectDataDisplaySelection(props.modelValue));

const placeholderHint = computed(() => {
  const text = String(props.specialSettings?.placeholder ?? '').trim();
  if (!text || hasSelection.value || formDisplayGroups.value.length) return '';
  return text;
});

function cellDisplayText(path: string): string {
  return formatSelectDataPathDisplayText(displaySnapshots.value, path, effectiveEmptyText.value);
}

function subformCellText(path: string): string {
  return formatSelectDataSubformCellText(props.modelValue, path, effectiveEmptyText.value);
}

function subformDisplayRows(
  group: Extract<DisplayPathPreviewGroup, { kind: 'subform' }>,
): string[][] {
  return collectSelectDataSubformDisplayRows(
    displaySnapshots.value,
    group,
    effectiveEmptyText.value,
  );
}

function onPickClick() {
  if (props.readonly) return;
  emit('pick');
}
</script>

<template>
  <div
    class="select-data-field-view"
    :class="{
      'select-data-field-view--readonly': readonly,
      'select-data-field-view--runtime-bare': variant === 'runtime-bare',
      'select-data-field-view--dialog-panel': variant === 'dialog-panel',
      'select-data-field-view--display-only': displayOnly,
      'select-data-field-view--subform-cell': isSubformCellLayout,
    }"
  >
    <div v-if="isSubformCellLayout" class="select-data-field-view__cell-row">
      <button
        v-if="!displayOnly"
        type="button"
        class="select-data-field-view__cell-trigger"
        :title="buttonLabel"
        :disabled="readonly"
        @click="onPickClick"
      >
        ＋
      </button>
      <div
        v-for="col in subformCellColumns"
        :key="col.key"
        class="select-data-field-view__cell-value"
        :style="subformCellValueStyle"
      >
        {{ subformCellText(col.path) }}
      </div>
    </div>

    <template v-else>
      <button
        v-if="!displayOnly"
        type="button"
        class="select-data-field-view__btn"
        :disabled="readonly"
        @click="onPickClick"
      >
        + {{ buttonLabel }}
      </button>

      <div v-if="formDisplayGroups.length" class="select-data-field-view__body">
        <template v-for="(group, gi) in formDisplayGroups" :key="`sdg-${gi}`">
          <div v-if="group.kind === 'root'" class="select-data-field-view__field">
            <div class="select-data-field-view__field-label">{{ group.column.label }}</div>
            <div class="select-data-field-view__field-value">
              {{ cellDisplayText(group.column.key) }}
            </div>
          </div>
          <div v-else class="select-data-field-view__subform">
            <div class="select-data-field-view__field-label">{{ group.label }}</div>
            <div class="select-data-field-view__subform-table-shell">
              <table class="select-data-field-view__subform-table">
                <thead>
                  <tr>
                    <th v-for="col in group.columns" :key="col.key">{{ col.label }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(row, ri) in subformDisplayRows(group)" :key="`sdr-${gi}-${ri}`">
                    <td v-for="(col, ci) in group.columns" :key="col.key">{{ row[ci] }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </template>
      </div>

      <p
        v-if="placeholderHint && !displayOnly"
        class="select-data-field-view__hint select-data-field-view__placeholder"
      >
        {{ placeholderHint }}
      </p>

      <p v-if="sourceHint && !displayOnly" class="select-data-field-view__hint">{{ sourceHint }}</p>
    </template>
  </div>
</template>

<style scoped lang="scss">
.select-data-field-view {
  display: flex;
  flex-direction: column;
  width: 100%;
  min-width: 0;
}

.select-data-field-view__btn {
  box-sizing: border-box;
  width: 100%;
  min-height: 42px;
  margin: 0;
  padding: 0 12px;
  border: 1px dashed var(--el-border-color, #dcdfe6);
  border-radius: var(--cube-form-control-radius, 8px);
  background: var(--el-fill-color-blank, #fff);
  color: #7f8aa3;
  font-size: 12px;
  line-height: 1.4;
  text-align: center;
  cursor: pointer;
}

.select-data-field-view__btn:hover:not(:disabled) {
  border-color: var(--el-color-primary-light-5, #bfc9ff);
  color: var(--el-color-primary, #5f6fff);
}

.select-data-field-view__btn:disabled {
  cursor: not-allowed;
  opacity: 0.72;
}

.select-data-field-view--display-only .select-data-field-view__body {
  margin-top: 0;
}

.select-data-field-view__body {
  margin-top: 8px;
  padding: 2px 14px;
  border: 1px solid #e4e7ed;
  border-radius: 10px;
  background: #f5f7fa;
  display: flex;
  flex-direction: column;
}

.select-data-field-view__field,
.select-data-field-view__subform {
  padding: 10px 0;
  border-bottom: 1px solid #ebeef5;

  &:last-child {
    border-bottom: none;
    padding-bottom: 12px;
  }

  &:first-child {
    padding-top: 12px;
  }
}

.select-data-field-view__field {
  display: grid;
  grid-template-columns: minmax(72px, 34%) 1fr;
  align-items: center;
  column-gap: 12px;
}

.select-data-field-view__subform {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.select-data-field-view__field-label {
  font-size: 13px;
  color: #303133;
  margin-bottom: 0;
  line-height: 1.4;
}

.select-data-field-view__field-value {
  color: #909399;
  font-size: 13px;
  line-height: 1.4;
  word-break: break-word;
}

.select-data-field-view__subform-table-shell {
  width: 100%;
}

.select-data-field-view__subform-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
  background: #fff;
  border-radius: 6px;
  overflow: hidden;
}

.select-data-field-view__subform-table th,
.select-data-field-view__subform-table td {
  border: 1px solid var(--fd-border-field, #e3eaf3);
  padding: 8px 10px;
  text-align: left;
}

.select-data-field-view__subform-table th {
  background: #f2f4f7;
  color: #303133;
  font-weight: 600;
}

.select-data-field-view__subform-table td {
  color: #909399;
}

.select-data-field-view__hint {
  margin: 6px 0 0;
  padding: 0 2px;
  font-size: 11px;
  line-height: 1.5;
  color: #94a3b8;
}

.select-data-field-view__placeholder {
  color: #909399;
  font-size: 12px;
}

.select-data-field-view--subform-cell {
  flex-direction: row;
  width: auto;
}

.select-data-field-view__cell-row {
  display: flex;
  align-items: stretch;
  min-width: 0;
}

.select-data-field-view__cell-trigger {
  box-sizing: border-box;
  flex: 0 0 34px;
  width: 34px;
  min-height: 30px;
  margin: 0;
  padding: 0;
  border: 1px dashed var(--el-border-color, #dcdfe6);
  border-radius: var(--cube-form-control-radius, 6px);
  background: var(--el-fill-color-blank, #fff);
  color: #7f8aa3;
  font-size: 13px;
  line-height: 1;
  cursor: pointer;
}

.select-data-field-view__cell-trigger:hover:not(:disabled) {
  border-color: var(--el-color-primary-light-5, #bfc9ff);
  color: var(--el-color-primary, #5f6fff);
}

.select-data-field-view__cell-trigger:disabled {
  cursor: not-allowed;
  opacity: 0.72;
}

.select-data-field-view__cell-value {
  box-sizing: border-box;
  display: flex;
  align-items: center;
  padding: 0 10px;
  border-left: 1px solid var(--fd-border-field, #e3eaf3);
  color: #909399;
  font-size: 12px;
  line-height: 1.4;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.select-data-field-view--runtime-bare .select-data-field-view__body {
  border-color: var(--el-border-color-lighter, #e4e7ed);
  background: var(--el-fill-color-light, #f5f7fa);
}

.select-data-field-view--runtime-bare .select-data-field-view__subform-table {
  background: var(--el-fill-color-blank, #fff);
}

.select-data-field-view--dialog-panel .select-data-field-view__body {
  margin-top: 0;
  padding: 0;
  border: none;
  border-radius: 0;
  background: transparent;
  box-shadow: none;
}

.select-data-field-view--dialog-panel .select-data-field-view__field {
  grid-template-columns: minmax(108px, 160px) 1fr;
  align-items: center;
  padding: 10px 0;
  column-gap: 24px;
  border-bottom: none;
}

.select-data-field-view--dialog-panel .select-data-field-view__subform {
  gap: 10px;
  padding: 12px 0 0;
  border-bottom: none;
}

.select-data-field-view--dialog-panel .select-data-field-view__field:first-child {
  padding-top: 0;
}

.select-data-field-view--dialog-panel .select-data-field-view__field:last-child,
.select-data-field-view--dialog-panel .select-data-field-view__subform:last-child {
  padding-bottom: 0;
}

.select-data-field-view--dialog-panel .select-data-field-view__field-label {
  font-size: 13px;
  font-weight: 400;
  color: #6b7280;
  line-height: 1.5;
}

.select-data-field-view--dialog-panel .select-data-field-view__field-value {
  font-size: 14px;
  color: #111827;
  line-height: 1.6;
}

.select-data-field-view--dialog-panel .select-data-field-view__subform-table-shell {
  box-sizing: border-box;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  overflow: hidden;
  background: #fff;
}

.select-data-field-view--dialog-panel .select-data-field-view__subform-table {
  font-size: 13px;
  border-collapse: collapse;
  border: none;
  border-radius: 0;
  overflow: visible;
}

.select-data-field-view--dialog-panel .select-data-field-view__subform-table th,
.select-data-field-view--dialog-panel .select-data-field-view__subform-table td {
  padding: 10px 14px;
  border-right: 1px solid #dcdfe6;
  border-bottom: 1px solid #dcdfe6;
  text-align: left;
}

.select-data-field-view--dialog-panel .select-data-field-view__subform-table th:last-child,
.select-data-field-view--dialog-panel .select-data-field-view__subform-table td:last-child {
  border-right: none;
}

.select-data-field-view--dialog-panel
  .select-data-field-view__subform-table
  tbody
  tr:last-child
  td {
  border-bottom: none;
}

.select-data-field-view--dialog-panel .select-data-field-view__subform-table th {
  background: #f5f7fa;
  color: #303133;
  font-weight: 500;
  font-size: 13px;
}

.select-data-field-view--dialog-panel .select-data-field-view__subform-table td {
  color: #303133;
  background: #fff;
}
</style>
