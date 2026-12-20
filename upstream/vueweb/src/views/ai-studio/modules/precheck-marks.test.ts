import assert from 'node:assert/strict';
import { test } from 'node:test';
import { blockingSummary, buildPrecheckMarks, columnKeyOf, tabMarks, tabOf } from './precheck-marks';

const cols = [
  { key: 'grp', name: '采购', node_type: 'group', parent_key: null },
  { key: 'frm_po', name: '采购订单', node_type: 'flow_form', parent_key: 'grp' },
  { key: 'frm_in', name: '入库单', node_type: 'form', parent_key: 'grp' },
] as any[];

const issue = (level: 'error' | 'warning', locator: Record<string, unknown> | null, category = 'field') =>
  ({ level, category, code: 'x', message: `${level}-${JSON.stringify(locator)}`, locator }) as any;

test('按 locator 选页签：字段/关联→表单字段，流转/打印/数据工厂/仪表盘各归各', () => {
  assert.equal(tabOf(issue('warning', { stage: 'fields', column_key: 'frm_po' })), 'form');
  assert.equal(tabOf(issue('warning', { stage: 'relations', column_key: 'frm_po' }, 'relation')), 'form');
  assert.equal(tabOf(issue('error', { stage: 'artifacts', column_key: 'frm_po', artifact_kind: 'approval_flow' }, 'approval')), 'flow');
  assert.equal(tabOf(issue('error', { stage: 'artifacts', column_key: 'frm_po', artifact_kind: 'print_template' }, 'print')), 'print');
  assert.equal(tabOf(issue('error', { stage: 'artifacts', column_key: 'frm_po', artifact_kind: 'data_flow' }, 'data_flow')), 'data_flow');
  assert.equal(tabOf(issue('warning', { stage: 'artifacts', artifact_kind: 'dashboard' })), 'page');
  // 没 locator 按分类兜底
  assert.equal(tabOf(issue('warning', null, 'print')), 'print');
});

test('老完整度缺项用 form 当栏目键；整体问题没有栏目', () => {
  assert.equal(columnKeyOf(issue('warning', { stage: 'fields', form: 'frm_in', code: 'qty' })), 'frm_in');
  assert.equal(columnKeyOf(issue('warning', { stage: 'outline', form: 'frm_missing' })), '');
  assert.equal(columnKeyOf(issue('warning', { stage: 'outline' })), '');
});

test('按栏目归类、计数，找不到的栏目归整体，错误排前', () => {
  const marks = buildPrecheckMarks(
    [
      issue('warning', { stage: 'fields', column_key: 'frm_po', field_id: 'fld_1' }),
      issue('error', { stage: 'artifacts', column_key: 'frm_po', artifact_kind: 'approval_flow' }, 'approval'),
      issue('warning', { stage: 'outline' }, 'outline'),
      issue('warning', { stage: 'fields', column_key: 'frm_gone' }),
      issue('error', { stage: 'fields', column_key: 'frm_in' }),
    ],
    cols,
  );
  assert.equal(marks.errors, 2);
  assert.equal(marks.warnings, 3);
  assert.equal(marks.byColumn.frm_po.errors, 1);
  assert.equal(marks.byColumn.frm_po.warnings, 1);
  assert.equal(marks.byColumn.frm_po.issues[0].level, 'error');
  assert.equal(marks.global.length, 2);
  assert.deepEqual(tabMarks(marks.byColumn.frm_po), { form: 'warning', flow: 'error' });
  assert.equal(tabMarks(undefined).form, undefined);
  assert.equal(
    blockingSummary(marks, { frm_po: '采购订单', frm_in: '入库单' }),
    '「采购订单」1 处（流转）、「入库单」1 处（表单字段）',
  );
});

test('没有自检结果时全是 0', () => {
  const marks = buildPrecheckMarks(undefined, cols);
  assert.equal(marks.errors + marks.warnings, 0);
  assert.deepEqual(marks.byColumn, {});
  assert.equal(blockingSummary(marks, {}), '');
});
