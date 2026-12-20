/**
 * 筛选下拉选项：表单走服务端 field-distinct(filters)；
 * 数据工厂复用同一入口（网关转现有 field-distinct，不在前端用缓存行推导）。
 */
import type { DashboardWidget } from '../types/schema';
import type { DashboardFilterState } from '../utils/filter';
import { parseDashboardDatasetRef } from './dashboard-datasets';
import {
  collectCascadeFilterConds,
  effectiveWidgetDatasetId,
  findMappedFilterField,
  isLinkableDashboardWidget,
  listDashboardDistinctValues,
  readFilterSourceField,
} from './dashboard-query-engine';
import { loadDashboardFieldDistinctPage } from './dashboard-runtime-query';

export interface DashboardFilterOptionPage {
  values: string[];
  hasMore: boolean;
}

const FILTER_OPTION_PAGE_SIZE = 100;

export async function loadDashboardFilterOptionValues(
  input: Parameters<typeof loadDashboardFilterOptionPage>[0],
): Promise<string[]> {
  const page = await loadDashboardFilterOptionPage(input);
  return page.values;
}

export async function loadDashboardFilterOptionPage(input: {
  widget: DashboardWidget;
  widgets: DashboardWidget[];
  runtime: DashboardFilterState;
  resolveDatasetId: (sourceId: string) => string;
  systemAppId: number;
  dashboardColumnId: number;
  mode: 'design' | 'published';
  page?: number;
  keyword?: string;
}): Promise<DashboardFilterOptionPage> {
  const ids = input.widget.style?.targetWidgetIds;
  if (!Array.isArray(ids) || ids.length === 0) return { values: [], hasMore: false };
  const page = Math.max(1, Math.trunc(input.page ?? 1));
  const keyword = (input.keyword ?? '').trim();
  const targets = input.widgets.filter(
    (widget) => ids.includes(widget.widgetId) && isLinkableDashboardWidget(widget),
  );
  const seenSources = new Set<string>();
  const jobs = targets.flatMap((target) => {
    const sourceId = effectiveWidgetDatasetId(target);
    const datasetId = input.resolveDatasetId(sourceId) || sourceId;
    const sourceField = readFilterSourceField(input.widget);
    const field = findMappedFilterField(sourceField, datasetId);
    const fieldId = field?.fieldId || sourceField?.fieldId;
    const filters = fieldId
      ? collectCascadeFilterConds({
          widget: input.widget,
          widgets: input.widgets,
          runtime: input.runtime,
          datasetId,
        })
      : [];
    const sourceKey = JSON.stringify([sourceId, fieldId, filters]);
    if (!fieldId || seenSources.has(sourceKey)) return [];
    seenSources.add(sourceKey);
    return [
      {
        sourceId,
        datasetId,
        fieldId,
        filters,
        remote: Boolean(
          parseDashboardDatasetRef(sourceId) &&
            input.systemAppId > 0 &&
            input.dashboardColumnId > 0,
        ),
      },
    ];
  });
  const batches = await Promise.all(
    jobs.map(async (job) => {
      const { sourceId, datasetId, fieldId, filters, remote } = job;
      if (remote) {
        const result = await loadDashboardFieldDistinctPage({
          systemAppId: input.systemAppId,
          dashboardColumnId: input.dashboardColumnId,
          datasetId: sourceId,
          fieldId,
          filters,
          mode: input.mode,
          page,
          keyword,
          perPage: FILTER_OPTION_PAGE_SIZE,
        });
        return { values: result.values, hasMore: result.hasMore };
      }
      const values = listDashboardDistinctValues(datasetId, fieldId, filters).filter((value) =>
        keywordTokens(keyword).every((token) => value.toLowerCase().includes(token)),
      );
      values.sort((left, right) => left.localeCompare(right, 'zh-Hans-CN'));
      const start = (page - 1) * FILTER_OPTION_PAGE_SIZE;
      return {
        values: values.slice(start, start + FILTER_OPTION_PAGE_SIZE),
        hasMore: start + FILTER_OPTION_PAGE_SIZE < values.length,
      };
    }),
  );
  const options = new Set<string>();
  batches.forEach((batch) => batch.values.forEach((value) => options.add(value)));
  return {
    values: [...options].sort((left, right) => left.localeCompare(right, 'zh-Hans-CN')),
    hasMore: batches.some((batch) => batch.hasMore),
  };
}

function keywordTokens(keyword: string): string[] {
  return keyword.trim().toLowerCase().split(/\s+/).filter(Boolean);
}
