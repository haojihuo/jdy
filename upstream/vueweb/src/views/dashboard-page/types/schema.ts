/** 仪表盘栅格：现行标准 60 列 / 行高 10px / 间距 1。旧稿 12×80 仅兼容换算，不在此写入。 */
export const DASHBOARD_GRID_COLUMNS = 60;
export const DASHBOARD_GRID_ROW_HEIGHT = 10;
export const DASHBOARD_GRID_GAP = 1;

export type DashboardThemePreset =
  | 'custom'
  | 'default'
  | 'dark-tech'
  | 'deep-ocean'
  | 'mist-office'
  | 'teal-ops'
  | 'graphite-pro'
  | 'warm-sand'
  | 'violet-analysis'
  | 'high-contrast';

export type DashboardBuiltInThemePreset = Exclude<DashboardThemePreset, 'custom'>;

export type DashboardWidgetShadow = 'none' | 'soft' | 'strong';

export interface DashboardBuiltInThemeTokens {
  label: string;
  canvasBackground: string;
  widgetBackground: string;
  widgetFontColor: string;
  /** 辅助文字：组件类型、图例次要信息等 */
  mutedFontColor: string;
  widgetBorderColor: string;
  /** 组件是否显示边框；商务蓝调无边框，靠卡片与画布色差分层。 */
  showBorder: boolean;
  /** 组件圆角；商务蓝调为 0。 */
  widgetRadius: number;
  widgetShadow: DashboardWidgetShadow;
  borderWidth: number;
  axisColor: string;
  gridLineColor: string;
  trackColor: string;
  pieLabelLineColor: string;
  colorSchemeByWidget: {
    bar: string;
    line: string;
    pie: string;
    ranking: string;
    progress: string;
  };
}

export const DASHBOARD_THEME_PRESETS = {
  custom: {
    label: '自定义',
  },
  /** 与新建仪表盘 createDefaultGlobalSettings 一致。 */
  default: {
    label: '默认主题',
    canvasBackground: '#ffffff',
    widgetBackground: 'transparent',
    widgetFontColor: '#303847',
    mutedFontColor: '#64748b',
    widgetBorderColor: '#dde4ef',
    showBorder: true,
    widgetRadius: 8,
    widgetShadow: 'soft',
    borderWidth: 1,
    axisColor: '#64748b',
    gridLineColor: '#e8edf5',
    trackColor: '#edf1f7',
    pieLabelLineColor: '#94a3b8',
    colorSchemeByWidget: {
      bar: 'platform',
      line: 'platform',
      pie: 'platform',
      ranking: 'platform',
      progress: 'platform',
    },
  },
  'dark-tech': {
    label: '深色科技',
    canvasBackground: '#000000',
    widgetBackground: 'transparent',
    widgetFontColor: '#e6f7ff',
    mutedFontColor: '#7dd3fc',
    widgetBorderColor: '#00b7ff',
    showBorder: true,
    widgetRadius: 24,
    widgetShadow: 'none',
    borderWidth: 1,
    axisColor: '#bae6fd',
    gridLineColor: 'rgba(125, 211, 252, 0.22)',
    trackColor: '#164e63',
    pieLabelLineColor: '#7dd3fc',
    colorSchemeByWidget: {
      bar: 'platform',
      line: 'cool',
      pie: 'nature',
      ranking: 'vivid',
      progress: 'warm',
    },
  },
  /** 图二：深蓝画布 + 略浅卡片、白字；默认无描边，明细表单独保留边框。 */
  'deep-ocean': {
    label: '商务蓝调',
    canvasBackground: '#05224a',
    widgetBackground: '#093562',
    widgetFontColor: '#ffffff',
    mutedFontColor: '#9ec9ef',
    widgetBorderColor: '#3d8fd1',
    showBorder: false,
    widgetRadius: 0,
    widgetShadow: 'none',
    borderWidth: 1,
    axisColor: '#d6e8f8',
    gridLineColor: 'rgba(255, 255, 255, 0.14)',
    trackColor: '#0c4a6e',
    pieLabelLineColor: '#ffffff',
    colorSchemeByWidget: {
      bar: 'cool',
      line: 'vivid',
      pie: 'warm',
      ranking: 'nature',
      progress: 'platform',
    },
  },
  'mist-office': {
    label: '雾白办公',
    canvasBackground: '#dce4ef',
    widgetBackground: '#ffffff',
    widgetFontColor: '#1e293b',
    mutedFontColor: '#64748b',
    widgetBorderColor: '#d8e0ea',
    showBorder: false,
    widgetRadius: 8,
    widgetShadow: 'soft',
    borderWidth: 1,
    axisColor: '#64748b',
    gridLineColor: '#e2e8f0',
    trackColor: '#e8eef6',
    pieLabelLineColor: '#94a3b8',
    colorSchemeByWidget: {
      bar: 'office-mist',
      line: 'office-mist',
      pie: 'office-mist',
      ranking: 'office-mist',
      progress: 'office-mist',
    },
  },
  'teal-ops': {
    label: '青绿运营',
    canvasBackground: '#def4ef',
    widgetBackground: '#ffffff',
    widgetFontColor: '#134e4a',
    mutedFontColor: '#5b7c78',
    widgetBorderColor: '#5ec4b4',
    showBorder: true,
    widgetRadius: 16,
    widgetShadow: 'none',
    borderWidth: 1,
    axisColor: '#3f6b66',
    gridLineColor: '#d7ebe8',
    trackColor: '#e4f4f1',
    pieLabelLineColor: '#5b7c78',
    colorSchemeByWidget: {
      bar: 'ops-teal',
      line: 'ops-teal',
      pie: 'ops-teal',
      ranking: 'ops-teal',
      progress: 'ops-teal',
    },
  },
  'graphite-pro': {
    label: '石墨专业',
    canvasBackground: '#12151c',
    widgetBackground: '#2a3140',
    widgetFontColor: '#e8edf4',
    mutedFontColor: '#9aa6b8',
    widgetBorderColor: '#4b5568',
    showBorder: true,
    widgetRadius: 2,
    widgetShadow: 'none',
    borderWidth: 1,
    axisColor: '#c5cedb',
    gridLineColor: 'rgba(255, 255, 255, 0.1)',
    trackColor: '#323a48',
    pieLabelLineColor: '#c5cedb',
    colorSchemeByWidget: {
      bar: 'graphite',
      line: 'graphite',
      pie: 'graphite',
      ranking: 'graphite',
      progress: 'graphite',
    },
  },
  'warm-sand': {
    label: '暖砂人文',
    canvasBackground: '#eadfcb',
    widgetBackground: '#fffaf2',
    widgetFontColor: '#3f3428',
    mutedFontColor: '#7a6a58',
    widgetBorderColor: '#e4d8c6',
    showBorder: false,
    widgetRadius: 20,
    widgetShadow: 'strong',
    borderWidth: 1,
    axisColor: '#6b5c4b',
    gridLineColor: '#eadfcf',
    trackColor: '#efe6d8',
    pieLabelLineColor: '#8a7a68',
    colorSchemeByWidget: {
      bar: 'human-sand',
      line: 'human-sand',
      pie: 'human-sand',
      ranking: 'human-sand',
      progress: 'human-sand',
    },
  },
  'violet-analysis': {
    label: '紫灰分析',
    canvasBackground: '#e9e4f2',
    widgetBackground: 'transparent',
    widgetFontColor: '#312e42',
    mutedFontColor: '#6b6680',
    widgetBorderColor: '#8b7fb3',
    showBorder: true,
    widgetRadius: 0,
    widgetShadow: 'none',
    borderWidth: 1,
    axisColor: '#5b5670',
    gridLineColor: '#d4cde4',
    trackColor: '#ddd6eb',
    pieLabelLineColor: '#8b85a1',
    colorSchemeByWidget: {
      bar: 'analysis-violet',
      line: 'analysis-violet',
      pie: 'analysis-violet',
      ranking: 'analysis-violet',
      progress: 'analysis-violet',
    },
  },
  'high-contrast': {
    label: '高对比清晰',
    canvasBackground: '#e2e8f0',
    widgetBackground: '#ffffff',
    widgetFontColor: '#0f172a',
    mutedFontColor: '#334155',
    widgetBorderColor: '#0f172a',
    showBorder: true,
    widgetRadius: 0,
    widgetShadow: 'none',
    borderWidth: 2,
    axisColor: '#0f172a',
    gridLineColor: '#94a3b8',
    trackColor: '#e2e8f0',
    pieLabelLineColor: '#334155',
    colorSchemeByWidget: {
      bar: 'clear-contrast',
      line: 'clear-contrast',
      pie: 'clear-contrast',
      ranking: 'clear-contrast',
      progress: 'clear-contrast',
    },
  },
} as const satisfies Record<DashboardThemePreset, { label: string } | DashboardBuiltInThemeTokens>;

export const DASHBOARD_THEME_PRESET_OPTIONS: {
  value: DashboardThemePreset;
  label: string;
}[] = [
  { value: 'default', label: DASHBOARD_THEME_PRESETS.default.label },
  { value: 'dark-tech', label: DASHBOARD_THEME_PRESETS['dark-tech'].label },
  { value: 'deep-ocean', label: DASHBOARD_THEME_PRESETS['deep-ocean'].label },
  { value: 'mist-office', label: DASHBOARD_THEME_PRESETS['mist-office'].label },
  { value: 'teal-ops', label: DASHBOARD_THEME_PRESETS['teal-ops'].label },
  { value: 'graphite-pro', label: DASHBOARD_THEME_PRESETS['graphite-pro'].label },
  { value: 'warm-sand', label: DASHBOARD_THEME_PRESETS['warm-sand'].label },
  { value: 'violet-analysis', label: DASHBOARD_THEME_PRESETS['violet-analysis'].label },
  { value: 'high-contrast', label: DASHBOARD_THEME_PRESETS['high-contrast'].label },
  { value: 'custom', label: DASHBOARD_THEME_PRESETS.custom.label },
];

export function isBuiltInThemePreset(
  themeId: string | undefined | null,
): themeId is DashboardBuiltInThemePreset {
  return Boolean(themeId && themeId !== 'custom' && themeId in DASHBOARD_THEME_PRESETS);
}

/** 商务蓝调等「主题默认无边框」时，明细表仍显示组件边框。 */
export function themeShowsWidgetBorder(
  themeId: string | undefined | null,
  widgetType: string | undefined | null,
): boolean | undefined {
  const preset = resolveBuiltInThemePreset(themeId);
  if (!preset) return undefined;
  // 无边框主题下，明细表仍保留描边，避免与画布糊成一块
  if (!preset.showBorder && widgetType === 'table') return true;
  return preset.showBorder;
}

export function resolveBuiltInThemePreset(
  themeId: string | undefined | null,
): DashboardBuiltInThemeTokens | undefined {
  if (!isBuiltInThemePreset(themeId)) return undefined;
  return DASHBOARD_THEME_PRESETS[themeId];
}

/** 把内置主题 token 写到单个组件 style（新建/切换主题时共用）。 */
export function applyBuiltInThemeToWidget(
  widget: DashboardWidget,
  themeId: string | undefined | null,
): void {
  const theme = resolveBuiltInThemePreset(themeId);
  if (!theme || !isBuiltInThemePreset(themeId)) return;

  if (!widget.style) widget.style = {};
  const style = widget.style;
  const solidCard = Boolean(theme.widgetBackground && theme.widgetBackground !== 'transparent');
  const cardBackground = solidCard ? theme.widgetBackground : 'transparent';
  const schemeByWidget = theme.colorSchemeByWidget as Record<string, string>;

  style.fontColor = theme.widgetFontColor;
  style.fontColorMode = 'theme';
  style.borderColor = theme.widgetBorderColor;
  style.borderColorMode = 'theme';
  style.showBorder = themeShowsWidgetBorder(themeId, widget.widgetType) ?? theme.showBorder;
  style.borderRadius = theme.widgetRadius;
  style.borderWidth = theme.borderWidth;

  if (widget.widgetType === 'text' || widget.widgetType === 'clock') {
    style.color = theme.widgetFontColor;
    style.colorMode = 'theme';
    style.background = 'transparent';
    style.showBorder = false;
  }
  if (widget.widgetType === 'counter') {
    style.color = theme.widgetFontColor;
    style.colorMode = 'theme';
    style.background = cardBackground;
    style.fillMode = solidCard ? 'color' : 'transparent';
    if (solidCard) style.fillColor = theme.widgetBackground;
  }
  if (widget.widgetType === 'metric') {
    style.fillMode = solidCard ? 'color' : 'transparent';
    if (solidCard) style.fillColor = theme.widgetBackground;
  }
  if (
    ['bar', 'line', 'pie', 'ranking', 'table', 'progress', 'filter'].includes(widget.widgetType)
  ) {
    style.plotBackground = cardBackground;
  }
  if (widget.widgetType === 'table') style.headerBackgroundMode = 'auto';
  if (widget.widgetType === 'progress') style.trackColor = theme.trackColor;
  const scheme = schemeByWidget[widget.widgetType];
  if (scheme) style.colorScheme = scheme;
  if (widget.widgetType === 'pie') style.pieLabelLineColor = theme.pieLabelLineColor;
}

/** 解析画布/全局字色边框：内置主题优先用预设，自定义走 globalSettings。 */
export function resolveDashboardThemeSurface(settings?: {
  themePreset?: DashboardThemePreset | string;
  canvasBackground?: string;
  widgetFontColor?: string;
  widgetBorderColor?: string;
  widgetRadius?: number;
  widgetShadow?: DashboardWidgetShadow;
}): {
  canvasBackground: string;
  widgetFontColor: string;
  widgetBorderColor: string;
  widgetRadius: number;
  widgetShadow: DashboardWidgetShadow;
  borderWidth: number;
  preset?: DashboardBuiltInThemeTokens;
} {
  const preset = resolveBuiltInThemePreset(settings?.themePreset);
  if (preset) {
    return {
      canvasBackground: preset.canvasBackground,
      widgetFontColor: preset.widgetFontColor,
      widgetBorderColor: preset.widgetBorderColor,
      widgetRadius: preset.widgetRadius,
      widgetShadow: preset.widgetShadow,
      borderWidth: preset.borderWidth,
      preset,
    };
  }
  const shadow = settings?.widgetShadow;
  return {
    canvasBackground: settings?.canvasBackground || '#ffffff',
    widgetFontColor: settings?.widgetFontColor || '#303847',
    widgetBorderColor: settings?.widgetBorderColor || '#dde4ef',
    widgetRadius: Number.isFinite(settings?.widgetRadius) ? Number(settings?.widgetRadius) : 8,
    widgetShadow: shadow === 'none' || shadow === 'strong' || shadow === 'soft' ? shadow : 'soft',
    borderWidth: 1,
  };
}

export type DashboardSchemaView = 'draft' | 'published';

export type DashboardSourceType = 'form' | 'aggregation' | 'data_factory';

export type DashboardAggregation =
  | 'sum'
  | 'avg'
  | 'max'
  | 'min'
  | 'count'
  | 'distinct_count'
  | 'earliest'
  | 'latest';

export type DashboardWidgetType =
  | 'text'
  | 'clock'
  | 'counter'
  | 'metric'
  | 'bar'
  | 'line'
  | 'pie'
  | 'ranking'
  | 'table'
  | 'progress'
  | 'filter';

export interface DashboardLayout {
  type: 'grid';
  columns: typeof DASHBOARD_GRID_COLUMNS;
  rowHeight: typeof DASHBOARD_GRID_ROW_HEIGHT;
  gap: typeof DASHBOARD_GRID_GAP;
}

export interface GlobalSettings {
  /** jdy2-xj：统计范围。viewer 按查看人的数据权限；all 按全部数据；没有 = 以前建的看板，按全部数据 */
  dataScope?: 'viewer' | 'all';
  theme: 'light' | 'dark';
  themePreset: DashboardThemePreset;
  autoRefresh: boolean;
  refreshInterval: number;
  themeColor: string;
  canvasBackground: string;
  widgetFontColor: string;
  widgetBorderColor: string;
  widgetRadius: number;
  widgetShadow: DashboardWidgetShadow;
}

export interface DashboardWidgetPosition {
  x: number;
  y: number;
  w: number;
  h: number;
}

export type DashboardDateGranularity =
  | 'year'
  | 'year_quarter'
  | 'year_month'
  | 'year_week'
  | 'year_month_day';

export type DashboardMetricCalculation = 'none' | 'ratio' | 'mom' | 'yoy';

export interface DashboardFieldRef {
  fieldId: string;
  fieldName: string;
  /** 组件中的显示名称；为空时使用字段名称。 */
  alias?: string;
  /** 明细表：true 时不进表格列，只在行详情中显示。 */
  detailOnly?: boolean;
  /** 数值/日期原始值展示方式。 */
  numberFormat?: 'auto' | 'number' | 'currency' | 'percent' | 'text';
  /** 明细表 / 维度日期格式，如 YYYY年MM月。 */
  dateFormat?: string;
  /** 日期维度汇总粒度（对齐原型）。 */
  dateGranularity?: DashboardDateGranularity;
  sort?: 'default' | 'asc' | 'desc';
}

export interface DashboardMetricRef extends DashboardFieldRef {
  aggregation: DashboardAggregation;
  /** 高级计算：原值 / 占比 / 环比 / 同比。旧值 yoy_mom 读取时视为 none。 */
  calculation?: DashboardMetricCalculation;
  /** @deprecated 兼容旧字段，等同 calculation */
  advancedCalculation?: DashboardMetricCalculation;
}

export interface DashboardFilterCond {
  fieldId: string;
  operator: string;
  value?: unknown;
  /** 区间筛选的数字比较。缺省时文本「不等于」仍按普通文本匹配。 */
  match?: 'number';
}

export interface DashboardWidgetDataSource {
  sourceType: DashboardSourceType;
  sourceId: string;
  sourceName: string;
}

export interface DashboardWidgetDataBinding {
  dimensions: DashboardFieldRef[];
  metrics: DashboardMetricRef[];
  /** 进度图的当前值字段，兼容原型中的独立绑定槽位。 */
  currentValueField?: DashboardMetricRef[];
  /** 进度图的目标值字段，兼容原型中的独立绑定槽位。 */
  targetValueField?: DashboardMetricRef[];
  filters: DashboardFilterCond[];
  filterMatchMode: 'all' | 'any';
}

export interface DashboardWidget {
  widgetId: string;
  widgetType: DashboardWidgetType | string;
  chartType?: string;
  rendererKey: string;
  title: string;
  /** 文本组件正文；其他组件可忽略 */
  content?: string;
  position: DashboardWidgetPosition;
  datasetId?: string;
  dataSource?: DashboardWidgetDataSource;
  dataBinding?: DashboardWidgetDataBinding;
  style?: Record<string, unknown>;
}

export interface DashboardSchema {
  pageId: string;
  pageType: 'dashboard';
  pageName: string;
  versionNo: number;
  layout: DashboardLayout;
  widgets: DashboardWidget[];
  globalSettings: GlobalSettings;
}

export interface DashboardDatasetField {
  fieldId: string;
  fieldName: string;
  fieldType: string;
  children?: DashboardDatasetField[];
}

/** 一期只定形态，不接真实查询。组件只吃 fields + 后续 rows。 */
export interface DashboardDataset {
  datasetId: string;
  datasetName: string;
  sourceType: DashboardSourceType;
  fields: DashboardDatasetField[];
}

export interface DashboardScope {
  /** 系统应用 id */
  systemAppId: number;
  /** 栏目主键，业务主键 */
  columnId: number;
}

export function createDefaultDashboardLayout(): DashboardLayout {
  return {
    type: 'grid',
    columns: DASHBOARD_GRID_COLUMNS,
    rowHeight: DASHBOARD_GRID_ROW_HEIGHT,
    gap: DASHBOARD_GRID_GAP,
  };
}

export function createDefaultGlobalSettings(): GlobalSettings {
  return {
    dataScope: 'viewer', // jdy2-xj
    theme: 'light',
    themePreset: 'default',
    autoRefresh: true,
    refreshInterval: 60,
    themeColor: '#409eff',
    canvasBackground: '#ffffff',
    widgetFontColor: '#303847',
    widgetBorderColor: '#dde4ef',
    widgetRadius: 8,
    widgetShadow: 'soft',
  };
}

export function createEmptyDashboardSchema(input: {
  columnId: number;
  pageName?: string;
}): DashboardSchema {
  const columnId = Math.trunc(input.columnId);
  const pageName = input.pageName?.trim() || '未命名仪表盘';
  return {
    pageId: columnId > 0 ? `dashboard_${columnId}` : 'dashboard_draft',
    pageType: 'dashboard',
    pageName,
    versionNo: 1,
    layout: createDefaultDashboardLayout(),
    widgets: [],
    globalSettings: createDefaultGlobalSettings(),
  };
}

export function cloneDashboardSchema(schema: DashboardSchema): DashboardSchema {
  /** Schema 只允许 JSON 数据；JSON 克隆可兼容 Vue 的响应式 Proxy。 */
  return JSON.parse(JSON.stringify(schema)) as DashboardSchema;
}
