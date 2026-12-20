// 表单数据测试：公式、百分比、附件、关联、审批授权、编辑空值、选择数据查询。
// 源码用了 '@/'，先打包再跑：
//   esbuild utils/form-runtime/form-data.test.mjs --bundle --platform=node --format=esm --alias:@=. --alias:vue=./cli/node_modules/vue/index.mjs --outfile=/tmp/t.mjs && node --test /tmp/t.mjs
import { test } from 'node:test'
import assert from 'node:assert/strict'
import * as form from '../../pages/runtime/form/runtime-form.js'
import * as detailForm from '../approval/detail-form.js'
import * as selectData from './select-data/select-data-runtime-utils.js'
import { buildSelectDataServerQuery } from './generated/pc-select-data-query.js'
import * as formulas from './formula/runtime-formulas.js'

const field = (id, label, type, extra = {}) => ({ id, code: `c_${id}`, label, type, visible: true, specialSettings: {}, ...extra })
const options = (...values) => ({ options: values.map((value) => ({ label: value, value })) })
const shownWhen = (sourceFieldId, value) => ({ relationConfig: { enabled: true, sourceFieldId, value } })
const build = (schema) => form.buildRuntimeFieldTree(schema.map((item, i) => ({ order: i + 1, ...item })))

function create(schema, values = {}) {
	const tree = build(schema)
	const data = {}
	form.resetFormModel(tree, data)
	Object.assign(data, values)
	return { tree, data }
}
function load(schema, record, options) {
	const tree = build(schema)
	const data = {}
	form.resetFormModel(tree, data, undefined, 'edit')
	form.applyRecordToModel(tree, record, data, options)
	return { tree, data }
}
const compute = (schema, values) => {
	const { tree, data } = create(schema, values)
	return { ...data, ...formulas.computeFormulaUpdates(tree, data) }
}
const calc = (formulaText, values = {}, type = 'number') =>
	compute([field('a', '甲', 'number'), field('b', '乙', 'number'), field('r', '结果', type, { specialSettings: { formulaText } })], values).r

// —— 1. 公式不保存
test('新增：公式和配了默认值的只读字段要提交，普通只读字段不提交', () => {
	const { tree, data } = create([
		field('a', '数量', 'number'),
		field('t', '合计', 'number', { specialSettings: { formulaText: '{数量}*2' } }),
		field('d', '来源', 'input_text', { readonly: true, specialSettings: { defaultMode: 'custom', defaultValue: '手机' } }),
		field('n', '备注', 'input_text', { readonly: true })
	], { a: 3, t: 6 })
	assert.deepEqual(form.buildSubmitPayload(tree, data).root_values, { c_a: 3, c_t: 6, c_d: '手机' })
})
test('编辑：公式照样提交，其余只读字段保持库里原值', () => {
	const { tree, data } = load([
		field('a', '数量', 'number'),
		field('t', '合计', 'number', { specialSettings: { formulaText: '{数量}*2' } }),
		field('d', '来源', 'input_text', { readonly: true, specialSettings: { defaultMode: 'custom', defaultValue: '手机' } })
	], { c_a: 3, c_t: 6 })
	assert.deepEqual(form.buildSubmitPayload(tree, data, undefined, { mode: 'edit' }).root_values, { c_a: 3, c_t: 6 })
})

// —— 2. 附件没传完
test('附件还在上传时拦住提交，不是必填也拦，子表里也拦', () => {
	const uploading = [{ name: 'a.pdf', uid: 'u1', status: 'uploading' }]
	const root = create([field('f', '合同', 'attachment')], { f: uploading })
	assert.match(form.validateFormModel(root.tree, root.data).message, /合同.*上传中/)
	const sub = create([field('s', '明细', 'subform'), field('f', '照片', 'image_upload', { parentId: 's' })], { s: [{ f: uploading }] })
	assert.match(form.validateFormModel(sub.tree, sub.data).message, /明细.*第 1 行.*照片.*上传中/)
	root.data.f = [{ name: 'a.pdf', uid: 'u1', id: 9, url: '/a.pdf', status: 'success' }]
	assert.equal(form.validateFormModel(root.tree, root.data).ok, true)
})

// —— 3. 隐藏必填挡提交
const hiddenTabs = [
	field('k', '类型', 'radio', { specialSettings: options('个人', '公司') }),
	field('t', '个人资料', 'tabs', { specialSettings: { tabs: [{ id: 'x', label: '基本' }] }, ...shownWhen('k', '个人') }),
	field('n', '身份证', 'input_text', { parentId: 't', tabId: 'x', required: true })
]
test('标签页隐藏时，里面的必填不挡提交，值也清掉', () => {
	const { tree, data } = create(hiddenTabs, { k: '公司', n: '旧值' })
	form.pruneHiddenRelationValues(tree, data, 'create')
	assert.equal(data.n, undefined)
	assert.equal(form.validateFormModel(tree, data).ok, true)
	data.k = '个人'
	assert.equal(form.validateFormModel(tree, data).message, '请填写身份证')
})
test('子表隐藏时，列必填不挡提交', () => {
	const { tree, data } = create([
		field('k', '类型', 'radio', { specialSettings: options('有', '无') }),
		field('s', '明细', 'subform', { specialSettings: { defaultRows: 1 }, ...shownWhen('k', '有') }),
		field('n', '品名', 'input_text', { parentId: 's', required: true })
	], { k: '无' })
	assert.equal(form.validateFormModel(tree, data).ok, true)
})

// —— 4. 子表同行条件列
test('子表里的关联条件按当前行判断', () => {
	const tree = build([
		field('s', '明细', 'subform'),
		field('k', '类别', 'radio', { parentId: 's', specialSettings: options('甲', '乙') }),
		field('m', '型号', 'input_text', { parentId: 's', required: true, ...shownWhen('k', '甲') })
	])
	const data = { s: [{ k: '甲', m: '' }, { k: '乙', m: '旧' }] }
	const columns = tree[0].subformColumnFields
	const shown = (row) => form.getShellVisibleFields(columns, data, form.flattenRuntimeFields(tree), row).map((item) => item.id)
	assert.deepEqual(shown(data.s[0]), ['k', 'm'])
	assert.deepEqual(shown(data.s[1]), ['k'])
	assert.equal(form.validateFormModel(tree, data).message, '请填写型号')
	data.s[0].m = 'X1'
	assert.equal(form.validateFormModel(tree, data).ok, true)
	form.pruneHiddenRelationValues(tree, data, 'create')
	assert.deepEqual(form.buildSubmitPayload(tree, data).subform_values.s, [{ c_k: '甲', c_m: 'X1' }, { c_k: '乙', c_m: '' }])
})

// —— 5. 关联源字段被删
test('关联的单选被删、选项被删时照常显示', () => {
	const { tree, data } = create([
		field('a', '甲', 'input_text', { required: true, ...shownWhen('gone', '1') }),
		field('k', '类型', 'radio', { specialSettings: options('1') }),
		field('b', '乙', 'input_text', shownWhen('k', '已删选项'))
	], { a: 'x', b: 'y' })
	assert.deepEqual(form.getShellVisibleFields(tree, data).map((item) => item.id), ['a', 'k', 'b'])
	form.pruneHiddenRelationValues(tree, data, 'edit')
	assert.equal(data.a, 'x')
})

// —— 6. 百分比
const percent = (extra = {}) => field('p', '折扣', 'number', { specialSettings: { numberFormat: 'percent', ...extra } })
test('百分比来回换算不带误差，也不改存储值', () => {
	const f = build([percent()])[0]
	for (const [stored, shown] of [[0.29, '29'], [0.57, '57'], [0.07, '7'], [1.1, '110'], [0.12345, '12.345'], [-0.05, '-5']]) {
		assert.equal(String(form.formatNumberForDisplay(f, stored)), shown)
		assert.equal(form.parseNumberFromDisplay(f, shown), stored)
	}
})

// —— 7. 数字按钮
test('加减按钮可以减到负数，小数不出尾巴，百分比按 1% 加减', () => {
	const n = field('n', '温度', 'number')
	assert.equal(form.stepNumberValue(n, 0, -1), -1)
	assert.equal(form.stepNumberValue(n, '', -1), -1)
	assert.equal(form.stepNumberValue(n, 2.3, -1), 1.3)
	assert.equal(form.stepNumberValue(build([percent()])[0], 0.29, -1), 0.28)
	assert.equal(form.stepNumberValue(build([percent()])[0], 0, -1), -0.01)
})

// —— 9. 审批授权
const approvalSchema = [
	field('a', '金额', 'number', { readonly: true }),
	field('b', '备注', 'input_text'),
	field('s', '明细', 'subform'),
	field('x', '品名', 'input_text', { parentId: 's' }),
	field('y', '单价', 'number', { parentId: 's' })
]
const approvalRecord = { c_a: 1, c_b: '原备注', s: [{ c_x: '笔', c_y: 2 }] }
function approve(schema, record, permission) {
	const tree = detailForm.applyApprovalFieldPermissions(build(schema), permission)
	const data = {}
	form.resetFormModel(tree, data, undefined, 'edit')
	form.applyRecordToModel(tree, record, data)
	return { tree, data, payload: () => form.buildSubmitPayload(tree, data, undefined, { mode: 'approval' }) }
}
test('审批只授权子表里一列：改动能提交，不能增删行，别的字段不提交', () => {
	const { tree, data, payload } = approve(approvalSchema, approvalRecord, { editableIds: new Set(['y']) })
	const subform = tree.find((item) => item.id === 's')
	assert.equal(subform.readonly, false)
	assert.deepEqual(subform.subformColumnFields.map((item) => item.readonly), [true, false])
	assert.equal(subform.specialSettings.addable, false)
	assert.equal(subform.specialSettings.deletable, false)
	data.s[0].y = 5
	assert.deepEqual(payload(), { root_values: {}, subform_values: { s: [{ c_x: '笔', c_y: 5 }] } })
})
test('审批授权压过设计器的只读；没授权的子表整块不提交', () => {
	const { data, payload } = approve(approvalSchema, approvalRecord, { editableIds: new Set(['a']) })
	data.a = 8
	assert.deepEqual(payload(), { root_values: { c_a: 8 }, subform_values: {} })
})
test('审批节点隐藏的列不提交，也不改原来的字段树', () => {
	const source = build(approvalSchema)
	const tree = detailForm.applyApprovalFieldPermissions(source, { hiddenIds: new Set(['x']), editableIds: new Set(['s', 'y']) })
	const subform = tree.find((item) => item.id === 's')
	assert.deepEqual(subform.subformColumnFields.map((item) => item.id), ['y'])
	assert.equal(subform.specialSettings.addable, false)
	assert.equal(source.find((item) => item.id === 's').subformColumnFields.length, 2)
})

// —— 10. 审批中的公式
const totalSchema = [field('a', '数量', 'number'), field('b', '单价', 'number'), field('t', '合计', 'number', { specialSettings: { formulaText: '{数量}*{单价}' } })]
test('审批中改数量，合计跟着算；授权了合计才提交', () => {
	const only = approve(totalSchema, { c_a: 1, c_b: 5, c_t: 5 }, { editableIds: new Set(['a']) })
	only.data.a = 3
	const updates = formulas.computeFormulaUpdates(only.tree, only.data, { mode: 'edit' })
	assert.deepEqual(updates, { t: 15 })
	Object.assign(only.data, updates)
	assert.deepEqual(only.payload().root_values, { c_a: 3 })
	const both = approve(totalSchema, { c_a: 3, c_b: 5, c_t: 15 }, { editableIds: new Set(['a', 't']) })
	assert.deepEqual(both.payload().root_values, { c_a: 3, c_t: 15 })
})
test('公式引用了对本人隐藏的字段：不重算、不提交，保留库里的值', () => {
	for (const permission of [{ editableIds: new Set(['a', 't']) }, { editAll: true }]) {
		const { tree, data } = approve(totalSchema, { c_a: 3, c_t: 15 }, { hiddenIds: new Set(['b']), ...permission })
		assert.deepEqual(formulas.computeFormulaUpdates(tree, data, { mode: 'edit' }), {})
		assert.equal(data.t, 15)
		assert.deepEqual(form.buildSubmitPayload(tree, data, undefined, { mode: 'edit' }).root_values, { c_a: 3 })
	}
})

// —— 12. 公式两个等号、四舍五入（默认值公式）；实时公式
const byDefaultFormula = (defaultFormulaText, values, type = 'number') => {
	const { tree, data } = create([
		field('a', '甲', 'number'),
		field('m', '名', 'input_text'),
		field('r', '结果', type, { specialSettings: { defaultMode: 'formula', defaultFormulaText } })
	], values)
	formulas.applyDefaultFormulasToRuntimeTree(tree, data, { recalculate: true })
	return data.r
}
test('默认值公式：两个等号和一个等号结果一样', () => {
	for (const sign of ['==', '=']) {
		assert.equal(byDefaultFormula(`IF([名]${sign}"x","是","否")`, { m: 'x' }, 'input_text'), '是')
		assert.equal(byDefaultFormula(`IF([名]${sign}"x","是","否")`, { m: 'y' }, 'input_text'), '否')
	}
})
test('默认值公式：ROUND 逢五进位', () => {
	assert.equal(byDefaultFormula('ROUND([甲],2)', { a: 1.005 }), 1.01)
	assert.equal(byDefaultFormula('ROUND([甲],2)', { a: 2.675 }), 2.68)
	assert.equal(byDefaultFormula('ROUND([甲],0)', { a: 2.5 }), 3)
})
test('实时公式：四则运算和条件', () => {
	assert.equal(calc('{甲}*{乙}+1', { a: 2, b: 5 }), 11)
	assert.equal(calc('IF({甲}==2,10,20)', { a: 2 }), 10)
	assert.equal(calc('IF({甲}>{乙},"大","小")', { a: 2, b: 5 }, 'input_text'), '小')
})

// —— 8. 选择数据：过滤、搜索交给服务端
test('选择数据把过滤条件发给服务端；引用的字段还没填就不查', () => {
	const items = [{ field_id: 'nm', selectable: true, code: 'c_nm', label: '客户名', type: 'input_text', display_path: '客户名' }]
	const tree = build([field('a', '甲', 'input_text')])
	const { byId, byPath } = selectData.indexDisplayFieldItems(items)
	const settings = selectData.readSelectDataSpecialSettings({
		selectedDisplayFields: ['客户名'],
		filters: [{ sourceFieldId: 'nm', sourceDisplayPath: '客户名', operator: 'equals', valueType: 'form_field', targetFieldId: 'a' }]
	})
	const plan = (model) => buildSelectDataServerQuery({
		groups: selectData.buildPickerTableGroups(items, settings.selectedDisplayFields),
		filters: settings.filters,
		filterMatchMode: 'all',
		sortField: '客户名',
		sortOrder: 'desc',
		fieldById: byId,
		fieldByPath: byPath,
		currentFormModel: model,
		dialogFieldBySchemaId: selectData.buildDialogFieldBySchemaId(form.flattenRuntimeFields(tree))
	})
	assert.equal(plan({ a: '' }).kind, 'empty')
	const { kind, query } = plan({ a: '华为' })
	assert.equal(kind, 'query')
	assert.equal(query.filters.length, 1)
	assert.deepEqual(query.filters[0].value, ['华为'])
	assert.equal(query.filters[0].fieldId, 'c_nm')
	assert.deepEqual(query.field_ids, ['c_nm'])
	assert.deepEqual(query.keyword_field_ids, ['c_nm'])
	assert.equal(query.sort_field, 'c_nm')
	assert.equal(query.sort_order, 'desc')
})

// —— 13. 编辑时空值不填默认值
const defaultsSchema = [
	field('x', '标题', 'input_text', { specialSettings: { defaultValue: '默认标题' } }),
	field('n', '数量', 'number', { specialSettings: { defaultValue: 7 } }),
	field('s', '明细', 'subform', { specialSettings: { defaultRows: 1 } }),
	field('c', '品名', 'input_text', { parentId: 's', specialSettings: { defaultValue: '默认品名' } })
]
test('编辑时库里的空值保持空，新增时仍带默认值', () => {
	const edit = load(defaultsSchema, { c_x: '', c_n: null, s: [{ c_c: '' }] })
	assert.equal(edit.data.x, '')
	assert.equal(edit.data.n, '')
	assert.equal(edit.data.s[0].c, '')
	const fresh = create(defaultsSchema)
	assert.equal(fresh.data.x, '默认标题')
	assert.equal(fresh.data.n, 7)
	assert.equal(fresh.data.s[0].c, '默认品名')
})
test('编辑时默认值公式只算本次新增的子表行', () => {
	const schema = [
		field('s', '明细', 'subform', { specialSettings: { defaultRows: 0 } }),
		field('q', '数量', 'number', { parentId: 's' }),
		field('m', '金额', 'number', { parentId: 's', specialSettings: { defaultMode: 'formula', defaultFormulaText: '[数量]*2' } })
	]
	const { tree, data } = load(schema, { s: [{ c_q: 4, c_m: null }] })
	data.s.push(form.createNewSubformRow(tree[0]))
	data.s[1].q = 5
	formulas.applyDefaultFormulasToNewSubformRows(tree, data, { recalculate: true })
	assert.equal(data.s[0].m, '')
	assert.equal(data.s[1].m, 10)
})
