// 跑法：node --test utils/ai/precheck-marks.test.mjs
import assert from 'node:assert/strict'
import { test } from 'node:test'
import * as M from './precheck-marks.js'

const cols = [
	{ key: 'grp', name: '采购', node_type: 'group', parent_key: null },
	{ key: 'frm_po', name: '采购订单', node_type: 'flow_form', parent_key: 'grp' },
	{ key: 'frm_in', name: '入库单', node_type: 'form', parent_key: 'grp' },
	{ key: 'pg', name: '看板', node_type: 'dashboard', parent_key: null }
]
const is = (level, locator, category = 'field', more = {}) => ({ level, category, code: 'x', message: `${level} 说明`, locator, ...more })
const view = {
	forms: { frm_po: { fieldSchema: [
		{ id: 'f2', code: 'b', label: '子项', parentId: 'f1', order: 1 },
		{ id: 'f1', code: 'a', label: '明细', parentId: null, order: 2 },
		{ id: 'f0', code: 'c', label: '编号', parentId: null, order: 1, required: true }
	] } },
	approval_flows: [{ column_key: 'frm_po', node_count: 2 }], print_templates: [], data_flows: [], pages: [{ column_key: 'pg' }]
}

test('分段口径和电脑端一致', () => {
	assert.equal(M.tabOf(is('warning', { stage: 'fields' })), 'form')
	assert.equal(M.tabOf(is('warning', { stage: 'relations' }, 'relation')), 'form')
	assert.equal(M.tabOf(is('error', { artifact_kind: 'approval_flow' }, 'approval')), 'flow')
	assert.equal(M.tabOf(is('error', { artifact_kind: 'print_template' })), 'print')
	assert.equal(M.tabOf(is('error', { artifact_kind: 'data_flow' })), 'data_flow')
	assert.equal(M.tabOf(is('warning', { artifact_kind: 'dashboard' })), 'page')
	assert.equal(M.tabOf(is('warning', null, 'print')), 'print')
	assert.equal(M.columnKeyOf(is('warning', { stage: 'fields', form: 'frm_in' })), 'frm_in')
	assert.equal(M.columnKeyOf(is('warning', { stage: 'outline', form: 'x' })), '')
})

test('错误在前、按目录顺序、整体问题排最前、计数对', () => {
	const m = M.buildPrecheckMarks([
		is('warning', { stage: 'fields', column_key: 'frm_in' }),
		is('error', { stage: 'fields', column_key: 'frm_in' }),
		is('error', { stage: 'fields', column_key: 'frm_po' }),
		is('error', { stage: 'outline' }),
		is('warning', { stage: 'fields', column_key: 'frm_gone' })
	], cols)
	assert.deepEqual(m.errors.map((i) => i.columnName), ['整体', '采购订单', '入库单'])
	assert.equal(m.warnings[0].gone, true)
	assert.equal(m.byColumn.frm_in.items[0].level, 'error')
	const inside = M.childMark('grp', cols, m.byColumn)
	assert.deepEqual([inside.errors, inside.warnings, inside.first.columnName], [2, 1, '采购订单'])
	assert.equal(M.childMark('frm_in', cols, m.byColumn).first, null)
	assert.equal(M.blockingSummary(m), '整体问题 1 处、「采购订单」1 处、「入库单」1 处')
	assert.equal(M.headline(m).main, '自检：3 处要改（改好才能发布）')
	assert.equal(M.headline(m, true).main, '自检：3 处要改（改好再发布，或有问题的先不建）')
})

test('只有建议时写明不影响发布；没问题就什么都没有', () => {
	const m = M.buildPrecheckMarks([is('warning', { stage: 'outline' })], cols)
	assert.match(M.headline(m).soft, /不影响发布，可以不改/)
	for (const bad of [undefined, null, {}, 'x', [null, 1]]) assert.equal(M.buildPrecheckMarks(bad, cols).total, 0)
	assert.equal(M.buildPrecheckMarks([is('error', null)], undefined).errors.length, 1)
})

test('字段摊平：子表字段跟在容器后面', () => {
	assert.deepEqual(M.flatFields(view.forms.frm_po).map((f) => [f.label, f.depth]), [['编号', 0], ['明细', 0], ['子项', 1]])
	assert.deepEqual(M.flatFields(undefined), [])
	assert.equal(M.flatFields({ fieldSchema: [{ label: '甲' }, { label: '乙' }] }).length, 2)
})

test('跳转：每种情况都有落点和说明', () => {
	const at = (locator, category) => M.locateIssue(M.buildPrecheckMarks([is('error', locator, category)], cols).errors[0], cols, view)
	assert.deepEqual([at({ stage: 'fields', column_key: 'frm_po', field_id: 'f2' })].map((x) => [x.index, x.tab, x.fieldId])[0], [1, 'form', 'f2'])
	assert.equal(at({ stage: 'fields', column_key: 'frm_po', field_code: 'c' }).fieldId, 'f0')
	assert.match(at({ stage: 'fields', column_key: 'frm_po', field_code: 'zz' }).note, /没有这个字段/)
	assert.match(at({ stage: 'fields', column_key: 'frm_po' }).note, /整张表单/)
	assert.match(at({ column_key: 'frm_po', artifact_kind: 'approval_flow' }).note, /流转.*请在电脑上改/)
	assert.equal(at({ stage: 'outline', column_key: 'pg' }).tab, 'page')
	assert.match(at({ stage: 'outline', column_key: 'grp' }).note, /分组/)
	assert.match(at({ stage: 'outline' }).note, /整套系统/)
	assert.match(at({ column_key: 'nope' }).note, /不在目录里/)
	assert.match(at(null).note, /请在电脑上改/)
})

test('没有成品但有问题的分段也要出现', () => {
	const m = M.buildPrecheckMarks([is('error', { column_key: 'frm_in', artifact_kind: 'print_template' })], cols)
	assert.deepEqual(M.columnTabs(cols[2], view, m.byColumn.frm_in).map((t) => [t.key, t.errors]), [['form', 0], ['print', 1]])
	assert.deepEqual(M.columnTabs(cols[1], view, undefined).map((t) => t.key), ['form', 'flow'])
	assert.deepEqual(M.columnTabs(cols[0], view, undefined), [])
})

test('话里的栏目标识换成名字', () => {
	const m = M.buildPrecheckMarks([is('error', null, 'field', { message: '从栏目 frm_po 取数，字段 qty_x 不在' })], cols)
	assert.equal(m.errors[0].message, '从栏目「采购订单」取数，字段 qty_x 不在')
})
