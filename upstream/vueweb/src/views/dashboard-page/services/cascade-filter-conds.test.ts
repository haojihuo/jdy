import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { DashboardFilterState } from '../utils/filter';
import { updateFilterRuntime } from '../utils/filter';
import type { DashboardWidget } from '../types/schema';
import { collectCascadeFilterConds } from './dashboard-query-engine';

function cascadeWidget(id: string, parentId: string, fieldId: string): DashboardWidget {
  return {
    widgetId: id,
    widgetType: 'filter',
    rendererKey: 'filter',
    title: id,
    position: { x: 0, y: 0, w: 4, h: 2 },
    style: {
      filterKind: 'dropdown',
      filterFieldType: 'text',
      filterLinkMode: parentId ? 'linked' : 'normal',
      linkedFilterWidgetId: parentId,
    },
    dataBinding: {
      dimensions: [{ fieldId, fieldName: fieldId }],
      metrics: [],
      filters: [{ fieldId, operator: 'in' }],
      filterMatchMode: 'all',
    },
  };
}

test('中间级为空时仍收集有效的祖先条件', () => {
  const widgets = [
    cascadeWidget('class', '', 'classField'),
    cascadeWidget('name', 'class', 'nameField'),
    cascadeWidget('score', 'name', 'scoreField'),
  ];
  const state: DashboardFilterState = {};
  updateFilterRuntime(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  updateFilterRuntime(widgets, state, { widgetId: 'name', values: [], operator: 'in' });
  updateFilterRuntime(widgets, state, { widgetId: 'score', values: ['360'], operator: 'in' });
  assert.deepEqual(
    collectCascadeFilterConds({
      widget: widgets[2],
      widgets,
      runtime: state,
      datasetId: 'form:score',
    }).map((condition) => ({ fieldId: condition.fieldId, value: condition.value })),
    [{ fieldId: 'classField', value: ['1班'] }],
  );
});

test('直接上级有效时同时保留本级和祖先条件', () => {
  const widgets = [
    cascadeWidget('class', '', 'classField'),
    cascadeWidget('name', 'class', 'nameField'),
    cascadeWidget('score', 'name', 'scoreField'),
  ];
  const state: DashboardFilterState = {};
  updateFilterRuntime(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  updateFilterRuntime(widgets, state, {
    widgetId: 'name',
    values: ['唐僧'],
    operator: 'in',
  });
  assert.deepEqual(
    collectCascadeFilterConds({
      widget: widgets[2],
      widgets,
      runtime: state,
      datasetId: 'form:score',
    }).map((condition) => condition.fieldId),
    ['nameField', 'classField'],
  );
});

test('级联成环时祖先条件只收集一次', () => {
  const widgets = [
    cascadeWidget('class', 'name', 'classField'),
    cascadeWidget('name', 'class', 'nameField'),
    cascadeWidget('score', 'name', 'scoreField'),
  ];
  const state: DashboardFilterState = {};
  updateFilterRuntime(widgets, state, {
    widgetId: 'class',
    values: ['1班'],
    operator: 'in',
  });
  updateFilterRuntime(widgets, state, { widgetId: 'name', values: [], operator: 'in' });
  assert.deepEqual(
    collectCascadeFilterConds({
      widget: widgets[2],
      widgets,
      runtime: state,
      datasetId: 'form:score',
    }).map((condition) => condition.fieldId),
    ['classField'],
  );
});
