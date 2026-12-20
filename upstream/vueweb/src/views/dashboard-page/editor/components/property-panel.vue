<script setup lang="ts">
/* eslint-disable no-continue -- 明细字段按主表/子表分组时用 continue 更直观 */
import { computed, onUnmounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  COUNTER_MODE_OPTIONS,
  COUNTER_NUMERIC_DISPLAY_FORMAT_OPTIONS,
  COUNTER_START_MODE_OPTIONS,
  COUNTER_STEP_PERIOD_OPTIONS,
  type CounterDisplayFormat,
  type CounterMode,
  type CounterOnReach,
  type CounterStartMode,
  type CounterStepPeriod,
  defaultDisplayFormatForMode,
  normalizeCounterStepValue,
} from '../../utils/counter';
import {
  aggregationOptionsForFieldType,
  coerceAggregation,
  coerceMetricRefs,
  defaultAggregationForFieldType,
  aggregationLabel as formatAggregationLabel,
  isDateDimensionFieldType,
  isMetricFieldType,
  normalizeMetricCalculation,
  reconcileWidgetComparisonMetrics,
} from '../../utils/aggregation';
import { TABLE_ROW_LIMIT_OPTIONS, coerceTableRowLimit } from '../../utils/table-row-limit';
import { DASHBOARD_DECIMAL_OPTIONS } from '../../utils/number-format';
import {
  FILTER_AND_HINT,
  filterFieldMatchesKind,
  filterNeedsValue,
  hasOverlappingFilterTargets,
  normalizeFilterOperator,
  filterOperatorOptions as optionsForFilterKind,
  widgetUsesDetailedComponentFilters,
} from '../../utils/filter';
import {
  findCatalogField,
  findMappedCatalogField,
  flattenDashboardFields,
  formatDashboardFieldLabel,
  listCommonCatalogFields,
  listDashboardFieldOptions,
  listDataFactoryFlowOptions,
  listFormDashboardDatasets,
  loadDashboardDatasetFields,
  parseDashboardDatasetRef,
  resolveDashboardFieldLabel,
} from '../../services/dashboard-datasets';
import {
  type DashboardCatalogStatus,
  filterCatalogsReady,
  resolveFilterFieldSync,
  shouldRequestFieldCatalog,
} from '../../utils/filter-field-sync';
import {
  effectiveWidgetDatasetId,
  isLinkableDashboardWidget,
} from '../../services/dashboard-query-engine';
import {
  PIE_CATEGORY_OVERFLOW_HINT,
  showPieCategoryOverflowHint,
} from '../../utils/pie-category-count';
import {
  DASHBOARD_THEME_PRESET_OPTIONS,
  type DashboardAggregation,
  type DashboardDataset,
  type DashboardDatasetField,
  type DashboardDateGranularity,
  type DashboardFieldRef,
  type DashboardFilterCond,
  type DashboardMetricCalculation,
  type DashboardMetricRef,
  type DashboardSchema,
  type DashboardThemePreset,
  type DashboardWidget,
  applyBuiltInThemeToWidget,
  resolveBuiltInThemePreset,
  resolveDashboardThemeSurface,
  themeShowsWidgetBorder,
} from '../../types/schema';
import DashboardColorField from './color-field.vue';

const DashboardColorPicker = DashboardColorField;

defineOptions({ name: 'DashboardPropertyPanel' });

/** 主题下拉顺序：内置主题 → 自定义 */
const THEME_PRESET_OPTIONS = DASHBOARD_THEME_PRESET_OPTIONS;

const props = defineProps<{
  widget: DashboardWidget | null;
  schema: DashboardSchema;
  canvasStyle?: boolean;
  systemAppId?: number;
  /** 当前组件合并前的分类数。null 表示还没有成功查询。 */
  pieCategoryCount?: number | null;
}>();

const emit = defineEmits<{
  copy: [widget: DashboardWidget];
  delete: [widgetId: string];
}>();

type InspectorTab = 'data' | 'chartStyle';

const FILTER_KINDS = [
  { label: '普通筛选', value: 'dropdown' },
  { label: '区间筛选', value: 'range' },
  { label: '时间筛选', value: 'time' },
];

type ProgressMetricSlot = 'currentValueField' | 'targetValueField';

type BindingSlotName =
  | 'dimensions'
  | 'metrics'
  | 'currentValueField'
  | 'targetValueField'
  | 'detailFields';

type BindingSlotConfig = {
  label: string;
  min: number;
  max: number;
  empty: string;
};

type WidgetBindingConfig = Partial<Record<BindingSlotName, BindingSlotConfig>> & {
  combo?: boolean;
};

const WIDGET_BINDING_CONFIG: Record<string, WidgetBindingConfig> = {
  metric: {
    metrics: { label: '指标', min: 1, max: 3, empty: '请选择指标字段，最多 3 个' },
  },
  bar: {
    dimensions: { label: '维度', min: 1, max: 2, empty: '请选择维度字段，最多 2 个' },
    metrics: { label: '指标', min: 1, max: Number.POSITIVE_INFINITY, empty: '请选择指标字段' },
    combo: true,
  },
  line: {
    dimensions: { label: '维度', min: 1, max: 2, empty: '请选择维度字段，最多 2 个' },
    metrics: { label: '指标', min: 1, max: Number.POSITIVE_INFINITY, empty: '请选择指标字段' },
    combo: true,
  },
  pie: {
    dimensions: { label: '分类维度', min: 1, max: 1, empty: '请选择分类维度，最多 1 个' },
    metrics: { label: '指标', min: 1, max: 1, empty: '请选择指标字段，最多 1 个' },
  },
  ranking: {
    dimensions: { label: '排行维度', min: 1, max: 2, empty: '请选择排行维度，最多 2 个' },
    metrics: { label: '排序指标', min: 1, max: 1, empty: '请选择排序指标，最多 1 个' },
  },
  table: {
    detailFields: { label: '显示字段', min: 1, max: 24, empty: '请选择需要展示的字段，最多 24 个' },
  },
  progress: {
    currentValueField: {
      label: '当前值',
      min: 1,
      max: Number.POSITIVE_INFINITY,
      empty: '请选择指标字段',
    },
    targetValueField: {
      label: '目标值',
      min: 1,
      max: Number.POSITIVE_INFINITY,
      empty: '请选择指标字段',
    },
    dimensions: {
      label: '分组维度',
      min: 0,
      max: 10,
      empty: '请选择分组字段，可添加多个，最多 10 个',
    },
  },
};

const formDatasets = ref<DashboardDataset[]>([]);
const dataFactoryDatasets = ref<DashboardDataset[]>([]);
/** 数据流 datasetId → 最近一次成功物化时间 */
const dataFactoryUpdatedAt = ref<Record<string, string>>({});
const fieldsByDatasetId = ref<Record<string, DashboardDatasetField[]>>({});
const fieldCatalogStatus = ref<Record<string, DashboardCatalogStatus>>({});
const formCatalogStatus = ref<DashboardCatalogStatus>('idle');
const dataFactoryCatalogStatus = ref<DashboardCatalogStatus>('idle');
const datasetsLoading = ref(false);
let filterPanelAlive = true;
const filterLinkBaseline = ref('');
const filterRelinkPending = ref(false);
let formCatalogSeq = 0;
let dataFactoryCatalogSeq = 0;
const fieldCatalogSeq: Record<string, number> = {};

onUnmounted(() => {
  filterPanelAlive = false;
});

function emptyBinding(): DashboardWidget['dataBinding'] {
  return { dimensions: [], metrics: [], filters: [], filterMatchMode: 'all' };
}

/**
 * 数据源类型：表单 / 数据工厂。
 * 切换类型会清空已绑定数据集与字段绑定，两类数据源的 sourceId 与字段 key 互不通用。
 */
const dataSourceType = computed({
  get: (): 'form' | 'data_factory' =>
    props.widget?.dataSource?.sourceType === 'data_factory' ? 'data_factory' : 'form',
  set: (value: 'form' | 'data_factory') => {
    const widget = props.widget;
    if (!widget) return;
    if (dataSourceType.value === value) return;
    widget.dataSource = { sourceType: value, sourceId: '', sourceName: '' };
    widget.datasetId = undefined;
    widget.dataBinding = emptyBinding();
    if (value === 'data_factory') {
      loadDataFactoryCatalog().catch(() => {});
    }
  },
});

function datasetFromCache(datasetId: string): DashboardDataset | null {
  if (!datasetId) return null;
  const listed =
    formDatasets.value.find((item) => item.datasetId === datasetId) ??
    dataFactoryDatasets.value.find((item) => item.datasetId === datasetId);
  if (!listed) return null;
  return {
    ...listed,
    fields: fieldsByDatasetId.value[datasetId] ?? listed.fields,
  };
}

const datasetOptions = computed(() =>
  dataSourceType.value === 'data_factory'
    ? [...dataFactoryDatasets.value]
    : [...formDatasets.value],
);

const datasetPlaceholder = computed(() =>
  dataSourceType.value === 'data_factory' ? '选择本系统数据流' : '选择本系统表单',
);

const datasetEmptyHint = computed(() => {
  if (datasetsLoading.value || datasetOptions.value.length) return '';
  return dataSourceType.value === 'data_factory'
    ? '当前应用没有可用数据流：需要已发布且已成功更新过数据的数据流。'
    : '';
});

/** 数据工厂数据源展示最近一次物化时间，提醒仪表盘读的是快照而不是实时数据。 */
const datasetUpdatedHint = computed(() => {
  if (dataSourceType.value !== 'data_factory') return '';
  const time = dataFactoryUpdatedAt.value[props.widget?.dataSource?.sourceId ?? ''] ?? '';
  return time ? `数据最后更新 ${time}` : '';
});

const currentDataset = computed(() => datasetFromCache(props.widget?.dataSource?.sourceId ?? ''));

async function loadFormCatalog(): Promise<void> {
  const systemAppId = Math.trunc(props.systemAppId ?? 0);
  formCatalogSeq += 1;
  const seq = formCatalogSeq;
  if (systemAppId <= 0) {
    formDatasets.value = [];
    formCatalogStatus.value = 'idle';
    return;
  }
  formCatalogStatus.value = 'loading';
  datasetsLoading.value = true;
  try {
    const datasets = await listFormDashboardDatasets(systemAppId);
    if (!filterPanelAlive || seq !== formCatalogSeq) return;
    formDatasets.value = datasets;
    formCatalogStatus.value = 'success';
  } catch (error) {
    if (!filterPanelAlive || seq !== formCatalogSeq) return;
    formDatasets.value = [];
    formCatalogStatus.value = 'error';
    ElMessage.error(error instanceof Error ? error.message : '加载数据源失败');
  } finally {
    if (seq === formCatalogSeq) datasetsLoading.value = false;
  }
}

/** 数据工厂数据源：只列已发布且有最近一次成功物化输出的数据流。 */
async function loadDataFactoryCatalog(): Promise<void> {
  const systemAppId = Math.trunc(props.systemAppId ?? 0);
  dataFactoryCatalogSeq += 1;
  const seq = dataFactoryCatalogSeq;
  if (systemAppId <= 0) {
    dataFactoryDatasets.value = [];
    dataFactoryCatalogStatus.value = 'idle';
    return;
  }
  dataFactoryCatalogStatus.value = 'loading';
  datasetsLoading.value = true;
  try {
    const flows = await listDataFactoryFlowOptions(systemAppId);
    if (!filterPanelAlive || seq !== dataFactoryCatalogSeq) return;
    dataFactoryDatasets.value = flows.map((flow) => ({
      datasetId: flow.datasetId,
      datasetName: flow.datasetName,
      sourceType: 'data_factory' as const,
      fields: [],
    }));
    dataFactoryUpdatedAt.value = Object.fromEntries(
      flows.map((flow) => [flow.datasetId, flow.lastUpdateTime]),
    );
    dataFactoryCatalogStatus.value = 'success';
  } catch (error) {
    if (!filterPanelAlive || seq !== dataFactoryCatalogSeq) return;
    dataFactoryDatasets.value = [];
    dataFactoryUpdatedAt.value = {};
    dataFactoryCatalogStatus.value = 'error';
    ElMessage.error(error instanceof Error ? error.message : '加载数据工厂数据流失败');
  } finally {
    if (seq === dataFactoryCatalogSeq) datasetsLoading.value = false;
  }
}

async function ensureDatasetFields(datasetId: string): Promise<void> {
  if (!datasetId) return;
  const status = fieldCatalogStatus.value[datasetId];
  if (!shouldRequestFieldCatalog(status)) return;
  const systemAppId = Math.trunc(props.systemAppId ?? 0);
  if (systemAppId <= 0) return;
  const widgetId = props.widget?.widgetId ?? '';
  const seq = (fieldCatalogSeq[datasetId] ?? 0) + 1;
  fieldCatalogSeq[datasetId] = seq;
  fieldCatalogStatus.value = { ...fieldCatalogStatus.value, [datasetId]: 'loading' };
  try {
    const fields = await loadDashboardDatasetFields(systemAppId, datasetId);
    if (
      !filterPanelAlive ||
      props.widget?.widgetId !== widgetId ||
      fieldCatalogSeq[datasetId] !== seq
    ) {
      return;
    }
    fieldsByDatasetId.value = { ...fieldsByDatasetId.value, [datasetId]: fields };
    fieldCatalogStatus.value = { ...fieldCatalogStatus.value, [datasetId]: 'success' };
  } catch (error) {
    if (
      !filterPanelAlive ||
      props.widget?.widgetId !== widgetId ||
      fieldCatalogSeq[datasetId] !== seq
    ) {
      return;
    }
    fieldCatalogStatus.value = { ...fieldCatalogStatus.value, [datasetId]: 'error' };
    ElMessage.error(error instanceof Error ? error.message : '加载字段失败');
  }
}

watch(
  () => props.systemAppId,
  () => {
    formDatasets.value = [];
    dataFactoryDatasets.value = [];
    formCatalogStatus.value = 'idle';
    dataFactoryCatalogStatus.value = 'idle';
    fieldCatalogStatus.value = {};
    loadFormCatalog().catch(() => {});
    if (dataSourceType.value === 'data_factory') {
      loadDataFactoryCatalog().catch(() => {});
    }
  },
  { immediate: true },
);

watch(
  () => props.widget?.dataSource?.sourceId,
  (id) => {
    if (id) ensureDatasetFields(id).catch(() => {});
  },
  { immediate: true },
);

// 选中已绑定数据工厂的组件时补拉数据流列表，否则数据集下拉显示不出已保存的选项
watch(
  () => dataSourceType.value,
  (type) => {
    if (type === 'data_factory' && !dataFactoryDatasets.value.length && !datasetsLoading.value) {
      loadDataFactoryCatalog().catch(() => {});
    }
  },
  { immediate: true },
);

watch(
  () => props.schema.widgets.map((item) => effectiveWidgetDatasetId(item)).join(','),
  () => {
    for (const widget of props.schema.widgets) {
      const id = effectiveWidgetDatasetId(widget);
      if (id) ensureDatasetFields(id).catch(() => {});
    }
  },
  { immediate: true },
);

const activeTab = ref<InspectorTab>('data');
const metricPickerOpen = ref(false);
const metricPickerKeyword = ref('');
const metricPickerTarget = ref<'metrics' | 'currentValueField' | 'targetValueField'>('metrics');
const dimensionPickerOpen = ref(false);
const dimensionPickerKeyword = ref('');
const dimensionPickerTarget = ref<'dimensions' | 'detailFields'>('dimensions');
const editingMetricFieldId = ref('');
const editingDimensionFieldId = ref('');
const editingTableFieldId = ref('');
const filterEditorOpen = ref(false);

const CANVAS_BACKGROUND_PRESETS = [
  {
    name: '夜幕紫蓝',
    value: 'linear-gradient(135deg, #111827 0%, #312e81 55%, #1d4ed8 100%)',
  },
  {
    name: '晨雾渐变',
    value: 'linear-gradient(135deg, #c8d2e3 0%, #cfe8e2 48%, #f3efe6 100%)',
  },
  {
    name: '落日霞光',
    value: 'linear-gradient(135deg, #fce4ec 0%, #f8c8b8 52%, #f9dfb5 100%)',
  },
  {
    name: '极地流光',
    value:
      'radial-gradient(ellipse 85% 65% at 0% 0%, rgba(34, 211, 238, 0.38) 0%, transparent 65%), radial-gradient(ellipse 75% 70% at 100% 100%, rgba(168, 85, 247, 0.4) 0%, transparent 65%), #101a30',
  },
  {
    name: '冰蓝光晕',
    value:
      'radial-gradient(ellipse 90% 70% at 100% 0%, rgba(186, 230, 253, 0.72) 0%, transparent 58%), radial-gradient(ellipse 80% 60% at 0% 100%, rgba(191, 219, 254, 0.55) 0%, transparent 52%), #f1f5f9',
  },
  {
    name: '轻量点阵',
    value: '#f5f7fa radial-gradient(#c5cad3 1px, transparent 1.25px) 0 0 / 14px 14px',
  },
] as const;

watch(
  () => props.widget?.widgetId,
  () => {
    activeTab.value = 'data';
    metricPickerOpen.value = false;
    metricPickerKeyword.value = '';
    metricPickerTarget.value = 'metrics';
    dimensionPickerOpen.value = false;
    dimensionPickerKeyword.value = '';
    dimensionPickerTarget.value = 'dimensions';
    editingMetricFieldId.value = '';
    editingDimensionFieldId.value = '';
    editingTableFieldId.value = '';
    filterEditorOpen.value = false;
  },
);

const widgetType = computed(() => props.widget?.widgetType ?? '');
const isTextWidget = computed(() => widgetType.value === 'text');
const isClockWidget = computed(() => widgetType.value === 'clock');
const isCounterWidget = computed(() => widgetType.value === 'counter');
/** 文本/时间/计时计数：无数据 Tab，直接配置内容与外观 */
const isSimpleContentWidget = computed(
  () => isTextWidget.value || isClockWidget.value || isCounterWidget.value,
);
const isTabbedWidget = computed(() => Boolean(props.widget) && !isSimpleContentWidget.value);
const typeLabel = computed(() => {
  const map: Record<string, string> = {
    text: '文本',
    clock: '时间',
    counter: '计时计数',
    metric: '指标卡',
    bar: '柱状图',
    line: '折线图',
    pie: '饼图',
    ranking: '排行榜',
    table: '明细表',
    progress: '进度图',
    filter: '筛选组件',
  };
  return map[widgetType.value] || widgetType.value || '组件';
});

function ensureStyle(widget: DashboardWidget): Record<string, unknown> {
  // 仅保证 style 对象存在；不要在这里 markThemeCustom。
  // 筛选组件等会在选中后自动写 targetWidgetIds，误伤会把内置主题打成「自定义」。
  if (!widget.style) widget.style = {};
  return widget.style;
}

function markThemeCustom(): void {
  const globalSettings = props.schema.globalSettings;
  if (globalSettings.themePreset !== 'custom') {
    globalSettings.themePreset = 'custom';
  }
}

function ensureBinding(widget: DashboardWidget) {
  if (!widget.dataBinding) {
    widget.dataBinding = {
      dimensions: [],
      metrics: [],
      filters: [],
      filterMatchMode: 'all',
    };
  }
  return widget.dataBinding;
}

function ensureGlobalSettings() {
  return props.schema.globalSettings;
}

const bindingConfig = computed(
  () => WIDGET_BINDING_CONFIG[widgetType.value] ?? ({} as WidgetBindingConfig),
);
const dimensionSlot = computed(() => bindingConfig.value.dimensions);
const metricSlot = computed(() => bindingConfig.value.metrics);
const progressCurrentSlot = computed(() => bindingConfig.value.currentValueField);
const progressTargetSlot = computed(() => bindingConfig.value.targetValueField);
const detailSlot = computed(() => bindingConfig.value.detailFields);
const bindingComboHint = computed(() => {
  if (!bindingConfig.value.combo) return '';
  return '1个维度 + 多个指标，或 2个维度 + 1个指标';
});
const bindingSectionTitle = computed(() => {
  if (widgetType.value === 'ranking') return '排行配置';
  if (widgetType.value === 'table') return '明细配置';
  if (widgetType.value === 'progress') return '进度绑定';
  return '字段绑定';
});
const bindingSectionNote = computed(() => {
  if (widgetType.value === 'ranking') return 'Top N';
  if (widgetType.value === 'table') return '显示字段';
  if (widgetType.value === 'progress') return '当前值 / 目标值';
  if (widgetType.value === 'pie') return '分类 / 指标';
  return '维度 / 指标';
});

const datasetId = computed({
  get: () => props.widget?.dataSource?.sourceId ?? '',
  set: (id: string | null) => {
    const widget = props.widget;
    if (!widget) return;
    const nextId = (id ?? '').trim();
    if (!nextId) {
      widget.dataSource = undefined;
      widget.datasetId = undefined;
      widget.dataBinding = emptyBinding();
      return;
    }
    const ds =
      datasetFromCache(nextId) ?? datasetOptions.value.find((item) => item.datasetId === nextId);
    if (!ds) return;
    widget.dataSource = {
      // sourceType 跟随所选数据集：form:{columnId} 或 data_factory:{flowId}
      sourceType: ds.sourceType,
      sourceId: ds.datasetId,
      sourceName: ds.datasetName.replace(/（示例）$/, ''),
    };
    widget.datasetId = ds.datasetId;
    widget.dataBinding = emptyBinding();
    ensureDatasetFields(nextId).catch(() => {});
  },
});

/** 维度/指标选择器展示全部字段；类型是否合适在选中时再提示。 */
const dimensionOptions = computed(() => listDashboardFieldOptions(currentDataset.value, 'all'));

const metricOptions = computed(() => listDashboardFieldOptions(currentDataset.value, 'all'));

function fieldMeta(fieldId: string) {
  return findCatalogField(currentDataset.value, fieldId);
}

function fieldDisplayName(fieldId: string, fallbackName = ''): string {
  return resolveDashboardFieldLabel(currentDataset.value, fieldId, fallbackName);
}

function warnIfFieldRoleMismatch(fieldId: string, role: 'dimension' | 'metric'): void {
  const meta = fieldMeta(fieldId);
  if (!meta) return;
  const name = fieldDisplayName(fieldId, meta.fieldName);
  const type = meta.fieldType || '未知';
  if (role === 'metric' && !isMetricFieldType(meta.fieldType)) {
    ElMessage.warning(
      `当前字段不符合指标要求（「${name}」类型为 ${type}）。若填写的是阿拉伯数字仍可汇总`,
    );
    return;
  }
  if (role === 'dimension' && isMetricFieldType(meta.fieldType)) {
    ElMessage.warning(
      `当前字段不符合维度要求（「${name}」是数字类型，更适合作为指标）。作为维度时将按离散值分组`,
    );
  }
}

function resolveMetricFieldType(fieldId: string): string | undefined {
  return fieldMeta(fieldId)?.fieldType;
}

/** 字段元数据就绪后纠正历史非法汇总（数字 + earliest/latest 等）。 */
function coerceWidgetMetricAggregations(widget: DashboardWidget | null | undefined): void {
  if (!widget?.dataBinding) return;
  reconcileWidgetComparisonMetrics(widget);
  // 字段尚未加载时无法按类型纠正；查询侧仍有兜底
  if (!currentDataset.value) return;
  const binding = widget.dataBinding;
  const metrics = coerceMetricRefs(binding.metrics, resolveMetricFieldType);
  const currentValueField = coerceMetricRefs(binding.currentValueField, resolveMetricFieldType);
  const targetValueField = coerceMetricRefs(binding.targetValueField, resolveMetricFieldType);
  if (metrics && metrics !== binding.metrics) binding.metrics = metrics;
  if (currentValueField && currentValueField !== binding.currentValueField) {
    binding.currentValueField = currentValueField;
  }
  if (targetValueField && targetValueField !== binding.targetValueField) {
    binding.targetValueField = targetValueField;
  }
  reconcileWidgetComparisonMetrics(widget);
}

watch(
  () => [
    props.widget?.widgetId,
    props.widget?.dataSource?.sourceId,
    currentDataset.value?.datasetId,
    flattenDashboardFields(currentDataset.value)
      .map((field) => `${field.fieldId}:${field.fieldType}`)
      .join(','),
  ],
  () => {
    coerceWidgetMetricAggregations(props.widget);
  },
  { immediate: true },
);

const dimensionFieldIds = computed({
  get: () => props.widget?.dataBinding?.dimensions.map((d) => d.fieldId) ?? [],
  set: (ids: string[]) => {
    const widget = props.widget;
    if (!widget) return;
    const binding = ensureBinding(widget);
    const previous = new Map(binding.dimensions.map((item) => [item.fieldId, item]));
    binding.dimensions = ids
      .map((id) => {
        const existing = previous.get(id);
        if (existing) return existing;
        const meta = fieldMeta(id);
        if (!meta) return null;
        const isDate =
          meta.fieldType === 'date' ||
          meta.fieldType === 'datetime' ||
          meta.fieldType === 'dateRange';
        return {
          fieldId: meta.fieldId,
          fieldName: fieldDisplayName(meta.fieldId, meta.fieldName),
          ...(isDate ? { dateGranularity: 'year_month' as const, dateFormat: 'YYYY年MM月' } : {}),
        } satisfies DashboardFieldRef;
      })
      .filter((item): item is DashboardFieldRef => Boolean(item));
  },
});

const metricSelectionLimit = computed(() => {
  const configured = metricSlot.value?.max ?? 1;
  // 组合规则：2 个维度时只能 1 个指标；1 个维度时多个指标不限数量
  if (bindingConfig.value.combo && dimensionFieldIds.value.length >= 2) return 1;
  return configured;
});
const dimensionSelectionLimit = computed(() => dimensionSlot.value?.max ?? 1);
const metricLimitBounded = computed(() => Number.isFinite(metricSelectionLimit.value));

function comboLimitMessage(nextDimensionCount: number, nextMetricCount: number): string {
  if (!bindingConfig.value.combo) return '';
  if (nextDimensionCount > 1 && nextMetricCount > 1) {
    return `${typeLabel.value}支持「1个维度 + 多个指标」或「2个维度 + 1个指标」`;
  }
  return '';
}

const metricFieldIds = computed({
  get: () => props.widget?.dataBinding?.metrics.map((m) => m.fieldId) ?? [],
  set: (ids: string[]) => {
    const widget = props.widget;
    if (!widget) return;
    const binding = ensureBinding(widget);
    const previous = new Map(binding.metrics.map((item) => [item.fieldId, item]));
    binding.metrics = ids
      .slice(0, metricSelectionLimit.value)
      .map((id) => {
        const existing = previous.get(id);
        const meta = fieldMeta(id);
        const fieldType = meta?.fieldType;
        if (existing) {
          return {
            ...existing,
            aggregation: coerceAggregation(fieldType, existing.aggregation),
          };
        }
        return meta
          ? ({
              fieldId: meta.fieldId,
              fieldName: fieldDisplayName(meta.fieldId, meta.fieldName),
              aggregation: defaultAggregationForFieldType(fieldType),
              calculation: 'none',
            } satisfies DashboardMetricRef)
          : null;
      })
      .filter((item): item is DashboardMetricRef => Boolean(item));
  },
});

const metricCount = computed(() => props.widget?.dataBinding?.metrics.length ?? 0);
const metricComboBlocked = computed(() =>
  Boolean(comboLimitMessage(dimensionFieldIds.value.length, metricCount.value + 1)),
);
const dimensionComboBlocked = computed(() =>
  Boolean(comboLimitMessage(dimensionFieldIds.value.length + 1, metricCount.value)),
);
const canAddMetric = computed(
  () => metricCount.value < metricSelectionLimit.value && !metricComboBlocked.value,
);
const canAddDimension = computed(
  () =>
    dimensionFieldIds.value.length < dimensionSelectionLimit.value && !dimensionComboBlocked.value,
);

const showPieDimensionOverflowHint = computed(
  () => widgetType.value === 'pie' && showPieCategoryOverflowHint(props.pieCategoryCount),
);

type MetricPickerGroup = {
  label: string;
  fields: Array<{ fieldId: string; fieldName: string; fieldType: string }>;
};

function buildPickerGroups(allowedIds: string[]): MetricPickerGroup[] {
  const dataset = currentDataset.value;
  if (!dataset) return [];
  const allowed = new Set(allowedIds);
  const groups: MetricPickerGroup[] = [];
  const rootFields = dataset.fields
    .filter((field) => field.fieldType !== 'subform' && allowed.has(field.fieldId))
    .map((field) => ({
      fieldId: field.fieldId,
      fieldName: field.fieldName,
      fieldType: field.fieldType,
    }));
  if (rootFields.length) groups.push({ label: '主表字段', fields: rootFields });
  dataset.fields.forEach((field) => {
    const children = (field.children ?? [])
      .filter((child) => allowed.has(child.fieldId))
      .map((child) => ({
        fieldId: child.fieldId,
        fieldName: formatDashboardFieldLabel(child, new Map([[field.fieldId, field.fieldName]])),
        fieldType: child.fieldType,
      }));
    if (children.length) groups.push({ label: `${field.fieldName} · 子表单`, fields: children });
  });
  return groups;
}

function filterPickerGroups(groups: MetricPickerGroup[], keyword: string): MetricPickerGroup[] {
  const needle = keyword.trim().toLowerCase();
  if (!needle) return groups;
  return groups
    .map((group) => ({
      ...group,
      fields: group.fields.filter((field) =>
        `${field.fieldName} ${field.fieldId}`.toLowerCase().includes(needle),
      ),
    }))
    .filter((group) => group.fields.length);
}

const allFieldOptions = computed(() => flattenDashboardFields(currentDataset.value));

const rawTableDisplayFields = computed(() => {
  const binding = props.widget?.dataBinding;
  if (!binding) return [];
  const byId = new Map<string, DashboardFieldRef | DashboardMetricRef>();
  for (const field of [...binding.dimensions, ...binding.metrics]) {
    if (!byId.has(field.fieldId)) byId.set(field.fieldId, field);
  }
  return [...byId.values()];
});

type TableDisplayItem = {
  key: string;
  kind: 'field' | 'subform';
  label: string;
  fields: Array<DashboardFieldRef | DashboardMetricRef>;
};

function subformLabel(code: string): string {
  return currentDataset.value?.fields.find((field) => field.fieldId === code)?.fieldName || code;
}

const tableDisplayItems = computed<TableDisplayItem[]>(() => {
  const root = new Map<string, DashboardFieldRef | DashboardMetricRef>();
  const subforms = new Map<string, Array<DashboardFieldRef | DashboardMetricRef>>();
  for (const field of rawTableDisplayFields.value) {
    const [container] = field.fieldId.split('.', 1);
    if (!field.fieldId.includes('.') || !container) {
      root.set(field.fieldId, field);
      continue;
    }
    const list = subforms.get(container) ?? [];
    list.push(field);
    subforms.set(container, list);
  }
  const style = props.widget?.style ?? {};
  const savedOrder = Array.isArray(style.detailFieldOrder)
    ? style.detailFieldOrder.filter((id): id is string => typeof id === 'string')
    : [];
  const childOrders =
    style.subformFieldOrder && typeof style.subformFieldOrder === 'object'
      ? (style.subformFieldOrder as Record<string, unknown>)
      : {};
  const result: TableDisplayItem[] = [];
  const used = new Set<string>();
  const appendSubform = (code: string) => {
    const fields = subforms.get(code);
    if (!fields || used.has(`subform:${code}`)) return;
    const order = Array.isArray(childOrders[code])
      ? childOrders[code].filter((id): id is string => typeof id === 'string')
      : [];
    const byId = new Map(fields.map((field) => [field.fieldId, field]));
    const ordered = order.map((id) => byId.get(id)).filter(Boolean) as Array<
      DashboardFieldRef | DashboardMetricRef
    >;
    const orderedIds = new Set(ordered.map((field) => field.fieldId));
    fields.forEach((field) => {
      if (!orderedIds.has(field.fieldId)) ordered.push(field);
    });
    used.add(`subform:${code}`);
    result.push({
      key: `subform:${code}`,
      kind: 'subform',
      label: subformLabel(code),
      fields: ordered,
    });
  };
  for (const key of savedOrder) {
    if (key.startsWith('subform:')) {
      appendSubform(key.slice('subform:'.length));
      continue;
    }
    const field = root.get(key);
    if (!field || used.has(key)) continue;
    used.add(key);
    result.push({
      key,
      kind: 'field',
      label: field.alias || fieldDisplayName(field.fieldId, field.fieldName),
      fields: [field],
    });
  }
  root.forEach((field, key) => {
    if (used.has(key)) return;
    used.add(key);
    result.push({
      key,
      kind: 'field',
      label: field.alias || fieldDisplayName(field.fieldId, field.fieldName),
      fields: [field],
    });
  });
  subforms.forEach((_, code) => appendSubform(code));
  return result;
});

const tableDisplayFields = computed(() => tableDisplayItems.value.flatMap((item) => item.fields));

const tableDisplayFieldIds = computed(() => tableDisplayFields.value.map((field) => field.fieldId));
const canAddDetailField = computed(
  () => tableDisplayFieldIds.value.length < (detailSlot.value?.max ?? 24),
);

function toggleTableField(fieldId: string): void {
  const widget = props.widget;
  if (!widget) return;
  const binding = ensureBinding(widget);
  if (binding.dimensions.some((field) => field.fieldId === fieldId)) {
    binding.dimensions = binding.dimensions.filter((field) => field.fieldId !== fieldId);
    const style = ensureStyle(widget);
    removeTableFieldFromOrder(style, fieldId);
    return;
  }
  if (binding.metrics.some((field) => field.fieldId === fieldId)) {
    binding.metrics = binding.metrics.filter((field) => field.fieldId !== fieldId);
    const style = ensureStyle(widget);
    removeTableFieldFromOrder(style, fieldId);
    return;
  }
  const max = detailSlot.value?.max ?? 24;
  if (tableDisplayFieldIds.value.length >= max) {
    ElMessage.warning(`${detailSlot.value?.label || '显示字段'}最多 ${max} 个字段`);
    return;
  }
  const meta = fieldMeta(fieldId);
  if (!meta) return;
  if (isMetricFieldType(meta.fieldType)) {
    binding.metrics = [
      ...binding.metrics,
      {
        fieldId: meta.fieldId,
        fieldName: fieldDisplayName(meta.fieldId, meta.fieldName),
        aggregation: defaultAggregationForFieldType(meta.fieldType),
      },
    ];
  } else {
    binding.dimensions = [
      ...binding.dimensions,
      { fieldId: meta.fieldId, fieldName: fieldDisplayName(meta.fieldId, meta.fieldName) },
    ];
  }
  const style = ensureStyle(widget);
  if (fieldId.includes('.')) {
    const [code] = fieldId.split('.', 1);
    const current = readSubformFieldOrder(style, code);
    style.subformFieldOrder = {
      ...(style.subformFieldOrder as Record<string, unknown> | undefined),
      [code]: [...current.filter((id) => id !== fieldId), fieldId],
    };
    ensureTableItemOrder(style, `subform:${code}`);
  } else {
    ensureTableItemOrder(style, fieldId);
  }
}

function readTableItemOrder(style: Record<string, unknown>): string[] {
  const saved = Array.isArray(style.detailFieldOrder)
    ? style.detailFieldOrder.filter((id): id is string => typeof id === 'string')
    : [];
  const fallback = tableDisplayItems.value.map((item) => item.key);
  return [
    ...saved.filter((key) => fallback.includes(key)),
    ...fallback.filter((key) => !saved.includes(key)),
  ];
}

function ensureTableItemOrder(style: Record<string, unknown>, key: string): void {
  const order = readTableItemOrder(style).filter((item) => item !== key);
  style.detailFieldOrder = [...order, key];
}

function readSubformFieldOrder(style: Record<string, unknown>, code: string): string[] {
  const value = style.subformFieldOrder;
  const saved =
    value && typeof value === 'object' && Array.isArray((value as Record<string, unknown>)[code])
      ? ((value as Record<string, unknown>)[code] as unknown[]).filter(
          (id): id is string => typeof id === 'string',
        )
      : [];
  const fallback =
    tableDisplayItems.value
      .find((item) => item.key === `subform:${code}`)
      ?.fields.map((field) => field.fieldId) ?? [];
  return [
    ...saved.filter((id) => fallback.includes(id)),
    ...fallback.filter((id) => !saved.includes(id)),
  ];
}

function removeTableFieldFromOrder(style: Record<string, unknown>, fieldId: string): void {
  if (!fieldId.includes('.')) {
    style.detailFieldOrder = readTableItemOrder(style).filter((key) => key !== fieldId);
    return;
  }
  const [code] = fieldId.split('.', 1);
  const nextChildren = readSubformFieldOrder(style, code).filter((id) => id !== fieldId);
  style.subformFieldOrder = {
    ...(style.subformFieldOrder as Record<string, unknown> | undefined),
    [code]: nextChildren,
  };
  if (nextChildren.length === 0) {
    style.detailFieldOrder = readTableItemOrder(style).filter((key) => key !== `subform:${code}`);
  }
}

function moveTableDisplayItem(itemKey: string, direction: -1 | 1): void {
  const widget = props.widget;
  if (!widget) return;
  const style = ensureStyle(widget);
  const order = readTableItemOrder(style);
  const index = order.indexOf(itemKey);
  const nextIndex = index + direction;
  if (index < 0 || nextIndex < 0 || nextIndex >= order.length) return;
  [order[index], order[nextIndex]] = [order[nextIndex]!, order[index]!];
  // 整体替换 style，确保画布侧对 props.widget.style 的依赖能立刻触发
  widget.style = {
    ...style,
    detailFieldOrder: [...order],
  };
  syncTableBindingOrder();
}

function moveSubformDisplayField(code: string, fieldId: string, direction: -1 | 1): void {
  const widget = props.widget;
  if (!widget) return;
  const style = ensureStyle(widget);
  const order = readSubformFieldOrder(style, code);
  const index = order.indexOf(fieldId);
  const nextIndex = index + direction;
  if (index < 0 || nextIndex < 0 || nextIndex >= order.length) return;
  [order[index], order[nextIndex]] = [order[nextIndex]!, order[index]!];
  widget.style = {
    ...style,
    subformFieldOrder: {
      ...((style.subformFieldOrder as Record<string, unknown> | undefined) ?? {}),
      [code]: [...order],
    },
  };
  syncTableBindingOrder();
}

/** 同步基础数组顺序，保证草稿预览和旧版后端回退路径也不会保留旧列顺序。 */
function syncTableBindingOrder(): void {
  const widget = props.widget;
  if (!widget?.dataBinding) return;
  const rank = new Map(tableDisplayFields.value.map((field, index) => [field.fieldId, index]));
  const compare = (
    left: DashboardFieldRef | DashboardMetricRef,
    right: DashboardFieldRef | DashboardMetricRef,
  ) =>
    (rank.get(left.fieldId) ?? Number.MAX_SAFE_INTEGER) -
    (rank.get(right.fieldId) ?? Number.MAX_SAFE_INTEGER);
  widget.dataBinding = {
    ...widget.dataBinding,
    dimensions: [...widget.dataBinding.dimensions].sort(compare),
    metrics: [...widget.dataBinding.metrics].sort(compare),
  };
}

function updateTableField(fieldId: string, patch: Partial<DashboardFieldRef>): void {
  const widget = props.widget;
  if (!widget || !fieldId) return;
  const binding = ensureBinding(widget);
  binding.dimensions = binding.dimensions.map((field) =>
    field.fieldId === fieldId ? { ...field, ...patch } : field,
  );
  binding.metrics = binding.metrics.map((field) =>
    field.fieldId === fieldId ? { ...field, ...patch } : field,
  );
}

const editingTableField = computed(
  () =>
    tableDisplayFields.value.find((field) => field.fieldId === editingTableFieldId.value) ?? null,
);

const editingTableFieldAlias = computed({
  get: () => editingTableField.value?.alias ?? editingTableField.value?.fieldName ?? '',
  set: (value: string) => updateTableField(editingTableFieldId.value, { alias: value }),
});

const editingTableNumberFormat = computed({
  get: () => editingTableField.value?.numberFormat ?? 'auto',
  set: (value: DashboardFieldRef['numberFormat']) =>
    updateTableField(editingTableFieldId.value, { numberFormat: value }),
});

const editingTableDateFormat = computed({
  get: () => editingTableField.value?.dateFormat ?? 'YYYY-MM-DD',
  set: (value: string) => updateTableField(editingTableFieldId.value, { dateFormat: value }),
});

function editingTableFieldType(): string {
  return fieldMeta(editingTableFieldId.value)?.fieldType || '';
}

function isEditingTableDateField(): boolean {
  const type = editingTableFieldType();
  return type === 'date' || type === 'dateRange' || type === 'datetime';
}

function isEditingTableNumberField(): boolean {
  const type = editingTableFieldType();
  return type === 'number' || type === 'currency' || type === 'percent';
}

function openTableFieldSettings(fieldId: string): void {
  editingTableFieldId.value = fieldId;
  editingMetricFieldId.value = '';
  editingDimensionFieldId.value = '';
  metricPickerOpen.value = false;
  dimensionPickerOpen.value = false;
}

function closeTableFieldSettings(): void {
  editingTableFieldId.value = '';
}

const metricPickerGroups = computed(() =>
  buildPickerGroups(metricOptions.value.map((field) => field.fieldId)),
);

const filteredMetricPickerGroups = computed(() =>
  filterPickerGroups(metricPickerGroups.value, metricPickerKeyword.value),
);

const pickerMetricIds = computed(() => {
  if (metricPickerTarget.value === 'currentValueField') {
    return readProgressMetricRefs('currentValueField').map((metric) => metric.fieldId);
  }
  if (metricPickerTarget.value === 'targetValueField') {
    return readProgressMetricRefs('targetValueField').map((metric) => metric.fieldId);
  }
  return metricFieldIds.value;
});

const pickerMetricLimit = computed(() => {
  if (metricPickerTarget.value === 'currentValueField') {
    return progressCurrentSlot.value?.max ?? Number.POSITIVE_INFINITY;
  }
  if (metricPickerTarget.value === 'targetValueField') {
    return progressTargetSlot.value?.max ?? Number.POSITIVE_INFINITY;
  }
  return metricSelectionLimit.value;
});
const pickerMetricLimitBounded = computed(() => Number.isFinite(pickerMetricLimit.value));

const pickerMetricLabel = computed(() => {
  if (metricPickerTarget.value === 'currentValueField') {
    return progressCurrentSlot.value?.label ?? '当前值';
  }
  if (metricPickerTarget.value === 'targetValueField') {
    return progressTargetSlot.value?.label ?? '目标值';
  }
  return metricSlot.value?.label ?? '指标';
});

function openMetricPicker(): void {
  metricPickerTarget.value = 'metrics';
  metricPickerKeyword.value = '';
  metricPickerOpen.value = true;
}

function openProgressMetricPicker(slot: ProgressMetricSlot): void {
  metricPickerTarget.value = slot;
  metricPickerKeyword.value = '';
  metricPickerOpen.value = true;
}

function closeMetricPicker(): void {
  metricPickerOpen.value = false;
  metricPickerTarget.value = 'metrics';
}

function isMetricSelected(fieldId: string): boolean {
  return pickerMetricIds.value.includes(fieldId);
}

function toggleMetricField(fieldId: string): void {
  if (metricPickerTarget.value !== 'metrics') {
    const selected = pickerMetricIds.value;
    let next = selected;
    if (selected.includes(fieldId)) {
      next = selected.filter((id) => id !== fieldId);
    } else if (selected.length < pickerMetricLimit.value) {
      warnIfFieldRoleMismatch(fieldId, 'metric');
      next = [...selected, fieldId];
    }
    if (!selected.includes(fieldId) && selected.length >= pickerMetricLimit.value) {
      ElMessage.warning(
        pickerMetricLimitBounded.value
          ? `${pickerMetricLabel.value}最多 ${pickerMetricLimit.value} 个字段`
          : `${pickerMetricLabel.value}数量已达上限`,
      );
      return;
    }
    updateProgressMetricRefs(metricPickerTarget.value, next);
    return;
  }
  const selected = metricFieldIds.value;
  if (selected.includes(fieldId)) {
    metricFieldIds.value = selected.filter((id) => id !== fieldId);
    return;
  }
  if (selected.length >= metricSelectionLimit.value) {
    ElMessage.warning(
      metricLimitBounded.value
        ? `${metricSlot.value?.label || '指标'}最多 ${metricSelectionLimit.value} 个字段`
        : `${metricSlot.value?.label || '指标'}数量已达上限`,
    );
    return;
  }
  const blocked = comboLimitMessage(dimensionFieldIds.value.length, selected.length + 1);
  if (blocked) {
    ElMessage.warning(blocked);
    return;
  }
  warnIfFieldRoleMismatch(fieldId, 'metric');
  metricFieldIds.value = [...selected, fieldId];
}

const dimensionPickerGroups = computed(() => {
  if (dimensionPickerTarget.value === 'detailFields') {
    return buildPickerGroups(allFieldOptions.value.map((field) => field.fieldId));
  }
  return buildPickerGroups(dimensionOptions.value.map((field) => field.fieldId));
});

const filteredDimensionPickerGroups = computed(() =>
  filterPickerGroups(dimensionPickerGroups.value, dimensionPickerKeyword.value),
);

const pickerDimensionIds = computed(() =>
  dimensionPickerTarget.value === 'detailFields'
    ? tableDisplayFieldIds.value
    : dimensionFieldIds.value,
);

const pickerDimensionLimit = computed(() =>
  dimensionPickerTarget.value === 'detailFields'
    ? (detailSlot.value?.max ?? 24)
    : dimensionSelectionLimit.value,
);

function openDimensionPicker(): void {
  dimensionPickerTarget.value = 'dimensions';
  dimensionPickerKeyword.value = '';
  dimensionPickerOpen.value = true;
  editingDimensionFieldId.value = '';
  editingMetricFieldId.value = '';
  editingTableFieldId.value = '';
}

function openDetailFieldPicker(): void {
  dimensionPickerTarget.value = 'detailFields';
  dimensionPickerKeyword.value = '';
  dimensionPickerOpen.value = true;
}

function closeDimensionPicker(): void {
  dimensionPickerOpen.value = false;
  dimensionPickerTarget.value = 'dimensions';
}

function isDimensionSelected(fieldId: string): boolean {
  return pickerDimensionIds.value.includes(fieldId);
}

function toggleDimensionField(fieldId: string): void {
  if (dimensionPickerTarget.value === 'detailFields') {
    toggleTableField(fieldId);
    return;
  }
  const selected = dimensionFieldIds.value;
  if (selected.includes(fieldId)) {
    dimensionFieldIds.value = selected.filter((id) => id !== fieldId);
    return;
  }
  if (selected.length >= dimensionSelectionLimit.value) {
    ElMessage.warning(
      `${dimensionSlot.value?.label || '维度'}最多 ${dimensionSelectionLimit.value} 个字段`,
    );
    return;
  }
  const blocked = comboLimitMessage(selected.length + 1, metricCount.value);
  if (blocked) {
    ElMessage.warning(blocked);
    return;
  }
  warnIfFieldRoleMismatch(fieldId, 'dimension');
  dimensionFieldIds.value = [...selected, fieldId];
}

const editingMetric = computed(() => {
  const fieldId = editingMetricFieldId.value;
  const binding = props.widget?.dataBinding;
  if (!fieldId || !binding) return null;
  return (
    binding.metrics.find((metric) => metric.fieldId === fieldId) ??
    binding.currentValueField?.find((metric) => metric.fieldId === fieldId) ??
    binding.targetValueField?.find((metric) => metric.fieldId === fieldId) ??
    null
  );
});

function orderedComparisonMetrics(): DashboardMetricRef[] {
  const widget = props.widget;
  const binding = widget?.dataBinding;
  if (!binding) return [];
  const current = binding.currentValueField ?? [];
  const target = binding.targetValueField ?? [];
  if (widget?.widgetType === 'progress' && (current.length > 0 || target.length > 0)) {
    return [...current, ...target];
  }
  return binding.metrics ?? [];
}

const earlierComparisonMode = computed<'mom' | 'yoy' | null>(() => {
  const fieldId = editingMetricFieldId.value;
  for (const metric of orderedComparisonMetrics()) {
    if (metric.fieldId === fieldId) break;
    const calc = normalizeMetricCalculation(metric.calculation || metric.advancedCalculation);
    if (calc === 'mom' || calc === 'yoy') return calc;
  }
  return null;
});

const editingMetricAlias = computed({
  get: () => editingMetric.value?.alias ?? editingMetric.value?.fieldName ?? '',
  set: (value: string) => updateMetric(editingMetricFieldId.value, { alias: value }),
});

const editingMetricAggregation = computed({
  get: () => {
    const metric = editingMetric.value;
    if (!metric) return 'sum';
    return coerceAggregation(fieldMeta(metric.fieldId)?.fieldType, metric.aggregation);
  },
  set: (value: DashboardAggregation) =>
    updateMetric(editingMetricFieldId.value, { aggregation: value }),
});

const editingMetricAggregationOptions = computed(() =>
  aggregationOptionsForFieldType(fieldMeta(editingMetricFieldId.value)?.fieldType),
);

const hasDateDimension = computed(() =>
  (props.widget?.dataBinding?.dimensions ?? []).some((item) =>
    isDateDimensionFieldType(fieldMeta(item.fieldId)?.fieldType),
  ),
);

const editingMetricCalculation = computed({
  get: (): DashboardMetricCalculation =>
    normalizeMetricCalculation(
      editingMetric.value?.calculation || editingMetric.value?.advancedCalculation,
    ),
  set: (value: DashboardMetricCalculation) => {
    if (
      (value === 'mom' || value === 'yoy') &&
      (widgetType.value === 'pie' || !hasDateDimension.value)
    ) {
      return;
    }
    if (value === 'mom' && earlierComparisonMode.value === 'yoy') return;
    if (value === 'yoy' && earlierComparisonMode.value === 'mom') return;
    updateMetric(editingMetricFieldId.value, { calculation: value, advancedCalculation: value });
    if (props.widget) reconcileWidgetComparisonMetrics(props.widget);
  },
});

const comparisonDisabledHint = computed(() => {
  if (widgetType.value === 'pie') return '饼图为单期构成展示，不提供同比或环比';
  if (!hasDateDimension.value) return '请选择日期/时间维度后使用同比或环比';
  if (earlierComparisonMode.value === 'mom') return '同一组件已使用环比，不能再设置同比';
  if (earlierComparisonMode.value === 'yoy') return '同一组件已使用同比，不能再设置环比';
  return '';
});

const editingMetricNumberFormat = computed({
  get: () => editingMetric.value?.numberFormat ?? 'auto',
  set: (value: 'auto' | 'number' | 'currency' | 'percent') =>
    updateMetric(editingMetricFieldId.value, { numberFormat: value }),
});

function updateMetric(fieldId: string, patch: Partial<DashboardMetricRef>): void {
  const widget = props.widget;
  if (!widget || !fieldId) return;
  const binding = ensureBinding(widget);
  binding.metrics = binding.metrics.map((metric) =>
    metric.fieldId === fieldId ? { ...metric, ...patch } : metric,
  );
  if (binding.currentValueField?.length) {
    binding.currentValueField = binding.currentValueField.map((metric) =>
      metric.fieldId === fieldId ? { ...metric, ...patch } : metric,
    );
  }
  if (binding.targetValueField?.length) {
    binding.targetValueField = binding.targetValueField.map((metric) =>
      metric.fieldId === fieldId ? { ...metric, ...patch } : metric,
    );
  }
}

function openMetricSettings(fieldId: string): void {
  editingMetricFieldId.value = fieldId;
  editingDimensionFieldId.value = '';
  editingTableFieldId.value = '';
  metricPickerOpen.value = false;
  const current = props.widget?.dataBinding?.metrics.find((metric) => metric.fieldId === fieldId);
  if (!current) return;
  const next = coerceAggregation(resolveMetricFieldType(fieldId), current.aggregation);
  if (next !== current.aggregation) updateMetric(fieldId, { aggregation: next });
}

function closeMetricSettings(): void {
  editingMetricFieldId.value = '';
}

const editingDimension = computed(
  () =>
    props.widget?.dataBinding?.dimensions.find(
      (dimension) => dimension.fieldId === editingDimensionFieldId.value,
    ) ?? null,
);

const editingDimensionAlias = computed({
  get: () => editingDimension.value?.alias ?? editingDimension.value?.fieldName ?? '',
  set: (value: string) => updateDimension(editingDimensionFieldId.value, { alias: value }),
});

const editingDimensionGranularity = computed({
  get: (): DashboardDateGranularity => editingDimension.value?.dateGranularity || 'year_month',
  set: (value: DashboardDateGranularity) => {
    const options = dateFormatOptionsForGranularity(value);
    const nextFormat = options.some(([item]) => item === editingDimension.value?.dateFormat)
      ? editingDimension.value?.dateFormat
      : options[0]?.[0];
    updateDimension(editingDimensionFieldId.value, {
      dateGranularity: value,
      dateFormat: nextFormat,
    });
  },
});

const editingDimensionDateFormat = computed({
  get: () => {
    const options = dateFormatOptionsForGranularity(editingDimensionGranularity.value);
    const current = editingDimension.value?.dateFormat;
    if (current && options.some(([item]) => item === current)) return current;
    return options[0]?.[0] || 'YYYY年MM月';
  },
  set: (value: string) => updateDimension(editingDimensionFieldId.value, { dateFormat: value }),
});

const editingDimensionDateFormatOptions = computed(() =>
  dateFormatOptionsForGranularity(editingDimensionGranularity.value),
);

function isEditingDimensionDateField(): boolean {
  const type = fieldMeta(editingDimensionFieldId.value)?.fieldType || '';
  return type === 'date' || type === 'datetime' || type === 'dateRange';
}

function dateFormatOptionsForGranularity(
  granularity: DashboardDateGranularity,
): Array<[string, string]> {
  const groups: Record<DashboardDateGranularity, Array<[string, string]>> = {
    year: [
      ['YYYY年', '2015年'],
      ['YYYY', '2015'],
    ],
    year_quarter: [
      ['YYYY年Qq', '2015年Q1'],
      ['YYYY/Qq', '2015/Q1'],
    ],
    year_month: [
      ['YYYY年MM月', '2015年01月'],
      ['YYYY/MM月', '2015/01月'],
      ['YYYY/MM', '2015/01'],
      ['YY/MM', '15/01'],
    ],
    year_week: [
      ['YYYY年第WW周', '2015年第01周'],
      ['YYYY/WW周', '2015/01周'],
    ],
    year_month_day: [
      ['YYYY年MM月DD日', '2015年01月01日'],
      ['YYYY-MM-DD', '2015-01-01'],
      ['YYYY/MM/DD', '2015/01/01'],
    ],
  };
  return groups[granularity] || groups.year_month;
}

function updateDimension(fieldId: string, patch: Partial<DashboardFieldRef>): void {
  const widget = props.widget;
  if (!widget || !fieldId) return;
  const binding = ensureBinding(widget);
  binding.dimensions = binding.dimensions.map((dimension) =>
    dimension.fieldId === fieldId ? { ...dimension, ...patch } : dimension,
  );
}

function openDimensionSettings(fieldId: string): void {
  editingDimensionFieldId.value = fieldId;
  editingMetricFieldId.value = '';
  editingTableFieldId.value = '';
  dimensionPickerOpen.value = false;
}

function closeDimensionSettings(): void {
  editingDimensionFieldId.value = '';
}

function aggregationLabel(value: DashboardAggregation): string {
  return formatAggregationLabel(value);
}

const filterFieldOptions = computed(() => listDashboardFieldOptions(currentDataset.value));

const componentFilters = computed({
  get: () => props.widget?.dataBinding?.filters ?? [],
  set: (filters: DashboardFilterCond[]) => {
    const widget = props.widget;
    if (!widget) return;
    ensureBinding(widget).filters = filters;
  },
});

const filterMatchMode = computed({
  get: () => props.widget?.dataBinding?.filterMatchMode ?? 'all',
  set: (value: 'all' | 'any') => {
    const widget = props.widget;
    if (!widget) return;
    ensureBinding(widget).filterMatchMode = value;
  },
});

const detailedComponentFilters = computed(() =>
  widgetUsesDetailedComponentFilters(props.widget?.widgetType),
);

function conditionValues(filter: DashboardFilterCond): string[] {
  if (Array.isArray(filter.value)) {
    return filter.value.map((item) => String(item).trim()).filter((item) => item !== '');
  }
  if (filter.value === null || filter.value === undefined || filter.value === '') return [];
  return [String(filter.value).trim()].filter(Boolean);
}

/** 条件值编辑：等于/不等于用单个文本；包含于支持逗号分隔多个值（对齐原型） */
function conditionTextValue(filter: DashboardFilterCond): string {
  if (Array.isArray(filter.value)) {
    return filter.value
      .map((item) => String(item ?? '').trim())
      .filter(Boolean)
      .join(',');
  }
  if (filter.value === null || filter.value === undefined) return '';
  return String(filter.value);
}

function parseConditionTextValue(operator: string, text: string): string | string[] {
  const raw = text.trim();
  if (operator === 'in' || operator === 'not_in') {
    if (!raw) return [];
    return raw
      .split(/[,，]/)
      .map((item) => item.trim())
      .filter(Boolean);
  }
  return raw;
}

function defaultFilterValueForOperator(operator: string): string | string[] {
  if (detailedComponentFilters.value && operator === 'between') return ['', ''];
  return operator === 'in' || operator === 'not_in' ? [] : '';
}

function componentFilterInputType(filter: DashboardFilterCond): 'text' | 'number' | 'date' {
  if (filter.operator === 'in' || filter.operator === 'not_in') return 'text';
  const type = filterFieldOptions.value.find(
    (field) => field.fieldId === filter.fieldId,
  )?.fieldType;
  if (filter.operator === 'recent_days' || ['number', 'currency', 'percent'].includes(type ?? ''))
    return 'number';
  return ['date', 'datetime', 'dateRange', 'date_range', 'date_time'].includes(type ?? '')
    ? 'date'
    : 'text';
}

const COMPONENT_DATE_FILTER_OPTIONS = [
  { value: 'eq', label: '等于' },
  { value: 'neq', label: '不等于' },
  { value: 'gt', label: '大于' },
  { value: 'lt', label: '小于' },
  { value: 'gte', label: '大于等于' },
  { value: 'lte', label: '小于等于' },
  { value: 'between', label: '选择范围' },
  { value: 'today', label: '今天' },
  { value: 'yesterday', label: '昨天' },
  { value: 'this_week', label: '本周' },
  { value: 'this_month', label: '本月' },
  { value: 'this_quarter', label: '本季度' },
  { value: 'this_year', label: '本年' },
  { value: 'recent_days', label: '最近N天' },
  { value: 'is_empty', label: '为空' },
  { value: 'is_not_empty', label: '不为空' },
];

const COMPONENT_NUMBER_FILTER_OPTIONS = [
  { value: 'eq', label: '等于' },
  { value: 'neq', label: '不等于' },
  { value: 'gt', label: '大于' },
  { value: 'gte', label: '大于等于' },
  { value: 'lt', label: '小于' },
  { value: 'lte', label: '小于等于' },
  { value: 'between', label: '选择范围' },
  { value: 'is_empty', label: '为空' },
  { value: 'is_not_empty', label: '不为空' },
];

function componentFilterOperators(filter: DashboardFilterCond) {
  if (!detailedComponentFilters.value) {
    return [
      { value: 'eq', label: '等于' },
      { value: 'in', label: '包含于' },
      { value: 'neq', label: '不等于' },
    ];
  }
  const type = componentFilterInputType({ ...filter, operator: '' });
  if (type === 'text') return optionsForFilterKind('dropdown');
  const options = (
    type === 'number' ? COMPONENT_NUMBER_FILTER_OPTIONS : COMPONENT_DATE_FILTER_OPTIONS
  ).map((option) => ({ ...option }));
  // 已保存的数字/日期「包含于」仍可展示和编辑，不主动重写旧配置。
  if (filter.operator === 'in') options.push({ value: 'in', label: '等于任意一个' });
  return options;
}

function changeComponentFilterField(index: number, fieldId: string): void {
  const filter = componentFilters.value[index];
  if (!filter || filter.fieldId === fieldId) return;
  if (!detailedComponentFilters.value) {
    updateFilter(index, { fieldId, value: defaultFilterValueForOperator(filter.operator) });
    return;
  }
  const options = componentFilterOperators({ ...filter, fieldId, operator: '' });
  const operator = options.some((option) => option.value === filter.operator)
    ? filter.operator
    : 'eq';
  updateFilter(index, { fieldId, operator, value: defaultFilterValueForOperator(operator) });
}

function updateFilterRange(index: number, endpoint: number, value: string): void {
  const filter = componentFilters.value[index];
  const range = Array.isArray(filter?.value) ? [...filter.value] : ['', ''];
  range[endpoint] = value;
  updateFilter(index, { value: range });
}

function filterFieldName(fieldId: string): string {
  return filterFieldOptions.value.find((field) => field.fieldId === fieldId)?.fieldName ?? fieldId;
}

const usedFilterFieldIds = computed(
  () => new Set(componentFilters.value.map((filter) => filter.fieldId)),
);

const availableFilterFields = computed(() =>
  filterFieldOptions.value.filter((field) => !usedFilterFieldIds.value.has(field.fieldId)),
);

const FILTER_OPERATOR_LABELS: Record<string, string> = {
  eq: '等于',
  neq: '不等于',
  in: '包含于',
};

function filterOperatorLabel(operator: string): string {
  return FILTER_OPERATOR_LABELS[operator] ?? operator;
}

function filterSummary(filter: DashboardFilterCond): string {
  if (detailedComponentFilters.value) {
    const operator =
      componentFilterOperators(filter).find((item) => item.value === filter.operator)?.label ??
      filterOperatorLabel(filter.operator);
    if (!filterNeedsValue(filter.operator)) return operator;
    if (filter.operator === 'between') {
      const values = Array.isArray(filter.value) ? filter.value : ['', ''];
      return `${operator} ${values[0] ?? ''} ～ ${values[1] ?? ''}`;
    }
    const values = conditionValues(filter);
    return values.length ? `${operator} ${values.join('、')}` : `${operator} · 未设置条件值`;
  }
  const values = conditionValues(filter);
  const operator = filterOperatorLabel(filter.operator);
  return values.length ? `${operator} ${values.join('、')}` : `${operator} · 未设置条件值`;
}

// 同一字段只保留一个条件，与原型拖拽同字段不会重复添加的行为保持一致
function isFilterFieldTaken(fieldId: string, exceptIndex: number): boolean {
  return componentFilters.value.some(
    (filter, filterIndex) => filterIndex !== exceptIndex && filter.fieldId === fieldId,
  );
}

function updateFilter(index: number, patch: Partial<DashboardFilterCond>): void {
  if (patch.fieldId && isFilterFieldTaken(patch.fieldId, index)) return;
  componentFilters.value = componentFilters.value.map((filter, filterIndex) =>
    filterIndex === index ? { ...filter, ...patch } : filter,
  );
}

function addComponentFilter(): void {
  const field = availableFilterFields.value[0];
  if (!field) return;
  componentFilters.value = [
    ...componentFilters.value,
    { fieldId: field.fieldId, operator: 'eq', value: '' },
  ];
}

function removeComponentFilter(index: number): void {
  componentFilters.value = componentFilters.value.filter((_, filterIndex) => filterIndex !== index);
}

function openFilterEditor(): void {
  filterEditorOpen.value = true;
  metricPickerOpen.value = false;
  editingMetricFieldId.value = '';
  editingTableFieldId.value = '';
}

function closeFilterEditor(): void {
  filterEditorOpen.value = false;
}

function readProgressMetricRefs(slot: ProgressMetricSlot): DashboardMetricRef[] {
  const binding = props.widget?.dataBinding;
  const explicit = binding?.[slot];
  if (Array.isArray(explicit) && explicit.length) return explicit;
  if (slot === 'currentValueField') return binding?.metrics.slice(0, 1) ?? [];
  return binding?.metrics.slice(1, 2) ?? [];
}

function syncProgressMetrics(
  binding: ReturnType<typeof ensureBinding>,
  current: DashboardMetricRef[],
  target: DashboardMetricRef[],
): void {
  binding.currentValueField = current;
  binding.targetValueField = target;
  binding.metrics = [...current, ...target];
}

function updateProgressMetricRefs(slot: ProgressMetricSlot, ids: string[]): void {
  const widget = props.widget;
  if (!widget) return;
  const binding = ensureBinding(widget);
  const previous = new Map(readProgressMetricRefs(slot).map((item) => [item.fieldId, item]));
  const slotMax =
    (slot === 'currentValueField'
      ? progressCurrentSlot.value?.max
      : progressTargetSlot.value?.max) ?? Number.POSITIVE_INFINITY;
  const limitedIds = Number.isFinite(slotMax) ? ids.slice(0, slotMax) : ids;
  const next = limitedIds
    .map((id) => {
      const existing = previous.get(id);
      const meta = fieldMeta(id);
      const fieldType = meta?.fieldType;
      if (existing) {
        return {
          ...existing,
          aggregation: coerceAggregation(fieldType, existing.aggregation),
        };
      }
      return meta
        ? ({
            fieldId: meta.fieldId,
            fieldName: fieldDisplayName(meta.fieldId, meta.fieldName),
            aggregation: defaultAggregationForFieldType(fieldType),
          } satisfies DashboardMetricRef)
        : null;
    })
    .filter((item): item is DashboardMetricRef => Boolean(item));
  const current = slot === 'currentValueField' ? next : readProgressMetricRefs('currentValueField');
  const target = slot === 'targetValueField' ? next : readProgressMetricRefs('targetValueField');
  syncProgressMetrics(binding, current, target);
}

function removeProgressMetric(slot: ProgressMetricSlot, fieldId: string): void {
  updateProgressMetricRefs(
    slot,
    readProgressMetricRefs(slot)
      .map((metric) => metric.fieldId)
      .filter((id) => id !== fieldId),
  );
}

const progressCurrentMetrics = computed(() => readProgressMetricRefs('currentValueField'));
const progressTargetMetrics = computed(() => readProgressMetricRefs('targetValueField'));
const canAddCurrentMetric = computed(
  () =>
    progressCurrentMetrics.value.length <
    (progressCurrentSlot.value?.max ?? Number.POSITIVE_INFINITY),
);
const canAddTargetMetric = computed(
  () =>
    progressTargetMetrics.value.length <
    (progressTargetSlot.value?.max ?? Number.POSITIVE_INFINITY),
);

function themeStyleValue(key: string): string | undefined {
  const preset = resolveBuiltInThemePreset(props.schema.globalSettings.themePreset);
  if (!preset) return undefined;
  const widgetBg = preset.widgetBackground;
  const solidCard = Boolean(widgetBg && widgetBg !== 'transparent');
  // 文本/时间只跟字色，不铺卡片底；计时计数跟随卡片主题底
  if (key === 'background') {
    if (widgetType.value === 'text' || widgetType.value === 'clock' || !solidCard) {
      return 'transparent';
    }
    return widgetBg;
  }
  if (key === 'plotBackground') return solidCard ? widgetBg : 'transparent';
  if (key === 'fillMode') return solidCard ? 'color' : 'transparent';
  if (key === 'fillColor' && solidCard) return widgetBg;
  if (key === 'color') return preset.widgetFontColor;
  if (key === 'borderColor') return preset.widgetBorderColor;
  if (key === 'trackColor') return preset.trackColor;
  if (key === 'colorScheme') {
    const schemes = preset.colorSchemeByWidget as Record<string, string>;
    return schemes[widgetType.value];
  }
  return undefined;
}

function styleString(key: string, fallback = '', customizeTheme = false) {
  return computed({
    get: () => {
      const themedValue = themeStyleValue(key);
      if (themedValue !== undefined) return themedValue;
      const value = props.widget?.style?.[key];
      if (key === 'color' && props.widget?.style?.colorMode === 'theme') {
        return ensureGlobalSettings().widgetFontColor || fallback;
      }
      if (key === 'borderColor' && props.widget?.style?.borderColorMode === 'theme') {
        return ensureGlobalSettings().widgetBorderColor || fallback;
      }
      return typeof value === 'string' ? value : fallback;
    },
    set: (value: string) => {
      const widget = props.widget;
      if (!widget) return;
      // 仅主题样式控件显式启用，排序等数据配置不切换主题。
      if (customizeTheme) {
        onLiveColorChange(key, value);
        return;
      }
      ensureStyle(widget)[key] = value;
    },
  });
}

function styleNumber(key: string, fallback: number) {
  return computed({
    get: () => {
      const value = Number(props.widget?.style?.[key]);
      return Number.isFinite(value) ? value : fallback;
    },
    set: (value: number | undefined) => {
      const widget = props.widget;
      if (!widget) return;
      ensureStyle(widget)[key] = Number.isFinite(value) ? Number(value) : fallback;
    },
  });
}

function styleBoolean(key: string, fallback = false) {
  return computed({
    get: () => {
      const value = props.widget?.style?.[key];
      return typeof value === 'boolean' ? value : fallback;
    },
    set: (value: boolean) => {
      const widget = props.widget;
      if (!widget) return;
      ensureStyle(widget)[key] = value;
    },
  });
}

const widgetTitle = computed({
  get: () => props.widget?.title ?? '',
  set: (title: string) => {
    const widget = props.widget;
    if (!widget) return;
    widget.title = title;
  },
});

const textContent = computed({
  get: () => props.widget?.content ?? '',
  set: (content: string) => {
    const widget = props.widget;
    if (!widget) return;
    widget.content = content;
  },
});

const textFontSize = styleNumber('fontSize', 15);
const textColor = styleString('color', '#303847', true);
const textAlign = styleString('align', 'center');
const textPadding = styleNumber('padding', 30);
const textBorderColor = styleString('borderColor', '#dde4ef', true);

/** 时间组件格式配置（仅存配置，不存实时时间） */
const clockFormat = styleString('clockFormat', 'datetime');
const clockHour12 = styleBoolean('hour12', false);
const clockShowSeconds = styleBoolean('showSeconds', true);
const clockFontSize = styleNumber('fontSize', 22);

const counterModeOptions = COUNTER_MODE_OPTIONS;
const counterStepPeriodOptions = COUNTER_STEP_PERIOD_OPTIONS;
const counterStartModeOptions = COUNTER_START_MODE_OPTIONS;
const counterNumericDisplayFormatOptions = COUNTER_NUMERIC_DISPLAY_FORMAT_OPTIONS;

const counterMode = computed({
  get: () => {
    const value = String(props.widget?.style?.counterMode ?? 'day_up');
    return (
      counterModeOptions.some((item) => item.value === value) ? value : 'day_up'
    ) as CounterMode;
  },
  set: (value: CounterMode) => {
    const widget = props.widget;
    if (!widget) return;
    const style = ensureStyle(widget);
    style.counterMode = value;
    style.counterDisplayFormat = defaultDisplayFormatForMode(value);
    if (value === 'countdown') {
      style.counterStartMode = 'specified';
      style.counterStartPending = false;
    }
    validateCounterTargetValue();
  },
});

const counterStartMode = computed({
  get: () =>
    (props.widget?.style?.counterStartMode === 'on_save'
      ? 'on_save'
      : 'specified') as CounterStartMode,
  set: (value: CounterStartMode) => {
    const widget = props.widget;
    if (!widget) return;
    const style = ensureStyle(widget);
    style.counterStartMode = value;
    if (value === 'on_save') {
      // 仅标记待开始，不写入当前时间、不立即计时
      style.counterStartPending = true;
    } else {
      style.counterStartPending = false;
      if (!String(style.counterStartAt ?? '').trim()) {
        const today = new Date();
        const y = today.getFullYear();
        const m = String(today.getMonth() + 1).padStart(2, '0');
        const d = String(today.getDate()).padStart(2, '0');
        style.counterStartAt =
          counterMode.value === 'day_up'
            ? `${y}-${m}-${d}`
            : `${y}-${m}-${d} ${String(today.getHours()).padStart(2, '0')}:${String(today.getMinutes()).padStart(2, '0')}:${String(today.getSeconds()).padStart(2, '0')}`;
      }
    }
  },
});

const counterStartPending = computed(() => props.widget?.style?.counterStartPending === true);

const counterStartAt = computed({
  get: () => String(props.widget?.style?.counterStartAt ?? ''),
  set: (value: string | null) => {
    const widget = props.widget;
    if (!widget) return;
    const style = ensureStyle(widget);
    style.counterStartAt = value ?? '';
    style.counterStartMode = 'specified';
    style.counterStartPending = false;
  },
});
const counterTargetAt = computed({
  get: () => String(props.widget?.style?.counterTargetAt ?? ''),
  set: (value: string | null) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).counterTargetAt = value ?? '';
  },
});
const counterInitialValue = computed({
  get: () => {
    const value = Number(props.widget?.style?.counterInitialValue);
    return Number.isFinite(value) ? value : 0;
  },
  set: (value: number | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    const style = ensureStyle(widget);
    const next = Number.isFinite(value) ? Number(value) : 0;
    style.counterInitialValue = next;
  },
});
const counterStepValue = computed({
  get: () => normalizeCounterStepValue(props.widget?.style?.counterStepValue),
  set: (value: number | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).counterStepValue = normalizeCounterStepValue(value);
  },
});
const counterStepPeriod = computed({
  get: () => {
    const value = String(props.widget?.style?.counterStepPeriod ?? 'day');
    return (
      counterStepPeriodOptions.some((item) => item.value === value) ? value : 'day'
    ) as CounterStepPeriod;
  },
  set: (value: CounterStepPeriod) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).counterStepPeriod = value;
  },
});
const counterTargetValue = computed<number | undefined>({
  get: () => {
    const raw = props.widget?.style?.counterTargetValue;
    if (raw === null || raw === undefined || String(raw).trim() === '') return undefined;
    const value = Number(raw);
    return Number.isFinite(value) ? value : undefined;
  },
  set: (value: number | null | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    // 输入时不限制目标大小，失焦后再校验目标与初始值的关系。
    ensureStyle(widget).counterTargetValue = value ?? '';
  },
});

function validateCounterTargetValue(): void {
  const widget = props.widget;
  if (!widget) return;
  const mode = counterMode.value;
  if (!['day_up', 'number_up', 'number_down'].includes(mode)) return;
  const style = ensureStyle(widget);
  const raw = style.counterTargetValue;
  if (raw === null || raw === undefined || String(raw).trim() === '') {
    style.counterTargetValue = '';
    return;
  }
  const num = Number(raw);
  const initial = Number(style.counterInitialValue);
  let message = '';
  if (Math.abs(num) > Number.MAX_SAFE_INTEGER) {
    message = '目标值超出安全计算范围，请重新输入';
  } else if (!Number.isFinite(num)) {
    message = '目标值请输入有效数字';
  } else if (mode === 'day_up' && (!Number.isInteger(num) || num < 1)) {
    message = '天数累计的目标值必须为大于或等于 1 的整数';
  } else if (mode === 'number_up' && Number.isFinite(initial) && num < initial) {
    message = '数值累计的目标值不能小于初始值';
  } else if (mode === 'number_down' && Number.isFinite(initial) && num > initial) {
    message = '数值倒数的目标值不能大于初始值';
  }
  if (message) {
    style.counterTargetValue = '';
    ElMessage.warning(message);
    return;
  }
  style.counterTargetValue = num;
}

const counterOnReach = computed({
  get: () =>
    (props.widget?.style?.counterOnReach === 'continue' ? 'continue' : 'stop') as CounterOnReach,
  set: (value: CounterOnReach) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).counterOnReach = value;
  },
});
const counterExpiredMessage = styleString('counterExpiredMessage', '已到期');
const counterDisplayFormat = computed({
  get: () => {
    const value = String(props.widget?.style?.counterDisplayFormat ?? '');
    if (counterNumericDisplayFormatOptions.some((item) => item.value === value)) {
      return value as CounterDisplayFormat;
    }
    return 'number';
  },
  set: (value: CounterDisplayFormat) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).counterDisplayFormat = value;
  },
});
const counterPrefix = styleString('counterPrefix', '');
const counterSuffix = styleString('counterSuffix', '');
const counterDecimalPlaces = styleString('decimalPlaces', 'auto');
const counterUseThousands = styleBoolean('useThousands', true);
const counterShowRuleHint = styleBoolean('showRuleHint', true);
const counterFontSize = styleNumber('fontSize', 28);
const counterAlign = styleString('align', 'center');
const counterColor = styleString('color', '#303847', true);
const counterFillMode = styleString('fillMode', 'transparent', true);
const counterFillColor = styleString('fillColor', '#ffffff', true);
const counterBorderColor = styleString('borderColor', '#dde4ef', true);

const showCounterStart = computed(
  () =>
    counterMode.value === 'day_up' ||
    counterMode.value === 'time_up' ||
    counterMode.value === 'number_up' ||
    counterMode.value === 'number_down',
);
const showCounterTargetAt = computed(() => counterMode.value === 'countdown');
const showCounterNumericFields = computed(
  () => counterMode.value === 'number_up' || counterMode.value === 'number_down',
);
const showCounterTargetValue = computed(
  () =>
    counterMode.value === 'day_up' ||
    counterMode.value === 'number_up' ||
    counterMode.value === 'number_down',
);
const showCounterDisplayFormat = computed(
  () => counterMode.value === 'number_up' || counterMode.value === 'number_down',
);
const showCounterDecimalPlaces = computed(() => showCounterDisplayFormat.value);
const showCounterThousands = computed(() => showCounterDisplayFormat.value);
const counterStartLabel = computed(() =>
  counterMode.value === 'day_up' ? '开始日期' : '开始时间',
);
const counterStartType = computed(() => (counterMode.value === 'day_up' ? 'date' : 'datetime'));

const TEXT_LEVEL_PRESETS = {
  body: { fontSize: 15, fontWeight: '400' },
  emphasis: { fontSize: 15, fontWeight: '600' },
  subtitle: { fontSize: 18, fontWeight: '700' },
  title: { fontSize: 22, fontWeight: '800' },
} as const;

const textLevel = computed({
  get: () => {
    const fontSize = Number(props.widget?.style?.fontSize ?? TEXT_LEVEL_PRESETS.body.fontSize);
    const fontWeight = String(
      props.widget?.style?.fontWeight ?? TEXT_LEVEL_PRESETS.body.fontWeight,
    );
    const matched = Object.entries(TEXT_LEVEL_PRESETS).find(
      ([, preset]) => preset.fontSize === fontSize && preset.fontWeight === fontWeight,
    );
    return matched?.[0] ?? 'custom';
  },
  set: (level: string) => {
    const widget = props.widget;
    const preset = TEXT_LEVEL_PRESETS[level as keyof typeof TEXT_LEVEL_PRESETS];
    if (!widget || !preset) return;
    const style = ensureStyle(widget);
    style.fontSize = preset.fontSize;
    style.fontWeight = preset.fontWeight;
  },
});
const textBackgroundColor = computed({
  get: () => {
    const themed = themeStyleValue('background');
    if (themed && /^#[0-9a-f]{6}$/i.test(themed)) return themed;
    const bg = props.widget?.style?.background;
    return typeof bg === 'string' && /^#[0-9a-f]{6}$/i.test(bg) ? bg : '#ffffff';
  },
  set: (color: string) => {
    const widget = props.widget;
    if (!widget) return;
    const style = ensureStyle(widget);
    const bg = style.background;
    const isColorMode = typeof bg === 'string' && bg !== 'transparent' && Boolean(bg);
    if (isColorMode) {
      markThemeCustom();
      style.background = color;
    }
  },
});
const textBackgroundMode = computed({
  get: () => {
    if (resolveBuiltInThemePreset(props.schema.globalSettings.themePreset)) return 'transparent';
    const bg = props.widget?.style?.background;
    return typeof bg === 'string' && bg !== 'transparent' && bg ? 'color' : 'transparent';
  },
  set: (mode: string) => {
    const widget = props.widget;
    if (!widget) return;
    markThemeCustom();
    const style = ensureStyle(widget);
    if (mode === 'transparent') {
      style.background = 'transparent';
      return;
    }
    const current = style.background;
    style.background =
      typeof current === 'string' && /^#[0-9a-f]{6}$/i.test(current) ? current : '#ffffff';
  },
});

const sortOrder = computed({
  get: () => (props.widget?.style?.sortOrder === 'asc' ? 'asc' : 'desc'),
  set: (value: 'asc' | 'desc') => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).sortOrder = value;
  },
});
/** 限制数量：默认关=展示全部；开启后才显示数量输入。 */
const limitEnabled = styleBoolean('limitEnabled', false);
const topN = computed({
  get: () => {
    const value = Number(props.widget?.style?.topN);
    return Number.isFinite(value) && value > 0 ? Math.trunc(value) : 10;
  },
  set: (value: number | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).topN = Number.isFinite(value) ? Math.max(1, Math.trunc(Number(value))) : 10;
  },
});
const chartSort = styleString('sort', 'metric_desc');

const metricPrefix = styleString('prefix', '');
const metricSuffix = styleString('suffix', '');
const metricDecimal = styleString('decimalPlaces', 'auto');
const metricValueSize = styleNumber('valueSize', 30);
const metricFillMode = styleString('fillMode', 'transparent', true);
const metricFillColor = styleString('fillColor', '#ffffff', true);

const showLegend = styleBoolean('showLegend', true);
const showDataLabel = computed({
  get: () => {
    const value = props.widget?.style?.showDataLabel;
    return typeof value === 'boolean' ? value : widgetType.value === 'pie';
  },
  set: (value: boolean) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).showDataLabel = value;
  },
});
const legendPosition = styleString('legendPosition', 'bottom');
const colorScheme = styleString('colorScheme', 'platform', true);
const COLOR_SCHEME_SWATCHES: Record<string, string[]> = {
  platform: ['#4f46e5', '#06b6d4', '#16a34a', '#f59e0b', '#ef4444', '#a855f7'],
  business: ['#8dd3c7', '#ffffb3', '#bebada', '#fb8072', '#80b1d3', '#fdb462'],
  cool: ['#4e79a7', '#f28e2b', '#e15759', '#76b7b2', '#59a14f', '#edc948'],
  warm: ['#1b9e77', '#d95f02', '#7570b3', '#e7298a', '#66a61e', '#e6ab02'],
  tech: ['#003f5c', '#2f4b7c', '#665191', '#a05195', '#d45087', '#f95d6a'],
  nature: ['#a6cee3', '#1f78b4', '#b2df8a', '#33a02c', '#fb9a99', '#e31a1c'],
  vivid: ['#e41a1c', '#377eb8', '#4daf4a', '#984ea3', '#ff7f00', '#ffff33'],
  muted: ['#577590', '#f4a261', '#e76f51', '#81b29a', '#6a994e', '#e9c46a'],
  minimal: ['#111827', '#374151', '#6b7280', '#2563eb', '#10b981', '#f59e0b'],
  'warm-vibrant': ['#ef4444', '#f97316', '#eab308', '#22c55e', '#3b82f6', '#a855f7'],
  'business-steady': ['#2563eb', '#0891b2', '#059669', '#d97706', '#7c3aed', '#64748b'],
  'future-tech': ['#00e5ff', '#2979ff', '#7c4dff', '#00e676', '#ffea00', '#ff4081'],
  contrast: ['#0f172a', '#e11d48', '#2563eb', '#16a34a', '#f59e0b', '#7c3aed'],
  'office-mist': ['#2563eb', '#0ea5e9', '#14b8a6', '#3b82f6', '#06b6d4', '#0284c7'],
  'ops-teal': ['#0d9488', '#059669', '#2563eb', '#14b8a6', '#0ea5e9', '#047857'],
  graphite: ['#3b82f6', '#22d3ee', '#8b5cf6', '#60a5fa', '#06b6d4', '#a78bfa'],
  'human-sand': ['#c2410c', '#65a30d', '#64748b', '#ea580c', '#4d7c0f', '#94a3b8'],
  'analysis-violet': ['#4f46e5', '#7c3aed', '#2563eb', '#06b6d4', '#6366f1', '#8b5cf6'],
  'clear-contrast': ['#0f172a', '#2563eb', '#dc2626', '#16a34a', '#ca8a04', '#7c3aed'],
};
const colorSchemeSwatches = computed(
  () => COLOR_SCHEME_SWATCHES[String(colorScheme.value)] || COLOR_SCHEME_SWATCHES.platform,
);
const valueUnit = styleString('valueUnit', 'auto');
const customUnit = styleString('customUnit', '');
const chartDecimal = styleString('decimalPlaces', 'auto');
const showAxis = styleBoolean('showAxis', true);
const showGrid = styleBoolean('showGrid', true);
const barDirection = styleString('barDirection', 'vertical');
const barMode = styleString('barMode', 'normal');
const linePoint = styleBoolean('linePoint', true);
const lineArea = styleBoolean('lineArea', false);
const lineSmooth = styleBoolean('lineSmooth', true);
const lineWidth = styleNumber('lineWidth', 2);
const xLabelOrientation = styleString('xLabelOrientation', 'horizontal');
const forceAllLabels = styleBoolean('forceAllLabels', false);
const xAxisAbbr = styleBoolean('xAxisAbbr', false);
const xAxisTitle = styleString('xAxisTitle', '');
const yAxisTitle = styleString('yAxisTitle', '');
const yAxisMax = styleString('yAxisMax', '');
const yAxisMin = styleString('yAxisMin', '');
const pieType = styleString('pieType', 'pie');
const pieLabelLayout = computed({
  get: () => {
    const value = props.widget?.style?.pieLabelLayout;
    if (value === 'outer' || value === 'inside' || value === 'legend') return value;
    return props.widget?.style?.showDataLabel === false ? 'legend' : 'outer';
  },
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    const style = ensureStyle(widget);
    style.pieLabelLayout = value;
    style.showDataLabel = value !== 'legend';
  },
});
const pieLabelLineColor = styleString('pieLabelLineColor', '#000000', true);
const pieLabelContent = styleString('pieLabelContent', 'value');
const pieLegendContent = styleString('pieLegendContent', 'name');
const pieCenterContent = styleString('pieCenterContent', 'none');
const chartLimit = computed({
  get: () => {
    const value = Number(props.widget?.style?.limit);
    const fallback = widgetType.value === 'line' ? 8 : 6;
    return Number.isFinite(value) && value > 0 ? Math.trunc(value) : fallback;
  },
  set: (value: number | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    const fallback = widgetType.value === 'line' ? 8 : 6;
    const n = Number.isFinite(value) ? Math.trunc(Number(value)) : fallback;
    ensureStyle(widget).limit = Math.max(1, n);
  },
});

const chartPlotBackgroundMode = computed({
  get: () => {
    const preset = resolveBuiltInThemePreset(props.schema.globalSettings.themePreset);
    if (preset) {
      return preset.widgetBackground && preset.widgetBackground !== 'transparent'
        ? 'color'
        : 'transparent';
    }
    const value = props.widget?.style?.plotBackground;
    return typeof value === 'string' && value !== 'transparent' && value ? 'color' : 'transparent';
  },
  set: (mode: string) => {
    const widget = props.widget;
    if (!widget) return;
    markThemeCustom();
    const style = ensureStyle(widget);
    if (mode === 'transparent') {
      style.plotBackground = 'transparent';
      return;
    }
    const current = style.plotBackground;
    style.plotBackground =
      typeof current === 'string' && /^#[0-9a-f]{6}$/i.test(current) ? current : '#ffffff';
  },
});

const chartPlotBackgroundColor = computed({
  get: () => {
    const themed = themeStyleValue('plotBackground');
    if (themed && /^#[0-9a-f]{6}$/i.test(themed)) return themed;
    const value = props.widget?.style?.plotBackground;
    return typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value) ? value : '#ffffff';
  },
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    markThemeCustom();
    ensureStyle(widget).plotBackground = value;
  },
});

const rankingStyle = styleString('rankStyle', 'podium');
const rankingShowValue = styleBoolean('showValue', true);
const rankingShowDivider = styleBoolean('showDivider', true);
const rankingRowHeight = styleNumber('rowHeight', 34);
const rankingSortBy = styleString('rankingSortBy', 'value');

const tableShowHeader = styleBoolean('showHeader', true);
const tableShowIndex = styleBoolean('showIndex', false);
const tableShowBorder = styleBoolean('tableBorderVisible', true);
const tableZebra = styleBoolean('zebra', true);
const tableRowHeight = styleNumber('rowHeight', 32);
const tableTextOverflow = styleString('textOverflow', 'ellipsis');
const tableAlign = computed({
  get: () => {
    const value = props.widget?.style?.align;
    if (value === 'center' || value === 'right') return value;
    return 'left';
  },
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).align = value === 'center' || value === 'right' ? value : 'left';
  },
});
const tableShowSummary = styleBoolean('showSummary', true);
/**
 * 明细表「显示前 N 条」：取数窗口（先筛再按 created_at/_id 取最新 N 条主表）。
 * 与下方「排序字段」分离——排序只作用于已取到的这 N 条。
 */
const tableRowLimit = computed({
  get: () => coerceTableRowLimit(props.widget?.style?.tableRowLimit),
  set: (value: number) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).tableRowLimit = coerceTableRowLimit(value);
  },
});
const tableFreezeFirst = styleBoolean('freezeFirst', true);
const tableColumnWidth = computed({
  get: () => (props.widget?.style?.columnWidth === 'normal' ? 'normal' : 'fit'),
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).columnWidth = value === 'normal' ? 'normal' : 'fit';
  },
});
const tableAutoScroll = styleBoolean('autoScroll', false);
const tableAutoScrollSpeed = computed({
  get: () => {
    const value = props.widget?.style?.autoScrollSpeed;
    return value === 'slow' || value === 'fast' ? value : 'normal';
  },
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).autoScrollSpeed = value === 'slow' || value === 'fast' ? value : 'normal';
  },
});
const tableSortFieldOptions = computed(() => {
  const binding = props.widget?.dataBinding;
  const seen = new Set<string>();
  const options: { fieldId: string; fieldName: string }[] = [];
  for (const field of [...(binding?.dimensions ?? []), ...(binding?.metrics ?? [])]) {
    if (!seen.has(field.fieldId)) {
      seen.add(field.fieldId);
      options.push({
        fieldId: field.fieldId,
        fieldName: fieldDisplayName(field.fieldId, field.fieldName),
      });
    }
  }
  return options;
});
const tableSortField = computed({
  get: () => {
    const value = props.widget?.style?.sortField;
    if (typeof value !== 'string' || !value) return '';
    return tableSortFieldOptions.value.some((item) => item.fieldId === value) ? value : '';
  },
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).sortField = value;
  },
});
const tableHeaderBackground = computed({
  get: () => {
    const value = props.widget?.style?.headerBackground;
    return typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value) ? value : '#f8fafc';
  },
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    markThemeCustom();
    ensureStyle(widget).headerBackground = value;
  },
});
const tableHeaderBackgroundMode = computed({
  get: () => {
    const mode = props.widget?.style?.headerBackgroundMode;
    if (mode === 'color') return 'color';
    if (mode === 'auto') return 'auto';
    return typeof props.widget?.style?.headerBackground === 'string' ? 'color' : 'auto';
  },
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    markThemeCustom();
    ensureStyle(widget).headerBackgroundMode = value === 'color' ? 'color' : 'auto';
  },
});
const progressType = styleString('progressType', 'bar');
const progressDisplay = styleString('progressDisplay', 'completion');
const progressTrackColor = styleString('trackColor', '#edf1f7', true);
const progressDecimal = styleString('decimalPlaces', 'auto');
const progressShowPercent = styleBoolean('showPercent', true);
const progressShowCurrent = styleBoolean('showCurrentValue', true);
const progressShowTarget = styleBoolean('showTargetValue', true);
const progressLimit = computed({
  get: () => {
    const value = Number(props.widget?.style?.limit);
    return Number.isFinite(value) && value > 0 ? Math.trunc(value) : 8;
  },
  set: (value: number | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    const n = Number.isFinite(value) ? Math.trunc(Number(value)) : 8;
    ensureStyle(widget).limit = Math.max(1, n);
  },
});

const linkableWidgets = computed(() =>
  props.schema.widgets.filter((item) => isLinkableDashboardWidget(item, props.widget?.widgetId)),
);
const linkedWidgetIds = computed({
  get: () => {
    const raw = props.widget?.style?.targetWidgetIds;
    return Array.isArray(raw) ? raw.map(String) : [];
  },
  set: (ids: string[]) => {
    if (!props.widget) return;
    if (!ids.length && linkableWidgets.value.length) {
      ElMessage.warning('筛选组件至少需要关联一个组件');
      return;
    }
    ensureStyle(props.widget).targetWidgetIds = ids;
  },
});
const allWidgetsLinked = computed(
  () =>
    linkableWidgets.value.length > 0 &&
    linkedWidgetIds.value.length === linkableWidgets.value.length,
);
function toggleAllLinkedWidgets(selected: boolean): void {
  linkedWidgetIds.value = (
    selected ? linkableWidgets.value : linkableWidgets.value.slice(0, 1)
  ).map((item) => item.widgetId);
}
function setLinkedWidgetSelected(widgetId: string, selected: boolean): void {
  linkedWidgetIds.value = selected
    ? [...new Set([...linkedWidgetIds.value, widgetId])]
    : linkedWidgetIds.value.filter((id) => id !== widgetId);
}
const linkedWidgets = computed(() =>
  linkableWidgets.value.filter((item) => linkedWidgetIds.value.includes(item.widgetId)),
);
const filterKind = computed({
  get: () => {
    const value = props.widget?.style?.filterKind;
    return value === 'range' || value === 'time' ? value : 'dropdown';
  },
  set: (value: string) => {
    const widget = props.widget;
    if (!widget) return;
    const kind = value === 'range' || value === 'time' ? value : 'dropdown';
    ensureStyle(widget).filterKind = kind;
    ensureBinding(widget).filters = [
      { fieldId: '', operator: kind === 'dropdown' ? 'in' : 'between', value: [] },
    ];
  },
});
const commonFilterFields = computed(() =>
  listCommonCatalogFields(linkedWidgets.value, datasetFromCache).filter((field) =>
    filterFieldMatchesKind(field.fieldType, filterKind.value),
  ),
);
const filterFieldId = computed({
  get: () => props.widget?.dataBinding?.filters?.[0]?.fieldId || '',
  set: (id: string) => {
    const widget = props.widget;
    if (!widget) return;
    const meta = commonFilterFields.value.find((field) => field.fieldId === id);
    if (meta && filterKind.value === 'range' && !isMetricFieldType(meta.fieldType)) {
      ElMessage.warning(
        `当前字段不符合区间筛选的数字类型要求（「${meta.fieldName}」类型为 ${meta.fieldType}）。若填写的是阿拉伯数字仍可筛选，非数字内容不参与区间比较`,
      );
    }
    const binding = ensureBinding(widget);
    binding.dimensions = meta ? [{ fieldId: meta.fieldId, fieldName: meta.fieldName }] : [];
    binding.filters = [
      {
        fieldId: meta?.fieldId || '',
        operator: normalizeFilterOperator(binding.filters[0]?.operator || '', filterKind.value),
        value: [],
      },
    ];
    ensureStyle(widget).filterFieldType = meta?.fieldType || '';
  },
});
const filterOperator = computed({
  get: () =>
    normalizeFilterOperator(
      props.widget?.dataBinding?.filters?.[0]?.operator || '',
      filterKind.value,
    ),
  set: (operator: string) => {
    if (!props.widget) return;
    ensureBinding(props.widget).filters = [{ fieldId: filterFieldId.value, operator, value: [] }];
  },
});
const filterOperatorOptions = computed(() => optionsForFilterKind(filterKind.value));
const filterFieldMappings = computed(() => {
  const currentName = props.widget?.dataBinding?.dimensions[0]?.fieldName || '';
  const currentType = String(props.widget?.style?.filterFieldType || '');
  const source =
    commonFilterFields.value.find((field) => field.fieldId === filterFieldId.value) ||
    commonFilterFields.value.find(
      (field) => field.fieldName === currentName && field.fieldType === currentType && currentName,
    );
  if (!source || !linkedWidgets.value.length) return [];
  return linkedWidgets.value.map((item) => {
    const dataset = datasetFromCache(effectiveWidgetDatasetId(item));
    return {
      widgetId: item.widgetId,
      title: item.title || item.widgetType,
      datasetName: dataset?.datasetName || item.dataSource?.sourceName || '未命名数据集',
      fieldName: findMappedCatalogField(source, dataset)?.fieldName || '',
    };
  });
});

/** 相同「数据集 · 映射字段」合并成一行，避免每个组件各占一行显得乱 */
const filterFieldMappingGroups = computed(() => {
  const groups = new Map<
    string,
    { key: string; datasetName: string; fieldName: string; titles: string[] }
  >();
  for (const row of filterFieldMappings.value) {
    const fieldName = row.fieldName || '无可映射字段';
    const key = `${row.datasetName}::${fieldName}`;
    const existing = groups.get(key);
    if (existing) {
      existing.titles.push(row.title);
    } else {
      groups.set(key, {
        key,
        datasetName: row.datasetName,
        fieldName,
        titles: [row.title],
      });
    }
  }
  return [...groups.values()];
});
const cascadeFilterOptions = computed(() =>
  props.schema.widgets
    .filter((item) => {
      if (item.widgetType !== 'filter' || item.widgetId === props.widget?.widgetId) return false;
      const seen = new Set<string>();
      let parent: DashboardWidget | undefined = item;
      while (parent && !seen.has(parent.widgetId)) {
        if (parent.widgetId === props.widget?.widgetId) return false;
        seen.add(parent.widgetId);
        const parentId: unknown =
          parent.style?.filterLinkMode === 'linked' ? parent.style.linkedFilterWidgetId : '';
        parent = props.schema.widgets.find((candidate) => candidate.widgetId === parentId);
      }
      return true;
    })
    .map((item) => ({
      widgetId: item.widgetId,
      label: `${item.title || '筛选组件'} / ${
        item.dataBinding?.dimensions[0]?.fieldName || '筛选字段'
      }`,
    })),
);
const overlappingFilterHint = computed(() =>
  hasOverlappingFilterTargets(props.schema.widgets, props.widget) ? FILTER_AND_HINT : '',
);
const filterLinkMode = computed({
  get: () => (props.widget?.style?.filterLinkMode === 'linked' ? 'linked' : 'single'),
  set: (value: string) => {
    if (!props.widget) return;
    const style = ensureStyle(props.widget);
    style.filterLinkMode = value;
    style.linkedFilterWidgetId =
      value === 'linked' ? cascadeFilterOptions.value[0]?.widgetId || '' : '';
  },
});
const linkedFilterWidgetId = computed({
  get: () => String(props.widget?.style?.linkedFilterWidgetId || ''),
  set: (value: string) => {
    if (props.widget) ensureStyle(props.widget).linkedFilterWidgetId = value;
  },
});

const linkedFilterCatalogsReady = computed(() => {
  const datasetIds = linkedWidgets.value.map((item) => effectiveWidgetDatasetId(item));
  return filterCatalogsReady({
    datasetIds,
    datasetSourceTypes: datasetIds.map((id) => parseDashboardDatasetRef(id)?.sourceType || ''),
    formCatalogStatus: formCatalogStatus.value,
    dataFactoryCatalogStatus: dataFactoryCatalogStatus.value,
    listedFormIds: formDatasets.value.map((item) => item.datasetId),
    listedFactoryIds: dataFactoryDatasets.value.map((item) => item.datasetId),
    fieldStatus: fieldCatalogStatus.value,
  });
});

const savedFilterFieldInvalid = computed(() => {
  if (widgetType.value !== 'filter') return false;
  const widget = props.widget;
  if (!widget) return false;
  return (
    resolveFilterFieldSync({
      ready: linkedFilterCatalogsReady.value,
      currentFieldId: filterFieldId.value,
      currentFieldName: widget.dataBinding?.dimensions[0]?.fieldName || '',
      currentFieldType: String(widget.style?.filterFieldType || ''),
      commonFields: commonFilterFields.value,
    }).action === 'invalid'
  );
});

watch(
  () => [
    props.widget?.widgetId,
    filterKind.value,
    linkedWidgetIds.value,
    commonFilterFields.value,
    linkableWidgets.value.map((item) => effectiveWidgetDatasetId(item)),
    fieldsByDatasetId.value,
    fieldCatalogStatus.value,
    formCatalogStatus.value,
    dataFactoryCatalogStatus.value,
  ],
  () => {
    const widget = props.widget;
    if (!filterPanelAlive || widget?.widgetType !== 'filter') return;
    const style = ensureStyle(widget);
    noteFilterLinkChange(linkedWidgetIds.value.join('\n'));
    const candidates = linkableWidgets.value;
    const savedIds = Array.isArray(style.targetWidgetIds) ? style.targetWidgetIds.map(String) : [];
    const ids = linkedWidgetIds.value.filter((id) =>
      candidates.some((item) => item.widgetId === id),
    );
    if (!ids.length && !savedIds.length && candidates.length) ids.push(candidates[0].widgetId);
    if (JSON.stringify(ids) !== JSON.stringify(linkedWidgetIds.value)) style.targetWidgetIds = ids;
    // 筛选组件只消费关联组件的数据源，不再自动绑定表单。
    if (widget.dataSource !== undefined) widget.dataSource = undefined;
    if (widget.datasetId !== undefined) widget.datasetId = undefined;
    if (style.filterRuntimeValue !== undefined) style.filterRuntimeValue = undefined;
    const decision = resolveFilterFieldSync({
      ready: linkedFilterCatalogsReady.value,
      relink: filterRelinkPending.value,
      currentFieldId: filterFieldId.value,
      currentFieldName: widget.dataBinding?.dimensions[0]?.fieldName || '',
      currentFieldType: String(style.filterFieldType || ''),
      commonFields: commonFilterFields.value,
    });
    if (decision.action === 'wait') return;
    filterRelinkPending.value = false;
    if (decision.action === 'init') filterFieldId.value = decision.fieldId;
    if (decision.action === 'remap') applyMappedFilterField(widget, decision.fieldId);
  },
  { immediate: true },
);

function noteFilterLinkChange(signature: string): void {
  if (filterLinkBaseline.value === '') {
    filterLinkBaseline.value = signature;
    return;
  }
  if (signature === filterLinkBaseline.value) return;
  filterRelinkPending.value = true;
  filterLinkBaseline.value = signature;
}

function applyMappedFilterField(widget: DashboardWidget, fieldId: string): void {
  const meta = commonFilterFields.value.find((field) => field.fieldId === fieldId);
  if (!meta || filterFieldId.value === meta.fieldId) return;
  const binding = ensureBinding(widget);
  const current = binding.filters[0];
  binding.dimensions = [{ fieldId: meta.fieldId, fieldName: meta.fieldName }];
  binding.filters = [
    {
      fieldId: meta.fieldId,
      operator: normalizeFilterOperator(current?.operator || '', filterKind.value),
      value: current?.value ?? [],
    },
  ];
  ensureStyle(widget).filterFieldType = meta.fieldType;
}

const canvasBackground = computed({
  get: () => resolveDashboardThemeSurface(ensureGlobalSettings()).canvasBackground,
  set: (value: string) => {
    markThemeCustom();
    ensureGlobalSettings().canvasBackground = value;
  },
});

/** 上次选用的纯色；选特色预设时保留，避免取色器回退成白色 */
const lastSolidCanvasBackground = ref('#ffffff');

function isSolidCanvasColor(value: string): boolean {
  return /^#[0-9a-f]{6}$/i.test(value);
}

watch(
  canvasBackground,
  (value) => {
    if (isSolidCanvasColor(value)) lastSolidCanvasBackground.value = value;
  },
  { immediate: true },
);

const activeCanvasBackgroundPreset = computed(
  () => CANVAS_BACKGROUND_PRESETS.find((preset) => preset.value === canvasBackground.value) ?? null,
);

const themePreset = computed<DashboardThemePreset>({
  get: () => ensureGlobalSettings().themePreset || 'default',
  set: (value) => {
    applyThemePreset(value);
  },
});

function applyThemePreset(value: DashboardThemePreset): void {
  const settings = ensureGlobalSettings();
  settings.themePreset = value;
  const theme = resolveBuiltInThemePreset(value);
  if (!theme) return;

  settings.canvasBackground = theme.canvasBackground;
  settings.widgetFontColor = theme.widgetFontColor;
  settings.widgetBorderColor = theme.widgetBorderColor;
  settings.widgetRadius = theme.widgetRadius;
  settings.widgetShadow = theme.widgetShadow;
  settings.theme =
    theme.canvasBackground === '#000000' ||
    theme.canvasBackground === '#12151c' ||
    theme.canvasBackground === '#05224a'
      ? 'dark'
      : 'light';

  for (const widget of props.schema.widgets) {
    applyBuiltInThemeToWidget(widget, value);
  }
}

const canvasBackgroundPickerValue = computed(() => {
  const value = canvasBackground.value;
  if (isSolidCanvasColor(value)) return value;
  return lastSolidCanvasBackground.value;
});

const globalWidgetFontColor = computed({
  get: () => resolveDashboardThemeSurface(ensureGlobalSettings()).widgetFontColor,
  set: (value: string) => {
    markThemeCustom();
    ensureGlobalSettings().widgetFontColor = value;
  },
});

const globalWidgetBorderColor = computed({
  get: () => resolveDashboardThemeSurface(ensureGlobalSettings()).widgetBorderColor,
  set: (value: string) => {
    markThemeCustom();
    ensureGlobalSettings().widgetBorderColor = value;
  },
});

const componentFontColor = computed(() => {
  const preset = resolveBuiltInThemePreset(props.schema.globalSettings.themePreset);
  if (preset) return preset.widgetFontColor;
  const value = props.widget?.style?.fontColor;
  if (props.widget?.style?.fontColorMode === 'theme') return globalWidgetFontColor.value;
  return typeof value === 'string' && value ? value : globalWidgetFontColor.value;
});

const componentBorderColor = computed(() => {
  const preset = resolveBuiltInThemePreset(props.schema.globalSettings.themePreset);
  if (preset) return preset.widgetBorderColor;
  const value = props.widget?.style?.borderColor;
  const mode = props.widget?.style?.borderColorMode;
  if (mode === 'theme') return globalWidgetBorderColor.value;
  return typeof value === 'string' && value && mode === 'custom'
    ? value
    : globalWidgetBorderColor.value;
});

const componentBorderVisible = computed({
  get: () => {
    const themed = themeShowsWidgetBorder(
      props.schema.globalSettings.themePreset,
      props.widget?.widgetType,
    );
    if (themed !== undefined) return themed;
    const value = props.widget?.style?.showBorder;
    return typeof value === 'boolean' ? value : true;
  },
  set: (value: boolean) => {
    const widget = props.widget;
    if (!widget) return;
    markThemeCustom();
    ensureStyle(widget).showBorder = value;
  },
});

function onCanvasBackgroundActiveChange(value: string | null): void {
  if (!value || !isSolidCanvasColor(value)) return;
  lastSolidCanvasBackground.value = value;
  canvasBackground.value = value;
}

function onGlobalColorChange(
  key: 'widgetFontColor' | 'widgetBorderColor',
  value: string | null,
): void {
  if (!value) return;
  markThemeCustom();
  ensureGlobalSettings()[key] = value;
}

function onLiveColorChange(key: string, value: string | null): void {
  const widget = props.widget;
  if (!widget || !value) return;
  markThemeCustom();
  const style = ensureStyle(widget);
  style[key] = value;
  if (key === 'fontColor' || key === 'borderColor' || key === 'color') {
    style[`${key}Mode`] = 'custom';
  }
}

function selectCanvasBackgroundPreset(value: string): void {
  // 选预设不覆盖 lastSolid，纯色取色器仍显示上次纯色
  canvasBackground.value = value;
}

const widgetRadius = computed({
  get: () => resolveDashboardThemeSurface(ensureGlobalSettings()).widgetRadius,
  set: (value: number | undefined) => {
    markThemeCustom();
    ensureGlobalSettings().widgetRadius = Number.isFinite(value) ? Number(value) : 8;
  },
});

const counterBorderRadius = computed({
  get: () => {
    const value = Number(props.widget?.style?.borderRadius);
    return Number.isFinite(value) ? value : widgetRadius.value;
  },
  set: (value: number | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    ensureStyle(widget).borderRadius = Number.isFinite(value) ? Number(value) : widgetRadius.value;
  },
});

const textBorderRadius = computed({
  get: () => {
    const preset = resolveBuiltInThemePreset(props.schema.globalSettings.themePreset);
    if (preset) return preset.widgetRadius;
    const value = Number(props.widget?.style?.borderRadius);
    return Number.isFinite(value) ? value : widgetRadius.value;
  },
  set: (value: number | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    markThemeCustom();
    ensureStyle(widget).borderRadius = Number.isFinite(value) ? Number(value) : widgetRadius.value;
  },
});

const componentRadius = computed({
  get: () => {
    const preset = resolveBuiltInThemePreset(props.schema.globalSettings.themePreset);
    if (preset) return preset.widgetRadius;
    const value = Number(props.widget?.style?.borderRadius);
    return Number.isFinite(value) ? value : widgetRadius.value;
  },
  set: (value: number | undefined) => {
    const widget = props.widget;
    if (!widget) return;
    markThemeCustom();
    ensureStyle(widget).borderRadius = Number.isFinite(value) ? Number(value) : widgetRadius.value;
  },
});

const showChartData = computed(() => ['bar', 'line', 'pie'].includes(widgetType.value));
const showCardBackgroundData = computed(() =>
  ['bar', 'line', 'pie', 'ranking', 'table', 'progress', 'filter'].includes(widgetType.value),
);
const showRankingData = computed(() => widgetType.value === 'ranking');
const showMetricData = computed(() => widgetType.value === 'metric');
const showTableData = computed(() => widgetType.value === 'table');
const showProgressData = computed(() => widgetType.value === 'progress');
const showFilterData = computed(() => widgetType.value === 'filter');
const showBindingData = computed(
  () =>
    showChartData.value || showRankingData.value || showTableData.value || showProgressData.value,
);

/** 需要选数据集的组件：指标卡/图/表/进度（筛选吃关联组件数据源，不在此选） */
const showDataSourceSection = computed(
  () =>
    showMetricData.value ||
    showChartData.value ||
    showRankingData.value ||
    showTableData.value ||
    showProgressData.value,
);
</script>

<template>
  <div
    class="dashboard-property-panel"
    :class="{
      'is-component-config': widget && !canvasStyle,
      'is-canvas-config': canvasStyle,
    }"
  >
    <template v-if="dimensionPickerOpen && widget">
      <section class="dashboard-property-panel__field-picker">
        <header class="dashboard-property-panel__field-picker-head">
          <p class="dashboard-property-panel__field-picker-kicker">字段选择</p>
          <ElButton
            class="dashboard-property-panel__return-button"
            text
            size="small"
            @click="closeDimensionPicker"
          >
            返回配置
          </ElButton>
        </header>
        <div class="dashboard-property-panel__field-picker-selected">
          <div class="dashboard-property-panel__field-picker-label">
            已选 {{ pickerDimensionIds.length }} / {{ pickerDimensionLimit }}
          </div>
          <div
            v-if="pickerDimensionIds.length"
            class="dashboard-property-panel__field-picker-chips"
          >
            <button
              v-for="fieldId in pickerDimensionIds"
              :key="fieldId"
              type="button"
              class="dashboard-property-panel__field-picker-chip"
              @click="toggleDimensionField(fieldId)"
            >
              {{ fieldDisplayName(fieldId) }}
              <span>×</span>
            </button>
          </div>
        </div>
        <ElInput v-model="dimensionPickerKeyword" clearable placeholder="搜索字段" />
        <div class="dashboard-property-panel__field-picker-list">
          <section v-for="group in filteredDimensionPickerGroups" :key="group.label">
            <p class="dashboard-property-panel__field-picker-group-title">{{ group.label }}</p>
            <button
              v-for="field in group.fields"
              :key="field.fieldId"
              type="button"
              class="dashboard-property-panel__field-picker-item"
              :class="{ 'is-selected': isDimensionSelected(field.fieldId) }"
              :disabled="
                !isDimensionSelected(field.fieldId) &&
                pickerDimensionIds.length >= pickerDimensionLimit
              "
              @click="toggleDimensionField(field.fieldId)"
            >
              <span>{{ field.fieldName }}</span>
              <small>{{ field.fieldType }}</small>
              <b v-if="isDimensionSelected(field.fieldId)">✓</b>
            </button>
          </section>
          <ElEmpty
            v-if="!filteredDimensionPickerGroups.length"
            description="没有匹配的字段"
            :image-size="56"
          />
        </div>
      </section>
    </template>

    <template v-else-if="metricPickerOpen && widget">
      <section class="dashboard-property-panel__field-picker">
        <header class="dashboard-property-panel__field-picker-head">
          <p class="dashboard-property-panel__field-picker-kicker">字段选择</p>
          <ElButton
            class="dashboard-property-panel__return-button"
            text
            size="small"
            @click="closeMetricPicker"
          >
            返回配置
          </ElButton>
        </header>

        <div class="dashboard-property-panel__field-picker-selected">
          <div class="dashboard-property-panel__field-picker-label">
            已选 {{ pickerMetricIds.length }}
            <template v-if="pickerMetricLimitBounded">/ {{ pickerMetricLimit }}</template>
          </div>
          <div v-if="pickerMetricIds.length" class="dashboard-property-panel__field-picker-chips">
            <button
              v-for="fieldId in pickerMetricIds"
              :key="fieldId"
              type="button"
              class="dashboard-property-panel__field-picker-chip"
              @click="toggleMetricField(fieldId)"
            >
              {{ fieldDisplayName(fieldId) }}
              <span>×</span>
            </button>
          </div>
        </div>

        <ElInput v-model="metricPickerKeyword" clearable placeholder="搜索字段" />

        <div class="dashboard-property-panel__field-picker-list">
          <section v-for="group in filteredMetricPickerGroups" :key="group.label">
            <p class="dashboard-property-panel__field-picker-group-title">{{ group.label }}</p>
            <button
              v-for="field in group.fields"
              :key="field.fieldId"
              type="button"
              class="dashboard-property-panel__field-picker-item"
              :class="{ 'is-selected': isMetricSelected(field.fieldId) }"
              :disabled="
                !isMetricSelected(field.fieldId) && pickerMetricIds.length >= pickerMetricLimit
              "
              @click="toggleMetricField(field.fieldId)"
            >
              <span>{{ field.fieldName }}</span>
              <small>{{ field.fieldType }}</small>
              <b v-if="isMetricSelected(field.fieldId)">✓</b>
            </button>
          </section>
          <ElEmpty
            v-if="!filteredMetricPickerGroups.length"
            description="没有匹配的字段"
            :image-size="56"
          />
        </div>
      </section>
    </template>

    <template v-else-if="editingDimension && widget">
      <section class="dashboard-property-panel__field-settings">
        <header class="dashboard-property-panel__field-picker-head">
          <div>
            <p class="dashboard-property-panel__field-picker-kicker">单字段配置</p>
            <h3>{{ editingDimension.fieldName }}</h3>
          </div>
          <ElButton
            class="dashboard-property-panel__return-button"
            text
            size="small"
            @click="closeDimensionSettings"
          >
            返回维度
          </ElButton>
        </header>

        <div class="dashboard-property-panel__field-settings-source">
          {{ editingDimension.fieldName }} ·
          {{ fieldMeta(editingDimension.fieldId)?.fieldType || '字段' }}
        </div>
        <div class="dashboard-property-panel__field">
          <label>修改显示名</label>
          <ElInput v-model="editingDimensionAlias" maxlength="40" />
        </div>
        <template v-if="isEditingDimensionDateField()">
          <div class="dashboard-property-panel__field">
            <label>汇总方式</label>
            <ElSelect v-model="editingDimensionGranularity" class="is-full">
              <ElOption label="年" value="year" />
              <ElOption label="年-季" value="year_quarter" />
              <ElOption label="年-月" value="year_month" />
              <ElOption label="年-周" value="year_week" />
              <ElOption label="年-月-日" value="year_month_day" />
            </ElSelect>
          </div>
          <div class="dashboard-property-panel__field">
            <label>数据格式</label>
            <ElSelect v-model="editingDimensionDateFormat" class="is-full">
              <ElOption
                v-for="[value, sample] in editingDimensionDateFormatOptions"
                :key="value"
                :label="`${value}（${sample}）`"
                :value="value"
              />
            </ElSelect>
          </div>
        </template>
      </section>
    </template>

    <template v-else-if="editingMetric && widget">
      <section class="dashboard-property-panel__field-settings">
        <header class="dashboard-property-panel__field-picker-head">
          <div>
            <p class="dashboard-property-panel__field-picker-kicker">单字段配置</p>
            <h3>{{ editingMetric.fieldName }}</h3>
          </div>
          <ElButton
            class="dashboard-property-panel__return-button"
            text
            size="small"
            @click="closeMetricSettings"
          >
            返回指标
          </ElButton>
        </header>

        <div class="dashboard-property-panel__field-settings-source">
          {{ editingMetric.fieldName }} ·
          {{ fieldMeta(editingMetric.fieldId)?.fieldType || '字段' }}
        </div>
        <div class="dashboard-property-panel__field">
          <label>修改显示名</label>
          <ElInput v-model="editingMetricAlias" maxlength="40" />
        </div>
        <div class="dashboard-property-panel__field">
          <label>汇总方式</label>
          <ElSelect v-model="editingMetricAggregation" class="is-full">
            <ElOption
              v-for="item in editingMetricAggregationOptions"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </ElSelect>
        </div>
        <div class="dashboard-property-panel__field">
          <label>高级计算</label>
          <ElSelect v-model="editingMetricCalculation" class="is-full">
            <ElOption label="原值" value="none" />
            <ElOption label="占比" value="ratio" />
            <ElOption
              label="环比"
              value="mom"
              :disabled="
                widgetType === 'pie' || !hasDateDimension || earlierComparisonMode === 'yoy'
              "
            />
            <ElOption
              label="同比"
              value="yoy"
              :disabled="
                widgetType === 'pie' || !hasDateDimension || earlierComparisonMode === 'mom'
              "
            />
          </ElSelect>
          <p v-if="comparisonDisabledHint" class="dashboard-property-panel__hint">
            {{ comparisonDisabledHint }}
          </p>
        </div>
        <div class="dashboard-property-panel__field">
          <label>数据格式</label>
          <ElSelect v-model="editingMetricNumberFormat" class="is-full">
            <ElOption label="自动" value="auto" />
            <ElOption label="数字" value="number" />
            <ElOption label="金额" value="currency" />
            <ElOption label="百分比" value="percent" />
          </ElSelect>
        </div>
      </section>
    </template>

    <template v-else-if="editingTableField && widget">
      <section class="dashboard-property-panel__field-settings">
        <header class="dashboard-property-panel__field-picker-head">
          <div>
            <p class="dashboard-property-panel__field-picker-kicker">单字段配置</p>
            <h3>{{ editingTableField.fieldName }}</h3>
          </div>
          <ElButton
            class="dashboard-property-panel__return-button"
            text
            size="small"
            @click="closeTableFieldSettings"
          >
            返回配置
          </ElButton>
        </header>

        <div class="dashboard-property-panel__field-settings-source">
          {{ editingTableField.fieldName }} · {{ editingTableFieldType() || '字段' }}
        </div>
        <div class="dashboard-property-panel__field">
          <label>修改显示名</label>
          <ElInput v-model="editingTableFieldAlias" maxlength="40" />
        </div>
        <div v-if="isEditingTableNumberField()" class="dashboard-property-panel__field">
          <label>数据格式</label>
          <ElSelect v-model="editingTableNumberFormat" class="is-full">
            <ElOption label="自动" value="auto" />
            <ElOption label="数值" value="number" />
            <ElOption label="金额" value="currency" />
            <ElOption label="百分比" value="percent" />
          </ElSelect>
        </div>
        <template v-if="isEditingTableDateField()">
          <div class="dashboard-property-panel__field">
            <label>日期格式</label>
            <ElSelect v-model="editingTableDateFormat" class="is-full">
              <ElOption label="2015-01-01" value="YYYY-MM-DD" />
              <ElOption label="2015-01-01 01:01:01" value="YYYY-MM-DD HH:mm:ss" />
              <ElOption label="2015/1/1" value="YYYY/M/D" />
              <ElOption label="2015年1月1日" value="YYYY年M月D日" />
              <ElOption label="2015年1月" value="YYYY年M月" />
            </ElSelect>
          </div>
          <div class="dashboard-property-panel__field">
            <label>原始值</label>
            <ElSelect v-model="editingTableNumberFormat" class="is-full">
              <ElOption label="按日期格式显示" value="auto" />
              <ElOption label="显示原始文本" value="text" />
            </ElSelect>
          </div>
        </template>
      </section>
    </template>

    <template v-else-if="filterEditorOpen && widget">
      <section class="dashboard-property-panel__filter-editor">
        <header class="dashboard-property-panel__field-picker-head">
          <div>
            <p class="dashboard-property-panel__field-picker-kicker">组件数据</p>
          </div>
          <ElButton
            class="dashboard-property-panel__return-button"
            text
            size="small"
            @click="closeFilterEditor"
          >
            返回配置
          </ElButton>
        </header>

        <div class="dashboard-property-panel__filter-match">
          <span>满足</span>
          <ElSelect v-model="filterMatchMode" size="small">
            <ElOption label="所有" value="all" />
            <ElOption label="任一" value="any" />
          </ElSelect>
          <span>条件的数据</span>
        </div>

        <p v-if="!componentFilters.length" class="dashboard-property-panel__filter-empty">
          还没有条件，添加后仅当前组件的数据会被过滤
        </p>

        <article
          v-for="(filter, index) in componentFilters"
          :key="`${filter.fieldId}-${index}`"
          class="dashboard-property-panel__filter-card"
        >
          <div class="dashboard-property-panel__filter-card-head">
            <strong>条件 {{ index + 1 }}</strong>
            <button
              type="button"
              class="dashboard-property-panel__bound-remove"
              title="删除条件"
              @click="removeComponentFilter(index)"
            >
              ×
            </button>
          </div>
          <label class="dashboard-property-panel__filter-card-label">字段</label>
          <ElSelect
            :model-value="filter.fieldId"
            size="small"
            class="is-full"
            @update:model-value="(value) => changeComponentFilterField(index, String(value))"
          >
            <ElOption
              v-for="field in filterFieldOptions"
              :key="field.fieldId"
              :label="field.fieldName"
              :value="field.fieldId"
              :disabled="isFilterFieldTaken(field.fieldId, index)"
            />
          </ElSelect>
          <label class="dashboard-property-panel__filter-card-label">条件</label>
          <ElSelect
            :model-value="filter.operator"
            size="small"
            class="is-full"
            @update:model-value="
              (value) =>
                updateFilter(index, {
                  operator: String(value),
                  value: defaultFilterValueForOperator(String(value)),
                })
            "
          >
            <ElOption
              v-for="option in componentFilterOperators(filter)"
              :key="option.value"
              :label="option.label"
              :value="option.value"
            />
          </ElSelect>
          <label class="dashboard-property-panel__filter-card-label">条件值</label>
          <p
            v-if="detailedComponentFilters && !filterNeedsValue(filter.operator)"
            class="dashboard-property-panel__filter-card-hint"
          >
            无需填写条件值
          </p>
          <template v-else-if="detailedComponentFilters && filter.operator === 'between'">
            <ElInput
              v-for="endpoint in [0, 1]"
              :key="endpoint"
              :model-value="
                String(Array.isArray(filter.value) ? (filter.value[endpoint] ?? '') : '')
              "
              :type="componentFilterInputType(filter)"
              size="small"
              class="is-full"
              :placeholder="endpoint === 0 ? '起始值（可不填）' : '结束值（可不填）'"
              clearable
              @update:model-value="
                (value) => updateFilterRange(index, endpoint, String(value ?? ''))
              "
            />
          </template>
          <ElInput
            v-else
            :model-value="conditionTextValue(filter)"
            :type="detailedComponentFilters ? componentFilterInputType(filter) : 'text'"
            size="small"
            class="is-full"
            :placeholder="
              ['in', 'not_in'].includes(filter.operator)
                ? '多个值用逗号分隔'
                : filter.operator === 'recent_days'
                  ? '请输入正整数天数'
                  : '请输入条件值'
            "
            :min="filter.operator === 'recent_days' ? 1 : undefined"
            :step="filter.operator === 'recent_days' ? 1 : undefined"
            clearable
            @update:model-value="
              (value) =>
                updateFilter(index, {
                  value: detailedComponentFilters
                    ? String(value ?? '')
                    : parseConditionTextValue(filter.operator, String(value ?? '')),
                })
            "
          />
          <p
            v-if="
              filter.operator === 'in' || (detailedComponentFilters && filter.operator === 'not_in')
            "
            class="dashboard-property-panel__filter-card-hint"
          >
            {{ detailedComponentFilters ? '多个值用逗号分隔' : '「包含于」可填多个值，用逗号分隔' }}
          </p>
        </article>

        <button
          type="button"
          class="dashboard-property-panel__add-btn"
          :disabled="!availableFilterFields.length"
          @click="addComponentFilter"
        >
          {{ availableFilterFields.length ? '+ 添加条件' : '可用字段已全部添加' }}
        </button>
      </section>
    </template>

    <template v-else-if="props.canvasStyle">
      <details class="dashboard-property-panel__section" open>
        <summary class="dashboard-property-panel__section-head">
          <h4>主题方案</h4>
          <span>页面级</span>
        </summary>
        <div class="dashboard-property-panel__field">
          <label>当前主题</label>
          <ElSelect v-model="themePreset" size="small" class="is-full">
            <ElOption
              v-for="item in THEME_PRESET_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </ElSelect>
        </div>
      </details>

      <details class="dashboard-property-panel__section" open>
        <summary class="dashboard-property-panel__section-head">
          <h4>整体颜色</h4>
          <span>页面级</span>
        </summary>
        <div class="dashboard-property-panel__canvas-bg">
          <div class="dashboard-property-panel__field">
            <label>纯色背景</label>
            <DashboardColorPicker
              :model-value="canvasBackgroundPickerValue"
              :clearable="false"
              popper-class="dashboard-live-color-picker"
              @active-change="onCanvasBackgroundActiveChange"
            />
          </div>
          <div class="dashboard-property-panel__field">
            <label>特色背景</label>
            <div class="dashboard-property-panel__background-presets">
              <button
                v-for="preset in CANVAS_BACKGROUND_PRESETS"
                :key="preset.name"
                type="button"
                class="dashboard-property-panel__background-preset"
                :class="{ 'is-active': activeCanvasBackgroundPreset?.name === preset.name }"
                @click="selectCanvasBackgroundPreset(preset.value)"
              >
                <span
                  class="dashboard-property-panel__background-swatch"
                  :style="{ background: preset.value }"
                />
                <span class="dashboard-property-panel__background-preset-name">
                  {{ preset.name }}
                </span>
              </button>
            </div>
          </div>
        </div>
        <div class="dashboard-property-panel__grid">
          <div class="dashboard-property-panel__field">
            <label>全局字体颜色</label>
            <DashboardColorPicker
              :model-value="globalWidgetFontColor"
              :clearable="false"
              popper-class="dashboard-live-color-picker"
              @active-change="onGlobalColorChange('widgetFontColor', $event)"
            />
          </div>
          <div class="dashboard-property-panel__field">
            <label>全局边框颜色</label>
            <DashboardColorPicker
              :model-value="globalWidgetBorderColor"
              :clearable="false"
              popper-class="dashboard-live-color-picker"
              @active-change="onGlobalColorChange('widgetBorderColor', $event)"
            />
          </div>
        </div>
      </details>

      <details class="dashboard-property-panel__section" open>
        <summary class="dashboard-property-panel__section-head">
          <h4>组件外观</h4>
          <span>全局默认</span>
        </summary>
        <div class="dashboard-property-panel__field">
          <label>组件圆角</label>
          <ElInputNumber
            v-model="widgetRadius"
            controls-position="right"
            size="small"
            :min="0"
            :max="24"
            class="dashboard-property-panel__canvas-radius is-full"
          />
        </div>
      </details>
    </template>

    <template v-else-if="!widget">
      <div class="dashboard-property-panel__empty">
        <ElEmpty description="请选择组件" :image-size="84">
          <p class="dashboard-property-panel__hint">点击画布中的组件，在此查看和配置组件属性。</p>
        </ElEmpty>
      </div>
    </template>

    <template v-else-if="isSimpleContentWidget">
      <details class="dashboard-property-panel__section" open>
        <summary class="dashboard-property-panel__section-head">
          <h4>
            {{ widget?.title || (isClockWidget ? '时间' : isCounterWidget ? '计时计数' : '文本') }}
          </h4>
        </summary>
        <div class="dashboard-property-panel__field">
          <label>组件标题</label>
          <ElInput v-model="widgetTitle" size="small" maxlength="40" />
        </div>
        <div v-if="isTextWidget" class="dashboard-property-panel__field">
          <label>显示文本</label>
          <ElInput
            v-model="textContent"
            type="textarea"
            :rows="4"
            maxlength="500"
            show-word-limit
            placeholder="请输入文本"
          />
        </div>
        <div v-else-if="isClockWidget" class="dashboard-property-panel__grid">
          <div class="dashboard-property-panel__field dashboard-property-panel__field--full">
            <label>显示格式</label>
            <ElSelect v-model="clockFormat" size="small" class="is-full">
              <ElOption label="14:30:08" value="time" />
              <ElOption label="2000-01-01" value="date" />
              <ElOption label="2000-01-01 14:30:08" value="datetime" />
              <ElOption label="2000-01-01 星期六 14:30:08" value="full" />
              <ElOption label="2000/01/01" value="slash_date" />
              <ElOption label="2000/01/01 14:30:08" value="slash_datetime" />
              <ElOption label="2000/01/01 星期六 14:30:08" value="slash_full" />
              <ElOption label="2000年01月01日" value="cn_date" />
              <ElOption label="2000年01月01日 14:30:08" value="cn_datetime" />
              <ElOption label="2000年01月01日 星期六 14:30:08" value="cn_full" />
              <ElOption label="01月01日 14:30:08" value="cn_md_time" />
              <ElOption label="01月01日 星期六 14:30:08" value="cn_md_full" />
            </ElSelect>
          </div>
          <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
            <label>12 小时制</label>
            <ElSwitch v-model="clockHour12" size="small" />
          </div>
          <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
            <label>显示秒</label>
            <ElSwitch v-model="clockShowSeconds" size="small" />
          </div>
        </div>
        <template v-else-if="isCounterWidget">
          <div class="dashboard-property-panel__field">
            <label>计时计数模式</label>
            <ElSelect v-model="counterMode" size="small" class="is-full">
              <ElOption
                v-for="item in counterModeOptions"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </ElSelect>
          </div>
          <div v-if="showCounterStart" class="dashboard-property-panel__field">
            <label>开始方式</label>
            <ElSelect v-model="counterStartMode" size="small" class="is-full">
              <ElOption
                v-for="item in counterStartModeOptions"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </ElSelect>
          </div>
          <div
            v-if="showCounterStart && counterStartMode === 'specified'"
            class="dashboard-property-panel__field"
          >
            <label>{{ counterStartLabel }}</label>
            <ElDatePicker
              v-model="counterStartAt"
              :type="counterStartType"
              :value-format="counterStartType === 'date' ? 'YYYY-MM-DD' : 'YYYY-MM-DD HH:mm:ss'"
              :placeholder="counterStartLabel"
              size="small"
              class="is-full"
            />
          </div>
          <div
            v-if="showCounterStart && counterStartMode === 'on_save'"
            class="dashboard-property-panel__field"
          >
            <label>{{ counterStartLabel }}</label>
            <ElInput
              :model-value="counterStartPending ? '保存后开始' : counterStartAt || '保存后开始'"
              size="small"
              disabled
            />
          </div>
          <div v-if="showCounterTargetAt" class="dashboard-property-panel__field">
            <label>目标日期／时间</label>
            <ElDatePicker
              v-model="counterTargetAt"
              type="datetime"
              value-format="YYYY-MM-DD HH:mm:ss"
              placeholder="选择目标时间"
              size="small"
              class="is-full"
            />
          </div>
          <div v-if="showCounterNumericFields" class="dashboard-property-panel__grid">
            <div class="dashboard-property-panel__field">
              <label>初始值</label>
              <ElInputNumber
                v-model="counterInitialValue"
                controls-position="right"
                size="small"
                class="is-full"
                @blur="validateCounterTargetValue"
              />
            </div>
            <div class="dashboard-property-panel__field">
              <label>{{ counterMode === 'number_down' ? '每次减少' : '每次增加' }}</label>
              <ElInputNumber
                v-model="counterStepValue"
                controls-position="right"
                size="small"
                :min="0"
                class="is-full"
              />
            </div>
            <div class="dashboard-property-panel__field dashboard-property-panel__field--full">
              <label>变化周期</label>
              <ElSelect v-model="counterStepPeriod" size="small" class="is-full">
                <ElOption
                  v-for="item in counterStepPeriodOptions"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </ElSelect>
            </div>
          </div>
          <div v-if="showCounterTargetValue" class="dashboard-property-panel__field">
            <label>目标值</label>
            <ElInputNumber
              v-model="counterTargetValue"
              controls-position="right"
              size="small"
              :min="-Infinity"
              :max="Infinity"
              class="is-full"
              placeholder="可选，留空表示无目标"
              @blur="validateCounterTargetValue"
            />
          </div>
          <div v-if="showCounterTargetValue" class="dashboard-property-panel__field">
            <label>达到目标后</label>
            <ElSelect v-model="counterOnReach" size="small" class="is-full">
              <ElOption label="停止" value="stop" />
              <ElOption label="继续" value="continue" />
            </ElSelect>
          </div>
          <div v-if="showCounterTargetAt" class="dashboard-property-panel__field">
            <label>到期提示文字</label>
            <ElInput v-model="counterExpiredMessage" size="small" maxlength="40" />
          </div>
          <div class="dashboard-property-panel__grid">
            <div v-if="showCounterDisplayFormat" class="dashboard-property-panel__field">
              <label>显示格式</label>
              <ElSelect v-model="counterDisplayFormat" size="small" class="is-full">
                <ElOption
                  v-for="item in counterNumericDisplayFormatOptions"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </ElSelect>
            </div>
            <div v-if="showCounterDecimalPlaces" class="dashboard-property-panel__field">
              <label>小数位</label>
              <ElSelect v-model="counterDecimalPlaces" size="small" class="is-full">
                <ElOption
                  v-for="item in DASHBOARD_DECIMAL_OPTIONS"
                  :key="item.value"
                  :label="item.label"
                  :value="item.value"
                />
              </ElSelect>
            </div>
            <div class="dashboard-property-panel__field">
              <label>前缀</label>
              <ElInput v-model="counterPrefix" size="small" maxlength="20" />
            </div>
            <div class="dashboard-property-panel__field">
              <label>后缀</label>
              <ElInput v-model="counterSuffix" size="small" maxlength="20" />
            </div>
            <div
              v-if="showCounterThousands"
              class="dashboard-property-panel__field dashboard-property-panel__field--switch"
            >
              <label>千分位</label>
              <ElSwitch v-model="counterUseThousands" size="small" />
            </div>
            <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
              <label>显示规则说明</label>
              <ElSwitch v-model="counterShowRuleHint" size="small" />
            </div>
          </div>
        </template>
      </details>

      <details class="dashboard-property-panel__section dashboard-property-panel__chart-style" open>
        <summary class="dashboard-property-panel__section-head">
          <h4>组件样式</h4>
        </summary>
        <div class="dashboard-property-panel__grid">
          <div class="dashboard-property-panel__field">
            <label>字号</label>
            <ElInputNumber
              v-if="isClockWidget"
              v-model="clockFontSize"
              controls-position="right"
              size="small"
              :min="12"
              :max="72"
              class="is-full"
            />
            <ElInputNumber
              v-else-if="isCounterWidget"
              v-model="counterFontSize"
              controls-position="right"
              size="small"
              :min="12"
              :max="72"
              class="is-full"
            />
            <ElInputNumber
              v-else
              v-model="textFontSize"
              controls-position="right"
              size="small"
              :min="12"
              :max="72"
              class="is-full"
            />
          </div>
          <div v-if="isTextWidget" class="dashboard-property-panel__field">
            <label>文字级别</label>
            <ElSelect v-model="textLevel" size="small" class="is-full">
              <ElOption label="正文" value="body" />
              <ElOption label="强调" value="emphasis" />
              <ElOption label="小标题" value="subtitle" />
              <ElOption label="主标题" value="title" />
              <ElOption label="自定义" value="custom" />
            </ElSelect>
          </div>
          <div class="dashboard-property-panel__field">
            <label>水平对齐</label>
            <ElSelect
              :model-value="isCounterWidget ? counterAlign : textAlign"
              size="small"
              class="is-full"
              @update:model-value="
                (value) =>
                  isCounterWidget ? (counterAlign = String(value)) : (textAlign = String(value))
              "
            >
              <ElOption label="左对齐" value="left" />
              <ElOption label="居中" value="center" />
              <ElOption label="右对齐" value="right" />
            </ElSelect>
          </div>
          <template v-if="isCounterWidget">
            <div class="dashboard-property-panel__field">
              <label>文字颜色</label>
              <DashboardColorPicker
                :model-value="counterColor"
                :clearable="false"
                popper-class="dashboard-live-color-picker"
                @active-change="onLiveColorChange('color', $event)"
              />
            </div>
            <div class="dashboard-property-panel__field">
              <label>圆角</label>
              <ElInputNumber
                v-model="counterBorderRadius"
                controls-position="right"
                size="small"
                :min="0"
                :max="24"
                class="is-full"
              />
            </div>
            <div class="dashboard-property-panel__field">
              <label>背景类型</label>
              <ElSelect v-model="counterFillMode" size="small" class="is-full">
                <ElOption label="透明" value="transparent" />
                <ElOption label="自定义颜色" value="color" />
              </ElSelect>
            </div>
            <div class="dashboard-property-panel__field">
              <label>背景颜色</label>
              <DashboardColorPicker
                :model-value="counterFillColor"
                :clearable="false"
                :disabled="counterFillMode !== 'color'"
                popper-class="dashboard-live-color-picker"
                @active-change="onLiveColorChange('fillColor', $event)"
              />
            </div>
            <div class="dashboard-property-panel__field">
              <label>边框颜色</label>
              <DashboardColorPicker
                :model-value="counterBorderColor"
                :clearable="false"
                popper-class="dashboard-live-color-picker"
                @active-change="onLiveColorChange('borderColor', $event)"
              />
            </div>
          </template>
          <template v-else-if="isClockWidget">
            <div class="dashboard-property-panel__field">
              <label>文字颜色</label>
              <DashboardColorPicker
                :model-value="textColor"
                :clearable="false"
                popper-class="dashboard-live-color-picker"
                @active-change="onLiveColorChange('color', $event)"
              />
            </div>
            <div class="dashboard-property-panel__field">
              <label>圆角</label>
              <ElInputNumber
                v-model="textBorderRadius"
                controls-position="right"
                size="small"
                :min="0"
                :max="24"
                class="is-full"
              />
            </div>
          </template>
          <template v-else>
            <div class="dashboard-property-panel__field">
              <label>内边距</label>
              <ElInputNumber
                v-model="textPadding"
                controls-position="right"
                size="small"
                :min="0"
                :max="48"
                class="is-full"
              />
            </div>
            <div class="dashboard-property-panel__field">
              <label>圆角</label>
              <ElInputNumber
                v-model="textBorderRadius"
                controls-position="right"
                size="small"
                :min="0"
                :max="24"
                class="is-full"
              />
            </div>
            <div class="dashboard-property-panel__field dashboard-property-panel__field--full">
              <label>文字颜色</label>
              <DashboardColorPicker
                :model-value="textColor"
                :clearable="false"
                popper-class="dashboard-live-color-picker"
                @active-change="onLiveColorChange('color', $event)"
              />
            </div>
          </template>
          <template v-if="!isCounterWidget">
            <div class="dashboard-property-panel__field">
              <label>背景类型</label>
              <ElSelect v-model="textBackgroundMode" size="small" class="is-full">
                <ElOption label="透明" value="transparent" />
                <ElOption label="自定义颜色" value="color" />
              </ElSelect>
            </div>
            <div class="dashboard-property-panel__field">
              <label>背景颜色</label>
              <DashboardColorPicker
                :model-value="textBackgroundColor"
                :clearable="false"
                popper-class="dashboard-live-color-picker"
                :disabled="textBackgroundMode !== 'color'"
                @active-change="onLiveColorChange('background', $event)"
              />
            </div>
            <div class="dashboard-property-panel__field">
              <label>边框颜色</label>
              <DashboardColorPicker
                :model-value="textBorderColor"
                :clearable="false"
                popper-class="dashboard-live-color-picker"
                @active-change="onLiveColorChange('borderColor', $event)"
              />
            </div>
          </template>
          <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
            <label>组件边框</label>
            <ElSwitch v-model="componentBorderVisible" size="small" />
          </div>
        </div>
      </details>
    </template>

    <template v-else-if="isTabbedWidget && widget">
      <div class="dashboard-property-panel__tabs">
        <button
          type="button"
          class="dashboard-property-panel__tab"
          :class="{ 'is-active': activeTab === 'data' }"
          @click="activeTab = 'data'"
        >
          数据配置
        </button>
        <button
          type="button"
          class="dashboard-property-panel__tab"
          :class="{ 'is-active': activeTab === 'chartStyle' }"
          @click="activeTab = 'chartStyle'"
        >
          组件样式
        </button>
      </div>

      <template v-if="activeTab === 'data'">
        <details class="dashboard-property-panel__section" open>
          <summary class="dashboard-property-panel__section-head">
            <h4>基础信息</h4>
          </summary>
          <div class="dashboard-property-panel__field">
            <label>组件标题</label>
            <ElInput v-model="widgetTitle" size="small" maxlength="40" />
          </div>
        </details>

        <details v-if="showDataSourceSection" class="dashboard-property-panel__section" open>
          <summary class="dashboard-property-panel__section-head">
            <h4>数据源</h4>
          </summary>
          <div class="dashboard-property-panel__field">
            <label>数据源类型</label>
            <ElSelect v-model="dataSourceType" size="small" class="is-full">
              <ElOption label="表单" value="form" />
              <ElOption label="数据工厂" value="data_factory" />
            </ElSelect>
          </div>
          <div class="dashboard-property-panel__field">
            <label>数据集</label>
            <ElSelect
              v-model="datasetId"
              size="small"
              class="is-full"
              filterable
              :loading="datasetsLoading"
              :placeholder="datasetPlaceholder"
            >
              <ElOption
                v-for="ds in datasetOptions"
                :key="ds.datasetId"
                :value="ds.datasetId"
                :label="ds.datasetName"
              />
            </ElSelect>
            <p v-if="datasetEmptyHint" class="dashboard-property-panel__hint">
              {{ datasetEmptyHint }}
            </p>
            <p v-else-if="datasetUpdatedHint" class="dashboard-property-panel__hint">
              {{ datasetUpdatedHint }}
            </p>
            <p
              v-if="overlappingFilterHint && widgetType !== 'filter'"
              class="dashboard-property-panel__hint"
            >
              {{ overlappingFilterHint }}
            </p>
          </div>
          <div v-if="showTableData" class="dashboard-property-panel__field">
            <label>显示前 N 条</label>
            <ElSelect v-model="tableRowLimit" size="small" class="is-full">
              <ElOption
                v-for="n in TABLE_ROW_LIMIT_OPTIONS"
                :key="n"
                :value="n"
                :label="'前 ' + n + ' 条'"
              />
            </ElSelect>
            <p class="dashboard-property-panel__hint">
              先按筛选取数，再按创建时间取最新 N 条主表（无创建时间则按
              id）；子表跟随这些主表。排序与合计只作用于这 N 条。
            </p>
          </div>
        </details>

        <details v-if="showMetricData" class="dashboard-property-panel__section" open>
          <summary class="dashboard-property-panel__section-head">
            <h4>指标配置</h4>
            <span>{{ metricCount }} 个指标</span>
          </summary>
          <div class="dashboard-property-panel__field">
            <label>指标字段</label>
            <div class="dashboard-property-panel__bound-zone">
              <article
                v-for="metric in widget.dataBinding?.metrics ?? []"
                :key="metric.fieldId"
                class="dashboard-property-panel__bound-card"
              >
                <span class="dashboard-property-panel__bound-name">
                  {{ metric.alias || fieldDisplayName(metric.fieldId, metric.fieldName) }}
                </span>
                <span class="dashboard-property-panel__bound-agg">
                  {{ aggregationLabel(metric.aggregation) }}
                </span>
                <span class="dashboard-property-panel__bound-actions">
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="字段设置"
                    @click="openMetricSettings(metric.fieldId)"
                  >
                    ⋯
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-remove"
                    title="移除指标"
                    @click="toggleMetricField(metric.fieldId)"
                  >
                    ×
                  </button>
                </span>
              </article>
              <p v-if="!metricCount" class="dashboard-property-panel__bound-empty">
                {{ metricSlot?.empty || '请选择指标字段' }}
              </p>
            </div>
            <button
              type="button"
              class="dashboard-property-panel__add-btn"
              :disabled="!canAddMetric"
              @click="openMetricPicker"
            >
              {{ canAddMetric ? '+ 添加指标字段' : '已达上限' }}
            </button>
          </div>
        </details>

        <details v-if="showBindingData" class="dashboard-property-panel__section" open>
          <summary class="dashboard-property-panel__section-head">
            <h4>{{ bindingSectionTitle }}</h4>
            <span>{{ bindingSectionNote }}</span>
          </summary>
          <p v-if="bindingComboHint" class="dashboard-property-panel__hint">
            {{ bindingComboHint }}
          </p>

          <div v-if="progressCurrentSlot" class="dashboard-property-panel__field">
            <label>{{ progressCurrentSlot.label }}</label>
            <div class="dashboard-property-panel__bound-zone">
              <article
                v-for="metric in progressCurrentMetrics"
                :key="`current-${metric.fieldId}`"
                class="dashboard-property-panel__bound-card"
              >
                <span class="dashboard-property-panel__bound-name">
                  {{ metric.alias || fieldDisplayName(metric.fieldId, metric.fieldName) }}
                </span>
                <span class="dashboard-property-panel__bound-agg">
                  {{ aggregationLabel(metric.aggregation) }}
                </span>
                <span class="dashboard-property-panel__bound-actions">
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="字段设置"
                    @click="openMetricSettings(metric.fieldId)"
                  >
                    ⋯
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-remove"
                    title="移除当前值"
                    @click="removeProgressMetric('currentValueField', metric.fieldId)"
                  >
                    ×
                  </button>
                </span>
              </article>
              <p
                v-if="!progressCurrentMetrics.length"
                class="dashboard-property-panel__bound-empty"
              >
                {{ progressCurrentSlot.empty }}
              </p>
            </div>
            <button
              type="button"
              class="dashboard-property-panel__add-btn"
              :disabled="!canAddCurrentMetric"
              @click="openProgressMetricPicker('currentValueField')"
            >
              {{ canAddCurrentMetric ? '+ 添加当前值' : '已达上限' }}
            </button>
          </div>

          <div v-if="progressTargetSlot" class="dashboard-property-panel__field">
            <label>{{ progressTargetSlot.label }}</label>
            <div class="dashboard-property-panel__bound-zone">
              <article
                v-for="metric in progressTargetMetrics"
                :key="`target-${metric.fieldId}`"
                class="dashboard-property-panel__bound-card"
              >
                <span class="dashboard-property-panel__bound-name">
                  {{ metric.alias || fieldDisplayName(metric.fieldId, metric.fieldName) }}
                </span>
                <span class="dashboard-property-panel__bound-agg">
                  {{ aggregationLabel(metric.aggregation) }}
                </span>
                <span class="dashboard-property-panel__bound-actions">
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="字段设置"
                    @click="openMetricSettings(metric.fieldId)"
                  >
                    ⋯
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-remove"
                    title="移除目标值"
                    @click="removeProgressMetric('targetValueField', metric.fieldId)"
                  >
                    ×
                  </button>
                </span>
              </article>
              <p v-if="!progressTargetMetrics.length" class="dashboard-property-panel__bound-empty">
                {{ progressTargetSlot.empty }}
              </p>
            </div>
            <button
              type="button"
              class="dashboard-property-panel__add-btn"
              :disabled="!canAddTargetMetric"
              @click="openProgressMetricPicker('targetValueField')"
            >
              {{ canAddTargetMetric ? '+ 添加目标值' : '已达上限' }}
            </button>
          </div>

          <div v-if="detailSlot" class="dashboard-property-panel__field">
            <label>{{ detailSlot.label }}</label>
            <div class="dashboard-property-panel__bound-zone">
              <article
                v-for="(item, index) in tableDisplayItems"
                :key="item.key"
                class="dashboard-property-panel__bound-card"
              >
                <span class="dashboard-property-panel__bound-name">
                  {{ index + 1 }}. {{ item.label }}
                </span>
                <span class="dashboard-property-panel__bound-actions">
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="上移字段"
                    :disabled="index === 0"
                    @click="moveTableDisplayItem(item.key, -1)"
                  >
                    ↑
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="下移字段"
                    :disabled="index === tableDisplayItems.length - 1"
                    @click="moveTableDisplayItem(item.key, 1)"
                  >
                    ↓
                  </button>
                  <button
                    v-if="item.kind === 'field'"
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="字段设置"
                    @click="openTableFieldSettings(item.fields[0]!.fieldId)"
                  >
                    ⋯
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-remove"
                    title="移除显示字段"
                    @click="item.fields.forEach((field) => toggleTableField(field.fieldId))"
                  >
                    ×
                  </button>
                </span>
              </article>
              <p v-if="!tableDisplayFields.length" class="dashboard-property-panel__bound-empty">
                {{ detailSlot.empty }}
              </p>
            </div>
            <section
              v-for="item in tableDisplayItems.filter((entry) => entry.kind === 'subform')"
              :key="`${item.key}-children`"
              class="dashboard-property-panel__subform-fields"
            >
              <p class="dashboard-property-panel__subform-fields-title">
                {{ item.label }} · 子表字段
              </p>
              <article
                v-for="(field, childIndex) in item.fields"
                :key="field.fieldId"
                class="dashboard-property-panel__bound-card dashboard-property-panel__bound-card--subform"
              >
                <span class="dashboard-property-panel__bound-name">
                  {{ childIndex + 1 }}.
                  {{ field.alias || fieldDisplayName(field.fieldId, field.fieldName) }}
                </span>
                <span class="dashboard-property-panel__bound-actions">
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="上移子表字段"
                    :disabled="childIndex === 0"
                    @click="
                      moveSubformDisplayField(item.key.slice('subform:'.length), field.fieldId, -1)
                    "
                  >
                    ↑
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="下移子表字段"
                    :disabled="childIndex === item.fields.length - 1"
                    @click="
                      moveSubformDisplayField(item.key.slice('subform:'.length), field.fieldId, 1)
                    "
                  >
                    ↓
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="字段设置"
                    @click="openTableFieldSettings(field.fieldId)"
                  >
                    ⋯
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-remove"
                    title="移除子表字段"
                    @click="toggleTableField(field.fieldId)"
                  >
                    ×
                  </button>
                </span>
              </article>
            </section>
            <button
              type="button"
              class="dashboard-property-panel__add-btn"
              :disabled="!canAddDetailField"
              @click="openDetailFieldPicker"
            >
              {{ canAddDetailField ? '+ 添加显示字段' : '已达上限' }}
            </button>
          </div>

          <div v-if="dimensionSlot" class="dashboard-property-panel__field">
            <label>{{ dimensionSlot.label }}</label>
            <div class="dashboard-property-panel__bound-zone">
              <article
                v-for="dimension in widget.dataBinding?.dimensions ?? []"
                :key="dimension.fieldId"
                class="dashboard-property-panel__bound-card"
              >
                <span class="dashboard-property-panel__bound-name">
                  {{ dimension.alias || fieldDisplayName(dimension.fieldId, dimension.fieldName) }}
                </span>
                <span class="dashboard-property-panel__bound-actions">
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="字段设置"
                    @click="openDimensionSettings(dimension.fieldId)"
                  >
                    ⋯
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-remove"
                    title="移除字段"
                    @click="toggleDimensionField(dimension.fieldId)"
                  >
                    ×
                  </button>
                </span>
              </article>
              <p v-if="!dimensionFieldIds.length" class="dashboard-property-panel__bound-empty">
                {{ dimensionSlot.empty }}
              </p>
            </div>
            <button
              type="button"
              class="dashboard-property-panel__add-btn"
              :disabled="!canAddDimension"
              @click="openDimensionPicker"
            >
              {{ canAddDimension ? `+ 添加${dimensionSlot.label}` : '已达上限' }}
            </button>
            <p
              v-if="showPieDimensionOverflowHint"
              class="dashboard-property-panel__hint dashboard-property-panel__pie-hint"
              role="note"
            >
              <svg
                class="dashboard-property-panel__pie-hint-icon"
                viewBox="0 0 20 20"
                fill="none"
                stroke="currentColor"
                stroke-width="1.6"
                aria-hidden="true"
              >
                <circle cx="10" cy="10" r="7.5" />
                <path d="M10 9v5" stroke-linecap="round" />
                <circle cx="10" cy="6.5" r="0.8" fill="currentColor" stroke="none" />
              </svg>
              <span>{{ PIE_CATEGORY_OVERFLOW_HINT }}</span>
            </p>
          </div>

          <div v-if="metricSlot" class="dashboard-property-panel__field">
            <label>{{ metricSlot.label }}</label>
            <div class="dashboard-property-panel__bound-zone">
              <article
                v-for="metric in widget.dataBinding?.metrics ?? []"
                :key="metric.fieldId"
                class="dashboard-property-panel__bound-card"
              >
                <span class="dashboard-property-panel__bound-name">
                  {{ metric.alias || fieldDisplayName(metric.fieldId, metric.fieldName) }}
                </span>
                <span class="dashboard-property-panel__bound-agg">
                  {{ aggregationLabel(metric.aggregation) }}
                </span>
                <span class="dashboard-property-panel__bound-actions">
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu"
                    title="字段设置"
                    @click="openMetricSettings(metric.fieldId)"
                  >
                    ⋯
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-remove"
                    title="移除指标"
                    @click="toggleMetricField(metric.fieldId)"
                  >
                    ×
                  </button>
                </span>
              </article>
              <p v-if="!metricCount" class="dashboard-property-panel__bound-empty">
                {{ metricSlot.empty }}
              </p>
            </div>
            <button
              type="button"
              class="dashboard-property-panel__add-btn"
              :disabled="!canAddMetric"
              @click="openMetricPicker"
            >
              {{ canAddMetric ? `+ 添加${metricSlot.label}` : '已达上限' }}
            </button>
          </div>

          <div v-if="showChartData && widgetType !== 'pie'" class="dashboard-property-panel__field">
            <label>排序</label>
            <ElSelect v-model="chartSort" size="small" class="is-full">
              <ElOption label="按指标降序" value="metric_desc" />
              <ElOption label="按指标升序" value="metric_asc" />
              <ElOption label="按维度升序" value="name_asc" />
              <ElOption label="按维度降序" value="name_desc" />
            </ElSelect>
          </div>
          <div
            v-if="widgetType === 'bar' || widgetType === 'line'"
            class="dashboard-property-panel__field"
          >
            <label>限制数量</label>
            <ElSwitch v-model="limitEnabled" size="small" />
          </div>
          <div
            v-if="(widgetType === 'bar' || widgetType === 'line') && limitEnabled"
            class="dashboard-property-panel__field"
          >
            <label>显示数量</label>
            <ElInputNumber
              v-model="chartLimit"
              controls-position="right"
              size="small"
              :min="1"
              class="is-full"
            />
          </div>
          <div v-if="showRankingData" class="dashboard-property-panel__field">
            <label>限制数量</label>
            <ElSwitch v-model="limitEnabled" size="small" />
          </div>
          <div v-if="showRankingData && limitEnabled" class="dashboard-property-panel__field">
            <label>Top N</label>
            <ElInputNumber
              v-model="topN"
              controls-position="right"
              size="small"
              :min="1"
              class="is-full"
            />
          </div>
          <div v-if="showRankingData && hasDateDimension" class="dashboard-property-panel__field">
            <label>排序依据</label>
            <ElSelect v-model="rankingSortBy" size="small" class="is-full">
              <ElOption label="当前值" value="value" />
              <ElOption label="环比/同比变化率" value="change" />
            </ElSelect>
          </div>
          <div v-if="showTableData" class="dashboard-property-panel__field">
            <label>排序字段</label>
            <ElSelect
              v-model="tableSortField"
              size="small"
              clearable
              placeholder="保持原序"
              class="is-full"
            >
              <ElOption
                v-for="col in tableSortFieldOptions"
                :key="col.fieldId"
                :value="col.fieldId"
                :label="col.fieldName"
              />
            </ElSelect>
          </div>
          <div v-if="showTableData && tableSortField" class="dashboard-property-panel__field">
            <label>排序方向</label>
            <ElSelect v-model="sortOrder" size="small" class="is-full">
              <ElOption label="降序" value="desc" />
              <ElOption label="升序" value="asc" />
            </ElSelect>
          </div>
          <div v-if="showProgressData" class="dashboard-property-panel__field">
            <label>限制数量</label>
            <ElSwitch v-model="limitEnabled" size="small" />
          </div>
          <div v-if="showProgressData && limitEnabled" class="dashboard-property-panel__field">
            <label>显示行数</label>
            <ElInputNumber
              v-model="progressLimit"
              controls-position="right"
              size="small"
              :min="1"
              class="is-full"
            />
          </div>
        </details>

        <details v-if="!showFilterData" class="dashboard-property-panel__section" open>
          <summary class="dashboard-property-panel__section-head">
            <h4>过滤条件</h4>
            <span>{{ componentFilters.length }} 条</span>
          </summary>
          <div class="dashboard-property-panel__field">
            <label>按当前组件数据源过滤</label>
            <div class="dashboard-property-panel__filter-match">
              <span>满足</span>
              <ElSelect v-model="filterMatchMode" size="small">
                <ElOption label="所有" value="all" />
                <ElOption label="任一" value="any" />
              </ElSelect>
              <span>条件的数据</span>
            </div>
            <div class="dashboard-property-panel__bound-zone">
              <article
                v-for="(filter, index) in componentFilters"
                :key="`${filter.fieldId}-${index}`"
                class="dashboard-property-panel__bound-card"
              >
                <span class="dashboard-property-panel__bound-name">
                  {{ filterFieldName(filter.fieldId) }}
                </span>
                <span class="dashboard-property-panel__bound-actions">
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-menu is-cn"
                    title="设置条件"
                    @click="openFilterEditor"
                  >
                    筛
                  </button>
                  <button
                    type="button"
                    class="dashboard-property-panel__bound-remove"
                    title="移除条件"
                    @click="removeComponentFilter(index)"
                  >
                    ×
                  </button>
                </span>
                <p class="dashboard-property-panel__bound-meta">{{ filterSummary(filter) }}</p>
              </article>
              <p v-if="!componentFilters.length" class="dashboard-property-panel__bound-empty">
                未设置过滤条件
              </p>
            </div>
            <button
              type="button"
              class="dashboard-property-panel__add-btn"
              @click="openFilterEditor"
            >
              + 配置条件
            </button>
          </div>
        </details>

        <details v-if="showFilterData" class="dashboard-property-panel__section" open>
          <summary class="dashboard-property-panel__section-head">
            <h4>筛选配置</h4>
            <span>字段 / 条件</span>
          </summary>
          <div class="dashboard-property-panel__field">
            <label>1. 关联组件</label>
            <ElSelect
              v-model="linkedWidgetIds"
              size="small"
              multiple
              collapse-tags
              class="is-full dashboard-property-panel__linked-widget-select"
              :disabled="!linkableWidgets.length"
              placeholder="至少选择 1 个数据组件"
            >
              <template #header>
                <ElCheckbox
                  :model-value="allWidgetsLinked"
                  :indeterminate="linkedWidgetIds.length > 0 && !allWidgetsLinked"
                  @update:model-value="(value) => toggleAllLinkedWidgets(Boolean(value))"
                >
                  全选
                </ElCheckbox>
              </template>
              <ElOption
                v-for="item in linkableWidgets"
                :key="item.widgetId"
                :value="item.widgetId"
                :label="item.title || item.widgetType"
              >
                <ElCheckbox
                  :model-value="linkedWidgetIds.includes(item.widgetId)"
                  @click.stop
                  @update:model-value="
                    (value) => setLinkedWidgetSelected(item.widgetId, Boolean(value))
                  "
                >
                  {{ item.title || item.widgetType }}
                </ElCheckbox>
              </ElOption>
            </ElSelect>
            <p v-if="!linkableWidgets.length" class="dashboard-property-panel__hint">
              请先添加图表、指标卡、排行榜、进度图或明细表。
            </p>
            <p v-else-if="overlappingFilterHint" class="dashboard-property-panel__hint">
              {{ overlappingFilterHint }}
            </p>
          </div>
          <div class="dashboard-property-panel__field">
            <label>2. 筛选类型</label>
            <ElSelect v-model="filterKind" size="small" class="is-full">
              <ElOption
                v-for="item in FILTER_KINDS"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </ElSelect>
          </div>
          <div class="dashboard-property-panel__field">
            <label>3. 筛选字段</label>
            <ElSelect
              v-model="filterFieldId"
              size="small"
              class="is-full"
              :disabled="!commonFilterFields.length"
              placeholder="暂无可选字段"
            >
              <ElOption
                v-for="field in commonFilterFields"
                :key="field.fieldId"
                :value="field.fieldId"
                :label="field.fieldName"
              />
            </ElSelect>
            <p v-if="savedFilterFieldInvalid" class="dashboard-property-panel__hint">
              已保存的筛选字段已失效，请重新选择。
            </p>
            <p
              v-else-if="
                linkedWidgetIds.length && linkedFilterCatalogsReady && !commonFilterFields.length
              "
              class="dashboard-property-panel__hint"
            >
              所选组件没有符合当前筛选类型的公共字段，请调整筛选类型或关联组件。
            </p>
          </div>
          <div v-if="filterFieldMappingGroups.length" class="dashboard-property-panel__field">
            <label>字段映射</label>
            <div class="dashboard-property-panel__filter-mapping">
              <div
                v-for="group in filterFieldMappingGroups"
                :key="group.key"
                class="dashboard-property-panel__filter-mapping-group"
              >
                <div class="dashboard-property-panel__filter-mapping-meta">
                  {{ group.datasetName }} · {{ group.fieldName }}
                </div>
                <div class="dashboard-property-panel__filter-mapping-widgets">
                  {{ group.titles.join('、') }}
                  <span v-if="group.titles.length > 1">（{{ group.titles.length }}）</span>
                </div>
              </div>
            </div>
          </div>
          <div class="dashboard-property-panel__field">
            <label>4. 运行页默认条件</label>
            <ElSelect v-model="filterOperator" size="small" class="is-full">
              <ElOption
                v-for="item in filterOperatorOptions"
                :key="item.value"
                :label="item.label"
                :value="item.value"
              />
            </ElSelect>
          </div>
          <div class="dashboard-property-panel__field">
            <label>级联联动</label>
            <ElSelect v-model="filterLinkMode" size="small" class="is-full">
              <ElOption label="不级联" value="single" />
              <ElOption label="开启级联" value="linked" />
            </ElSelect>
          </div>
          <div v-if="filterLinkMode === 'linked'" class="dashboard-property-panel__field">
            <label>上级筛选器</label>
            <ElSelect
              v-model="linkedFilterWidgetId"
              size="small"
              class="is-full"
              :disabled="!cascadeFilterOptions.length"
              placeholder="选择本页其它筛选器"
            >
              <ElOption
                v-for="item in cascadeFilterOptions"
                :key="item.widgetId"
                :value="item.widgetId"
                :label="item.label"
              />
            </ElSelect>
          </div>
        </details>
      </template>

      <template v-else>
        <div class="dashboard-property-panel__chart-style">
          <details class="dashboard-property-panel__section" open>
            <summary class="dashboard-property-panel__section-head">
              <h4>组件外观</h4>
            </summary>
            <div class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field">
                <label>组件圆角</label>
                <ElInputNumber
                  v-model="componentRadius"
                  controls-position="right"
                  size="small"
                  :min="0"
                  :max="24"
                  class="is-full"
                />
              </div>
              <div class="dashboard-property-panel__field">
                <label>字体颜色</label>
                <DashboardColorPicker
                  :model-value="componentFontColor"
                  :clearable="false"
                  popper-class="dashboard-live-color-picker"
                  @active-change="onLiveColorChange('fontColor', $event)"
                />
              </div>
              <div v-if="showMetricData" class="dashboard-property-panel__field">
                <label>字体大小</label>
                <ElInputNumber
                  v-model="metricValueSize"
                  controls-position="right"
                  size="small"
                  :min="10"
                  :max="72"
                  class="is-full"
                />
              </div>
              <template v-if="showTableData">
                <div class="dashboard-property-panel__field">
                  <label>表头背景</label>
                  <ElSelect v-model="tableHeaderBackgroundMode" size="small" class="is-full">
                    <ElOption label="跟随卡片背景" value="auto" />
                    <ElOption label="自定义颜色" value="color" />
                  </ElSelect>
                </div>
                <div class="dashboard-property-panel__field">
                  <label>表头颜色</label>
                  <DashboardColorPicker
                    :model-value="tableHeaderBackground"
                    :clearable="false"
                    :disabled="tableHeaderBackgroundMode !== 'color'"
                    popper-class="dashboard-live-color-picker"
                    @active-change="onLiveColorChange('headerBackground', $event)"
                  />
                </div>
              </template>
              <template v-if="showMetricData">
                <div class="dashboard-property-panel__field">
                  <label>填充模式</label>
                  <ElSelect v-model="metricFillMode" size="small" class="is-full">
                    <ElOption label="透明" value="transparent" />
                    <ElOption label="自定义颜色" value="color" />
                  </ElSelect>
                </div>
                <div class="dashboard-property-panel__field">
                  <label>填充颜色</label>
                  <DashboardColorPicker
                    :model-value="metricFillColor"
                    :clearable="false"
                    :disabled="metricFillMode !== 'color'"
                    popper-class="dashboard-live-color-picker"
                    @active-change="onLiveColorChange('fillColor', $event)"
                  />
                </div>
              </template>
              <template v-if="showCardBackgroundData">
                <div class="dashboard-property-panel__field">
                  <label>背景类型</label>
                  <ElSelect v-model="chartPlotBackgroundMode" size="small" class="is-full">
                    <ElOption label="透明" value="transparent" />
                    <ElOption label="自定义颜色" value="color" />
                  </ElSelect>
                </div>
                <div class="dashboard-property-panel__field">
                  <label>背景颜色</label>
                  <DashboardColorPicker
                    v-model="chartPlotBackgroundColor"
                    :clearable="false"
                    :disabled="chartPlotBackgroundMode !== 'color'"
                    popper-class="dashboard-live-color-picker"
                    @active-change="onLiveColorChange('plotBackground', $event)"
                  />
                </div>
              </template>
              <template v-if="showProgressData">
                <div class="dashboard-property-panel__field">
                  <label>轨道颜色</label>
                  <DashboardColorPicker
                    :model-value="progressTrackColor"
                    :clearable="false"
                    popper-class="dashboard-live-color-picker"
                    @active-change="onLiveColorChange('trackColor', $event)"
                  />
                </div>
              </template>
              <template v-if="widgetType === 'pie'">
                <div class="dashboard-property-panel__field">
                  <label>外侧连线颜色</label>
                  <DashboardColorPicker
                    :model-value="pieLabelLineColor"
                    :clearable="false"
                    popper-class="dashboard-live-color-picker"
                    @active-change="onLiveColorChange('pieLabelLineColor', $event)"
                  />
                </div>
              </template>
              <div class="dashboard-property-panel__field">
                <label>边框颜色</label>
                <DashboardColorPicker
                  :model-value="componentBorderColor"
                  :clearable="false"
                  popper-class="dashboard-live-color-picker"
                  @active-change="onLiveColorChange('borderColor', $event)"
                />
              </div>
              <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
                <label>组件边框</label>
                <ElSwitch v-model="componentBorderVisible" size="small" />
              </div>
            </div>
            <p class="dashboard-property-panel__hint">
              本组件的圆角、字体和边框颜色会覆盖画布样式中的全局默认值。
            </p>
          </details>

          <details
            v-if="showChartData || showRankingData || showProgressData"
            class="dashboard-property-panel__section"
            open
          >
            <summary class="dashboard-property-panel__section-head">
              <h4>图表配色</h4>
            </summary>
            <div class="dashboard-property-panel__field">
              <label>颜色方案</label>
              <ElSelect v-model="colorScheme" size="small" class="is-full">
                <ElOption label="平台默认" value="platform" />
                <ElOption label="柔和浅彩" value="business" />
                <ElOption label="经典均衡" value="cool" />
                <ElOption label="复古浓彩" value="warm" />
                <ElOption label="蓝紫暖调" value="tech" />
                <ElOption label="清新活力" value="nature" />
                <ElOption label="鲜明撞色" value="vivid" />
                <ElOption label="雅致低饱和" value="muted" />
                <ElOption label="极简高级" value="minimal" />
                <ElOption label="暖色活力" value="warm-vibrant" />
                <ElOption label="稳重商务" value="business-steady" />
                <ElOption label="科技未来" value="future-tech" />
                <ElOption label="高对比" value="contrast" />
                <ElOption label="雾蓝办公" value="office-mist" />
                <ElOption label="青绿运营" value="ops-teal" />
                <ElOption label="石墨专业" value="graphite" />
                <ElOption label="暖砂人文" value="human-sand" />
                <ElOption label="紫灰分析" value="analysis-violet" />
                <ElOption label="高对比清晰" value="clear-contrast" />
              </ElSelect>
              <div class="dashboard-property-panel__swatches" aria-hidden="true">
                <span
                  v-for="color in colorSchemeSwatches"
                  :key="color"
                  :style="{ background: color }"
                />
              </div>
            </div>
          </details>

          <details v-if="showMetricData" class="dashboard-property-panel__section" open>
            <summary class="dashboard-property-panel__section-head">
              <h4>数值显示</h4>
            </summary>
            <div class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field">
                <label>前缀</label>
                <ElInput v-model="metricPrefix" size="small" placeholder="如 ¥" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>后缀</label>
                <ElInput v-model="metricSuffix" size="small" placeholder="如 元、%" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>小数位</label>
                <ElSelect v-model="metricDecimal" size="small" class="is-full">
                  <ElOption
                    v-for="item in DASHBOARD_DECIMAL_OPTIONS"
                    :key="item.value"
                    :label="item.label"
                    :value="item.value"
                  />
                </ElSelect>
              </div>
            </div>
          </details>

          <details v-if="showChartData" class="dashboard-property-panel__section" open>
            <summary class="dashboard-property-panel__section-head">
              <h4>样式设置</h4>
            </summary>
            <div class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field">
                <label>图例位置</label>
                <ElSelect v-model="legendPosition" size="small" class="is-full">
                  <ElOption label="底部" value="bottom" />
                  <ElOption label="右侧" value="right" />
                  <ElOption v-if="widgetType === 'pie'" label="左侧" value="left" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>数值单位</label>
                <ElSelect v-model="valueUnit" size="small" class="is-full">
                  <ElOption label="自动" value="auto" />
                  <ElOption label="无单位" value="none" />
                  <ElOption label="元" value="yuan" />
                  <ElOption label="%" value="percent" />
                  <ElOption label="自定义" value="custom" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>自定义单位</label>
                <ElInput v-model="customUnit" size="small" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>小数位</label>
                <ElSelect v-model="chartDecimal" size="small" class="is-full">
                  <ElOption
                    v-for="item in DASHBOARD_DECIMAL_OPTIONS"
                    :key="item.value"
                    :label="item.label"
                    :value="item.value"
                  />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>显示图例</label>
                <ElSwitch v-model="showLegend" size="small" />
              </div>
              <div v-if="widgetType !== 'pie'" class="dashboard-property-panel__field">
                <label>显示数据标签</label>
                <ElSwitch v-model="showDataLabel" size="small" />
              </div>
              <div v-if="widgetType !== 'pie'" class="dashboard-property-panel__field">
                <label>显示坐标轴</label>
                <ElSwitch v-model="showAxis" size="small" />
              </div>
              <div v-if="widgetType !== 'pie'" class="dashboard-property-panel__field">
                <label>显示网格</label>
                <ElSwitch v-model="showGrid" size="small" />
              </div>
            </div>
          </details>

          <details
            v-if="widgetType === 'bar' || widgetType === 'line'"
            class="dashboard-property-panel__section"
            open
          >
            <summary class="dashboard-property-panel__section-head">
              <h4>{{ widgetType === 'line' ? '折线图样式' : '柱状图样式' }}</h4>
            </summary>
            <div v-if="widgetType === 'bar'" class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field dashboard-property-panel__field--full">
                <label>柱形方向</label>
                <div class="dashboard-property-panel__segments">
                  <button
                    type="button"
                    :class="{ 'is-active': barDirection === 'vertical' }"
                    @click="barDirection = 'vertical'"
                  >
                    纵向
                  </button>
                  <button
                    type="button"
                    :class="{ 'is-active': barDirection === 'horizontal' }"
                    @click="barDirection = 'horizontal'"
                  >
                    横向
                  </button>
                </div>
              </div>
              <div class="dashboard-property-panel__field dashboard-property-panel__field--full">
                <label>柱形模式</label>
                <ElSelect v-model="barMode" size="small" class="is-full">
                  <ElOption label="普通" value="normal" />
                  <ElOption label="堆叠" value="stack" />
                  <ElOption label="百分比堆叠" value="percent_stack" />
                </ElSelect>
              </div>
            </div>
            <div v-if="widgetType === 'line'" class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field">
                <label>线宽</label>
                <ElInputNumber
                  v-model="lineWidth"
                  controls-position="right"
                  size="small"
                  :min="1"
                  :max="4"
                  class="is-full"
                />
              </div>
              <div class="dashboard-property-panel__field">
                <label>数据点</label>
                <ElSwitch v-model="linePoint" size="small" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>面积填充</label>
                <ElSwitch v-model="lineArea" size="small" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>平滑曲线</label>
                <ElSwitch v-model="lineSmooth" size="small" />
              </div>
            </div>

            <details class="dashboard-property-panel__collapse" open>
              <summary>坐标 X 轴</summary>
              <div class="dashboard-property-panel__grid">
                <div class="dashboard-property-panel__field">
                  <label>标签文字</label>
                  <ElSelect v-model="xLabelOrientation" size="small" class="is-full">
                    <ElOption label="横向显示" value="horizontal" />
                    <ElOption label="倾斜显示" value="rotate" />
                    <ElOption label="纵向显示" value="vertical" />
                  </ElSelect>
                </div>
                <div class="dashboard-property-panel__field">
                  <label>X 轴标题</label>
                  <ElInput v-model="xAxisTitle" placeholder="请输入标题" />
                </div>
                <div class="dashboard-property-panel__field">
                  <label>强制显示所有标签</label>
                  <ElSwitch v-model="forceAllLabels" size="small" />
                </div>
                <div class="dashboard-property-panel__field">
                  <label>显示缩略轴</label>
                  <ElSwitch v-model="xAxisAbbr" size="small" />
                </div>
              </div>
            </details>

            <details class="dashboard-property-panel__collapse" open>
              <summary>坐标 Y 轴</summary>
              <div class="dashboard-property-panel__grid">
                <div class="dashboard-property-panel__field">
                  <label>Y 轴标题</label>
                  <ElInput v-model="yAxisTitle" placeholder="请输入标题" />
                </div>
                <div class="dashboard-property-panel__field">
                  <label>Y 轴最大值</label>
                  <ElInput v-model="yAxisMax" placeholder="自动计算" />
                </div>
                <div class="dashboard-property-panel__field">
                  <label>Y 轴最小值</label>
                  <ElInput v-model="yAxisMin" placeholder="自动计算" />
                </div>
              </div>
            </details>
          </details>

          <details v-if="widgetType === 'pie'" class="dashboard-property-panel__section" open>
            <summary class="dashboard-property-panel__section-head">
              <h4>样式模块</h4>
            </summary>
            <div class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field">
                <label>图形类型</label>
                <ElSelect v-model="pieType" size="small" class="is-full">
                  <ElOption label="饼图" value="pie" />
                  <ElOption label="环形图" value="donut" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>标签位置</label>
                <ElSelect v-model="pieLabelLayout" size="small" class="is-full">
                  <ElOption label="外侧连线" value="outer" />
                  <ElOption label="扇区内" value="inside" />
                  <ElOption label="仅图例" value="legend" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>数据标签内容</label>
                <ElSelect
                  v-model="pieLabelContent"
                  size="small"
                  class="is-full"
                  :disabled="pieLabelLayout === 'legend'"
                >
                  <ElOption label="仅数值" value="value" />
                  <ElOption label="仅占比" value="percent" />
                  <ElOption label="名称 + 占比" value="name_percent" />
                  <ElOption label="名称 + 数值" value="name_value" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>图例内容</label>
                <ElSelect v-model="pieLegendContent" size="small" class="is-full">
                  <ElOption label="名称" value="name" />
                  <ElOption label="名称 + 数值" value="name_value" />
                  <ElOption label="名称 + 占比" value="name_percent" />
                </ElSelect>
              </div>
              <div v-if="pieType === 'donut'" class="dashboard-property-panel__field">
                <label>环形中心</label>
                <ElSelect v-model="pieCenterContent" size="small" class="is-full">
                  <ElOption label="无" value="none" />
                  <ElOption label="合计" value="total" />
                  <ElOption label="指标名称" value="metric" />
                </ElSelect>
              </div>
            </div>
          </details>

          <details v-if="showRankingData" class="dashboard-property-panel__section" open>
            <summary class="dashboard-property-panel__section-head">
              <h4>排行榜样式</h4>
            </summary>
            <div class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field">
                <label>排名样式</label>
                <ElSelect v-model="rankingStyle" size="small" class="is-full">
                  <ElOption label="Top 3 榜" value="podium" />
                  <ElOption label="条形排行" value="bar" />
                  <ElOption label="榜单列表" value="list" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>行高</label>
                <ElInputNumber
                  v-model="rankingRowHeight"
                  controls-position="right"
                  size="small"
                  :min="28"
                  :max="56"
                  class="is-full"
                />
              </div>
              <div class="dashboard-property-panel__field">
                <label>数值单位</label>
                <ElSelect v-model="valueUnit" size="small" class="is-full">
                  <ElOption label="自动" value="auto" />
                  <ElOption label="无单位" value="none" />
                  <ElOption label="元" value="yuan" />
                  <ElOption label="%" value="percent" />
                  <ElOption label="自定义" value="custom" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>小数位</label>
                <ElSelect v-model="chartDecimal" size="small" class="is-full">
                  <ElOption
                    v-for="item in DASHBOARD_DECIMAL_OPTIONS"
                    :key="item.value"
                    :label="item.label"
                    :value="item.value"
                  />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>自定义单位</label>
                <ElInput v-model="customUnit" placeholder="如 万元、件" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>分割线</label>
                <ElSwitch v-model="rankingShowDivider" size="small" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>显示数值</label>
                <ElSwitch v-model="rankingShowValue" size="small" />
              </div>
            </div>
          </details>

          <details v-if="showTableData" class="dashboard-property-panel__section" open>
            <summary class="dashboard-property-panel__section-head">
              <h4>显示内容</h4>
            </summary>
            <div class="dashboard-property-panel__switch-list">
              <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
                <label>显示表头</label>
                <ElSwitch v-model="tableShowHeader" size="small" />
              </div>
              <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
                <label>显示序号</label>
                <ElSwitch v-model="tableShowIndex" size="small" />
              </div>
              <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
                <label>显示合计行</label>
                <ElSwitch v-model="tableShowSummary" size="small" />
              </div>
              <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
                <label>显示边框</label>
                <ElSwitch v-model="tableShowBorder" size="small" />
              </div>
              <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
                <label>斑马纹</label>
                <ElSwitch v-model="tableZebra" size="small" />
              </div>
            </div>
          </details>

          <details v-if="showTableData" class="dashboard-property-panel__section" open>
            <summary class="dashboard-property-panel__section-head">
              <h4>布局与排版</h4>
            </summary>
            <div class="dashboard-property-panel__field">
              <label>对齐方式</label>
              <div class="dashboard-property-panel__segments">
                <button
                  type="button"
                  :class="{ 'is-active': tableAlign === 'left' }"
                  @click="tableAlign = 'left'"
                >
                  左对齐
                </button>
                <button
                  type="button"
                  :class="{ 'is-active': tableAlign === 'center' }"
                  @click="tableAlign = 'center'"
                >
                  居中
                </button>
                <button
                  type="button"
                  :class="{ 'is-active': tableAlign === 'right' }"
                  @click="tableAlign = 'right'"
                >
                  右对齐
                </button>
              </div>
            </div>
            <div class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field">
                <label>列宽</label>
                <ElSelect v-model="tableColumnWidth" size="small" class="is-full">
                  <ElOption label="自适应" value="fit" />
                  <ElOption label="常规" value="normal" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>行高</label>
                <ElInputNumber
                  v-model="tableRowHeight"
                  controls-position="right"
                  size="small"
                  :min="28"
                  :max="56"
                  class="is-full"
                />
              </div>
              <div v-if="tableColumnWidth === 'fit'" class="dashboard-property-panel__field">
                <label>文本换行</label>
                <ElSelect v-model="tableTextOverflow" size="small" class="is-full">
                  <ElOption label="单行省略" value="ellipsis" />
                  <ElOption label="自动换行" value="wrap" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>小数位</label>
                <ElSelect v-model="chartDecimal" size="small" class="is-full">
                  <ElOption
                    v-for="item in DASHBOARD_DECIMAL_OPTIONS"
                    :key="item.value"
                    :label="item.label"
                    :value="item.value"
                  />
                </ElSelect>
              </div>
              <div v-if="tableAutoScroll" class="dashboard-property-panel__field">
                <label>滚动速度</label>
                <ElSelect v-model="tableAutoScrollSpeed" size="small" class="is-full">
                  <ElOption label="慢速" value="slow" />
                  <ElOption label="标准" value="normal" />
                  <ElOption label="快速" value="fast" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field dashboard-property-panel__field--switch">
                <label>自动滚动</label>
                <ElSwitch v-model="tableAutoScroll" size="small" />
              </div>
            </div>
            <div
              v-if="tableColumnWidth === 'normal'"
              class="dashboard-property-panel__field dashboard-property-panel__field--switch"
            >
              <label>冻结首列</label>
              <ElSwitch v-model="tableFreezeFirst" size="small" />
            </div>
          </details>

          <details v-if="showProgressData" class="dashboard-property-panel__section" open>
            <summary class="dashboard-property-panel__section-head">
              <h4>进度样式</h4>
            </summary>
            <div class="dashboard-property-panel__grid">
              <div class="dashboard-property-panel__field">
                <label>展示样式</label>
                <ElSelect v-model="progressType" size="small" class="is-full">
                  <ElOption label="进度条" value="bar" />
                  <ElOption label="环形进度" value="ring" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>数值含义</label>
                <ElSelect v-model="progressDisplay" size="small" class="is-full">
                  <ElOption label="完成率（当前值 / 目标值）" value="completion" />
                  <ElOption
                    label="增长率（同比 / 环比）"
                    value="growth"
                    :disabled="!hasDateDimension"
                  />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>数值单位</label>
                <ElSelect v-model="valueUnit" size="small" class="is-full">
                  <ElOption label="自动" value="auto" />
                  <ElOption label="无单位" value="none" />
                  <ElOption label="元" value="yuan" />
                  <ElOption label="%" value="percent" />
                  <ElOption label="自定义" value="custom" />
                </ElSelect>
              </div>
              <div class="dashboard-property-panel__field">
                <label>小数位</label>
                <ElSelect v-model="progressDecimal" size="small" class="is-full">
                  <ElOption
                    v-for="item in DASHBOARD_DECIMAL_OPTIONS"
                    :key="item.value"
                    :label="item.label"
                    :value="item.value"
                  />
                </ElSelect>
              </div>
              <div v-if="valueUnit === 'custom'" class="dashboard-property-panel__field">
                <label>自定义单位</label>
                <ElInput v-model="customUnit" placeholder="如 件、万元" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>显示百分比</label>
                <ElSwitch v-model="progressShowPercent" size="small" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>显示当前值</label>
                <ElSwitch v-model="progressShowCurrent" size="small" />
              </div>
              <div class="dashboard-property-panel__field">
                <label>显示目标值</label>
                <ElSwitch v-model="progressShowTarget" size="small" />
              </div>
            </div>
            <p v-if="!hasDateDimension" class="dashboard-property-panel__hint">
              请选择日期/时间维度后使用同比或环比
            </p>
          </details>
        </div>
      </template>
    </template>

    <div v-if="widget" class="dashboard-property-panel__actions">
      <ElButton @click="emit('copy', widget)">复制组件</ElButton>
      <ElButton type="danger" plain @click="emit('delete', widget.widgetId)">删除组件</ElButton>
    </div>
  </div>
</template>

<style scoped lang="scss">
.dashboard-property-panel {
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-height: 0;
  height: 100%;
  overflow: auto;
  padding: 2px;
}

.dashboard-property-panel__field-picker {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
  gap: 12px;
  padding: 4px 2px;
}

.dashboard-property-panel__field-settings,
.dashboard-property-panel__filter-editor {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 14px;
  min-height: 0;
  overflow: auto;
  padding: 4px 2px;
}

.dashboard-property-panel__field-settings-source {
  border: 1px dashed var(--el-border-color);
  border-radius: 8px;
  padding: 10px 12px;
  color: var(--el-text-color-secondary);
  background: var(--el-fill-color-lighter);
  font-size: 13px;
  font-weight: 700;
}

.dashboard-property-panel__filter-match {
  display: flex;
  align-items: center;
  gap: 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 8px 10px;
  color: var(--el-text-color-regular);
  background: #f8fafc;
  font-size: 12px;
  font-weight: 600;

  :deep(.el-select) {
    flex: 1;
    min-width: 0;
  }
}

.dashboard-property-panel__filter-empty {
  margin: 0;
  border: 1px dashed #cbd5e7;
  border-radius: 8px;
  padding: 14px 10px;
  color: var(--el-text-color-placeholder);
  background: #fbfcff;
  font-size: 12px;
  line-height: 1.5;
  text-align: center;
}

.dashboard-property-panel__filter-card {
  display: flex;
  flex-direction: column;
  gap: 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 10px;
  background: var(--el-bg-color);
}

.dashboard-property-panel__filter-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 2px;

  strong {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    color: var(--el-text-color-primary);
    font-size: 13px;
    font-weight: 700;
  }
}

.dashboard-property-panel__filter-card-label {
  color: var(--el-text-color-secondary);
  font-size: 12px;
  font-weight: 600;
}

.dashboard-property-panel__filter-card-hint {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.4;
}

.dashboard-property-panel__field-picker-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;

  h3 {
    margin: 2px 0 0;
    color: var(--el-text-color-primary);
    font-size: 15px;
    line-height: 1.3;
  }
}

.dashboard-property-panel__return-button {
  border: 1px solid var(--el-border-color) !important;
  border-radius: 6px;
  background: var(--el-bg-color) !important;

  &:hover {
    border-color: var(--el-color-primary-light-5) !important;
    background: var(--el-color-primary-light-9) !important;
  }
}

.dashboard-property-panel__field-picker-kicker,
.dashboard-property-panel__field-picker-group-title {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  font-weight: 700;
}

.dashboard-property-panel__field-picker-selected {
  border: 1px dashed var(--el-color-primary-light-5);
  border-radius: 10px;
  padding: 10px;
  background: var(--el-color-primary-light-9);
}

.dashboard-property-panel__field-picker-label {
  margin-bottom: 8px;
  color: var(--el-color-primary);
  font-size: 13px;
  font-weight: 800;
}

.dashboard-property-panel__field-picker-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.dashboard-property-panel__field-picker-chip {
  border: 1px solid var(--el-color-primary-light-5);
  border-radius: 6px;
  padding: 4px 7px;
  color: var(--el-color-primary);
  background: var(--el-bg-color);
  font-size: 12px;
  cursor: pointer;

  span {
    margin-left: 4px;
    color: var(--el-text-color-secondary);
  }
}

.dashboard-property-panel__field-picker-list {
  display: flex;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  gap: 12px;
  overflow: auto;
  padding-right: 2px;
}

.dashboard-property-panel__field-picker-group-title {
  margin-bottom: 6px;
}

.dashboard-property-panel__field-picker-item {
  display: grid;
  width: 100%;
  grid-template-columns: minmax(0, 1fr) auto auto;
  align-items: center;
  gap: 8px;
  margin-top: 5px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 9px 10px;
  color: var(--el-text-color-primary);
  background: var(--el-bg-color);
  text-align: left;
  cursor: pointer;

  span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 14px;
    font-weight: 700;
  }

  small {
    color: var(--el-text-color-secondary);
    font-size: 11px;
  }

  b {
    color: var(--el-color-primary);
  }

  &:hover:not(:disabled),
  &.is-selected {
    border-color: var(--el-color-primary-light-5);
    background: var(--el-color-primary-light-9);
  }

  &:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }
}

.dashboard-property-panel__add-btn {
  display: flex;
  width: 100%;
  align-items: center;
  justify-content: center;
  gap: 4px;
  border: 1px solid #d8dcff;
  border-radius: 8px;
  padding: 8px 10px;
  color: #5b6cff;
  background: #f6f7ff;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  transition:
    border-color 0.2s,
    background-color 0.2s;

  &:hover {
    border-color: #bfc6ff;
    background: #eef0ff;
  }

  &:active {
    background: #e4e7ff;
  }

  &:disabled {
    border-color: var(--el-border-color-lighter);
    color: var(--el-text-color-placeholder);
    background: var(--el-fill-color-lighter);
    cursor: not-allowed;
  }
}

.dashboard-property-panel__bound-zone {
  display: flex;
  flex-direction: column;
  gap: 8px;
  border: 1px dashed #cbd5e7;
  border-radius: 8px;
  padding: 10px;
  background: #fbfcff;
}

.dashboard-property-panel__bound-empty {
  margin: 0;
  padding: 4px 0;
  color: var(--el-text-color-placeholder);
  font-size: 12px;
  text-align: center;
}

.dashboard-property-panel__bound-card {
  display: grid;
  grid-template-columns: minmax(0, 1fr) max-content;
  align-items: center;
  gap: 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 7px 8px;
  background: var(--el-bg-color);
}

.dashboard-property-panel__subform-fields {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-top: 10px;
  padding: 10px;
  border: 1px dashed var(--el-border-color);
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
}

.dashboard-property-panel__subform-fields-title {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  font-weight: 600;
}

.dashboard-property-panel__bound-card--subform {
  margin: 0;
  background: var(--el-bg-color);
}

.dashboard-property-panel__bound-name small {
  margin-left: 4px;
  color: var(--el-text-color-secondary);
  font-size: 11px;
  font-weight: 400;
}

.dashboard-property-panel__bound-name {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-primary);
  font-size: 13px;
  font-weight: 700;
}

.dashboard-property-panel__bound-actions {
  display: flex;
  flex: none;
  align-items: center;
  gap: 6px;
}

.dashboard-property-panel__bound-meta {
  grid-column: 1 / -1;
  margin: 4px 0 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-secondary);
  font-size: 11px;
  line-height: 1.4;
}

.dashboard-property-panel__bound-menu,
.dashboard-property-panel__bound-remove {
  display: grid;
  width: 24px;
  height: 24px;
  flex: none;
  place-items: center;
  border-radius: 6px;
  padding: 0;
  font-size: 14px;
  font-weight: 700;
  line-height: 1;
  cursor: pointer;
}

.dashboard-property-panel__linked-widget-select {
  :deep(.el-tag__close) {
    display: none;
  }

  :deep(.el-select-dropdown__item) {
    padding: 0 12px;
  }

  :deep(.el-checkbox) {
    display: flex;
    width: 100%;
    align-items: center;
    min-height: 34px;
  }
}

.dashboard-property-panel__bound-menu {
  border: 1px solid #d8dcff;
  color: #5b6cff;
  background: #f6f7ff;

  &.is-cn {
    font-size: 12px;
  }

  &:hover {
    border-color: #bfc6ff;
    background: #eef0ff;
  }
}

.dashboard-property-panel__bound-remove {
  border: 1px solid #ffd2d2;
  color: var(--el-color-danger);
  background: #fff6f6;

  &:hover {
    border-color: #ffb4b4;
    background: #ffecec;
  }
}

.dashboard-property-panel__section {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  padding: 12px;
  background: #f8fafc;
}

.dashboard-property-panel__section-head {
  display: flex;
  align-items: center;
  gap: 6px;
  min-height: 26px;
  margin-bottom: 12px;
  cursor: pointer;
  list-style: none;

  &::-webkit-details-marker {
    display: none;
  }

  &::before {
    content: '';
    flex: none;
    width: 6px;
    height: 6px;
    margin: -3px 3px 0 2px;
    border-right: 1.5px solid #94a3b8;
    border-bottom: 1.5px solid #94a3b8;
    transform: rotate(45deg);
    transition: transform 0.16s ease;
  }

  h4 {
    margin: 0;
    flex: 1;
    font-size: 14px;
    font-weight: 700;
    color: var(--el-text-color-primary);
  }

  span {
    flex: none;
    font-size: 12px;
    font-weight: 600;
    color: var(--el-text-color-secondary);
  }
}

.dashboard-property-panel__section:not([open]) > .dashboard-property-panel__section-head {
  margin-bottom: 0;
}

.dashboard-property-panel__section:not([open]) > .dashboard-property-panel__section-head::before {
  margin-top: 1px;
  transform: rotate(-45deg);
}

.dashboard-property-panel__field {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-bottom: 12px;

  label {
    font-size: 12px;
    font-weight: 600;
    color: var(--el-text-color-secondary);
  }

  &:last-child {
    margin-bottom: 0;
  }
}

.dashboard-property-panel__value {
  font-size: 13px;
  color: var(--el-text-color-primary);
  word-break: break-all;
}

.dashboard-property-panel__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px 16px;
}

.dashboard-property-panel__filter-mapping {
  display: grid;
  gap: 8px;
}

.dashboard-property-panel__filter-mapping-group {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 8px 10px;
  background: #fafbfc;
}

.dashboard-property-panel__filter-mapping-meta {
  color: var(--el-text-color-regular);
  font-size: 12px;
  font-weight: 600;
  line-height: 1.4;
}

.dashboard-property-panel__filter-mapping-widgets {
  margin-top: 4px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
}

.dashboard-property-panel__collapse {
  margin-top: 14px;
  padding-top: 12px;
  border-top: 1px solid var(--el-border-color-lighter);
}

.dashboard-property-panel__collapse summary {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  color: var(--el-text-color-primary);
  font-size: 14px;
  font-weight: 900;
  cursor: pointer;
  list-style: none;
}

.dashboard-property-panel__collapse summary::-webkit-details-marker {
  display: none;
}

.dashboard-property-panel__collapse summary::before {
  content: '⌄';
  color: var(--el-text-color-secondary);
  font-size: 14px;
}

.dashboard-property-panel__collapse:not([open]) summary {
  margin-bottom: 0;
}

.dashboard-property-panel__collapse:not([open]) summary::before {
  content: '›';
}

.dashboard-property-panel__canvas-bg {
  display: flex;
  flex-direction: column;
  gap: 12px;
  margin-bottom: 4px;
}

.dashboard-property-panel__background-presets {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.dashboard-property-panel__background-preset {
  position: relative;
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  padding: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  color: var(--el-text-color-regular);
  background: var(--el-bg-color);
  cursor: pointer;
  text-align: left;
  transition:
    border-color 0.16s ease,
    background-color 0.16s ease;
}

.dashboard-property-panel__background-preset:hover,
.dashboard-property-panel__background-preset.is-active {
  border-color: var(--el-color-primary-light-5);
  background: var(--el-color-primary-light-9);
}

.dashboard-property-panel__background-preset.is-active::after {
  content: '✓';
  position: absolute;
  top: 4px;
  right: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  border-radius: 50%;
  color: #fff;
  background: var(--el-color-primary);
  font-size: 10px;
  font-weight: 700;
  line-height: 1;
}

.dashboard-property-panel__background-swatch {
  width: 24px;
  height: 24px;
  flex: none;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
}

.dashboard-property-panel__background-preset-name {
  min-width: 0;
  overflow: hidden;
  font-size: 12px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dashboard-property-panel__empty {
  min-height: 280px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.dashboard-property-panel__tabs {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.dashboard-property-panel__tab {
  height: 48px;
  border: 0;
  border-bottom: 3px solid transparent;
  border-radius: 0;
  background: transparent;
  color: var(--el-text-color-secondary);
  font-size: 16px;
  font-weight: 800;
  cursor: pointer;
}

.dashboard-property-panel__tab.is-active {
  border-bottom-color: var(--el-color-primary);
  color: var(--el-color-primary);
  background: transparent;
}

:deep(.dashboard-property-panel__canvas-radius.el-input-number) {
  height: 40px;
  line-height: 38px;
}

:deep(.dashboard-property-panel__canvas-radius.is-controls-right .el-input-number__increase),
:deep(.dashboard-property-panel__canvas-radius.is-controls-right .el-input-number__decrease) {
  width: 32px;
  height: 19px;
  line-height: 19px;
}

:deep(.dashboard-property-panel__canvas-radius.is-controls-right .el-input-number__increase) {
  top: 1px;
}

:deep(.dashboard-property-panel__canvas-radius.is-controls-right .el-input-number__decrease) {
  bottom: 1px;
}

.dashboard-property-panel__actions {
  display: flex;
  gap: 8px;
  padding-top: 4px;

  :deep(.el-button) {
    flex: 1;
    margin: 0;
  }
}

.is-full {
  width: 100%;
}

:global(.dashboard-property-panel .el-input__wrapper),
:global(.dashboard-property-panel .el-select__wrapper),
:global(.dashboard-property-panel .el-textarea__inner) {
  min-height: 40px;
  border-radius: 8px;
  box-shadow: 0 0 0 1px #d7e1ef inset;
}

:global(.dashboard-property-panel .el-textarea__inner) {
  padding: 12px 14px;
}

:global(.dashboard-property-panel .el-color-picker:not(.dashboard-color-field__picker)) {
  width: 100%;
  height: 40px;
}

:global(
  .dashboard-property-panel
    .el-color-picker:not(.dashboard-color-field__picker)
    .el-color-picker__trigger
) {
  width: 100%;
  height: 40px;
  border-radius: 8px;
}

// 竖向色相条的 thumb 必须是「满宽 + 4px 高」。落到横向的「4px 宽 + 满高」时，
// 除了在色带左边留一条白竖线，还会让 element-plus 的拖拽算法
// (rect.height - thumb.offsetHeight) 变成 0，点一下就算出 NaN 色相，颜色直接变黑。
:global(.dashboard-live-color-picker .el-color-hue-slider__thumb) {
  width: 100% !important;
  height: 4px !important;
}

// 面板底部就是 element-plus 自带的 hex 输入框（#ffffff），默认只有 160px，这里拉满剩余宽度。
:global(.dashboard-live-color-picker .el-color-picker-panel__footer) {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 12px;
}

:global(.dashboard-live-color-picker .el-color-picker-panel__footer .el-input) {
  flex: 1;
  width: auto;
}
.dashboard-property-panel.is-canvas-config {
  background: #f8fafc;

  .dashboard-property-panel__section {
    background: #fff;
  }
}

// 仅调整组件配置面板的视觉；控件选项保持原样。
.dashboard-property-panel.is-component-config {
  gap: 0;
  padding: 0;
  color: #27364b;
  background: #f8fafc;
  scrollbar-width: thin;
  scrollbar-color: #c8d2e2 transparent;

  .dashboard-property-panel__tabs {
    position: sticky;
    top: 0;
    z-index: 3;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    flex-shrink: 0;
    gap: 0;
    padding: 0;
    border-bottom: 1px solid #e8edf4;
    background: #f8fafc;
  }

  .dashboard-property-panel__tab {
    width: 100%;
    height: auto;
    padding: 10px 0 11px;
    border-bottom-width: 2px;
    color: #8893a4;
    font-size: 13px;
    font-weight: 400;

    &.is-active {
      border-bottom-color: #537bff;
      color: #426cf4;
      font-weight: 600;
    }
  }

  .dashboard-property-panel__section {
    flex-shrink: 0;
    margin: 0 14px 11px;
    padding: 0;
    overflow: hidden;
    border-color: #e6ebf3;
    border-radius: 12px;
    background: #fff;

    &:first-of-type {
      margin-top: 14px;
    }
  }

  .dashboard-property-panel__section-head {
    min-height: 0;
    gap: 8px;
    margin-bottom: 0;
    padding: 13px 14px;

    &::before {
      width: auto;
      height: auto;
      margin: 0 2px 0 0;
      border: 0;
      color: #9aa8bb;
      font-size: 17px;
      font-weight: 400;
      line-height: 1;
      content: '›';
      transform: rotate(0deg);
      transition: transform 0.15s ease;
    }

    h4 {
      flex: 1;
      font-size: 13px;
      font-weight: 600;
      color: #27364b;
    }

    span {
      min-width: 0;
      max-width: 45%;
      margin-left: auto;
      font-size: 11px;
      font-weight: 400;
      color: #8b97aa;
      overflow-wrap: anywhere;
    }
  }

  .dashboard-property-panel__section[open] > .dashboard-property-panel__section-head {
    padding-bottom: 8px;

    &::before {
      margin-top: 0;
      transform: rotate(90deg);
    }
  }

  .dashboard-property-panel__section:not([open]) > .dashboard-property-panel__section-head {
    margin-bottom: 0;

    &::before {
      margin-top: 0;
      transform: rotate(0deg);
    }
  }

  .dashboard-property-panel__section > :not(summary) {
    margin-right: 14px;
    margin-left: 14px;
  }

  .dashboard-property-panel__section > :not(summary):last-child {
    margin-bottom: 14px;
  }

  .dashboard-property-panel__field {
    gap: 6px;
    margin-bottom: 11px;

    label {
      font-size: 12px;
      font-weight: 400;
      color: #758196;
    }

    &:last-child {
      margin-bottom: 0;
    }
  }

  .dashboard-property-panel__grid {
    gap: 10px 12px;

    > .dashboard-property-panel__field {
      min-width: 0;
      margin-bottom: 0;
    }
  }

  .dashboard-property-panel__bound-zone {
    gap: 7px;
    padding: 0;
    border: 0;
    background: transparent;
  }

  .dashboard-property-panel__bound-card {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding: 9px 10px;
    border-color: #e4ebfb;
    border-radius: 8px;
    background: #f5f8ff;
  }

  .dashboard-property-panel__bound-name {
    min-width: 0;
    flex: 1;
    font-size: 12px;
    font-weight: 400;
    color: #27364b;
  }

  .dashboard-property-panel__bound-agg {
    flex: none;
    color: #8a97ad;
    font-size: 11px;
    line-height: 1.5;
  }

  .dashboard-property-panel__bound-actions {
    flex: none;
    gap: 4px;
  }

  .dashboard-property-panel__bound-menu {
    width: 22px;
    height: 22px;
    border: 1px solid #d7e1ef;
    border-radius: 4px;
    color: #8a97ad;
    background: #fff;
    font-size: 14px;
    font-weight: 500;

    &:hover {
      border-color: #c4d4ee;
      background: #e8eefb;
    }
  }

  .dashboard-property-panel__bound-remove {
    width: 22px;
    height: 22px;
    border: 1px solid #d7e1ef;
    border-radius: 4px;
    padding: 0;
    color: #9ca9bb;
    background: #fff;
    font-size: 14px;
    font-weight: 400;

    &:hover {
      border-color: #f3b7b7;
      color: #e56a6a;
      background: #fff5f5;
    }
  }

  .dashboard-property-panel__bound-meta {
    flex-basis: 100%;
    margin-top: 0;
    color: #8a97ad;
  }

  .dashboard-property-panel__add-btn {
    min-height: 31px;
    margin-top: 3px;
    padding: 1px 6px;
    border-style: dashed;
    border-color: #cbd8f0;
    border-radius: 7px;
    background: #fff;
    color: #6483c7;
    font-size: 12px;
    font-weight: 400;

    &:hover:not(:disabled) {
      background: #f5f8ff;
      border-color: #cbd8f0;
    }

    &:disabled {
      border-color: var(--el-border-color-lighter);
      background: var(--el-fill-color-lighter);
      color: var(--el-text-color-placeholder);
    }
  }

  .dashboard-property-panel__field-picker,
  .dashboard-property-panel__field-settings,
  .dashboard-property-panel__filter-editor {
    gap: 10px;
    padding: 14px;
  }

  .dashboard-property-panel__field-picker-item span {
    font-size: 12px;
    font-weight: 500;
  }

  .dashboard-property-panel__hint {
    margin: 0 0 9px;
    font-size: 11px;
    line-height: 1.65;
    color: #94a0b2;

    &.dashboard-property-panel__pie-hint {
      display: flex;
      align-items: flex-start;
      gap: 8px;
      margin: 6px 0 0;
    }
  }

  .dashboard-property-panel__pie-hint-icon {
    flex: 0 0 16px;
    width: 16px;
    height: 16px;
    margin-top: 1px;
  }

  .dashboard-property-panel__switch-list {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  .dashboard-property-panel__field--full {
    grid-column: 1 / -1;
  }

  .dashboard-property-panel__field--switch,
  .dashboard-property-panel__field:has(> .el-switch) {
    flex-direction: row;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-height: 32px;
    margin-bottom: 0;
    padding: 4px 0;

    > label {
      margin: 0;
      flex: 1;
      min-width: 0;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
  }

  .dashboard-property-panel__segments {
    display: grid;
    grid-auto-flow: column;
    grid-auto-columns: 1fr;
    gap: 4px;
    padding: 3px;
    border-radius: 8px;
    background: #eef2f7;

    button {
      height: 28px;
      border: 1px solid transparent;
      border-radius: 6px;
      padding: 0 6px;
      color: #5d6b80;
      background: transparent;
      font-size: 12px;
      cursor: pointer;
    }

    button.is-active {
      border-color: #d7e3f8;
      color: #27364b;
      background: #fff;
      box-shadow: 0 1px 4px rgb(39 54 75 / 6%);
    }
  }

  .dashboard-property-panel__swatches {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 6px;
    margin-top: 8px;

    span {
      display: block;
      height: 18px;
      border-radius: 4px;
    }
  }

  .dashboard-property-panel__actions {
    position: sticky;
    bottom: 0;
    z-index: 4;
    flex-shrink: 0;
    gap: 8px;
    margin-top: auto;
    padding: 10px 14px;
    border-top: 1px solid #e8edf4;
    background: #fff;
  }

  :deep(.el-input__wrapper),
  :deep(.el-select__wrapper),
  :deep(.el-textarea__inner) {
    min-height: 34px;
    border-radius: 7px;
    font-size: 12px;
    box-shadow: 0 0 0 1px #dfe6f0 inset;
  }

  :deep(.el-input__inner) {
    height: 32px;
    font-size: 12px;
  }

  :deep(.el-textarea__inner) {
    padding: 8px 10px;
  }

  :deep(.el-input-number) {
    width: 100%;
    height: 34px;
    line-height: 32px;
  }

  // 步进器：数值左对齐，右侧一列独立的上下按钮，与预览稿一致
  :deep(.el-input-number.is-controls-right) {
    .el-input__wrapper {
      padding: 0 25px 0 9px;
    }

    .el-input__inner {
      text-align: left;
    }

    .el-input-number__decrease,
    .el-input-number__increase {
      width: 22px;
      height: 16px;
      right: 1px;
      border-left: 1px solid #e8edf4;
      color: #97a3b6;
      background: #fff;
      font-size: 10px;
      line-height: 16px;

      &:hover:not(.is-disabled) {
        color: #426cf4;
        background: #f5f8ff;
      }

      &.is-disabled {
        color: #c6cedb;
      }
    }

    .el-input-number__increase {
      top: 1px;
      bottom: auto;
      border-bottom: 1px solid #e8edf4;
      border-radius: 0 6px 0 0;
    }

    .el-input-number__decrease {
      top: auto;
      bottom: 1px;
      border-radius: 0 0 6px;
    }
  }

  :deep(.el-switch) {
    height: 20px;
    font-size: 12px;

    .el-switch__core {
      width: 32px;
      height: 18px;
      min-width: 32px;
    }
  }

  :deep(.dashboard-color-field) {
    width: 100%;
  }
}

// 只作用于「组件样式」标签：单列、名称在上，开关沉底且左名右钮。
.dashboard-property-panel.is-component-config .dashboard-property-panel__chart-style {
  padding-bottom: 8px;

  .dashboard-property-panel__grid,
  .dashboard-property-panel__switch-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .dashboard-property-panel__grid > .dashboard-property-panel__field,
  .dashboard-property-panel__switch-list > .dashboard-property-panel__field,
  .dashboard-property-panel__field--full {
    width: 100%;
    min-width: 0;
    margin-bottom: 0;
  }

  .dashboard-property-panel__section > .dashboard-property-panel__field,
  .dashboard-property-panel__collapse > .dashboard-property-panel__field {
    margin-bottom: 0;
  }

  .dashboard-property-panel__section > :not(summary) + :not(summary),
  .dashboard-property-panel__collapse > :not(summary) + :not(summary) {
    margin-top: 12px;
  }

  .dashboard-property-panel__section > :not(summary):last-child,
  .dashboard-property-panel__collapse > :not(summary):last-child {
    margin-bottom: 14px;
  }

  .dashboard-property-panel__field--switch,
  .dashboard-property-panel__field:has(> .el-switch) {
    flex-direction: row;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-height: 32px;
    padding: 4px 0;

    > label {
      margin: 0;
      flex: 1;
      min-width: 0;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
  }

  :deep(.el-input),
  :deep(.el-select),
  :deep(.el-input-number),
  :deep(.dashboard-color-field),
  :deep(.is-full) {
    width: 100%;
  }

  .dashboard-property-panel__hint {
    margin-top: 12px;
    margin-bottom: 0;
  }
}
</style>
