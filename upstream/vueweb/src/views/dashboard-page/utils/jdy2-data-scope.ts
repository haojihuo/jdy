/**
 * 看板的「统计范围」（XJ，S08-1）。值存在 globalSettings.dataScope，规则由网关执行（App\Support\Jdy2\DashboardAccess），
 * 这里只负责说清楚、以及公开全公司的数之前让设计人确认。
 * 没有这个值的是以前建的看板：超管和能搭建这个应用的人汇总按全部数据，其他人按自己的数据权限（RT4-1 后改）。
 * 「按全部数据」时，没有来源表单全部数据权限、也不能搭建这个应用的人只看不带条件的总合计，不分组、不能筛选；
 * 带固定条件的图表、数据流来源的图表、最大最小值不给他们看（RT4-7）。
 */
import { ElMessageBox } from 'element-plus';
import type { DashboardSchema, GlobalSettings } from '../types/schema';
import { aggregationLabel } from './aggregation';

export type DashboardDataScope = NonNullable<GlobalSettings['dataScope']>;

export function dashboardDataScope(
  settings: Partial<GlobalSettings> | null | undefined,
): DashboardDataScope {
  return settings?.dataScope === 'viewer' ? 'viewer' : 'all';
}

/** 给查看人看的一句话。 */
export function dataScopeNote(settings: Partial<GlobalSettings> | null | undefined): string {
  if (!settings?.dataScope) {
    return '这个看板没有设置过统计范围：能搭建这个应用的人看到全部数据的统计，其他人按自己的数据权限统计';
  }
  return dashboardDataScope(settings) === 'viewer'
    ? '按你的数据权限统计'
    : '图表和指标按全部数据统计：没有来源表单全部数据权限的人只看总合计，不分组、不能筛选；明细表和筛选选项只显示你有权查看的数据';
}

/**
 * 「按全部数据」时，看得到这个看板的人都会看到的数：不带条件的总合计。每个图表一行。
 * 带固定条件的、数据流来源的、有最大最小值的图表，没有全部数据权限的人看不到，不列。
 */
export function publicFigures(schema: DashboardSchema): string[] {
  return schema.widgets.flatMap((widget) => {
    if (['table', 'filter', 'text', 'clock', 'image'].includes(widget.widgetType)) return [];
    if (widget.dataSource?.sourceType === 'data_factory') return [];
    const binding = widget.dataBinding;
    if (binding?.filters?.length) return [];
    const items = [
      ...(binding?.metrics ?? []),
      ...(binding?.currentValueField ?? []),
      ...(binding?.targetValueField ?? []),
    ];
    if (!items.length || items.some((item) => ['min', 'max'].includes(item.aggregation))) return [];
    const metrics = items.map(
      (item) => `${item.alias || item.fieldName}（${aggregationLabel(item.aggregation)}）`,
    );
    return [`${widget.title || '未命名组件'}：${[...new Set(metrics)].join('、')}的总合计`];
  });
}

/** 列出会公开的数，让人确认。没有图表就不用问。取消返回 false。 */
export async function confirmPublicFigures(
  schema: DashboardSchema,
  action: '发布' | '选择',
): Promise<boolean> {
  const figures = publicFigures(schema);
  if (!figures.length) return true;
  const shown = figures.slice(0, 12);
  if (figures.length > shown.length) shown.push(`等 ${figures.length} 个图表`);
  const message = [
    '图表会按全部数据统计。能看到这个看板的人，不管自己的数据权限，都会看到下面这些数：',
    ...shown.map((item) => `· ${item}`),
    '没有来源表单全部数据权限的人只能看不带条件的总合计：不分组、不能筛选；带固定条件的图表、数据流来源的图表、最大值最小值、记录少于 5 条的都不显示。要让他们分组、筛选着看，请改用「按查看人的数据权限」。',
  ].join('\n');
  try {
    await ElMessageBox.confirm(message, '确认公开这些数', {
      type: 'warning',
      confirmButtonText: action === '发布' ? '确认发布' : '按全部数据',
      cancelButtonText: '取消',
      customStyle: { whiteSpace: 'pre-line', maxWidth: '560px', width: '92vw' },
    });
    return true;
  } catch {
    return false;
  }
}
