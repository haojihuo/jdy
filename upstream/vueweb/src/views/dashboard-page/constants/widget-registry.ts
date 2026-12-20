import type { DashboardWidgetPosition, DashboardWidgetType } from '../types/schema';

export interface DashboardPaletteItem {
  widgetType: DashboardWidgetType;
  rendererKey: string;
  title: string;
  description: string;
  group: 'base' | 'chart' | 'analysis';
  defaultSize: DashboardWidgetPosition;
  minSize: Pick<DashboardWidgetPosition, 'w' | 'h'>;
  /** Phase 1 仅展示占位，不开放拖拽 */
  dragEnabled: boolean;
}

/** 尺寸已按 60 列 / 10px 行高换算；拖拽在后续阶段接入。 */
export const DASHBOARD_PALETTE_ITEMS: DashboardPaletteItem[] = [
  {
    widgetType: 'text',
    rendererKey: 'TextRenderer',
    title: '文本',
    description: '标题、说明和备注',
    group: 'base',
    defaultSize: { x: 0, y: 0, w: 20, h: 8 },
    minSize: { w: 10, h: 4 },
    dragEnabled: false,
  },
  {
    widgetType: 'clock',
    rendererKey: 'ClockRenderer',
    title: '时间',
    description: '显示当前时间',
    group: 'base',
    defaultSize: { x: 0, y: 0, w: 20, h: 8 },
    minSize: { w: 10, h: 4 },
    dragEnabled: false,
  },
  {
    widgetType: 'counter',
    rendererKey: 'CounterRenderer',
    title: '计时计数',
    description: '按时间累计或倒数日期、数量、金额',
    group: 'base',
    defaultSize: { x: 0, y: 0, w: 20, h: 16 },
    minSize: { w: 10, h: 10 },
    dragEnabled: false,
  },
  {
    widgetType: 'metric',
    rendererKey: 'MetricCardRenderer',
    title: '指标卡',
    description: '展示一个或多个核心数字',
    group: 'base',
    defaultSize: { x: 0, y: 0, w: 15, h: 16 },
    minSize: { w: 10, h: 10 },
    dragEnabled: false,
  },
  {
    widgetType: 'bar',
    rendererKey: 'BarChartRenderer',
    title: '柱状图',
    description: '分类对比和排行',
    group: 'chart',
    defaultSize: { x: 0, y: 0, w: 30, h: 32 },
    minSize: { w: 12, h: 16 },
    dragEnabled: false,
  },
  {
    widgetType: 'line',
    rendererKey: 'LineChartRenderer',
    title: '折线图',
    description: '展示连续或有序分类的变化趋势',
    group: 'chart',
    defaultSize: { x: 0, y: 0, w: 30, h: 32 },
    minSize: { w: 12, h: 16 },
    dragEnabled: false,
  },
  {
    widgetType: 'pie',
    rendererKey: 'PieChartRenderer',
    title: '饼图',
    description: '展示分类占比',
    group: 'chart',
    defaultSize: { x: 0, y: 0, w: 20, h: 32 },
    minSize: { w: 12, h: 16 },
    dragEnabled: false,
  },
  {
    widgetType: 'ranking',
    rendererKey: 'RankingRenderer',
    title: '排行榜',
    description: 'Top N 排名展示',
    group: 'chart',
    defaultSize: { x: 0, y: 0, w: 20, h: 32 },
    minSize: { w: 12, h: 16 },
    dragEnabled: false,
  },
  {
    widgetType: 'table',
    rendererKey: 'DetailTableRenderer',
    title: '明细表',
    description: '按字段展示数据明细',
    group: 'analysis',
    defaultSize: { x: 0, y: 0, w: 40, h: 32 },
    minSize: { w: 12, h: 16 },
    dragEnabled: false,
  },
  {
    widgetType: 'progress',
    rendererKey: 'ProgressRenderer',
    title: '进度图',
    description: '展示目标完成情况',
    group: 'analysis',
    defaultSize: { x: 0, y: 0, w: 20, h: 24 },
    minSize: { w: 12, h: 16 },
    dragEnabled: false,
  },
  {
    widgetType: 'filter',
    rendererKey: 'FilterRenderer',
    title: '筛选',
    description: '关联指定组件进行页面筛选',
    group: 'base',
    defaultSize: { x: 0, y: 0, w: 15, h: 8 },
    minSize: { w: 10, h: 10 },
    dragEnabled: false,
  },
];
