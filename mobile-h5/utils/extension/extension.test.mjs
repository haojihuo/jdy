// 手机端「识别并填写」：配置怎么读、对照卡怎么摆、写进表单对不对、各种失败怎么说。
// 跑法同 form-data.test.mjs：先用 esbuild 打包（@ 指到 mobile-h5），再 node --test。接口全是假的。
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { nextTick, reactive } from 'vue'
import * as form from '../../pages/runtime/form/runtime-form.js'
import { isNewSubformRow } from '../form-runtime/schema/subform-row-identity.js'
import { createExtensionHost, progressText } from './host.js'
import { errorText, reasonText } from './errors.js'
import { bindingsOf, toPcFields } from './fields.js'
import { buildRows, makeScene, splitDirect, tickedByDefault } from './rows.js'
import { buttonText, extNames, setExtNames } from './names.js'

const f = (id, label, type, extra = {}) => ({ id, code: `c_${id}`, label, type, visible: true, specialSettings: {}, ...extra })
const build = (schema) => form.buildRuntimeFieldTree(schema.map((x, i) => ({ order: i + 1, ...x })))
const modelOf = (tree) => {
	const m = reactive({})
	form.resetFormModel(tree, m, form.flattenRuntimeFields ? form.flattenRuntimeFields(tree) : tree, 'create')
	return m
}
const settle = () => new Promise((r) => setTimeout(r, 5))
const photo = (n, extra = {}) => ({ name: `${n}.jpg`, size: 10, uid: `u${n}`, id: n, url: `https://x.test/${n}.jpg`, status: 'success', ...extra })

const out = (paramKey, targetFieldId, mode = 'fill_empty', extra = {}) => ({ paramKey, targetFieldId, mode, ...extra })
const bind = (extra) => ({ id: 'b1', toolId: 7, toolVersion: null, trigger: 'button', confirm: 'preview', inputs: { image: { source: 'self' } }, outputs: [], ...extra })
const DEF = {
	inputs: [{ key: 'image', label: '照片', type: 'image', required: true }],
	outputs: [
		{ key: 'name', label: '企业名称', type: 'text' },
		{ key: 'code', label: '统一社会信用代码', type: 'text' },
		{ key: 'found', label: '成立日期', type: 'date' },
		{ key: 'scope', label: '经营范围', type: 'text' },
		{ key: 'level', label: '等级', type: 'enum', enum: ['高', '低'], judgement: true },
		{ key: 'cap', label: '注册资本', type: 'number' }
	]
}
const ext = { enabled: true, mobile: true, name: '扩展中心', item: '扩展' }
const TOOL = { available: true, reason: null, version: 3, tool: { name: '执照', category: 'recognize' }, definition: DEF, price: { points: 0.5, text: '每次约 0.5 点' } }

function license(binding = {}) {
	const tree = build([
		f('p', '营业执照', 'image_upload', { specialSettings: { aiBindings: [bind({ outputs: [out('name', 'n'), out('code', 'c'), out('found', 'd'), out('scope', 's'), out('level', 'l'), out('cap', 'm')], ...binding })] } }),
		f('n', '企业名称', 'input_text'), f('c', '信用代码', 'input_text'), f('d', '成立日期', 'date_time', { specialSettings: { format: 'YYYY-MM-DD' } }),
		f('s', '经营范围', 'textarea'), f('l', '等级', 'radio', { specialSettings: { options: [{ label: '高', value: 'h' }, { label: '低', value: 'w' }] } }), f('m', '注册资本', 'number')
	])
	const root = modelOf(tree)
	root.p = [photo(1)]
	return { tree, root, field: tree[0], ctx: { field: tree[0], record: root }, b: bindingsOf(tree[0])[0] }
}
const RESULT = {
	run_id: 9,
	outputs: { name: '示例机械有限公司', code: '91120000MA0000008M', found: '2020年03月18日', scope: '', level: '高', cap: '500' },
	checks: { name: { level: 'ok' }, code: { level: 'review', text: '校验没通过，可能有一位看错了' }, found: { level: 'unknown' }, scope: { level: 'missing' }, level: { level: 'unknown' }, cap: { level: 'ok' } },
	confidence: {}, warnings: []
}

function fakeApi(over = {}) {
	const calls = { resolve: 0, run: [], feedback: [] }
	return {
		calls,
		resolveExtension: async () => { calls.resolve += 1; return over.resolve ? over.resolve(calls.resolve) : { ext, item: TOOL } },
		runExtension: async (id, body, opt) => { calls.run.push({ id, body }); return over.run ? over.run(body, opt, calls.run.length) : RESULT },
		sendExtensionFeedback: async (id, body) => { calls.feedback.push({ id, body }) }
	}
}
/** 总开关开着的 */
function opened(options) {
	const host = createExtensionHost(options)
	host.setCenter(true)
	return host
}
function hostOf(x, api, extra = {}) {
	return opened({ fields: () => x.tree, root: () => x.root, scope: () => ({ systemId: '1', columnId: '2' }), api, retryMs: 1, ...extra })
}

test('没挂扩展：没有绑定，也不会去问后台', () => {
	assert.equal(bindingsOf({ specialSettings: {} }).length, 0)
	assert.equal(bindingsOf(null).length, 0)
	const [plain] = build([f('a', '名称', 'input_text')])
	assert.equal(bindingsOf(plain).length, 0)
})

test('没写 id 的老配置，每次读到的是同一个', () => {
	const field = { specialSettings: { aiBindings: [{ toolId: 1, outputs: [] }] } }
	assert.equal(bindingsOf(field)[0].id, bindingsOf(field)[0].id)
})

test('字段树：标签页和子表里的字段，电脑端规则都找得到', () => {
	const tree = build([
		f('t', '页', 'tabs', { specialSettings: { tabs: [{ id: 'a', label: '甲' }, { id: 'b', label: '乙' }] } }),
		f('x', '甲字段', 'input_text', { parentId: 't', tabId: 'a' }), f('y', '乙字段', 'input_text', { parentId: 't', tabId: 'b' }),
		f('s', '明细', 'subform'), f('q', '列', 'number', { parentId: 's' })
	])
	const pc = toPcFields(tree)
	assert.deepEqual(pc[0].children.map((c) => c.id).sort(), ['x', 'y'])
	assert.deepEqual(pc[1].children.map((c) => c.id), ['q'])
})

test('对照卡：四种结果各自的颜色、勾不勾', () => {
	const x = license()
	const rows = buildRows(makeScene({ ...x.ctx, root: x.root, fields: toPcFields(x.tree) }), x.b, DEF.outputs, RESULT)
	const by = Object.fromEntries(rows.map((r) => [r.key, r]))
	assert.deepEqual(rows.map((r) => [r.key, r.level, tickedByDefault(r)]), [['name', 'ok', true], ['code', 'review', false], ['found', 'unknown', true], ['scope', 'missing', false], ['level', 'unknown', false], ['cap', 'ok', true]])
	assert.equal(by.code.why, '校验没通过，可能有一位看错了')
	assert.equal(by.scope.fixed, true)
	assert.equal(by.level.why, '这一项要您来定')
})

test('对照卡：后台没给 checks 时按把握度，0.6 以下不勾', () => {
	const x = license()
	const r = { ...RESULT, checks: undefined, confidence: { name: 0.95, code: 0.59, found: 0.6, cap: null } }
	const rows = buildRows(makeScene({ ...x.ctx, root: x.root, fields: toPcFields(x.tree) }), x.b, DEF.outputs, r)
	assert.deepEqual(rows.map((q) => [q.key, q.level, tickedByDefault(q)]), [['name', 'clear', true], ['code', 'review', false], ['found', 'unknown', true], ['scope', 'missing', false], ['level', 'review', false], ['cap', 'review', false]])
})

test('点按钮：弹对照卡，只写勾了的，没勾的不动；改过的按改后的写；记录反馈', async () => {
	const x = license()
	const api = fakeApi()
	const host = hostOf(x, api)
	await host.load(x.b)
	await host.run(x.ctx, x.b, 'button')
	const entry = host.entryOf(x.ctx, x.b)
	assert.equal(entry.phase, 'ready')
	assert.equal(host.sheet.value.mode, 'rows')
	assert.equal(x.root.n, '')
	host.sheet.value.apply({ keys: ['name', 'code', 'cap'], edits: { code: '91120000MA0000000M' } })
	assert.deepEqual([x.root.n, x.root.c, x.root.m, x.root.d, x.root.l], ['示例机械有限公司', '91120000MA0000000M', 500, '', x.root.l])
	assert.ok(!x.root.l || !x.root.l.length)
	assert.equal(entry.phase, 'done')
	assert.equal(host.sheet.value, null)
	assert.deepEqual(api.calls.feedback[0], { id: 9, body: { accepted: true, applied_keys: ['name', 'code', 'cap'], edited_keys: ['code'], confirmed: true } })
	assert.equal(host.markOf(x.root, 'n'), 'auto')
	x.root.n = '改了'
	assert.equal(host.markOf(x.root, 'n'), 'changed')
	assert.equal(host.markOf(x.root, 'd'), '')
	const { body } = api.calls.run[0]
	assert.equal(body.version, 3)
	assert.equal(body.context.trigger, 'button')
	assert.equal(body.inputs.image[0].url, 'https://x.test/1.jpg')
})

test('写入方式：只填空不盖、覆盖会换、追加接在后面', async () => {
	const x = license({ outputs: [out('name', 'n'), out('code', 'c', 'overwrite'), out('scope', 's', 'append')] })
	Object.assign(x.root, { n: '原来的', c: '旧', s: '第一行' })
	const host = hostOf(x, fakeApi({ run: () => ({ ...RESULT, outputs: { name: '新', code: '新码', scope: '第二行' }, checks: { name: { level: 'ok' }, code: { level: 'ok' }, scope: { level: 'ok' } } }) }))
	await host.load(x.b)
	await host.run(x.ctx, x.b, 'button')
	const { rows } = host.sheet.value
	assert.deepEqual(rows.map((r) => tickedByDefault(r)), [false, true, true])
	assert.equal(rows[0].why, '已经有内容，不会覆盖')
	host.sheet.value.apply({ keys: ['name', 'code', 'scope'], edits: {} })
	assert.deepEqual([x.root.n, x.root.c, x.root.s], ['原来的', '新码', '第一行\n第二行'])
	assert.match(host.entryOf(x.ctx, x.b).text, /企业名称（已经有内容）没有填/)
})

test('等结果的时候人自己填了：以人填的为准', async () => {
	const x = license({ outputs: [out('name', 'n')] })
	const host = hostOf(x, fakeApi())
	await host.load(x.b)
	await host.run(x.ctx, x.b, 'button')
	x.root.n = '人填的'
	host.sheet.value.apply({ keys: ['name'], edits: {} })
	assert.equal(x.root.n, '人填的')
})

test('只读和公式字段不写；一个都写不了就不给按钮', async () => {
	const x = license({ outputs: [out('name', 'n')] })
	x.tree[1] = { ...x.tree[1], readonly: true }
	x.tree = [...x.tree]
	const host = hostOf(x, fakeApi())
	assert.equal(host.pointless(x.b), true)
	const y = license()
	assert.equal(hostOf(y, fakeApi()).pointless(y.b), false)
})

test('直接写入：有把握的直接写，有疑点和没认出的弹卡；有判断类的一项都不直接写', async () => {
	const x = license({ confirm: 'direct', outputs: [out('name', 'n'), out('code', 'c'), out('scope', 's')] })
	const api = fakeApi()
	const host = hostOf(x, api)
	await host.load(x.b)
	await host.run(x.ctx, x.b, 'auto')
	assert.deepEqual([x.root.n, x.root.c], ['示例机械有限公司', ''])
	assert.deepEqual(host.sheet.value.rows.map((r) => r.key), ['code', 'scope'])
	host.sheet.value.apply({ keys: ['code'], edits: {} })
	assert.equal(x.root.c, '91120000MA0000008M')
	assert.equal(api.calls.feedback.length, 1)
	const y = license({ confirm: 'direct' })
	const h2 = hostOf(y, fakeApi())
	await h2.load(y.b)
	await h2.run(y.ctx, y.b, 'auto')
	assert.equal(y.root.n, '')
	assert.equal(h2.sheet.value.rows.length, 6)
	assert.deepEqual(splitDirect([], { must_confirm: true }), { write: [], ask: [] })
})

test('自动识别时人正在打字：不弹卡，留着等人点', async () => {
	const x = license()
	const host = hostOf(x, fakeApi(), { typing: () => true })
	await host.load(x.b)
	await host.run(x.ctx, x.b, 'auto')
	const entry = host.entryOf(x.ctx, x.b)
	assert.equal(host.sheet.value, null)
	assert.equal(entry.phase, 'ready')
	host.openCard(entry)
	assert.equal(host.sheet.value.mode, 'rows')
	host.sheet.value.close()
	assert.equal(entry.phase, 'ready')
	host.photoChanged(x.ctx, x.b)
	assert.equal(entry.phase, 'idle')
})

function hazard(carry = true) {
	const tree = build([
		f('p', '现场照片', 'image_upload', { specialSettings: { aiBindings: [bind({ trigger: 'auto_on_upload', outputs: [out('hazards', 'h', 'append', carry ? { carrySelfTo: 'hp' } : {})] })] } }),
		f('h', '隐患明细', 'subform', { specialSettings: { defaultRows: 1 } }),
		f('hd', '隐患描述', 'input_text', { parentId: 'h' }), f('hs', '整改建议', 'textarea', { parentId: 'h' }), f('hp', '照片', 'image_upload', { parentId: 'h' })
	])
	const root = modelOf(tree)
	root.p = [photo(1)]
	return { tree, root, ctx: { field: tree[0], record: root }, b: bindingsOf(tree[0])[0] }
}
const HDEF = { inputs: DEF.inputs, outputs: [{ key: 'hazards', label: '隐患', type: 'table', judgement: true, item: [{ key: 'description', label: '隐患描述', type: 'text' }, { key: 'rectification', label: '整改建议', type: 'text' }] }] }
const HRES = { run_id: 5, must_confirm: true, judgement: { hazards: true }, confidence: { hazards: 0.9 }, outputs: { hazards: [{ description: '线路裸露', rectification: '包好' }, { description: '通道堵塞', rectification: '清开' }] } }

test('隐患识别：一条都不先勾；只加勾了的那条，带上照片，原来的行还在', async () => {
	const x = hazard()
	const api = fakeApi({ resolve: () => ({ ext, item: { ...TOOL, definition: HDEF } }), run: () => HRES })
	const host = hostOf(x, api)
	await host.load(x.b)
	x.root.h[0].hd = '人先填的'
	await host.run(x.ctx, x.b, 'auto')
	const [row] = host.sheet.value.rows
	assert.equal(row.table.rows.length, 2)
	assert.equal(tickedByDefault(row), false)
	assert.equal(row.currentText, '已有 1 行')
	host.sheet.value.apply({ keys: ['hazards'], edits: { hazards: [HRES.outputs.hazards[1]] } })
	assert.deepEqual(x.root.h.map((r) => r.hd), ['人先填的', '通道堵塞'])
	assert.equal(x.root.h[1].hp[0].url, 'https://x.test/1.jpg')
	assert.notEqual(x.root.h[1].hp, x.root.p)
	assert.equal(isNewSubformRow(x.root.h[1]), true)
	assert.match(host.entryOf(x.ctx, x.b).text, /^「隐患明细」加了 1 行/)
})

function inRow() {
	const tree = build([
		f('s', '证照明细', 'subform', { specialSettings: { defaultRows: 2 } }),
		f('sp', '照片', 'image_upload', { parentId: 's', specialSettings: { aiBindings: [bind({ outputs: [out('name', 'sn'), out('code', 'top')] })] } }),
		f('sn', '名称', 'input_text', { parentId: 's' }), f('top', '总编号', 'input_text')
	])
	const root = modelOf(tree)
	const field = tree[0].subformColumnFields[0]
	return { tree, root, field, b: bindingsOf(field)[0] }
}

test('子表里的照片：写回这一行，主表字段写主表，别的行不动', async () => {
	const x = inRow()
	x.root.s[1].sp = [photo(2)]
	const host = hostOf(x, fakeApi())
	const ctx = { field: x.field, record: x.root.s[1] }
	await host.load(x.b)
	await host.run(ctx, x.b, 'button')
	host.sheet.value.apply({ keys: ['name', 'code'], edits: {} })
	assert.deepEqual([x.root.s[0].sn, x.root.s[1].sn, x.root.top], ['', '示例机械有限公司', '91120000MA0000008M'])
	assert.equal(host.entryOf({ field: x.field, record: x.root.s[0] }, x.b).phase, 'idle')
})

test('等结果时这一行被删了：结果不要，不会填到别的行', async () => {
	const x = inRow()
	x.root.s[1].sp = [photo(2)]
	let go
	const host = hostOf(x, fakeApi({ run: () => new Promise((r) => { go = () => r(RESULT) }) }))
	await host.load(x.b)
	const running = host.run({ field: x.field, record: x.root.s[1] }, x.b, 'button')
	await settle()
	assert.equal(host.busy.value, true)
	x.root.s = [x.root.s[0]]
	go()
	await running
	assert.equal(host.sheet.value, null)
	assert.equal(host.busy.value, false)
	assert.equal(x.root.s[0].sn, '')
})

test('等结果时换了照片：旧结果不用，自动的按新照片再认一次', async () => {
	const x = license({ trigger: 'auto_on_upload' })
	const go = []
	const api = fakeApi({ run: () => new Promise((r) => go.push(() => r(RESULT))) })
	const host = hostOf(x, api)
	await host.load(x.b)
	const running = host.run(x.ctx, x.b, 'auto')
	await settle()
	x.root.p = [photo(2)]
	go[0]()
	await settle()
	assert.equal(host.sheet.value, null)
	assert.equal(api.calls.run[1].body.inputs.image[0].url, 'https://x.test/2.jpg')
	go[1]()
	await running
	assert.equal(host.sheet.value.mode, 'rows')
})

test('离开页面：结果回来也不写不弹', async () => {
	const x = license({ confirm: 'direct', outputs: [out('name', 'n')] })
	let go
	const host = hostOf(x, fakeApi({ run: () => new Promise((r) => { go = () => r(RESULT) }) }))
	await host.load(x.b)
	const running = host.run(x.ctx, x.b, 'button')
	await settle()
	host.reset()
	go()
	await running
	assert.equal(x.root.n, '')
	assert.equal(host.sheet.value, null)
})

test('连点两下只跑一次；还没上传完的照片不送', async () => {
	const x = license()
	const api = fakeApi()
	const host = hostOf(x, api)
	await host.load(x.b)
	await Promise.all([host.run(x.ctx, x.b, 'button'), host.run(x.ctx, x.b, 'button')])
	assert.equal(api.calls.run.length, 1)
	host.sheet.value.close()
	x.root.p = [photo(3, { status: 'uploading', url: undefined })]
	await host.run(x.ctx, x.b, 'button')
	assert.equal(api.calls.run.length, 1)
	assert.equal(host.entryOf(x.ctx, x.b).text, '请先填好：照片。')
})

test('重拍：传好才换，传失败旧照片还在，没选就不动', async () => {
	const x = license()
	const api = fakeApi()
	const host = hostOf(x, api)
	await host.load(x.b)
	await host.retake(x.ctx, x.b, async (field, start) => { start(); throw new Error('网络断了') })
	assert.equal(x.root.p[0].id, 1)
	assert.match(host.entryOf(x.ctx, x.b).text, /原来的照片还在/)
	await host.retake(x.ctx, x.b, async () => null)
	assert.equal(api.calls.run.length, 0)
	await host.retake(x.ctx, x.b, async (field, start) => { start(); return photo(8) })
	assert.deepEqual(x.root.p.map((p) => p.id), [8])
	assert.equal(api.calls.run.length, 1)
	assert.equal(host.sheet.value.mode, 'rows')
	x.root.p = [photo(1), photo(2)]
	assert.equal(host.canRetake(x.ctx), false)
})

test('后台没开手机开关、旧后台没有 meta.ext、查询被拒：都不显示', async () => {
	for (const e of [null, {}, { enabled: true }, { enabled: false, mobile: true }, { enabled: true, mobile: false }]) {
		const x = license()
		const api = fakeApi({ resolve: () => ({ ext: e, item: TOOL }) })
		const host = hostOf(x, api)
		await host.load(x.b)
		assert.equal(host.stateOf(x.b).shown, false)
		assert.equal(host.stateOf(x.b).ok, false)
		x.root.p = [photo(1)]
		for (const trigger of ['auto', 'button']) await host.run(x.ctx, x.b, trigger)
		assert.equal(api.calls.run.length, 0, '开关没开，拍完也不能跑')
	}
	const x = license()
	const api = fakeApi({ resolve: () => { throw Object.assign(new Error('套餐不含'), { statusCode: 403, code: 'FEATURE_NOT_IN_PLAN' }) } })
	const host = hostOf(x, api)
	await host.load(x.b)
	assert.equal(host.stateOf(x.b), null)
	assert.equal(api.calls.resolve, 1)
})

test('查询时断网会再试，最多 3 次', async () => {
	const x = license()
	const ok = fakeApi({ resolve: (n) => { if (n < 3) throw new Error('网络连接不上'); return { ext, item: TOOL } } })
	const host = hostOf(x, ok)
	await Promise.all([host.load(x.b), host.load(x.b)])
	assert.equal(ok.calls.resolve, 3)
	assert.equal(host.stateOf(x.b).ok, true)
	const bad = fakeApi({ resolve: () => { throw new Error('网络连接不上') } })
	const off = hostOf(license(), bad)
	for (let i = 0; i < 3; i++) await off.load(x.b)
	assert.equal(bad.calls.resolve, 3, '再加一行明细、再拍一张，也不从头再问')
})

test('失败都写清楚原因，并说明不影响提交', async () => {
	const err = (code, statusCode, message = '', body = {}) => Object.assign(new Error(message), { code, statusCode, body: { code, ...body } })
	const cases = [
		[err('QUOTA_EXCEEDED', 402), /点数不够，请联系管理员/], [err('AI_QUOTA_EXCEEDED', 409), /点数不够/], [err('INSUFFICIENT_BALANCE', 402), /点数不够/], [err('', 402), /点数不够/],
		[err('AI_NOT_IN_PLAN', 403), /套餐不含/], [err('TOOL_CONSENT_REQUIRED', 403, '缺授权', { missing: ['allow_images'] }), /管理员还没有同意把照片发出去，请手工填写/],
		[err('TOOL_FORBIDDEN', 403), /没有权限，请联系企业管理员/], [err('TOOL_UPSTREAM', 503, 'upstream error'), /现在识别不了/], [err('TOOL_INTERNAL', 500, 'SQLSTATE'), /现在识别不了/],
		[new Error('网络连接不上，请检查网络'), /网络断了/], [new Error('网络太慢'), /网络太慢/], [err('TOOL_TIMEOUT', 200), /等了很久/], [new Error('Unauthorized'), /登录已过期/],
		[err('TOOL_BAD_INPUT', 400, '图片太大'), /图片太大/]
	]
	for (const [e, re] of cases) {
		assert.match(errorText(e), re)
		assert.match(errorText(e), /不影响填表和提交。$/)
		assert.doesNotMatch(errorText(e), /SQLSTATE|upstream/)
	}
	assert.equal(errorText(err('TOOL_BAD_INPUT', 400, '照片太糊，认不出来', { reason: 'photo' })), '照片太糊，认不出来。请重拍，或者先手工填写。不影响填表和提交。')
	const x = license()
	const host = hostOf(x, fakeApi({ run: () => { throw err('QUOTA_EXCEEDED', 402) } }))
	await host.load(x.b)
	const before = JSON.stringify(x.root)
	await host.run(x.ctx, x.b, 'button')
	assert.equal(host.entryOf(x.ctx, x.b).phase, 'error')
	assert.equal(JSON.stringify(x.root), before)
	assert.equal(host.busy.value, false)
})

test('名字跟着后台走；停用的说清楚', () => {
	assert.equal(buttonText({ label: '' }, { category: 'recognize' }), '识别并填写')
	assert.equal(buttonText({ label: ' 识别执照 ' }, null), '识别执照')
	setExtNames(ext)
	assert.match(reasonText('disabled'), /这个扩展已停用/)
	// 关着：后台带了新名字也不用；开过再关、旧后台没有这一段，都回到旧名字
	for (const off of [{ ...ext, enabled: false, name: '扩展中心', item: '扩展' }, null, undefined, {}, { name: '扩展中心', item: '扩展' }]) {
		setExtNames(ext)
		setExtNames(off)
		assert.deepEqual({ ...extNames }, { center: 'AI 小工具', item: '小工具' })
		assert.match(reasonText('disabled'), /这个小工具已停用/)
	}
	setExtNames(ext)
})

test('进度文字', () => {
	const steps = [{ status: 'succeeded' }, { status: 'running', node_name: '读图片' }]
	assert.equal(progressText({ steps, total: 4 }), '第 2 步，共 4 步：读图片')
	assert.equal(progressText({ steps: [], total: 0 }), '')
})

test('只提示不改值、运行前补充信息', async () => {
	const x = license({ confirm: 'notify', outputs: [], inputs: { image: { source: 'self' }, note: { source: 'prompt' } } })
	const def = { inputs: [...DEF.inputs, { key: 'note', label: '说明', type: 'text', required: true }], outputs: [{ key: 'ok', label: '是否合格', type: 'boolean' }] }
	const api = fakeApi({ resolve: () => ({ ext, item: { ...TOOL, definition: def } }), run: () => ({ run_id: 3, outputs: { ok: false }, evidence: { ok: '章不全' } }) })
	const host = hostOf(x, api)
	await host.load(x.b)
	const before = JSON.stringify(x.root)
	const going = host.run(x.ctx, x.b, 'button')
	await nextTick()
	assert.equal(host.sheet.value.mode, 'prompt')
	host.sheet.value.submit({ note: '看公章' })
	await going
	assert.equal(api.calls.run[0].body.inputs.note, '看公章')
	assert.deepEqual(host.sheet.value.checks, [{ key: 'ok', label: '是否合格', text: '否', pass: false, evidence: '章不全' }])
	host.sheet.value.close()
	assert.equal(JSON.stringify(x.root), before)
	await host.run(x.ctx, x.b, 'auto')
	assert.equal(api.calls.run.length, 1)
})

test('后台明确回了就不再问：401、403、404、500、没带状态码的都只问一次', async () => {
	const said = [new Error('Unauthorized'), new Error('这个接口不能用'), ...[403, 404, 500].map((s) => Object.assign(new Error('x'), { statusCode: s }))]
	for (const error of said) {
		let asked = 0
		const host = opened({ fields: () => [], root: () => ({}), retryMs: 1, api: { resolveExtension: async () => { asked += 1; throw error } } })
		for (let i = 0; i < 3; i++) await host.load({ toolId: 7, toolVersion: null })
		await new Promise((r) => setTimeout(r, 20))
		assert.equal(asked, 1, error.message)
	}
})

test('放了几张、扩展只收一张：说清楚认的是第一张；收多张的不说', async () => {
	const note = '放了 2 张照片，这次只认了第一张。想认别的，请只留那一张再识别'
	for (const [type, want] of [['image', note], ['images', '']]) {
		const x = license()
		x.root.p = [photo(1), photo(2)]
		const definition = { ...DEF, inputs: DEF.inputs.map((s) => (s.type === 'image' || s.type === 'images' ? { ...s, type } : s)) }
		const api = fakeApi({ resolve: () => ({ ext, item: { ...TOOL, definition } }) })
		const host = hostOf(x, api)
		await host.load(x.b)
		await host.run(x.ctx, x.b, 'button')
		assert.equal(api.calls.run[0].body.inputs.image.length, 2)
		assert.equal(host.sheet.value.note, want)
		host.sheet.value.apply({ keys: ['name'], edits: {} })
		assert.equal(host.entryOf(x.ctx, x.b).text.includes('只认了第一张'), want !== '')
	}
})

test('几个扩展一起断网：重试也合成一条，共 3 条请求', async () => {
	const sent = []
	let batch = null
	const resolveExtension = (id) => {
		if (!batch) {
			const refs = []
			sent.push(refs)
			batch = { refs, done: new Promise((_, no) => setTimeout(() => { batch = null; no(new Error('网络连接不上')) }, 0)) }
		}
		batch.refs.push(id)
		return batch.done
	}
	const host = opened({ fields: () => [], root: () => ({}), retryMs: 5, api: { resolveExtension } })
	await Promise.all([7, 8, 9].map((toolId) => host.load({ toolId, toolVersion: null })))
	assert.deepEqual(sent, [[7, 8, 9], [7, 8, 9], [7, 8, 9]])
})

test('总开关：开、关、没问到、旧的过期（关变开、开变关），各发几条', async () => {
	const b = { toolId: 7, toolVersion: null, trigger: 'button', outputs: [] }
	const make = (over) => {
		const api = fakeApi(over)
		return { api, host: createExtensionHost({ fields: () => [], root: () => ({}), retryMs: 1, api }) }
	}
	const down = { resolve: () => { throw new Error('网络连接不上') } }

	const open = make()
	open.host.setCenter(true)
	await open.host.load(b)
	await open.host.load(b)
	assert.equal(open.api.calls.resolve, 1)
	assert.equal(open.host.stateOf(b).ok, true)

	for (const over of [undefined, down]) {
		const off = make(over)
		off.host.setCenter(false)
		for (let i = 0; i < 3; i++) await off.host.load(b)
		assert.equal(off.api.calls.resolve, 0)
		assert.equal(off.host.stateOf(b), null)
	}

	const unknown = make()
	unknown.host.setCenter(null)
	await unknown.host.load(b)
	assert.equal(unknown.api.calls.resolve, 0)
	let known = false
	unknown.host.centerKnown.then(() => { known = true })
	await new Promise((r) => setTimeout(r, 5))
	assert.equal(known, false)

	// 先不知道或先关着，后来开了：补查一条，按钮出来；没当成「问过了」
	for (const before of [null, false]) {
		const late = make()
		late.host.setCenter(before)
		await late.host.load(b)
		late.host.setCenter(true)
		await late.host.load(b)
		assert.equal(late.api.calls.resolve, 1)
		assert.equal(late.host.stateOf(b).ok, true)
	}

	// 开着又关了：收起、不再问；中途一次没问到（null）维持原样；再开重新问
	open.host.setCenter(null)
	assert.equal(open.host.stateOf(b).ok, true)
	open.host.setCenter(false)
	assert.equal(open.host.stateOf(b), null)
	assert.equal(extNames.center, 'AI 小工具')
	await open.host.load(b)
	assert.equal(open.api.calls.resolve, 1)
	open.host.setCenter(true)
	await open.host.load(b)
	assert.equal(open.api.calls.resolve, 2)
	assert.equal(extNames.center, '扩展中心')
	// 换一张新表单，这时已经关了：名字也要回到旧的
	make().host.setCenter(false)
	assert.equal(extNames.center, 'AI 小工具')
})

test('总开关在等重试、等查询、识别到一半时关掉：后面的都不发，结果作废', async () => {
	const x = license()
	let answer
	const waiting = fakeApi({ resolve: () => new Promise((r) => { answer = r }) })
	const w = hostOf(x, waiting)
	const asked = w.load(x.b)
	w.setCenter(false)
	answer({ ext, item: TOOL })
	await asked
	assert.equal(w.stateOf(x.b), null)
	assert.equal(extNames.center, 'AI 小工具')

	const lost = fakeApi({ resolve: () => { throw new Error('网络连接不上') } })
	const l = hostOf(x, lost, { retryMs: 10 })
	const retrying = l.load(x.b)
	await new Promise((r) => setTimeout(r, 2))
	l.setCenter(false)
	await retrying
	assert.equal(lost.calls.resolve, 1)

	let finish
	const api = fakeApi({ run: () => new Promise((r) => { finish = r }) })
	const h = hostOf(x, api)
	await h.load(x.b)
	const before = JSON.stringify(x.root)
	const running = h.run(x.ctx, x.b, 'button')
	await new Promise((r) => setTimeout(r, 2))
	assert.equal(h.busy.value, true)
	h.setCenter(false)
	assert.equal(h.busy.value, false)
	finish(RESULT)
	await running
	assert.equal(h.sheet.value, null)
	assert.equal(JSON.stringify(x.root), before)
	await h.run(x.ctx, x.b, 'button')
	assert.equal(api.calls.run.length, 1)
})
