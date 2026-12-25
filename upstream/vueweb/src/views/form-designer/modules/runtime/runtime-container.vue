<script setup lang="ts">
import { computed, defineComponent, inject, nextTick, provide, ref, watch, watchEffect } from 'vue';
import { useElementSize } from '@vueuse/core';
import type { TableInstance } from 'element-plus';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  getPreviewFieldShellVisible,
  getSubformCellShellVisible,
  getSubformColumnShellVisible,
} from '../../utils/relation-attribute-utils';
import FieldDescriptionTip from '../../components/field-description-tip.vue';
import { SELECT_DATA_SOURCE_INVALID_TEXT } from '../../utils/select-data-runtime-utils';
import {
  ensureSelectDataSourceChecked,
  isSelectDataSourceDeleted,
} from '../../utils/select-data-source-status';
import {
  type SubformColumnDescriptor,
  buildSubformColumnDescriptors,
  fitSubformColumnsToViewport,
  resolveSubformSelectDataCellText,
} from './utils/subform-columns';
import {
  RUNTIME_CURRENT_MODEL_KEY,
  RUNTIME_FIELDS_KEY,
  RUNTIME_MODEL_KEY,
  RUNTIME_ROW_PATCH_KEY,
} from './context';
import RuntimeFieldDescription from './runtime-field-description.vue';
import RuntimeRenderer from './runtime-renderer.vue';
import type { RuntimeNode } from './types/runtime-node';
import type { FormRuntimeMode } from './types';
import { isRuntimeViewMode } from './types';
import {
  buildRuntimeNodes,
  getVisibleSubformChildren,
  readSubformRows,
  resolveRuntimeFieldLabel,
  resolveRuntimeFieldRequired,
} from './utils/runtime-node';
import { gridColumnSpanStyle, resolveGridColumnSpan } from './utils/grid-span';
import {
  SUBFORM_PAGE_SIZE,
  addSubformRowToModel,
  canAddSubformRow,
  canRemoveSubformRow,
  clampSubformPage,
  ensureSubformRowsMeetBounds,
  mergeSubformRowValues,
  removeSubformRow,
  resolveSubformPageCount,
  resolveSubformPageStart,
  resolveSubformRowBoundsFromSettings,
  updateSubformRowValue,
} from './utils/subform';

defineOptions({ name: 'RuntimeContainer' });

const props = defineProps<{
  node: RuntimeNode;
  mode: FormRuntimeMode;
}>();

const runtimeModelRef = inject(RUNTIME_MODEL_KEY, null);
const runtimeFieldsRef = inject(RUNTIME_FIELDS_KEY, null);

const runtimeModel = computed(() => runtimeModelRef?.value ?? {});
const runtimeFields = computed(() => runtimeFieldsRef?.value ?? []);

/** 单元格能否编辑只看渲染模式，具体到某一列还要看那一列自己的 readonly */
const subformEditable = computed(() => !isRuntimeViewMode(props.mode));

/**
 * 行的增删要额外看容器自身的 readonly。
 *
 * 容器只读却还能加行删行，加完的数据在提交载荷里又会被整块跳过（walkFieldsForPayload
 * 跳过 readonly 字段），等于让人白填一遍。审批节点把子表配成只读、只放开其中几列时，
 * 也是靠这里挡住行操作——列的授权不该顺带把行操作放开。
 */
const subformRowsMutable = computed(() => subformEditable.value && !props.node.field.readonly);

const subformAddable = computed(
  () => subformRowsMutable.value && props.node.field.specialSettings?.addable !== false,
);

const subformDeletable = computed(
  () => subformRowsMutable.value && props.node.field.specialSettings?.deletable !== false,
);

const subformRowBounds = computed(() =>
  resolveSubformRowBoundsFromSettings(props.node.field.specialSettings),
);

const subformRows = computed<Record<string, unknown>[]>(() => {
  if (props.node.containerType !== 'subform') return [];
  return readSubformRows(runtimeModel.value, props.node.field.id);
});

const subformPage = ref(1);
const subformShowPagination = computed(() => subformRows.value.length > SUBFORM_PAGE_SIZE);
const subformPageStart = computed(() =>
  resolveSubformPageStart(subformPage.value, subformRows.value.length),
);
/** 表格只渲染当前页；行操作统一换算成完整行数组下标 */
const pagedSubformRows = computed(() =>
  subformRows.value.slice(subformPageStart.value, subformPageStart.value + SUBFORM_PAGE_SIZE),
);

watch(
  () => subformRows.value.length,
  (rowCount) => {
    subformPage.value = clampSubformPage(subformPage.value, rowCount);
  },
);

function subformRowIndexLabel(pageRowIndex: number): number {
  return subformPageStart.value + pageRowIndex + 1;
}

const subformAddDisabled = computed(
  () => !canAddSubformRow(subformRows.value.length, subformRowBounds.value),
);

const subformRemoveDisabled = computed(
  () => !canRemoveSubformRow(subformRows.value.length, subformRowBounds.value),
);

const subformCellMode = computed<FormRuntimeMode>(() =>
  props.mode === 'view' ? 'view' : props.mode,
);

const subformAddButtonText = computed(() => {
  const custom = String(props.node.field.specialSettings?.addButtonText ?? '').trim();
  return custom || '新增一行';
});

const subformAddButtonHasLeadingPlus = computed(() => subformAddButtonText.value.startsWith('+'));

const subformEmptyText = computed(() => {
  const custom = String(props.node.field.specialSettings?.emptyText ?? '').trim();
  return custom || '暂无数据';
});

interface TabItem {
  id: string;
  label: string;
}

const tabsList = computed<TabItem[]>(() => {
  if (props.node.containerType !== 'tabs') return [];
  const raw = props.node.field.specialSettings?.tabs;
  if (!Array.isArray(raw)) {
    return [
      { id: 'tab_1', label: '标签页1' },
      { id: 'tab_2', label: '标签页2' },
    ];
  }
  return raw
    .map((item) => {
      if (!item || typeof item !== 'object') return null;
      const id = String((item as { id?: unknown }).id ?? '').trim();
      const label = String((item as { label?: unknown }).label ?? '').trim();
      if (!id) return null;
      return { id, label: label || id };
    })
    .filter((item): item is TabItem => item !== null);
});

const activeTabId = ref(
  String(props.node.field.specialSettings?.activeTabId || tabsList.value[0]?.id || 'tab_1'),
);

watch(
  () => props.node.field.specialSettings?.activeTabId,
  (value) => {
    if (typeof value === 'string' && value) activeTabId.value = value;
  },
);

const subformChildNodes = computed<RuntimeNode[]>(() => {
  if (props.node.containerType !== 'subform') return [];
  return buildRuntimeNodes(getVisibleSubformChildren(props.node.field));
});

watchEffect(() => {
  if (props.node.containerType !== 'subform') return;
  // 补足最少行数也是在改行，容器只读时不该动
  if (!subformRowsMutable.value) return;
  if (!runtimeModelRef) return;

  const currentRows = readSubformRows(runtimeModelRef.value, props.node.field.id);
  const { rows: nextRows, changed } = ensureSubformRowsMeetBounds(props.node.field, currentRows);
  if (changed) {
    updateSubformModelRows(nextRows);
  }
});

const SubformRowContext = defineComponent({
  name: 'SubformRowContext',
  props: {
    row: {
      type: Object,
      required: true,
    },
    rowIndex: {
      type: Number,
      required: true,
    },
  },
  setup(rowProps, { slots }) {
    provide(
      RUNTIME_CURRENT_MODEL_KEY,
      computed(() => rowProps.row as Record<string, unknown>),
    );
    provide(RUNTIME_ROW_PATCH_KEY, (updates: Record<string, unknown>) => {
      patchSubformRowValues(rowProps.rowIndex, updates);
    });
    return () => slots.default?.() ?? null;
  },
});

function childrenInTab(tabId: string): FieldSchema[] {
  return props.node.field.children.filter(
    (child) => child.visible !== false && (child.tabId || null) === tabId,
  );
}

function nodesInTab(tabId: string): RuntimeNode[] {
  return buildRuntimeNodes(childrenInTab(tabId));
}

/** tabs 内 parentKind='tabs' 时 span 仅走 preset 映射，layoutCols 不参与计算（与 Designer 一致）。 */
const tabsLayoutCols = 3;

function resolveTabChildGridStyle(childNode: RuntimeNode) {
  const span = resolveGridColumnSpan(childNode.field, 'tabs', tabsLayoutCols);
  return gridColumnSpanStyle(span);
}

/** tabs 内字段 shell 显隐：静态 visible + relationConfig（source 查找用完整 runtimeFields） */
function isRuntimeTabFieldVisible(field: FieldSchema): boolean {
  return getPreviewFieldShellVisible(field, runtimeFields.value, runtimeModel.value);
}

const subformColumnDescriptors = computed(() =>
  buildSubformColumnDescriptors(subformChildNodes.value).filter((column) =>
    getSubformColumnShellVisible({
      field: column.node.field,
      subformChildren: getVisibleSubformChildren(props.node.field),
      rootFields: runtimeFields.value,
      rootModel: runtimeModel.value,
      rows: subformRows.value,
    }),
  ),
);

// 查看模式下子表不渲染选择数据控件本身，源表单是否已删除要由这里触发检查
watchEffect(() => {
  for (const column of subformColumnDescriptors.value) {
    if (column.kind === 'selectDataDisplay' && column.leading) {
      ensureSelectDataSourceChecked(column.node.field.specialSettings);
    }
  }
});

/** 源表单已删除时不再展示快照：首列给失效提示（可编辑时由控件自身展示），其余展示列留空 */
function subformSelectDataCellText(
  column: SubformColumnDescriptor,
  row: Record<string, unknown>,
): string {
  if (!isSelectDataSourceDeleted(column.node.field.specialSettings)) {
    return resolveSubformSelectDataCellText(column, row);
  }
  return column.leading && !subformEditable.value ? SELECT_DATA_SOURCE_INVALID_TEXT : '';
}

const subformTableMinWidth = computed(() => {
  const indexCol = 52;
  const dataWidth = subformColumnDescriptors.value.reduce((sum, col) => sum + col.width, 0);
  const opCol = subformEditable.value && subformDeletable.value ? 88 : 0;
  return `${indexCol + dataWidth + opCol}px`;
});

const subformTableRef = ref<TableInstance>();
const subformScrollRef = ref<HTMLElement>();
const { width: subformViewportWidth } = useElementSize(subformScrollRef);
const displayedSubformColumns = computed(() =>
  fitSubformColumnsToViewport(
    subformColumnDescriptors.value,
    Math.floor(subformViewportWidth.value) -
      52 -
      (subformEditable.value && subformDeletable.value ? 88 : 0) -
      2,
  ),
);
watch(
  () => [
    displayedSubformColumns.value.map((column) => `${column.key}:${column.width}`).join('|'),
    subformTableMinWidth.value,
  ],
  async () => {
    await nextTick();
    subformTableRef.value?.doLayout();
  },
  { flush: 'post' },
);

function isSubformCellVisible(field: FieldSchema, row: Record<string, unknown>): boolean {
  if (props.node.containerType !== 'subform') return true;
  const subformChildren = getVisibleSubformChildren(props.node.field);
  return getSubformCellShellVisible({
    field,
    subformChildren,
    rootFields: runtimeFields.value,
    rootModel: runtimeModel.value,
    rowModel: row,
  });
}

function updateChildValue(fieldId: string, value: unknown) {
  if (!runtimeModelRef) return;
  runtimeModelRef.value = {
    ...runtimeModelRef.value,
    [fieldId]: value,
  };
}

function updateSubformModelRows(nextRows: Record<string, unknown>[]) {
  if (!runtimeModelRef) return;
  runtimeModelRef.value = {
    ...runtimeModelRef.value,
    [props.node.field.id]: nextRows,
  };
}

function addSubformRow() {
  if (!subformAddable.value || subformAddDisabled.value) return;
  const nextRows = addSubformRowToModel(props.node.field, subformRows.value);
  updateSubformModelRows(nextRows);
  subformPage.value = resolveSubformPageCount(nextRows.length);
}

function removeSubformRowAt(rowIndex: number) {
  if (!subformDeletable.value || subformRemoveDisabled.value) return;
  const nextRows = removeSubformRow(subformRows.value, rowIndex);
  updateSubformModelRows(nextRows);
}

function updateSubformCellValue(rowIndex: number, fieldId: string, value: unknown) {
  const nextRows = updateSubformRowValue(subformRows.value, rowIndex, fieldId, value);
  updateSubformModelRows(nextRows);
}

function patchSubformRowValues(rowIndex: number, updates: Record<string, unknown>) {
  if (!Object.keys(updates).length) return;
  updateSubformModelRows(mergeSubformRowValues(subformRows.value, rowIndex, updates));
}

const isPreviewMode = computed(() => props.mode === 'preview');

const tabsPreviewClasses = computed(() => {
  if (!isPreviewMode.value) return [];
  const classes = ['cube-form-preview-tabs'];
  if (props.node.field.specialSettings?.enableCustomColor) {
    classes.push('cube-form-preview-tabs--custom');
  }
  return classes;
});

const tabsPreviewStyle = computed(() => {
  if (!isPreviewMode.value || !props.node.field.specialSettings?.enableCustomColor) {
    return undefined;
  }
  return {
    '--tabs-accent': String(props.node.field.specialSettings.customColor || '#5F6FFF'),
  };
});
</script>

<template>
  <div
    v-if="node.containerType === 'tabs'"
    class="form-runtime-container form-runtime-container--tabs"
    data-runtime-container="tabs"
    :data-mode="mode"
  >
    <ElTabs
      v-if="tabsList.length"
      v-model="activeTabId"
      :type="isPreviewMode ? 'border-card' : undefined"
      class="form-runtime-container__tabs"
      :class="tabsPreviewClasses"
      :style="tabsPreviewStyle"
    >
      <ElTabPane v-for="tab in tabsList" :key="tab.id" :label="tab.label" :name="tab.id">
        <div class="form-runtime-container__tab-body form-runtime-container__tab-grid">
          <template v-for="childNode in nodesInTab(tab.id)" :key="childNode.field.id">
            <Transition name="runtime-field-reveal">
              <div
                v-if="isRuntimeTabFieldVisible(childNode.field)"
                class="form-runtime-container__tab-grid-item"
                :style="resolveTabChildGridStyle(childNode)"
              >
                <ElFormItem
                  :label="resolveRuntimeFieldLabel(childNode.field)"
                  :required="resolveRuntimeFieldRequired(childNode.field, mode)"
                >
                  <RuntimeFieldDescription :description="childNode.field.description" />
                  <RuntimeRenderer
                    :node="childNode"
                    :model-value="runtimeModel[childNode.field.id]"
                    :mode="mode"
                    @update:model-value="updateChildValue(childNode.field.id, $event)"
                  />
                </ElFormItem>
              </div>
            </Transition>
          </template>
        </div>
      </ElTabPane>
    </ElTabs>
    <div v-else class="form-runtime-container__empty">暂无标签页</div>
  </div>

  <div
    v-else-if="node.containerType === 'subform'"
    class="form-runtime-container form-runtime-container--subform cube-subform-column-preview cube-subform-layout-runtime"
    :class="{ 'form-runtime-container--subform-editable': subformEditable }"
    data-runtime-container="subform"
    :data-mode="mode"
    :data-subform-mode="subformEditable ? 'editable' : 'readonly'"
  >
    <template v-if="subformChildNodes.length">
      <div class="cube-subform-surface">
        <div ref="subformScrollRef" class="cube-subform-scroll cube-subform-scroll--viewport">
          <ElTable
            :key="`subform-page-${subformPage}`"
            ref="subformTableRef"
            :data="pagedSubformRows"
            border
            class="cube-subform-table cube-subform-table--fill"
            table-layout="fixed"
            :fit="false"
            :style="{ width: '100%', maxWidth: '100%', minWidth: '0' }"
            :empty-text="subformEmptyText"
          >
            <ElTableColumn
              type="index"
              :index="subformRowIndexLabel"
              label=""
              width="52"
              align="center"
              header-align="center"
              class-name="cube-subform-table__index-cell"
              header-cell-class-name="cube-subform-table__index-head"
            />
            <ElTableColumn
              v-for="column in displayedSubformColumns"
              :key="column.key"
              :label="column.label"
              :width="column.width"
              :min-width="column.width"
              header-align="center"
              :class-name="
                column.node.field.relationConfig?.enabled
                  ? 'cube-subform-table__data-cell runtime-column-reveal'
                  : 'cube-subform-table__data-cell'
              "
              :header-cell-class-name="
                column.node.field.relationConfig?.enabled ? 'runtime-column-reveal' : ''
              "
            >
              <template #header>
                <span>{{ column.label }}</span>
                <FieldDescriptionTip
                  v-if="column.leading"
                  :description="column.node.field.description"
                />
              </template>
              <template #default="{ row, $index }">
                <SubformRowContext :row="row" :row-index="subformPageStart + $index">
                  <template v-if="isSubformCellVisible(column.node.field, row)">
                    <div
                      v-if="column.kind === 'selectDataDisplay'"
                      class="cube-subform-select-data-cell"
                    >
                      <RuntimeRenderer
                        v-if="column.leading && subformEditable"
                        :node="column.node"
                        :model-value="row[column.node.field.id]"
                        :mode="subformCellMode"
                        @update:model-value="
                          updateSubformCellValue(
                            subformPageStart + $index,
                            column.node.field.id,
                            $event,
                          )
                        "
                      />
                      <span class="cube-subform-select-data-cell__text">
                        {{ subformSelectDataCellText(column, row) }}
                      </span>
                    </div>
                    <RuntimeRenderer
                      v-else
                      :node="column.node"
                      :model-value="row[column.node.field.id]"
                      :mode="subformCellMode"
                      @update:model-value="
                        updateSubformCellValue(
                          subformPageStart + $index,
                          column.node.field.id,
                          $event,
                        )
                      "
                    />
                  </template>
                  <div v-else class="cube-subform-cell-placeholder" />
                </SubformRowContext>
              </template>
            </ElTableColumn>
            <ElTableColumn
              v-if="subformEditable && subformDeletable"
              label="操作"
              width="88"
              align="center"
              header-align="center"
              fixed="right"
              class-name="cube-subform-table__action-cell"
            >
              <template #default="{ $index }">
                <ElButton
                  link
                  type="danger"
                  class="cube-subform-del-btn"
                  data-subform-action="remove"
                  :disabled="subformRemoveDisabled"
                  @click="removeSubformRowAt(subformPageStart + $index)"
                >
                  删除
                </ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </div>

        <div
          v-if="(subformEditable && subformAddable) || subformShowPagination"
          class="cube-subform-toolbar"
        >
          <ElButton
            v-if="subformEditable && subformAddable"
            link
            type="primary"
            class="cube-subform-add-btn"
            :class="{ 'cube-subform-add-btn--no-plus-prefix': subformAddButtonHasLeadingPlus }"
            data-subform-action="add"
            :disabled="subformAddDisabled"
            @click="addSubformRow"
          >
            {{ subformAddButtonText }}
          </ElButton>
          <ElPagination
            v-if="subformShowPagination"
            v-model:current-page="subformPage"
            class="cube-subform-pagination"
            data-subform-pagination
            :page-size="SUBFORM_PAGE_SIZE"
            :total="subformRows.length"
            layout="total, prev, pager, next"
            size="small"
            background
          />
        </div>
      </div>
    </template>
    <div v-else class="form-runtime-container__empty">暂无子表字段</div>
  </div>

  <span
    v-else
    class="form-runtime-container--placeholder"
    :data-container-type="node.containerType ?? 'unknown'"
    aria-hidden="true"
  />
</template>

<style scoped lang="scss">
.form-runtime-container {
  width: 100%;
  min-width: 0;
}

// 横向滚动由 ElTable 内部承接，固定操作列才会留在可视区域右侧。
.cube-subform-scroll--viewport {
  min-width: 0;
  overflow: hidden;
}
:deep(.cube-subform-table .el-scrollbar__view) {
  padding-bottom: 10px;
}

.cube-subform-toolbar {
  align-items: center;
  gap: 12px;
}

.cube-subform-pagination {
  margin-left: auto;
}

.form-runtime-container__tabs {
  width: 100%;
}

.form-runtime-container__tab-body {
  padding-top: 4px;
}

.form-runtime-container--tabs[data-mode='preview'] .form-runtime-container__tab-body {
  padding-top: var(--cube-form-tab-pane-padding-top, 2px);
}

.form-runtime-container--tabs[data-mode='preview'] {
  :deep(.cube-form-preview-tabs.el-tabs--border-card) {
    border-color: var(--el-border-color-light, var(--el-border-color-lighter));
  }

  :deep(.cube-form-preview-tabs.el-tabs--border-card > .el-tabs__header) {
    background-color: #f8fafc;
  }

  :deep(.cube-form-preview-tabs.el-tabs--border-card > .el-tabs__header .el-tabs__item.is-active) {
    font-weight: 600;
    background-color: #fff;
  }

  :deep(.el-form-item__label) {
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 650;
    color: #1f2937;
    line-height: 1.35;
  }

  :deep(.el-input__wrapper),
  :deep(.el-select__wrapper),
  :deep(.el-input-number),
  :deep(.el-date-editor.el-input),
  :deep(.el-date-editor.el-range-editor) {
    border-radius: var(--cube-form-control-radius, 8px);
    min-height: 38px;
    height: 38px;
    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
    background: var(--el-fill-color-blank, #fff);
  }

  :deep(.el-input-number) {
    width: 100%;
  }

  :deep(.el-date-editor.el-input),
  :deep(.el-date-editor.el-range-editor) {
    width: 100%;
    max-width: 100%;
    --el-date-editor-width: 100%;
  }

  :deep(.el-textarea__inner) {
    min-height: 96px;
    height: auto;
    border-radius: var(--cube-form-control-radius, 8px);
    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
    background: var(--el-fill-color-blank, #fff);
  }

  :deep(.el-input__wrapper:hover),
  :deep(.el-select__wrapper:hover),
  :deep(.el-input-number:hover),
  :deep(.el-date-editor.el-input:hover),
  :deep(.el-date-editor.el-range-editor:hover),
  :deep(.el-textarea__inner:hover) {
    box-shadow: var(--cube-form-control-inset-shadow-hover, 0 0 0 1px #d1d5db inset);
  }

  :deep(.el-input__wrapper.is-focus),
  :deep(.is-focus.el-select__wrapper),
  :deep(.is-focus.el-date-editor.el-input),
  :deep(.is-focus.el-date-editor.el-range-editor),
  :deep(.el-textarea__inner:focus) {
    box-shadow: var(--cube-form-control-inset-shadow-hover, 0 0 0 1px #d1d5db inset);
  }

  :deep(.el-input__inner::placeholder),
  :deep(.el-textarea__inner::placeholder),
  :deep(.el-select__placeholder) {
    color: #8a93a8;
  }

  :deep(.el-input.is-disabled .el-input__wrapper),
  :deep(.el-select.is-disabled .el-select__wrapper),
  :deep(.el-input-number.is-disabled),
  :deep(.el-date-editor.is-disabled) {
    background: var(--el-fill-color-blank, #fff);
    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
  }
}

.form-runtime-container__tab-grid {
  display: grid;
  grid-template-columns: repeat(12, minmax(0, 1fr));
  gap: var(--cube-form-grid-row-gap, 20px) var(--cube-form-grid-col-gap, 14px);
}

.form-runtime-container__tab-grid-item {
  min-width: 0;

  :deep(.el-form-item) {
    margin-bottom: 0;
  }
}

.form-runtime-container__empty {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

/** 选择数据展示字段列：首列为「触发按钮 + 值」，其余列只展示值 */
.cube-subform-select-data-cell {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;

  :deep(.form-runtime-select-data-control) {
    flex: 0 0 auto;
    width: auto;
  }
}

.cube-subform-select-data-cell__text {
  flex: 1 1 auto;
  min-width: 0;
  font-size: 13px;
  color: var(--el-text-color-regular, #606266);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.form-runtime-container--placeholder {
  display: block;
  min-height: 0;
}

.runtime-field-reveal-enter-active,
.runtime-field-reveal-leave-active {
  transition:
    opacity 160ms ease,
    transform 160ms ease;
}
.runtime-field-reveal-enter-from,
.runtime-field-reveal-leave-to {
  opacity: 0;
  transform: translateY(4px);
}
:deep(.runtime-column-reveal .cell) {
  animation: runtime-column-reveal 160ms ease;
}
@keyframes runtime-column-reveal {
  from {
    opacity: 0;
    transform: translateX(4px);
  }
  to {
    opacity: 1;
    transform: translateX(0);
  }
}
@media (prefers-reduced-motion: reduce) {
  .runtime-field-reveal-enter-active,
  .runtime-field-reveal-leave-active {
    transition: none;
  }
  :deep(.runtime-column-reveal .cell) {
    animation: none;
  }
}
</style>
