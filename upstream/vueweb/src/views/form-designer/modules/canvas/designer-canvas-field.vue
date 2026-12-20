<script setup lang="ts">
/* eslint-disable vue/no-mutating-props */
import { computed, inject, ref, shallowReactive, shallowRef, watch } from 'vue';
import { ElMessage, ElRadio, ElRadioGroup } from 'element-plus';
import { VueDraggable } from 'vue-draggable-plus';
import { Rank } from '@element-plus/icons-vue';
import { isFormulaField } from '@/features/formula-editor/runtime';
import type { FieldSchema, FieldType } from '../../types/schema';
import {
  getDateRangeDefaultPlaceholder,
  resolveDateTimePlaceholder,
} from '../../utils/date-display';
import { readDefaultFormulaText } from '../../utils/default-value-utils';
import { getMemberScopeLabel, getOrgScopeLabel } from '../../utils/org-display';
import { fieldTypeSupportsFormula } from '../properties/property-registry';
import { getSerialPreview } from '../../utils/serial-display';
import { resolveSingletonFieldLimitMessage } from '../../utils/field-placement-rules';
import { designerPreviewModelKey } from '../../utils/designer-preview-context';
import {
  getPreviewFieldShellVisible,
  getRadioNormalizedOptions,
  getRelationAttributeHintLine,
} from '../../utils/relation-attribute-utils';
import DesignerEmptyState from '../../components/designer-empty-state.vue';
import FieldDescriptionTip from '../../components/field-description-tip.vue';
import {
  normalizeSubformWidthPreset,
  subformColumnWidthPx,
  subformColumnWidthPxForField,
  subformSelectDataDisplayColumnWidthPx,
} from '../../utils/subform-column-width';
import { buildSelectDataSubformDisplayColumns } from '../../utils/select-data-display-utils';
import { resolveGridColumnSpan } from '../runtime/utils/grid-span';
import NumberControl from '../runtime/controls/number-control.vue';
import DesignerSubformCubeShell from './designer-subform-cube-shell.vue';
import RichTextEditor from './rich-text-editor.vue';
import DesignerDivider from './designer-divider.vue';
import SelectDataFieldView from './select-data-field-view.vue';
import QueryFieldView from './query-field-view.vue';

defineOptions({ name: 'DesignerCanvasField' });

const props = withDefaults(
  defineProps<{
    field: FieldSchema;
    parentKind?: 'root' | 'subform' | 'tabs';
    layoutCols?: number;
    selectedId?: string;
    readonly?: boolean;
    allFields?: FieldSchema[];
    /** 预览模式中父级链路是否仍为「展示」（用于子表/tab 嵌套与必填校验对齐） */
    ancestorPreviewShown?: boolean;
    /**
     * CUBE 等运行态预览：去掉字段块外边框、外边距与内边距（仅保留控件展示所需最小结构）
     */
    runtimeBare?: boolean;
    /** CUBE 栏目预览：拉取查询组件真实数据 */
    previewSystemId?: number;
    previewColumnId?: number;
  }>(),
  {
    parentKind: 'root',
    layoutCols: 3,
    selectedId: '',
    readonly: false,
    allFields: () => [],
    ancestorPreviewShown: true,
    runtimeBare: false,
    previewSystemId: undefined,
    previewColumnId: undefined,
  },
);

const emit = defineEmits<{
  select: [id: string];
  remove: [id: string];
  copy: [id: string];
}>();

/** 子表单内禁止拖入的字段类型（其余类型均可放入子表） */
const BLOCKED_IN_SUBFORM = new Set<FieldType>([
  'query',
  'rich_text',
  'divider',
  'tabs',
  'subform',
  // 流水号按整条表单数据发号，子表是逐行明细，放进来无法对应到单行
  'serial_number',
]);

/** 多标签页内仅禁止再嵌套多标签页 */
const BLOCKED_IN_TABS = new Set<FieldType>(['tabs']);

const tabsList = computed(() => {
  const raw = props.field.specialSettings.tabs;
  if (Array.isArray(raw)) return raw as Array<{ id: string; label: string }>;
  return [
    { id: 'tab_1', label: '标签页1' },
    { id: 'tab_2', label: '标签页2' },
  ];
});

const activeTabId = ref(
  String(props.field.specialSettings.activeTabId || tabsList.value[0]?.id || 'tab_1'),
);
const richTextPreviewHtml = ref('<p><br/></p>');

watch(
  () => props.field.specialSettings.activeTabId,
  (v) => {
    if (typeof v === 'string' && v) activeTabId.value = v;
  },
);

watch(activeTabId, (v) => {
  props.field.specialSettings.activeTabId = v;
});

const gridColumnSpan = computed(() =>
  resolveGridColumnSpan(props.field, props.parentKind, props.layoutCols),
);
const isSelected = computed(() => Boolean(props.selectedId && props.field.id === props.selectedId));
const isContainerField = computed(
  () => props.field.type === 'subform' || props.field.type === 'tabs',
);
const isReadonly = computed(() => props.readonly === true);
const isChoiceField = computed(() => ['radio', 'checkbox'].includes(props.field.type));
const isSelectField = computed(() => ['select', 'multi_select'].includes(props.field.type));
const subformEmptyText = computed(() =>
  getText(props.field.specialSettings.emptyText, '拖拽左侧控件到这里，新增子表字段'),
);
const showSubformAddAction = computed(() => props.field.specialSettings.addable !== false);
const showSubformDeleteAction = computed(() => props.field.specialSettings.deletable !== false);
const subformAddText = computed(() =>
  getText(props.field.specialSettings.addButtonText, '新增一行'),
);
const subformAddPreviewText = computed(() => subformAddText.value.trim());
const subformAddPreviewHasLeadingPlus = computed(() => subformAddPreviewText.value.startsWith('+'));

/** 子表：拖拽中只改本地列表，@end / 必要 @add 后再写回 props.field.children，减少 Sortable 与 Vue 抢同一数组导致的抖动 */
const subformLocalChildren = shallowRef<FieldSchema[]>([]);
const subformListDragging = ref(false);

function syncSubformLocalChildrenFromField(): void {
  if (props.field.type !== 'subform') return;
  if (subformListDragging.value) return;
  subformLocalChildren.value = [...props.field.children];
}

function flushSubformLocalToFieldChildren(): void {
  if (props.field.type !== 'subform') return;
  const next = subformLocalChildren.value;
  props.field.children.splice(0, props.field.children.length, ...next);
}

watch(
  () =>
    props.field.type === 'subform'
      ? props.field.children
          .map((c) => `${c.id}:${c.label}:${c.type}:${c.subformWidth ?? 'standard'}`)
          .join(',')
      : '',
  () => {
    syncSubformLocalChildrenFromField();
  },
  { immediate: true },
);

/**
 * 子表表头单元：普通字段一格；选择数据按「显示在表单中」的字段展开成多格，
 * 表头文案取展示字段名，首格额外算入选择数据触发按钮宽度。
 */
type SubformHeadCell = {
  key: string;
  label: string;
  width: number;
  child: FieldSchema;
};

const subformHeadCells = computed<SubformHeadCell[]>(() => {
  const cells: SubformHeadCell[] = [];

  for (const child of subformLocalChildren.value) {
    const displayColumns = resolveSubformSelectDataColumns(child);
    if (displayColumns.length) {
      displayColumns.forEach((column, index) => {
        cells.push({
          key: `${child.id}-hdr-${column.key}`,
          label: column.label,
          width: subformSelectDataDisplayColumnWidthPx(child, index === 0),
          child,
        });
      });
    } else {
      cells.push({
        key: `${child.id}-hdr`,
        label: child.label || child.id || '未命名',
        width: subformColumnWidthPxForField(child),
        child,
      });
    }
  }

  return cells;
});

/** 设计器画布内该字段自身在子表中占据的展示字段列（非子表内或未配置时为空） */
const ownSubformSelectDataColumns = computed(() =>
  props.parentKind === 'subform' ? resolveSubformSelectDataColumns(props.field) : [],
);

function resolveSubformSelectDataColumns(field: FieldSchema) {
  if (field.type !== 'select_data') return [];
  return buildSelectDataSubformDisplayColumns(field.id, field.specialSettings);
}

function onSubformDragStart(): void {
  if (props.field.type !== 'subform') return;
  subformListDragging.value = true;
}

function onSubformDragEnd(): void {
  if (props.field.type !== 'subform') return;
  subformListDragging.value = false;
  flushSubformLocalToFieldChildren();
}

function getText(value: unknown, fallback = ''): string {
  const text = String(value ?? '').trim();
  return text || fallback;
}

function getPlaceholder(field: FieldSchema): string {
  if (field.type === 'number') return getText(field.specialSettings.placeholder, '请输入数字');
  if (field.type === 'date_time') {
    return resolveDateTimePlaceholder(
      String(field.specialSettings.format),
      field.specialSettings.placeholder,
    );
  }
  if (field.type === 'date_range') {
    const fmt = String(field.specialSettings.format ?? 'YYYY-MM-DD');
    const start = getText(
      field.specialSettings.startPlaceholder,
      getDateRangeDefaultPlaceholder(fmt, 'start'),
    );
    const end = getText(
      field.specialSettings.endPlaceholder,
      getDateRangeDefaultPlaceholder(fmt, 'end'),
    );
    return `${start} - ${end}`;
  }
  if (field.type === 'select' || field.type === 'multi_select')
    return getText(field.specialSettings.placeholder, '请选择');
  return getText(field.specialSettings.placeholder, '请输入');
}

function getOptionList(field: FieldSchema): Array<{ label: string; color?: string }> {
  const raw = field.specialSettings.options;
  // 空数组表示用户已删空，不能回退到示例选项。
  if (Array.isArray(raw)) {
    return raw
      .map((item) => {
        const v = item as { label?: string; color?: string };
        return { label: getText(v.label, '选项'), color: v.color };
      })
      .filter((item) => Boolean(item.label));
  }
  return [{ label: '选项1' }, { label: '选项2' }, { label: '选项3' }, { label: '选项4' }];
}

const horizontalChoice = computed(
  () =>
    (props.field.type === 'checkbox' || props.field.type === 'radio') &&
    String(props.field.specialSettings.direction ?? '') === 'horizontal',
);

function getFormulaPreviewText(field: FieldSchema): string {
  if (!fieldTypeSupportsFormula(field.type)) return '';
  return readDefaultFormulaText(field.specialSettings);
}

function getPreviewLimitText(field: FieldSchema): string {
  if (field.type === 'input_text')
    return `最大长度 ${Number(field.specialSettings.maxLength ?? 50)} 字`;
  if (field.type === 'date_time' && Boolean(field.specialSettings.defaultCurrentTime))
    return '默认当前时间';
  if (field.type === 'member_multi') {
    return getMemberScopeLabel(field, props.allFields);
  }
  if (field.type === 'member_picker') {
    const base = getMemberScopeLabel(field, props.allFields);
    return `${base}${field.specialSettings.defaultCurrentAccount ? ' · 默认当前账号' : ''}`;
  }
  if (field.type === 'department_multi') {
    const scopeLabel = getOrgScopeLabel(field.specialSettings.scope, 'department');
    return `${scopeLabel} · 最多 ${Number(field.specialSettings.maxCount ?? 50)} 个`;
  }
  if (field.type === 'department_picker') {
    const scopeLabel = getOrgScopeLabel(field.specialSettings.scope, 'department');
    return `${scopeLabel}${field.specialSettings.defaultCurrentDepartment ? ' · 默认当前部门' : ''}`;
  }
  if (field.type === 'select_data') {
    return getText(field.specialSettings.sourceFormName, '请选择源表单');
  }
  if (field.type === 'query') {
    return getText(field.specialSettings.sourceFormName, '请选择查询表');
  }
  if (field.type === 'image_upload') {
    return field.specialSettings.enableImageRecognition ? '已开启图片识别' : '';
  }
  return '';
}

function childrenInTab(tabId: string): FieldSchema[] {
  return props.field.children.filter((c) => (c.tabId || null) === tabId);
}

/** 多标签页每页拖拽用稳定数组引用，避免 :model-value 每次 filter 出新数组导致 Sortable 与 Vue 反复失步抖动。
 * 注意：须用 `tabDragBuffers[id] = [...]` 整体替换，勿对子数组 splice；shallowReactive 不会追踪子数组原地变更，会导致排序与视图不同步。 */
const tabDragBuffers = shallowReactive<Record<string, FieldSchema[]>>({});

function tabDragBuffer(tabId: string): FieldSchema[] {
  if (!tabDragBuffers[tabId]) tabDragBuffers[tabId] = [];
  return tabDragBuffers[tabId];
}

/** 当前正在拖拽中的 Tab id；用于避免 field.children 的 watch 在拖拽中途把 tabDragBuffers 用旧数据覆盖 */
const tabPaneDraggingId = ref<string | null>(null);

function syncTabDragBuffersFromField(): void {
  if (props.field.type !== 'tabs') return;
  const skipId = tabPaneDraggingId.value;
  for (const t of tabsList.value) {
    if (!(skipId && t.id === skipId)) {
      const slice = props.field.children.filter((c) => (c.tabId || null) === t.id);
      const existing = tabDragBuffers[t.id];
      if (!existing) {
        tabDragBuffers[t.id] = [...slice];
      } else {
        const same =
          existing.length === slice.length &&
          existing.every((item, index) => item === slice[index]);
        if (!same) tabDragBuffers[t.id] = [...slice];
      }
    }
  }
}

watch(
  () =>
    props.field.type === 'tabs'
      ? `${tabsList.value.map((t) => t.id).join(',')}#${props.field.children.map((c) => `${c.id}:${String(c.tabId ?? '')}`).join('|')}`
      : null,
  () => {
    if (props.field.type === 'tabs') syncTabDragBuffersFromField();
  },
  { immediate: true },
);

function onTabDragListUpdate(tabId: string, next: FieldSchema[]): void {
  tabDragBuffers[tabId] = [...next];
}

function onTabPaneDragStart(tabId: string): void {
  tabPaneDraggingId.value = tabId;
}

/** Tabs：仅在拖拽结束（或 @add 内显式调用）时写回 props.field.children */
function onTabPaneDragEnd(tabId: string): void {
  try {
    onUpdateTabChildren(tabId, tabDragBuffers[tabId] ?? tabDragBuffer(tabId));
  } finally {
    if (tabPaneDraggingId.value === tabId) tabPaneDraggingId.value = null;
  }
}

function onUpdateTabChildren(tabId: string, newList: FieldSchema[]): void {
  newList.forEach((c) => {
    c.tabId = tabId;
  });
  const rest = props.field.children.filter((c) => (c.tabId || null) !== tabId);
  const ordered: FieldSchema[] = [];
  for (const t of tabsList.value) {
    if (t.id === tabId) ordered.push(...newList);
    else ordered.push(...rest.filter((c) => (c.tabId || null) === t.id));
  }
  const ch = props.field.children;
  ch.splice(0, ch.length, ...ordered);
}

function normalizeChildLayoutInSubform(node: FieldSchema): void {
  // 子表单画板使用独立宽度策略，不沿用外部画板 span 布局配置
  node.span = '1/4';
  node.spanCustomized = false;
  node.subformWidth = 'standard';
  node.tabId = null;
}

function onNestedAdd(parent: FieldSchema, evt?: { newIndex?: number }): void {
  if (parent.type !== 'subform') return;
  const list = subformLocalChildren.value;
  const addedIndex = typeof evt?.newIndex === 'number' ? evt.newIndex : list.length - 1;
  const added = list[addedIndex] || list[list.length - 1];
  list.forEach((c) => {
    c.tabId = null;
  });
  if (added && BLOCKED_IN_SUBFORM.has(added.type)) {
    const idx = list.findIndex((c) => c.id === added.id);
    if (idx >= 0) list.splice(idx, 1);
    ElMessage.warning('子表内不支持：查询、富文本、分割线、多标签页、子表单、流水号');
    flushSubformLocalToFieldChildren();
    return;
  }
  if (added) {
    normalizeChildLayoutInSubform(added);
    emit('select', added.id);
  }
  flushSubformLocalToFieldChildren();
}

function onTabChildAdd(tabId: string, evt?: { newIndex?: number }): void {
  props.field.children.forEach((c) => {
    if (c.tabId === null || c.tabId === '') c.tabId = tabId;
  });
  const list = tabDragBuffer(tabId);
  const addedIndex = typeof evt?.newIndex === 'number' ? evt.newIndex : list.length - 1;
  const added = list[addedIndex] || list[list.length - 1];
  // 标签页只是布局容器，里面的字段仍属主表单同一条数据，故沿用全表单的单例限制
  const tabRejectMessage = added
    ? ((BLOCKED_IN_TABS.has(added.type) ? '多标签页内不支持再嵌套多标签页' : null) ??
      resolveSingletonFieldLimitMessage(props.allFields ?? [], added.type, added.id))
    : null;
  if (added && tabRejectMessage) {
    const buf = tabDragBuffer(tabId);
    const idx = buf.findIndex((c) => c.id === added.id);
    if (idx >= 0) tabDragBuffers[tabId] = buf.filter((_, i) => i !== idx);
    const idxRoot = props.field.children.findIndex((c) => c.id === added.id);
    if (idxRoot >= 0) props.field.children.splice(idxRoot, 1);
    ElMessage.warning(tabRejectMessage);
    onUpdateTabChildren(tabId, tabDragBuffers[tabId]);
    tabPaneDraggingId.value = null;
    return;
  }
  if (added) emit('select', added.id);
  onUpdateTabChildren(tabId, tabDragBuffers[tabId]);
  tabPaneDraggingId.value = null;
}

/** 仅预览 Drawer `provide`，设计器画布不注入 */
const previewModel = inject(designerPreviewModelKey, undefined);

const previewAncestorPassed = computed(() => props.ancestorPreviewShown !== false);

/** 预览抽屉内按关联+visible 决定是否占位；设计画布无 previewModel，不由本项关闭（沿用 canvas-field--hidden 样式）。 */
const previewLeafPassThrough = computed(() => {
  if (previewModel === undefined) return true;
  return getPreviewFieldShellVisible(props.field, props.allFields ?? [], previewModel);
});

const previewShellVisible = computed(
  () => previewAncestorPassed.value && previewLeafPassThrough.value,
);

const isDesignerPreviewInteract = computed(() => previewModel !== undefined);

type RadioPreviewRow = { label: string; value: string; color?: string };

const radioPreviewRows = computed((): RadioPreviewRow[] => {
  if (props.field.type !== 'radio') return [];
  const normalized = getRadioNormalizedOptions(props.field);
  const raw = props.field.specialSettings.options;
  if (!Array.isArray(raw)) return normalized.map((item) => ({ ...item, color: undefined }));
  return normalized.map((item, index) => ({
    ...item,
    color: (raw[index] as { color?: string } | undefined)?.color,
  }));
});

const radioPreviewBinding = computed({
  get(): string | number | boolean {
    const m = previewModel;
    if (!m) return '';
    const v = m[props.field.id];
    if (v === undefined || v === null) return '';
    if (typeof v === 'boolean' || typeof v === 'number') return v;
    return String(v);
  },
  set(next: string | number | boolean) {
    const m = previewModel;
    if (!m) return;
    m[props.field.id] = String(next ?? '');
  },
});

const isPreviewFormulaField = computed(() => isFormulaField(props.field.specialSettings));

const previewNumberBinding = computed({
  get(): number | string | undefined {
    const value = previewModel?.[props.field.id];
    return typeof value === 'number' || typeof value === 'string' ? value : undefined;
  },
  set(value: number | string | undefined) {
    if (!previewModel || isPreviewFormulaField.value) return;
    if (value === undefined || value === '') Reflect.deleteProperty(previewModel, props.field.id);
    else previewModel[props.field.id] = value;
  },
});

const fieldDescription = computed(() =>
  typeof props.field.description === 'string' ? props.field.description.trim() : '',
);

const relationHintLine = computed(() =>
  props.field.relationConfig?.enabled
    ? getRelationAttributeHintLine(props.field, props.allFields ?? [])
    : '',
);

function onSelectSelf(): void {
  if (isReadonly.value) return;
  emit('select', props.field.id);
}
</script>

<template>
  <div
    v-show="previewShellVisible"
    class="canvas-field"
    :data-field-id="field.id"
    :class="{
      'canvas-field--nested': parentKind !== 'root',
      'canvas-field--tab-child': parentKind === 'tabs',
      'canvas-field--container': isContainerField && parentKind === 'root',
      'canvas-field--active': isSelected,
      'canvas-field--hidden': field.visible === false,
      'canvas-field--readonly': isReadonly,
      'canvas-field--runtime-bare': props.runtimeBare,
    }"
    :style="{ gridColumn: `span ${gridColumnSpan} / span ${gridColumnSpan}` }"
    @click.stop="onSelectSelf"
  >
    <div v-if="field.type !== 'divider'" class="canvas-field__head">
      <div class="canvas-field__head-main">
        <!-- 子表内的选择数据按展示字段占列，表头逐列显示展示字段名 -->
        <div v-if="ownSubformSelectDataColumns.length" class="canvas-field__subform-col-labels">
          <span class="canvas-field__subform-col-labels-spacer" aria-hidden="true"></span>
          <span
            v-for="column in ownSubformSelectDataColumns"
            :key="`hdr-${column.key}`"
            class="canvas-field__subform-col-label"
            :style="{
              width: `${subformColumnWidthPx(field.subformWidth)}px`,
              minWidth: `${subformColumnWidthPx(field.subformWidth)}px`,
            }"
          >
            {{ column.label }}
            <FieldDescriptionTip
              v-if="column.key === ownSubformSelectDataColumns[0]?.key"
              :description="fieldDescription"
            />
          </span>
        </div>
        <div
          v-else-if="field.type !== 'query' || field.specialSettings.showTitle !== false"
          class="canvas-field__label-row"
        >
          <span class="canvas-field__label" :title="field.label">
            {{ field.label || '未命名字段' }}
          </span>
          <span v-if="field.type === 'subform'" class="canvas-field__type-badge">子表</span>
          <!-- 子表列头放不下多行说明，与运行态一致改为问号悬浮提示 -->
          <FieldDescriptionTip
            v-if="props.parentKind === 'subform'"
            :description="fieldDescription"
          />
        </div>
        <p
          v-if="
            props.parentKind !== 'subform' &&
            !ownSubformSelectDataColumns.length &&
            fieldDescription
          "
          class="canvas-field__description"
        >
          {{ fieldDescription }}
        </p>
        <p v-if="relationHintLine" class="canvas-field__relation-hint">{{ relationHintLine }}</p>
      </div>
      <div v-if="!isReadonly" class="canvas-field__actions">
        <span class="drag-handle canvas-field__action-btn" title="拖动排序" @click.stop>
          <ElIcon :size="14"><Rank /></ElIcon>
        </span>
        <button
          class="canvas-field__action-btn"
          type="button"
          title="复制组件"
          @mousedown.stop.prevent
          @touchstart.stop.prevent
          @click.stop="emit('copy', field.id)"
        >
          ⎘
        </button>
        <button
          class="canvas-field__action-btn canvas-field__action-btn--danger" data-ai="field.remove"
          type="button"
          @mousedown.stop.prevent
          @touchstart.stop.prevent
          @click.stop="emit('remove', field.id)"
        >
          ×
        </button>
      </div>
    </div>
    <div v-else-if="!isReadonly" class="canvas-field__actions canvas-field__actions--divider">
      <span class="drag-handle canvas-field__action-btn" title="拖动排序" @click.stop>
        <ElIcon :size="14"><Rank /></ElIcon>
      </span>
      <button
        class="canvas-field__action-btn"
        type="button"
        title="复制组件"
        @mousedown.stop.prevent
        @touchstart.stop.prevent
        @click.stop="emit('copy', field.id)"
      >
        ⎘
      </button>
      <button
        class="canvas-field__action-btn canvas-field__action-btn--danger" data-ai="field.remove"
        type="button"
        @mousedown.stop.prevent
        @touchstart.stop.prevent
        @click.stop="emit('remove', field.id)"
      >
        ×
      </button>
    </div>

    <div v-if="field.type === 'subform'" class="canvas-field__nest canvas-field__nest--subform">
      <DesignerSubformCubeShell :enabled="props.runtimeBare">
        <div class="subform-table" :class="{ 'subform-table--runtime-cube': props.runtimeBare }">
          <div v-if="props.runtimeBare" class="subform-runtime-head-row" aria-hidden="true">
            <div class="subform-runtime-head-row__index"></div>
            <div
              v-for="headCell in subformHeadCells"
              :key="headCell.key"
              class="subform-runtime-head-row__cell"
              :class="[`subw-${normalizeSubformWidthPreset(headCell.child.subformWidth)}`]"
              :style="{
                width: `${headCell.width}px`,
                minWidth: `${headCell.width}px`,
                flexBasis: `${headCell.width}px`,
              }"
            >
              {{ headCell.label }}
            </div>
            <div v-if="showSubformDeleteAction" class="subform-runtime-head-row__op">操作</div>
          </div>
          <div
            class="subform-runtime-body-row"
            :class="{ 'subform-runtime-body-row--legacy': !props.runtimeBare }"
          >
            <div class="subform-index-col">
              <div class="subform-index-head"></div>
              <div class="subform-index-body">1</div>
            </div>
            <div
              class="subform-runtime-track"
              :class="{ 'subform-runtime-track--legacy': !props.runtimeBare }"
            >
              <VueDraggable
                v-if="!isReadonly"
                v-model="subformLocalChildren"
                class="subform-row"
                :class="{ 'subform-row--empty': !subformLocalChildren.length }"
                group="form-widgets"
                direction="horizontal"
                handle=".drag-handle"
                item-key="id"
                revert-on-spill
                :animation="120"
                :empty-insert-threshold="120"
                :bubble-scroll="false"
                ghost-class="subform-sortable-ghost"
                chosen-class="subform-sortable-chosen"
                drag-class="subform-sortable-drag"
                @start="onSubformDragStart"
                @end="onSubformDragEnd"
                @add="onNestedAdd(field, $event)"
              >
                <div
                  v-for="child in subformLocalChildren"
                  :key="child.id"
                  class="subform-cell"
                  :class="[
                    `subw-${normalizeSubformWidthPreset(child.subformWidth)}`,
                    { selected: selectedId === child.id },
                  ]"
                  :style="{
                    width: `${subformColumnWidthPxForField(child)}px`,
                    minWidth: `${subformColumnWidthPxForField(child)}px`,
                  }"
                >
                  <DesignerCanvasField
                    :field="child"
                    :all-fields="props.allFields"
                    parent-kind="subform"
                    :selected-id="selectedId"
                    :readonly="props.readonly"
                    :runtime-bare="props.runtimeBare"
                    :ancestor-preview-shown="previewShellVisible"
                    @select="emit('select', $event)"
                    @copy="emit('copy', $event)"
                    @remove="emit('remove', $event)"
                  />
                </div>
                <div
                  v-if="!subformLocalChildren.length"
                  class="subform-placeholder-cell subform-empty-state"
                >
                  <span class="subform-empty-state__icon" aria-hidden="true">⊕</span>
                  <div class="subform-empty-state__text">
                    <p class="subform-empty-state__title">拖入字段到子表</p>
                    <p class="subform-empty-state__hint">{{ subformEmptyText }}</p>
                  </div>
                </div>
              </VueDraggable>
              <div
                v-else
                class="subform-row"
                :class="{ 'subform-row--empty': !field.children.length }"
              >
                <div
                  v-for="child in field.children"
                  :key="child.id"
                  class="subform-cell"
                  :class="[
                    `subw-${normalizeSubformWidthPreset(child.subformWidth)}`,
                    { selected: selectedId === child.id },
                  ]"
                  :style="{
                    width: `${subformColumnWidthPxForField(child)}px`,
                    minWidth: `${subformColumnWidthPxForField(child)}px`,
                  }"
                >
                  <DesignerCanvasField
                    :field="child"
                    :all-fields="props.allFields"
                    parent-kind="subform"
                    :selected-id="selectedId"
                    :readonly="props.readonly"
                    :runtime-bare="props.runtimeBare"
                    :ancestor-preview-shown="previewShellVisible"
                  />
                </div>
                <div
                  v-if="!field.children.length"
                  class="subform-placeholder-cell subform-empty-state"
                >
                  <span class="subform-empty-state__icon" aria-hidden="true">⊕</span>
                  <div class="subform-empty-state__text">
                    <p class="subform-empty-state__title">拖入字段到子表</p>
                    <p class="subform-empty-state__hint">{{ subformEmptyText }}</p>
                  </div>
                </div>
              </div>
            </div>
            <div
              v-if="props.runtimeBare && showSubformDeleteAction"
              class="subform-runtime-op-body"
              aria-hidden="true"
            >
              <span class="subform-runtime-op-body__label">删除</span>
            </div>
          </div>
        </div>
        <template #footer>
          <template v-if="props.runtimeBare && (showSubformAddAction || showSubformDeleteAction)">
            <span
              v-if="showSubformAddAction"
              class="cube-subform-add-fake"
              :class="{ 'cube-subform-add-fake--text-has-plus': subformAddPreviewHasLeadingPlus }"
            >
              {{ subformAddPreviewText }}
            </span>
          </template>
          <div
            v-else-if="!isReadonly && (showSubformAddAction || showSubformDeleteAction)"
            class="subform-actions"
          >
            <button
              v-if="showSubformAddAction"
              type="button"
              class="subform-action-btn"
              :title="subformAddText"
            >
              ＋
            </button>
            <button
              v-if="showSubformDeleteAction"
              type="button"
              class="subform-action-btn"
              title="删除一行"
            >
              🗑
            </button>
          </div>
        </template>
      </DesignerSubformCubeShell>
    </div>

    <div v-else-if="field.type === 'tabs'" class="canvas-field__nest canvas-field__nest--tabs">
      <DesignerEmptyState
        v-if="!tabsList.length"
        compact
        bordered
        icon="tabs"
        title="暂无标签页"
        description="请在右侧属性面板的「多标签设置」中配置标签页"
        class="canvas-field__tabs-missing"
      />
      <ElTabs
        v-else
        v-model="activeTabId"
        type="border-card"
        :class="
          props.runtimeBare
            ? [
                'cube-form-preview-tabs',
                field.specialSettings.enableCustomColor ? 'cube-form-preview-tabs--custom' : '',
              ].filter(Boolean)
            : [
                'canvas-field__tabs',
                field.specialSettings.enableCustomColor ? 'canvas-field__tabs--custom' : '',
              ].filter(Boolean)
        "
        :style="
          Boolean(field.specialSettings.enableCustomColor)
            ? { '--tabs-accent': String(field.specialSettings.customColor || '#5F6FFF') }
            : {}
        "
      >
        <ElTabPane v-for="tab in tabsList" :key="tab.id" :label="tab.label" :name="tab.id">
          <!-- Tabs 内 Sortable：若个别环境指针与 DOM 仍不同步，可局部试 forceFallback（勿默认全局开启） -->
          <VueDraggable
            v-if="!isReadonly"
            :model-value="tabDragBuffer(tab.id)"
            class="canvas-field__nest-grid canvas-field__nest-grid--tabs-draggable cols-12"
            group="form-widgets"
            direction="vertical"
            handle=".drag-handle"
            item-key="id"
            revert-on-spill
            :animation="0"
            :swap-threshold="0.85"
            :invert-swap="false"
            :empty-insert-threshold="120"
            :bubble-scroll="false"
            ghost-class="tabs-sortable-ghost"
            chosen-class="tabs-sortable-chosen"
            drag-class="tabs-sortable-drag"
            @start="onTabPaneDragStart(tab.id)"
            @update:model-value="onTabDragListUpdate(tab.id, $event)"
            @add="onTabChildAdd(tab.id, $event)"
            @end="onTabPaneDragEnd(tab.id)"
          >
            <DesignerCanvasField
              v-for="child in tabDragBuffer(tab.id)"
              :key="child.id"
              :field="child"
              :all-fields="props.allFields"
              parent-kind="tabs"
              :selected-id="selectedId"
              :readonly="props.readonly"
              :runtime-bare="props.runtimeBare"
              :ancestor-preview-shown="previewShellVisible"
              @select="emit('select', $event)"
              @copy="emit('copy', $event)"
              @remove="emit('remove', $event)"
            />
          </VueDraggable>
          <div v-else class="canvas-field__nest-grid cols-12">
            <DesignerCanvasField
              v-for="child in childrenInTab(tab.id)"
              :key="child.id"
              :field="child"
              :all-fields="props.allFields"
              parent-kind="tabs"
              :selected-id="selectedId"
              :readonly="props.readonly"
              :runtime-bare="props.runtimeBare"
              :ancestor-preview-shown="previewShellVisible"
            />
          </div>
          <DesignerEmptyState
            v-if="!tabDragBuffer(tab.id).length"
            compact
            bordered
            icon="pointer"
            title="当前标签暂无字段"
            description="从左侧拖拽组件到此处"
            class="canvas-field__tab-pane-empty"
          />
        </ElTabPane>
      </ElTabs>
    </div>

    <div v-else class="canvas-field__body">
      <div v-if="field.type === 'textarea'" class="preview-box preview-input preview-textarea">
        {{ getPlaceholder(field) }}
      </div>

      <div
        v-else-if="field.type === 'number' && isDesignerPreviewInteract"
        class="preview-box preview-input preview-input-number"
      >
        <NumberControl
          v-model="previewNumberBinding"
          :field="field"
          mode="preview"
          :disabled="isPreviewFormulaField"
        />
      </div>

      <div
        v-else-if="field.type === 'date_time' || field.type === 'date_range'"
        class="preview-box preview-input"
      >
        <span>{{ getPlaceholder(field) }}</span>
        <span>📅</span>
      </div>

      <div v-else-if="isSelectField" class="preview-box preview-input preview-select">
        <span>{{ getPlaceholder(field) }}</span>
        <span>⌄</span>
      </div>

      <div
        v-else-if="field.type === 'radio' && isDesignerPreviewInteract"
        class="preview-box preview-options preview-options--interactive"
        :class="{
          'preview-options--horizontal': horizontalChoice,
        }"
        @mousedown.stop
        @click.stop
      >
        <ElRadioGroup
          v-model="radioPreviewBinding"
          class="preview-radio-group"
          :class="{
            'preview-radio-group--horizontal': horizontalChoice,
          }"
        >
          <div
            v-for="opt in radioPreviewRows"
            :key="opt.value"
            class="preview-option-row preview-option-row--interactive"
          >
            <ElRadio :label="opt.value">
              <span
                :style="
                  field.specialSettings.enableOptionColor && opt.color
                    ? { color: String(opt.color) }
                    : {}
                "
              >
                {{ opt.label }}
              </span>
            </ElRadio>
          </div>
        </ElRadioGroup>
      </div>

      <div
        v-else-if="isChoiceField"
        class="preview-box preview-options"
        :class="{
          'preview-options--horizontal': horizontalChoice,
        }"
      >
        <div v-for="(item, idx) in getOptionList(field)" :key="idx" class="preview-option-row">
          <span
            :class="
              field.type === 'radio'
                ? 'preview-option-dot preview-option-dot--radio'
                : 'preview-option-dot preview-option-dot--check'
            "
          ></span>
          <span
            :style="
              field.specialSettings.enableOptionColor && item.color
                ? { color: String(item.color) }
                : {}
            "
          >
            {{ item.label }}
          </span>
        </div>
      </div>

      <QueryFieldView
        v-else-if="field.type === 'query'"
        :special-settings="field.specialSettings"
        :mode="props.runtimeBare && props.previewSystemId ? 'runtime' : 'designer'"
        :variant="props.runtimeBare ? 'runtime-bare' : 'default'"
        :current-system-id="props.previewSystemId ?? null"
        :current-column-id="props.previewColumnId ?? null"
        :form-model="previewModel ?? {}"
        :dialog-fields="props.allFields as unknown as Array<Record<string, unknown>>"
      />

      <SelectDataFieldView
        v-else-if="field.type === 'select_data'"
        :special-settings="field.specialSettings"
        :readonly="isReadonly || field.readonly"
        :variant="props.runtimeBare ? 'runtime-bare' : 'default'"
        :subform-cell-layout="ownSubformSelectDataColumns.length ? 'columns' : 'stacked'"
        :subform-column-width="subformColumnWidthPx(field.subformWidth)"
      />

      <div
        v-else-if="
          [
            'member_picker',
            'member_multi',
            'department_picker',
            'department_multi',
            'attachment',
          ].includes(field.type)
        "
        class="preview-box preview-picker"
      >
        +
        {{
          String(field.specialSettings.buttonText || '').trim() ||
          (field.type.includes('department')
            ? '选择部门'
            : field.type.includes('member')
              ? '选择成员'
              : '选择/上传')
        }}
      </div>

      <div v-else-if="field.type === 'image_upload'">
        <!-- 子表列宽有限，压成缩略图条 + 触发按钮，与运行态单元格保持一致 -->
        <div v-if="parentKind === 'subform'" class="preview-image-cell">
          <span class="preview-image-cell-thumb"></span>
          <span class="preview-image-cell-thumb"></span>
          <span class="preview-image-cell-trigger">＋</span>
        </div>
        <div v-else-if="field.specialSettings.displayMode === 'list'" class="preview-image-list">
          <div class="preview-image-list-item">
            <span class="preview-image-mini"></span>
            <span class="preview-image-name">image_01.png</span>
            <span class="preview-image-size">1.2MB</span>
          </div>
          <div class="preview-image-list-item">
            <span class="preview-image-mini"></span>
            <span class="preview-image-name">image_02.jpg</span>
            <span class="preview-image-size">860KB</span>
          </div>
          <div class="preview-box preview-picker preview-image-list-upload">
            +
            {{ String(field.specialSettings.buttonText || '').trim() || '上传图片' }}
          </div>
        </div>
        <div v-else class="preview-image-card">
          <span class="preview-image-thumb">图片1</span>
          <span class="preview-image-thumb">图片2</span>
          <span class="preview-image-upload">+</span>
        </div>
      </div>

      <DesignerDivider
        v-else-if="field.type === 'divider'"
        class="preview-divider"
        :field="field"
      />

      <div
        v-else-if="field.type === 'rich_text'"
        class="preview-richtext-wrap"
        :class="{ 'preview-richtext-wrap--locked': !isReadonly }"
      >
        <RichTextEditor
          v-model="richTextPreviewHtml"
          :readonly="true"
          :show-toolbar="true"
          :min-height="Number(field.specialSettings.minHeight ?? 240)"
          placeholder="请输入内容"
        />
      </div>

      <div v-else-if="field.type === 'serial_number'" class="preview-box preview-input">
        <span>{{ getSerialPreview(field) || '自动生成编号' }}</span>
        <span>自动</span>
      </div>

      <div v-else class="preview-box preview-input">
        <span>{{ getPlaceholder(field) }}</span>
      </div>

      <div v-if="getPreviewLimitText(field)" class="preview-limit">
        {{ getPreviewLimitText(field) }}
      </div>
      <div v-if="getFormulaPreviewText(field)" class="preview-limit">
        计算公式：{{ getFormulaPreviewText(field) }}
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.canvas-field {
  min-width: 0;
  padding: var(--fd-space-sm, 8px) 10px;
  border: 1px solid var(--fd-border-field, #e3eaf3);
  border-radius: var(--fd-field-radius, 12px);
  background: var(--fd-bg-card, #fff);
  transition:
    border-color var(--fd-transition-fast, 0.16s ease),
    background-color var(--fd-transition-fast, 0.16s ease),
    box-shadow var(--fd-transition-fast, 0.16s ease);
  position: relative;
  cursor: pointer;
  &--nested {
    padding: 0;
    border-radius: 0;
    background: var(--fd-bg-card, #fff);
    border-color: var(--fd-border, #e5eaf3);
    box-shadow: none;
  }
  &--container {
    padding: 10px var(--fd-space-md, 12px);
    border-color: var(--fd-border-container, #d5e0f2);
    background: var(--fd-field-container-bg, #fcfdff);
  }
  &--active {
    background: var(--fd-primary-bg);
    border-color: var(--fd-primary-border);
    box-shadow: 0 0 0 2px var(--fd-primary-ring);
  }
  &--hidden {
    opacity: 0.58;
  }
  &--readonly {
    cursor: default;
  }
}

.canvas-field:not(.canvas-field--nested):not(.canvas-field--readonly):hover {
  background: var(--fd-field-hover-bg);
  border-color: var(--fd-border-hover);
  box-shadow: var(--fd-shadow-sm);
}

.canvas-field--container:not(.canvas-field--readonly):hover {
  border-color: var(--fd-border-chip-hover);
}

.canvas-field__head {
  margin-bottom: 8px;
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
}

.canvas-field__head-main {
  min-width: 0;
  flex: 1;
}

.canvas-field__label-row {
  min-width: 0;
  display: flex;
  align-items: baseline;
  gap: 8px;
}

/* 子表内选择数据的分列表头：占位宽度需与单元格内触发按钮、各展示字段格一致 */
.canvas-field__subform-col-labels {
  min-width: 0;
  display: flex;
  align-items: center;
  overflow: hidden;
}

.canvas-field__subform-col-labels-spacer {
  flex: 0 0 34px;
  width: 34px;
}

.canvas-field__subform-col-label {
  box-sizing: border-box;
  padding: 0 10px;
  font-size: var(--fd-font-sm, 12px);
  font-weight: 700;
  color: var(--fd-text-title, #2f384b);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.canvas-field__description {
  margin: 4px 0 0;
  padding: 0;
  font-size: var(--fd-font-xs, 11px);
  line-height: 1.45;
  color: var(--el-text-color-secondary);
  white-space: pre-wrap;
  word-break: break-word;
}

.canvas-field__relation-hint {
  margin: 4px 0 0;
  padding: 0;
  font-size: var(--fd-font-xs, 11px);
  line-height: 1.35;
  color: var(--fd-text-hint);
}

.canvas-field__label {
  min-width: 0;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--fd-font-sm, 12px);
  font-weight: 700;
  color: var(--fd-text-title, #2f384b);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.canvas-field__type {
  font-size: 10px;
  color: var(--el-text-color-secondary);
}

.canvas-field__actions {
  display: flex;
  align-items: center;
  gap: 4px;
  flex-shrink: 0;
  align-self: center;
  opacity: 0;
  transition: opacity 0.18s ease;
}

.canvas-field__actions--divider {
  position: absolute;
  top: 6px;
  right: 8px;
  z-index: 2;
}

.canvas-field:not(.canvas-field--readonly):hover .canvas-field__actions,
.canvas-field--active .canvas-field__actions {
  opacity: 1;
}

.canvas-field__action-btn {
  width: 24px;
  height: 24px;
  border-radius: 7px;
  border: 1px solid #dbe3f0;
  background: #fff;
  color: #7f8aa3;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  font-size: 13px;
  line-height: 1;
  padding: 0;
}

.canvas-field__action-btn:hover {
  border-color: var(--fd-border-hover);
  color: var(--fd-primary);
  background: var(--fd-field-hover-bg);
}

.canvas-field__action-btn--danger:hover {
  color: var(--el-color-danger);
}

.canvas-field__body {
  min-width: 0;
}

.preview-box {
  width: 100%;
  min-height: 36px;
  border: 1px solid #dfe5f0;
  border-radius: 8px;
  background: #fff;
}

.preview-input {
  min-height: 36px;
  padding: 0 10px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  color: #8a93a8;
  font-size: 12px;
}

.preview-select {
  color: #8d97a8;
}

.preview-textarea {
  min-height: 120px;
  align-items: flex-start;
  justify-content: flex-start;
  padding-top: 10px;
}

.preview-picker {
  min-height: 42px;
  border-style: dashed;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #7f8aa3;
  font-size: 12px;
}

.preview-options {
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.preview-options.preview-options--horizontal {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 96px), 1fr));
  align-items: start;
  justify-items: stretch;
  gap: 8px 12px;
}

.preview-options--horizontal > .preview-option-row,
.preview-radio-group--horizontal > .preview-option-row {
  width: 100%;
  max-width: 100%;
  min-width: 0;
}

.preview-options--interactive {
  cursor: default;
}

.preview-radio-group {
  display: flex;
  flex-direction: column;
  gap: 4px;
  width: 100%;
}

.preview-radio-group.preview-radio-group--horizontal {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 96px), 1fr));
  align-items: start;
  justify-items: stretch;
  gap: 8px 12px;
  font-size: var(--el-font-size-base, 14px);
  line-height: 1.4;
}

.preview-radio-group :deep(.el-radio) {
  margin-right: 0;
}

.preview-radio-group--horizontal :deep(.el-radio) {
  width: 100%;
  height: auto;
  max-width: 100%;
  min-width: 0;
  white-space: normal;
  align-items: flex-start;
}

.preview-radio-group--horizontal :deep(.el-radio__input),
.preview-radio-group--horizontal :deep(.el-radio__inner) {
  flex: none;
}

.preview-radio-group--horizontal :deep(.el-radio__inner) {
  width: var(--el-radio-input-width, 14px);
  height: var(--el-radio-input-height, 14px);
}

.preview-radio-group--horizontal :deep(.el-radio__label) {
  min-width: 0;
  white-space: normal;
  overflow-wrap: anywhere;
}

.preview-option-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  max-width: 100%;
  min-width: 0;
  font-size: 11px;
  color: var(--el-text-color-regular);
}

.preview-option-row > span:last-child {
  min-width: 0;
  overflow-wrap: anywhere;
}

.preview-option-row--interactive {
  display: block;
}

.preview-option-dot {
  flex: none;
  width: 12px;
  height: 12px;
  margin-top: 1px;
  box-sizing: border-box;
  border: 1px solid #cbd5e1;
}

.preview-option-dot--radio {
  border-radius: 50%;
}

.preview-option-dot--check {
  border-radius: 4px;
}

.preview-image-card {
  padding: 10px;
  border: 1px dashed var(--el-border-color);
  border-radius: 12px;
  background: #fbfcfd;
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
}

.preview-image-thumb,
.preview-image-upload {
  width: 70px;
  height: 70px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
}

.preview-image-thumb {
  border: 1px solid #d9e1ea;
  background: linear-gradient(135deg, #eef4fb 0%, #dfe8f6 100%);
  color: #8aa0bb;
}

.preview-image-upload {
  border: 1px dashed #cfd8e3;
  background: #fff;
  color: var(--el-text-color-secondary);
}

.preview-image-cell {
  display: flex;
  align-items: center;
  gap: 4px;
}

.preview-image-cell-thumb {
  flex-shrink: 0;
  width: 22px;
  height: 22px;
  border: 1px solid #d9e1ea;
  border-radius: 3px;
  background: linear-gradient(135deg, #eef4fb 0%, #dfe8f6 100%);
}

.preview-image-cell-trigger {
  box-sizing: border-box;
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 26px;
  margin-left: auto;
  border: 1px solid #cfd8e3;
  border-radius: 4px;
  background: #fff;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  line-height: 1;
}

.preview-image-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.preview-image-list-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border: 1px solid var(--el-border-color);
  border-radius: 12px;
  background: #fff;
}

.preview-image-mini {
  width: 22px;
  height: 22px;
  border-radius: 6px;
  background: linear-gradient(135deg, #eef4fb 0%, #dfe8f6 100%);
  border: 1px solid #d9e1ea;
  flex-shrink: 0;
}

.preview-image-name {
  flex: 1;
  min-width: 0;
  font-size: 12px;
  color: var(--el-text-color-regular);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.preview-image-size {
  flex: 0 0 auto;
  font-size: 12px;
  color: #98a2b3;
}

.preview-image-list-upload {
  min-height: 56px;
}

.preview-divider {
  width: 100%;
}

.preview-richtext {
  min-height: 96px;
  padding: 12px;
  color: var(--el-text-color-secondary);
  font-size: 11px;
  display: flex;
  align-items: center;
}

.preview-richtext-wrap {
  width: 100%;
}

/* 设计画布中只读展示：避免编辑器抢点击/拖拽事件 */
.preview-richtext-wrap.preview-richtext-wrap--locked :deep(.w-e-toolbar),
.preview-richtext-wrap.preview-richtext-wrap--locked :deep(.w-e-text-container),
.preview-richtext-wrap.preview-richtext-wrap--locked :deep(.w-e-scroll) {
  pointer-events: none;
  user-select: none;
}

.preview-limit {
  margin-top: 6px;
  font-size: 10px;
  color: var(--el-text-color-secondary);
  text-align: right;
}

.canvas-field__nest {
  margin-top: 4px;
  padding: 10px;
  border-radius: 8px;
  border: 1px dashed #dbe3f0;
  background: #f9fbff;
  &--tabs {
    padding: 0;
    border: none;
    background: transparent;
  }
  &--subform {
    border-radius: 12px;
    border-color: #c8d6f5;
    background: linear-gradient(180deg, #f8fbff 0%, #f3f7ff 100%);
  }
}

.canvas-field__type-badge {
  display: inline-flex;
  align-items: center;
  margin-left: 6px;
  padding: 1px 6px;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 600;
  line-height: 1.4;
  color: #4f6ef7;
  background: rgb(91 124 242 / 12%);
}

.canvas-field__nest-grid {
  display: grid;
  gap: 8px;
  min-height: 48px;
  &.cols-1 {
    grid-template-columns: 1fr;
  }
  &.cols-2 {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  &.cols-3 {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  &.cols-4 {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
  &.cols-12 {
    grid-template-columns: repeat(12, minmax(0, 1fr));
  }
}

/* Tabs 可拖拽根节点：min-height + 底留白在 Sortable 根上，避免高度塌陷与命中区错位 */
.canvas-field__nest--tabs .canvas-field__nest-grid--tabs-draggable {
  box-sizing: border-box;
  align-content: start;
  contain: layout;
  min-height: 200px;
  padding-bottom: calc(8px + 100px);
}

.canvas-field__nest--tabs .canvas-field__nest-grid--tabs-draggable > :deep(.canvas-field) {
  width: 100%;
  min-width: 0;
}

// 标签页中的字段沿用卡片留白；子表单元格继续使用紧凑样式。
.canvas-field:not(.canvas-field--runtime-bare)
  .canvas-field__nest--tabs
  :deep(.canvas-field--tab-child:not(.canvas-field--runtime-bare)) {
  padding: 8px 10px;
  border-radius: 10px;
}

.canvas-field__tabs-missing {
  min-height: 180px;
}

.canvas-field__tab-pane-empty {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  justify-content: center;
  margin: 0;
  pointer-events: none;
}

/* 设计画布专用：固定列宽、列内 label、Sortable 幽灵态。预览 runtime-cube 时由 cube-subform-column-preview.scss 与表头行对齐 */
.subform-table:not(.subform-table--runtime-cube) {
  .subform-row {
    display: flex;
    align-items: stretch;
    gap: 0;
    min-height: 62px;
    min-width: max-content;
    flex: 1;
  }

  .subform-row--empty {
    min-height: 84px;
  }

  display: flex;
  align-items: stretch;
  gap: 0;
  overflow-x: auto;
  padding-bottom: 4px;
  scrollbar-width: thin;
  scrollbar-color: #b7c0d1 #eef2f8;

  &::-webkit-scrollbar {
    height: 8px;
  }

  &::-webkit-scrollbar-track {
    background: #eef2f8;
    border-radius: 99px;
  }

  &::-webkit-scrollbar-thumb {
    background: #b7c0d1;
    border-radius: 99px;
  }

  .subform-index-col {
    width: 56px;
    min-width: 56px;
    border: 1px solid var(--el-border-color);
    border-right: none;
    border-radius: 8px 0 0 8px;
    background: #fff;
    overflow: hidden;
  }

  .subform-index-head {
    height: 30px;
    border-bottom: 1px solid var(--el-border-color);
    background: #edf1f7;
  }

  .subform-index-body {
    min-height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    color: #475067;
  }

  .subform-cell {
    width: 148px;
    min-width: 148px;
    max-width: none;
    flex: 0 0 auto;
    border: 1px solid var(--el-border-color);
    border-left: none;
    border-radius: 0;
    background: #fff;
    overflow: hidden;
    position: relative;
  }

  .subform-cell:last-child {
    border-radius: 0 8px 8px 0;
  }

  .subform-cell::after {
    content: '';
    position: absolute;
    inset: 0;
    border: 1px solid transparent;
    border-radius: inherit;
    pointer-events: none;
    transition: border-color 0.16s ease;
  }

  .subform-cell:hover::after {
    border-color: #c7d4ee;
  }

  .subform-cell.selected::after {
    border-color: rgb(91 124 242 / 38%);
    box-shadow: 0 0 0 2px rgb(91 124 242 / 12%);
  }

  .subform-cell.subw-half {
    width: 74px;
    min-width: 74px;
  }

  .subform-cell.subw-standard {
    width: 148px;
    min-width: 148px;
  }

  .subform-cell.subw-double {
    width: 296px;
    min-width: 296px;
  }

  .subform-placeholder-cell {
    flex: 1;
    min-width: 240px;
    min-height: 84px;
    border: 1px dashed #b8c8e8;
    border-left: none;
    border-radius: 0 8px 8px 0;
    background: #fbfdff;
    color: var(--el-text-color-secondary);
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 16px;
  }

  .subform-empty-state__icon {
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    color: #5b7cf2;
    background: rgb(91 124 242 / 10%);
  }

  .subform-empty-state__text {
    min-width: 0;
  }

  .subform-empty-state__title {
    margin: 0 0 2px;
    font-size: 12px;
    font-weight: 600;
    color: #475569;
  }

  .subform-empty-state__hint {
    margin: 0;
    font-size: 11px;
    line-height: 1.5;
    color: #94a3b8;
  }

  .subform-cell :deep(.canvas-field) {
    padding: 0;
    border: none;
    border-radius: 0;
    background: transparent;
    box-shadow: none;
  }

  .subform-cell :deep(.canvas-field--nested) {
    min-height: 0;
  }

  .subform-cell :deep(.canvas-field--nested .canvas-field__type-badge) {
    display: none;
  }

  .subform-cell :deep(.canvas-field--active) {
    background: rgb(91 124 242 / 8%);
    border-color: rgb(91 124 242 / 38%);
    box-shadow: 0 0 0 2px rgb(91 124 242 / 12%);
  }

  .subform-cell :deep(.canvas-field__head) {
    margin-bottom: 0;
    min-height: 30px;
    padding: 0 6px;
    border-bottom: 1px solid var(--el-border-color);
    background: #edf1f7;
  }

  .subform-cell :deep(.canvas-field__label) {
    font-size: 11px;
    font-weight: 600;
    color: #354155;
  }

  .subform-cell :deep(.canvas-field__body) {
    position: relative;
    padding: 5px;
    padding-bottom: 20px;
  }

  .subform-cell :deep(.canvas-field__actions) {
    gap: 4px;
  }

  .subform-cell :deep(.canvas-field__action-btn) {
    width: 22px;
    height: 22px;
    border-radius: 6px;
    font-size: 12px;
  }

  .subform-cell :deep(.preview-box) {
    border-radius: 6px;
  }

  .subform-cell :deep(.preview-limit) {
    position: absolute;
    right: 6px;
    bottom: 4px;
    margin: 0;
    text-align: right;
  }

  .subform-cell :deep(.preview-input),
  .subform-cell :deep(.preview-select) {
    min-height: 30px;
    height: 30px;
    padding: 0 7px;
    font-size: 11px;
  }

  .subform-cell :deep(.preview-picker) {
    min-height: 30px;
    height: 30px;
    padding: 0 7px;
    border-style: solid;
    justify-content: flex-start;
    font-size: 11px;
  }

  .subform-cell :deep(.preview-textarea) {
    min-height: 30px;
    height: 30px;
    padding-top: 0;
    align-items: center;
  }

  .subform-cell :deep(.preview-options) {
    padding: 6px 8px;
    gap: 4px;
  }

  .subform-cell :deep(.preview-option-row) {
    font-size: 12px;
  }

  .subform-row :deep(.subform-sortable-ghost) {
    opacity: 1 !important;
    position: relative;
  }

  .subform-row :deep(.subform-sortable-ghost.subw-half) {
    width: 74px !important;
    min-width: 74px !important;
    max-width: 74px !important;
  }

  .subform-row :deep(.subform-sortable-ghost.subw-standard) {
    width: 148px !important;
    min-width: 148px !important;
    max-width: 148px !important;
  }

  .subform-row :deep(.subform-sortable-ghost.subw-double) {
    width: 296px !important;
    min-width: 296px !important;
    max-width: 296px !important;
  }

  .subform-row :deep(.subform-sortable-ghost::before) {
    content: '';
    position: absolute;
    left: -5px;
    top: 6px;
    bottom: 6px;
    width: 2px;
    border-radius: 99px;
    background: #5b7cf2;
  }

  .subform-row :deep(.subform-sortable-drag.subw-half),
  .subform-row :deep(.subform-sortable-chosen.subw-half) {
    width: 74px !important;
    min-width: 74px !important;
    max-width: 74px !important;
  }

  .subform-row :deep(.subform-sortable-drag.subw-standard),
  .subform-row :deep(.subform-sortable-chosen.subw-standard) {
    width: 148px !important;
    min-width: 148px !important;
    max-width: 148px !important;
  }

  .subform-row :deep(.subform-sortable-drag.subw-double),
  .subform-row :deep(.subform-sortable-chosen.subw-double) {
    width: 296px !important;
    min-width: 296px !important;
    max-width: 296px !important;
  }

  .subform-row :deep(.subform-sortable-ghost .canvas-field) {
    border: 1px dashed #7c9bff !important;
    border-radius: 8px !important;
    background: #f5f8ff !important;
    transition: none !important;
  }

  .subform-row :deep(.subform-sortable-ghost .canvas-field__head) {
    min-height: 28px;
    padding: 0 8px;
    border-bottom: none;
    background: transparent;
  }

  .subform-row :deep(.subform-sortable-ghost .canvas-field__label) {
    color: #4662bb;
    font-size: 12px;
  }

  .subform-row :deep(.subform-sortable-ghost .canvas-field__actions),
  .subform-row :deep(.subform-sortable-ghost .canvas-field__body),
  .subform-row :deep(.subform-sortable-ghost .preview-limit) {
    display: none !important;
  }

  .subform-row :deep(.subform-sortable-chosen .canvas-field__actions),
  .subform-row :deep(.subform-sortable-drag .canvas-field__actions) {
    opacity: 0;
  }

  .subform-row:has(.subform-sortable-ghost) .subform-cell:not(.subform-sortable-ghost),
  .subform-row:has(.subform-sortable-ghost) .subform-placeholder-cell {
    opacity: 0.62;
  }

  /* 方案A：操作按钮只跟随当前选中列，不因 hover 在其他列出现 */
  .subform-cell :deep(.canvas-field:not(.canvas-field--active) .canvas-field__actions) {
    opacity: 0 !important;
    pointer-events: none;
  }

  .subform-row :deep(.subform-sortable-chosen .canvas-field),
  .subform-row :deep(.subform-sortable-drag .canvas-field),
  .subform-row :deep(.subform-sortable-ghost .canvas-field) {
    transition: none !important;
  }

  .subform-row :deep(.subform-sortable-chosen .canvas-field:hover),
  .subform-row :deep(.subform-sortable-drag .canvas-field:hover),
  .subform-row :deep(.subform-sortable-ghost .canvas-field:hover) {
    background: transparent !important;
  }

  .subform-row :deep(.subform-sortable-chosen .canvas-field__head),
  .subform-row :deep(.subform-sortable-drag .canvas-field__head),
  .subform-row :deep(.subform-sortable-ghost .canvas-field__head) {
    transition: none !important;
  }

  .subform-row :deep(.subform-sortable-chosen .preview-box),
  .subform-row :deep(.subform-sortable-drag .preview-box),
  .subform-row :deep(.subform-sortable-ghost .preview-box) {
    transition: none !important;
  }
}

.canvas-field__nest-grid :deep(.tabs-sortable-ghost) {
  opacity: 1 !important;
}

.canvas-field__nest-grid :deep(.tabs-sortable-ghost .canvas-field),
.canvas-field__nest-grid :deep(.tabs-sortable-chosen .canvas-field),
.canvas-field__nest-grid :deep(.tabs-sortable-drag .canvas-field) {
  transition: none !important;
}

.canvas-field__nest-grid :deep(.tabs-sortable-ghost .canvas-field) {
  /* 不用会挤占盒模型的 border 做 ghost，避免插入位抖动；高亮用 outline + 内阴影 */
  border-color: transparent !important;
  outline: 2px dashed rgba(124, 155, 255, 0.95);
  outline-offset: -2px;
  box-shadow: inset 0 0 0 1px rgba(124, 155, 255, 0.35);
  background: rgba(245, 248, 255, 0.96) !important;
}

.canvas-field__nest-grid :deep(.tabs-sortable-chosen .canvas-field__actions),
.canvas-field__nest-grid :deep(.tabs-sortable-drag .canvas-field__actions) {
  opacity: 0;
}

.subform-actions {
  margin-top: 10px;
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.subform-action-btn {
  width: 28px;
  height: 28px;
  border: 1px solid var(--el-border-color);
  border-radius: 7px;
  background: #fff;
  color: #9aa4ba;
  cursor: default;
  padding: 0;
}

.canvas-field__tabs {
  :deep(.el-tab-pane) {
    position: relative;
  }
  :deep(.el-tabs__header) {
    margin-bottom: 0;
  }
  :deep(.el-tabs__item) {
    font-size: 12px;
  }
  &--custom {
    :deep(.el-tabs__item.is-active) {
      color: var(--tabs-accent);
    }
    :deep(.el-tabs__active-bar) {
      background-color: var(--tabs-accent);
    }
  }
  :deep(.el-tabs__content) {
    padding: 14px 14px 20px 12px;
    background: #fafcff;
  }
}

/* 设计态：Tabs 内容区最小高度，减少拖拽中 TabPane 因占位变化上下跳 */
.canvas-field:not(.canvas-field--runtime-bare) .canvas-field__tabs :deep(.el-tab-pane) {
  min-height: 200px;
}

.canvas-field:not(.canvas-field--runtime-bare) .canvas-field__tabs :deep(.el-tabs__content) {
  min-height: 260px;
}

.canvas-field.canvas-field--runtime-bare
  .canvas-field__nest--tabs
  .canvas-field__nest-grid--tabs-draggable {
  min-height: 0;
  contain: none;
  padding-bottom: 8px;
}

.canvas-field.canvas-field--runtime-bare .canvas-field__tabs :deep(.el-tabs__content) {
  padding: 10px 10px 12px 8px;
  min-width: 0;
  overflow-x: auto;
}

/* CUBE / 运行态预览：去掉字段外壳线框与留白（根与子级由 runtimeBare 向下传递） */
.canvas-field.canvas-field--runtime-bare {
  padding: 0;
  margin: 0;
  border: none;
  border-radius: 0;
  background: transparent;
  box-shadow: none;

  &:hover,
  &.canvas-field--active {
    background: transparent;
    border-color: transparent;
    box-shadow: none;
  }

  &.canvas-field--nested {
    border: none;
    background: transparent;
  }
}

.canvas-field.canvas-field--runtime-bare .canvas-field__head {
  margin: 0 0 10px;
  padding: 0;
}

.canvas-field.canvas-field--runtime-bare .canvas-field__relation-hint {
  margin: 4px 0 0;
}

.canvas-field.canvas-field--runtime-bare .canvas-field__description {
  font-size: 12px;
  line-height: 1.5;
}

.canvas-field.canvas-field--runtime-bare .canvas-field__label {
  font-size: 13px;
  font-weight: 650;
  color: #1f2937;
}

.canvas-field.canvas-field--runtime-bare .canvas-field__nest {
  margin: 0;
  padding: 0;
  border: none;
  border-radius: 0;
  background: transparent;
}

.canvas-field.canvas-field--runtime-bare .canvas-field__nest-grid {
  gap: var(--cube-form-grid-row-gap) var(--cube-form-grid-col-gap);
}

.canvas-field.canvas-field--runtime-bare .canvas-field__tab-pane-empty {
  margin: 0;
  padding: 10px 0;
}

.canvas-field.canvas-field--runtime-bare .preview-box {
  margin: 0;
  padding: 8px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: var(--cube-form-control-radius);
  background: var(--el-fill-color-blank);
}

.canvas-field.canvas-field--runtime-bare .preview-input,
.canvas-field.canvas-field--runtime-bare .preview-select,
.canvas-field.canvas-field--runtime-bare .preview-textarea {
  min-height: 36px;
  padding: 0 4px;
  align-items: center;
}

.canvas-field.canvas-field--runtime-bare .preview-textarea {
  min-height: 96px;
  align-items: flex-start;
  padding-top: 8px;
}

.canvas-field.canvas-field--runtime-bare .preview-options {
  padding: 8px 10px;
  margin: 0;
  gap: 8px 12px;
}

.canvas-field.canvas-field--runtime-bare .preview-picker {
  min-height: 40px;
  padding: 0 12px;
  border: 1px dashed var(--el-border-color);
  border-radius: 8px;
  background: var(--el-fill-color-blank);
}

.canvas-field.canvas-field--runtime-bare .preview-limit {
  margin: 0;
  padding: 0;
  text-align: left;
}

.canvas-field.canvas-field--runtime-bare .preview-image-card,
.canvas-field.canvas-field--runtime-bare .preview-image-list-item {
  margin: 0;
  padding: 8px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-fill-color-blank);
}

.canvas-field.canvas-field--runtime-bare .preview-divider {
  padding-top: 0;
}

.canvas-field.canvas-field--runtime-bare .preview-richtext-wrap {
  margin: 0;
  padding: 0;
}
</style>
