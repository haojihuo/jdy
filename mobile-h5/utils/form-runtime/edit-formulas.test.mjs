// 编辑已有数据时的公式重算：打开不改不动，改了谁才重算用到它的公式。走页面用的同一个 useRuntimeDefaults。
// 跑法同 form-data.test.mjs：先用 esbuild 打包，再 node --test。
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { nextTick, reactive, ref } from 'vue'
import * as form from '../../pages/runtime/form/runtime-form.js'
import { useRuntimeDefaults } from '../../pages/runtime/form/use-runtime-defaults.js'
import { applyApprovalFieldPermissions } from '../approval/detail-form.js'

const field = (id, label, type, extra = {}) => ({ id, code: `c_${id}`, label, type, visible: true, specialSettings: {}, ...extra })
const build = (schema) => form.buildRuntimeFieldTree(schema.map((item, i) => ({ order: i + 1, ...item })))
const live = (text) => ({ specialSettings: { precision: 2, formulaMode: 'auto', formulaText: text } })
const byDesigner = (text) => ({ specialSettings: { precision: 2, defaultMode: 'formula', defaultFormulaText: text, formulaText: '' } })
const STYLES = { 旧式: live, 设计器: byDesigner }
const sub = { parentId: 's' }

/** 明细（件数 × 单价 × 折扣 = 小计，含税 = 小计 × 1.13）→ 合计 → 总额（加运费）→ 半价 */
const order = (fx) => [
	field('m', '备注', 'input_text'),
	field('s', '明细', 'subform', { specialSettings: { defaultRows: 1 } }),
	field('q', '件数', 'number', sub),
	field('p', '单价', 'number', sub),
	field('d', '折扣', 'number', { ...sub, specialSettings: { numberFormat: 'percent' } }),
	field('a', '小计', 'number', { ...sub, ...fx('ROUND([件数]*[单价]*[折扣],2)') }),
	field('b', '含税', 'number', { ...sub, ...fx('ROUND([小计]*1.13,2)') }),
	field('sum', '合计', 'number', fx('SUM([小计])')),
	field('f', '运费', 'number'),
	field('all', '总额', 'number', fx('[合计]+[运费]')),
	field('h', '半价', 'number', fx('ROUND([总额]/2,2)'))
]
const ROW = { c_q: 2, c_p: 10, c_d: 1, c_a: 20, c_b: 22.6 }
const RECORD = { c_m: '', c_sum: 20, c_f: 5, c_all: 25, c_h: 12.5, s: [ROW] }

const quietly = (fn) => {
	const warn = console.warn
	console.warn = () => {}
	try { return fn() } finally { console.warn = warn }
}
const settle = async (ms = 0) => {
	await nextTick()
	await nextTick()
	if (ms) await new Promise((done) => setTimeout(done, ms))
	await nextTick()
}

/** 和填写页、审批页一样的打开顺序；permission 有值时按审批人打开 */
async function open(schema, record, { mode = 'edit', permission, payloadMode = permission ? 'approval' : 'edit' } = {}) {
	let tree = build(schema)
	if (permission) tree = applyApprovalFieldPermissions(tree, permission)
	const data = reactive({})
	form.resetFormModel(tree, data, undefined, mode)
	const defaults = quietly(() => useRuntimeDefaults({ runtimeFields: ref(tree), formData: data, mode: ref(mode), editable: ref(true), payloadMode: ref(payloadMode) }))
	if (mode === 'edit') form.applyRecordToModel(tree, structuredClone(record), data, { fillEmptySubform: true })
	defaults.rememberLoadedRecord?.()
	form.pruneHiddenRelationValues(tree, data, mode)
	await defaults.initRuntimeDefaults()
	await settle()
	const subform = tree.find((item) => item.type === 'subform')
	const submitMode = permission ? payloadMode : mode
	return {
		tree,
		data,
		addRow(values) {
			data.s = [...data.s, form.createNewSubformRow(subform)]
			Object.assign(data.s[data.s.length - 1], values)
		},
		removeRow(index) { data.s = data.s.filter((_, i) => i !== index) },
		totals: () => [data.sum, data.all, data.h],
		payload: () => form.buildSubmitPayload(tree, data, undefined, { mode: submitMode })
	}
}

for (const [name, fx] of Object.entries(STYLES)) {
	test(`${name}公式：编辑改件数，小计、合计、总额、半价跟着变，提交的也是新值`, async () => {
		const page = await open(order(fx), RECORD)
		page.data.s[0].q = 5
		await settle()
		assert.deepEqual([page.data.s[0].a, page.data.s[0].b, ...page.totals()], [50, 56.5, 50, 55, 27.5])
		const { root_values, subform_values } = page.payload()
		assert.deepEqual([root_values.c_sum, root_values.c_all, root_values.c_h], [50, 55, 27.5])
		assert.deepEqual(subform_values.s, [{ c_q: 5, c_p: 10, c_d: 1, c_a: 50, c_b: 56.5 }])
	})
	test(`${name}公式：老数据和公式对不上，打开不动，改无关字段也不动`, async () => {
		const old = { ...RECORD, c_sum: 999, c_all: 888, c_h: null, s: [{ ...ROW, c_a: 77, c_b: '' }] }
		const page = await open(order(fx), old)
		await settle(260)
		const before = page.payload()
		assert.deepEqual([before.root_values.c_sum, before.root_values.c_all], [999, 888])
		assert.equal(page.data.h, '')
		page.data.m = '只改备注'
		await settle(260)
		assert.deepEqual([page.data.s[0].a, page.data.s[0].b, ...page.totals()], [77, '', 999, 888, ''])
	})
	test(`${name}公式：只重算用到改动值的那些，别的行和上游旧值不动`, async () => {
		const old = { ...RECORD, c_sum: 999, c_all: 888, s: [{ ...ROW, c_a: 77 }, { ...ROW }] }
		const page = await open(order(fx), old)
		page.data.f = 6
		await settle()
		assert.deepEqual([page.data.s[0].a, ...page.totals()], [77, 999, 1005, 502.5])
		page.data.s[1].q = 3
		await settle()
		assert.deepEqual([page.data.s[0].a, page.data.s[1].a, ...page.totals()], [77, 30, 107, 113, 56.5])
	})
	test(`${name}公式：改了又改回原样，公式回到库里的值`, async () => {
		const page = await open(order(fx), { ...RECORD, c_sum: 999, c_all: 888, s: [{ ...ROW, c_a: 77 }] })
		page.data.s[0].q = '5'
		await settle()
		assert.equal(page.data.s[0].a, 50)
		page.data.s[0].q = '2.0'
		await settle()
		assert.deepEqual([page.data.s[0].a, ...page.totals()], [77, 999, 888, 12.5])
	})
	test(`${name}公式：加行、删行后合计重算；加一行空行不影响合计`, async () => {
		const page = await open(order(fx), { ...RECORD, c_sum: 50, c_all: 55, c_h: 27.5, s: [ROW, { ...ROW, c_q: 3, c_a: 30 }] })
		page.addRow({})
		await settle()
		assert.deepEqual(page.totals(), [50, 55, 27.5])
		Object.assign(page.data.s[2], { q: 1, p: 7, d: 1 })
		await settle()
		assert.deepEqual([page.data.s[2].a, page.data.s[2].b, ...page.totals()], [7, 7.91, 57, 62, 31])
		page.removeRow(1)
		await settle()
		assert.deepEqual([page.data.s[0].a, page.data.s[1].a, ...page.totals()], [20, 7, 27, 32, 16])
	})
	test(`${name}公式：百分比和逢五进位与新建时算的一样`, async () => {
		const values = { q: 3, p: 9.99, d: 0.335 }
		const edit = await open(order(fx), RECORD)
		Object.assign(edit.data.s[0], values)
		await settle()
		const create = await open(order(fx), null, { mode: 'create' })
		Object.assign(create.data.s[0], values)
		create.data.f = 5
		await settle(700)
		assert.equal(edit.data.s[0].a, 10.04)
		assert.deepEqual([edit.data.s[0].b, ...edit.totals()], [create.data.s[0].b, ...create.totals()])
	})
	test(`${name}公式：空草稿接着填，公式照常算`, async () => {
		const page = await open(order(fx), { s: [{ c_q: null, c_p: null, c_d: null, c_a: null, c_b: null }] })
		Object.assign(page.data.s[0], { q: 4, p: 10, d: 1 })
		page.data.f = 1
		await settle()
		assert.deepEqual([page.data.s[0].a, page.data.s[0].b, ...page.totals()], [40, 45.2, 40, 41, 20.5])
	})
	test(`${name}公式：审批人只授权件数，算给他看，但公式主表值不提交`, async () => {
		const page = await open(order(fx), RECORD, { permission: { editableIds: new Set(['q']) } })
		page.data.s[0].q = 5
		await settle()
		assert.deepEqual([page.data.s[0].a, ...page.totals()], [50, 50, 55, 27.5])
		assert.deepEqual(page.payload().root_values, {})
	})
	test(`${name}公式：审批人授权了公式，改件数后一起提交`, async () => {
		const page = await open(order(fx), RECORD, { permission: { editableIds: new Set(['q', 'a', 'b', 'sum', 'all', 'h']) } })
		page.data.s[0].q = 5
		await settle()
		const { root_values, subform_values } = page.payload()
		assert.deepEqual(root_values, { c_sum: 50, c_all: 55, c_h: 27.5 })
		assert.equal(subform_values.s[0].c_a, 50)
	})
	test(`${name}公式：用到对本人隐藏的字段就不重算`, async () => {
		const page = await open(order(fx), { ...RECORD, s: [{ c_q: 2, c_d: 1, c_a: 20, c_b: 22.6 }] }, { permission: { hiddenIds: new Set(['p']), editableIds: new Set(['q', 'a', 'sum', 'all', 'h']) } })
		page.data.s[0].q = 5
		await settle(260)
		assert.deepEqual([page.data.s[0].a, ...page.totals()], [20, 20, 25, 12.5])
	})
	test(`${name}公式：退回后发起人改，公式一起提交`, async () => {
		const page = await open(order(fx), RECORD, { permission: { editAll: true }, payloadMode: 'edit' })
		page.data.s[0].p = 11
		await settle()
		const { root_values } = page.payload()
		assert.deepEqual([root_values.c_sum, root_values.c_all], [22, 27])
	})
}

test('编辑：运费空着，打开不会把总额清空', async () => {
	const page = await open(order(live), { ...RECORD, c_f: null, c_all: 20, c_h: 10 })
	await settle(260)
	assert.deepEqual(page.totals(), [20, 20, 10])
})

test('编辑：设计器设为只读的默认值公式也重算，并随提交带上（服务端放行）', async () => {
	const schema = order(byDesigner).map((item) => (item.id === 'sum' ? { ...item, readonly: true } : item))
	const page = await open(schema, RECORD)
	page.data.s[0].q = 5
	await settle()
	assert.equal(page.data.s[0].a, 50)
	assert.equal(page.totals()[0], 50)
	assert.equal(page.payload().root_values.c_sum, 50)
})

test('编辑：设计器设为不可见的字段参与计算，用库里的值', async () => {
	const schema = [
		field('x', '售价', 'number'),
		field('y', '成本', 'number', { visible: false }),
		field('z', '手续费', 'number', { visible: false, ...byDesigner('[售价]*0.1') }),
		field('r', '利润', 'number', byDesigner('[售价]-[成本]-[手续费]'))
	]
	const page = await open(schema, { c_x: 100, c_y: 60, c_z: 10, c_r: 30 })
	assert.equal(page.data.r, 30)
	page.data.x = 200
	await settle(260)
	assert.equal(page.data.r, 120)
	assert.deepEqual(page.payload().root_values, { c_x: 200, c_r: 120 })
})

test('编辑：公式字段隐藏后再显示，值还在；隐藏期间改的也算进去', async () => {
	const radio = { specialSettings: { options: ['是', '否'].map((value) => ({ label: value, value })) } }
	const schema = [
		field('k', '开票', 'radio', radio),
		field('x', '金额', 'number'),
		field('t', '税额', 'number', { ...byDesigner('[金额]*0.1'), relationConfig: { enabled: true, sourceFieldId: 'k', value: '是' } })
	]
	const page = await open(schema, { c_k: '是', c_x: 100, c_t: 7 })
	const switchTo = async (value) => {
		page.data.k = value
		form.pruneHiddenRelationValues(page.tree, page.data, 'edit')
		await settle(260)
	}
	await switchTo('否')
	assert.equal('t' in page.data, false)
	await switchTo('是')
	assert.equal(page.data.t, 7)
	await switchTo('否')
	page.data.x = 300
	await settle()
	assert.equal('t' in page.data, false)
	await switchTo('是')
	assert.equal(page.data.t, 30)
})

test('编辑：本人手改了默认值公式的结果，别处改动不覆盖；改了它用到的值才重算', async () => {
	const schema = [field('x', '甲', 'number'), field('m', '备注', 'input_text'), field('r', '结果', 'number', byDesigner('[甲]*2'))]
	const page = await open(schema, { c_x: 1, c_r: 2 })
	page.data.r = 9
	await settle()
	page.data.m = '说明'
	await settle()
	assert.equal(page.data.r, 9)
	page.data.x = 5
	await settle()
	assert.equal(page.data.r, 10)
})

test('编辑：循环引用的公式不算，不会卡住', async () => {
	const schema = [field('x', '甲', 'number'), field('a', '乙', 'number', byDesigner('[丙]+[甲]')), field('b', '丙', 'number', byDesigner('[乙]+1'))]
	const page = await open(schema, { c_x: 1, c_a: 3, c_b: 4 })
	page.data.x = 5
	await settle(260)
	assert.deepEqual([page.data.a, page.data.b], [3, 4])
})

test('编辑：子表行用到主表字段，主表改了每一行都重算；标签页里的合计也跟着变', async () => {
	const schema = [
		field('rate', '税率', 'number'),
		field('s', '明细', 'subform'),
		field('x', '金额', 'number', sub),
		field('t', '税额', 'number', { ...sub, ...byDesigner('ROUND([金额]*[税率],2)') }),
		field('tabs', '汇总', 'tabs', { specialSettings: { tabs: [{ id: 'one', label: '一' }] } }),
		field('sum', '税额合计', 'number', { parentId: 'tabs', tabId: 'one', ...byDesigner('SUM([明细-税额])') })
	]
	const page = await open(schema, { c_rate: 0.1, c_sum: 30, s: [{ c_x: 100, c_t: 10 }, { c_x: 200, c_t: 20 }] })
	page.data.rate = 0.2
	await settle()
	assert.deepEqual([page.data.s[0].t, page.data.s[1].t, page.data.sum], [20, 40, 60])
})
