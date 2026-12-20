// 手机端导航与列表的纯函数：node --test mobile-h5/utils/app/mb-helpers.test.mjs（Node ≥ 22，无需依赖）
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { cardFields, formatCardValue, keywordFields, readAccess, rowActions, rowStatus } from './form-list.js'
import { flattenColumns, matchScore, pickMatches } from './search-match.js'
import { resolveProcessTarget } from '../message/process-target.js'
import { actionState, dangerText, diffRows, impactText, isDeleting, settledText } from '../ai/action-view.js'

const sameSite = { isSameSite: (u) => u.startsWith('https://jdy.test/') || u === 'https://jdy.test' }
const go = (u) => resolveProcessTarget(u, sameSite)

test('卡片字段：只取顶层、可见、能写成一行字的，按顺序', () => {
	const fields = [
		{ code: 'b', type: 'input_text', order: 2 },
		{ code: 'a', type: 'number', order: 1 },
		{ code: 'x', type: 'attachment', order: 0 },
		{ code: 'h', type: 'input_text', order: 0, visible: false },
		{ code: 'sub', type: 'input_text', order: 0, parentId: 'p' }
	]
	assert.deepEqual(cardFields(fields).map((f) => f.code), ['a', 'b'])
	assert.deepEqual(keywordFields(fields).ids, ['a', 'b'])
	assert.equal(keywordFields(fields).types.a, 'number')
})

test('值的显示：百分数没有浮点尾巴，千分位、选项、人员、日期范围', () => {
	const pct = { type: 'number', specialSettings: { numberFormat: 'percent' } }
	assert.equal(formatCardValue(pct, 0.07), '7%')
	assert.equal(formatCardValue(pct, 0.29), '29%')
	assert.equal(formatCardValue({ type: 'number', specialSettings: { showThousandsSeparator: true, keepDecimalDigits: true, precision: 2 } }, 1234567.5), '1,234,567.50')
	assert.equal(formatCardValue({ type: 'number' }, 0), '0')
	const sel = { type: 'select', specialSettings: { options: [{ label: '进行中', value: 'o1' }] } }
	assert.equal(formatCardValue(sel, 'o1'), '进行中')
	assert.equal(formatCardValue({ ...sel, type: 'multi_select' }, ['o1', '其它']), '进行中、其它')
	assert.equal(formatCardValue({ type: 'member_multi' }, [{ id: 1, name: '张三' }, { id: 2, name: '李四' }]), '张三、李四')
	assert.equal(formatCardValue({ type: 'member_picker' }, '{"id":"1","name":"张三"}'), '张三')
	assert.equal(formatCardValue({ type: 'date_range' }, { start: '2026-12-01', end: '2026-12-03' }), '2026-12-01 至 2026-12-03')
	assert.equal(formatCardValue({ type: 'input_text' }, null), '')
})

test('行操作：和电脑端同一套规则', () => {
	const all = readAccess({ can_create: true, can_read: true, can_mutate: true })
	const view = readAccess({ can_create: false, can_read: true, can_mutate: false })
	assert.deepEqual(rowActions({ status: 'submitted' }, { access: all, isFlow: false }), { edit: true, resubmit: false, removeDraft: false })
	assert.deepEqual(rowActions({ status: 'submitted' }, { access: view, isFlow: false }), { edit: false, resubmit: false, removeDraft: false })
	assert.deepEqual(rowActions({ status: 'draft' }, { access: view, isFlow: false }), { edit: false, resubmit: false, removeDraft: false })
	assert.deepEqual(rowActions({ status: 'draft' }, { access: all, isFlow: true }), { edit: true, resubmit: false, removeDraft: true })
	// 流程表单提交后不能直接改
	assert.equal(rowActions({ status: 'submitted' }, { access: all, isFlow: true, flow: { status: 'running' }, mine: true }).edit, false)
	assert.equal(rowActions({ status: 'submitted' }, { access: all, isFlow: true, flow: { status: 'returned' }, mine: true }).resubmit, true)
	assert.equal(rowActions({ status: 'submitted' }, { access: all, isFlow: true, flow: { status: 'returned' }, mine: false }).resubmit, false)
	assert.equal(rowStatus({ status: 'draft' }).text, '草稿')
	assert.equal(rowStatus({ status: 'submitted' }, { status: 'running' }).text, '审批中')
	assert.equal(rowStatus({ status: 'submitted' }, null), null)
})

test('消息去处理：审批、表单、系统都落到手机页面', () => {
	assert.equal(go('/approval-app/todo-detail?id=9&taskId=8&systemId=3'), '/pages/approval/detail?approvalType=1&mode=todo&instanceId=9&taskId=8&systemId=3')
	assert.equal(go('/approval-app/initiated-detail?id=9&systemId=3'), '/pages/approval/detail?approvalType=2&mode=initiated&instanceId=9&systemId=3')
	assert.equal(go('https://jdy.test/approval-app/cc-detail?id=9&systemId=3&taskId=1'), '/pages/approval/detail?approvalType=4&mode=cc&instanceId=9&taskId=1&systemId=3')
	assert.equal(go('/approval-app/todo-detail?id=9&systemId=3'), '/pages/approval/list?approvalType=1')
	assert.equal(go('/approval-app/done'), '/pages/approval/list?approvalType=3')
	assert.equal(go('/cube/system-manage?systemId=3'), '/pages/column/list?systemId=3')
	assert.equal(go('https://jdy.test/m/?cid=1#/pages/single/form/page?systemId=3&columnId=4&mode=view&recordId=ab'), '/pages/single/form/page?systemId=3&columnId=4&mode=view&recordId=ab')
	assert.equal(go('/s/AbCd12'), '/pages/survey/fill?code=AbCd12')
})

test('消息去处理：认不出、别的网站、危险地址都不跳', () => {
	for (const bad of ['', 'javascript:alert(1)', '//evil.test/pages/home/index', 'https://evil.test/approval-app/todo', 'https://evil.test/m/#/pages/home/index', '/basic-settings/cube-system', '/pages/login/index', '/pages/../home', '/app-market/1', '/approval-app/other', '/cube/system-manage?systemId=3;x']) {
		assert.equal(go(bad), '', bad)
	}
	assert.equal(go('/approval-app/todo-detail?id=%E0%A4%A&taskId=8&systemId=3'), '/pages/approval/list?approvalType=1')
})

test('搜索：栏目摊平、命中排序、自定义页面也能搜到', () => {
	const tree = [{ name: '生产', kind: 'group', children: [{ id: '4', column_id: 4, name: '设备点检', kind: 'form', formType: 'flow' }, { id: '5', name: '看板页', kind: 'custom_page' }] }]
	const cols = flattenColumns(tree, { id: 3, name: '设备系统' })
	assert.deepEqual(cols.map((c) => [c.id, c.path, c.formType]), [['4', '设备系统 / 生产', 'flow'], ['5', '设备系统 / 生产', '']])
	assert.equal(matchScore('', '设备'), 0)
	assert.ok(matchScore('设备点检', '设备点检') > matchScore('设备', '设备点检'))
	assert.deepEqual(pickMatches(cols, '点检', (c) => [c.name, c.path]).map((c) => c.id), ['4'])
	assert.deepEqual(pickMatches(cols, '生产 点检', (c) => [c.name, c.path]).map((c) => c.id), ['4'])
})

test('AI 确认卡：状态、过期、删除再问、改前改后', () => {
	const base = { id: 1, kind: 'record_update', risk: 'normal', title: '改一条', status: 'pending', expires_at: '2026-12-16T00:00:00Z', preview: { columns: [{ key: 'n', label: '姓名' }, { key: 's', label: '状态' }], rows: [{ before: { n: '张三', s: '在职' }, after: { s: '离职' } }], total: 1 } }
	assert.equal(actionState(base, Date.parse('2026-12-15T00:00:00Z')), 'pending')
	assert.equal(actionState(base, Date.parse('2026-12-17T00:00:00Z')), 'expired')
	assert.equal(actionState({ ...base, status: 'done' }, Date.parse('2026-12-17T00:00:00Z')), 'done')
	const [row] = diffRows(base)
	assert.equal(row.title, '张三')
	assert.deepEqual(row.cells, [{ label: '状态', before: '在职', after: '离职', changed: true }])
	assert.equal(impactText(base), '影响 1 条数据')
	assert.equal(isDeleting(base), false)
	assert.equal(isDeleting({ kind: 'record_delete' }), true)
	assert.equal(dangerText({ kind: 'record_delete', preview: { total: 3 } }), '确定要删除这 3 条数据吗？')
	assert.equal(settledText({ title: '删 1 条' }, 'rejected'), '已取消：删 1 条')
})
