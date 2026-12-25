/** 手机端产品首页里不碰界面、不发请求的部分（好单独测） */
import { cardFields, formatCardValue } from './form-list.js'

export function homeOnFor(state, systemId) {
	if (!systemId || state?.enabled !== true) return false
	const one = state.systems?.[String(systemId)]
	return one === undefined ? state.all === true : one === true
}

export function savedRecordId(saved) {
	const d = saved?.data && typeof saved.data === 'object' ? saved.data : saved
	return String(d?.mongo_instance_id || d?.instance?.mongo_instance_id || '')
}

/** 后台只给大类，这里换成有的图标 */
const ICONS = {
	camera: 'camera', wallet: 'file-text', calendar: 'calendar', users: 'users', box: 'briefcase', wrench: 'wrench', message: 'message-square', form: 'clipboard-edit'
}

export function homeIcon(name) {
	return ICONS[name] || ICONS.form
}

/** 一张单子拿哪句话当标题：卡片上第一个有值的字段 */
export function recordTitle(fields, values) {
	for (const f of cardFields(fields, 6)) {
		const text = formatCardValue(f, values?.[f.code])
		if (text) return text.length > 40 ? `${text.slice(0, 40)}…` : text
	}
	return ''
}

export const COLUMN_KINDS = [
	{ kind: 'fill', title: '您可以填的', tag: '能填', tone: 'blue' },
	{ kind: 'view', title: '您可以看的', tag: '只看', tone: 'gray' },
	{ kind: 'auto', title: '系统自动生成的（不用填）', tag: '自动', tone: 'gray' },
	{ kind: 'pc', title: '在电脑上用的', tag: '电脑', tone: 'gray' }
]

/** 「全部功能」分组；keyword 同时搜表名和制作人起的分组名 */
export function groupColumns(columns, keyword = '') {
	const kw = String(keyword).trim().toLowerCase()
	const list = (columns || []).filter((c) => !kw || `${c.name} ${c.group}`.toLowerCase().includes(kw))
	return COLUMN_KINDS.map((k) => ({
		...k,
		items: list.filter((c) => c.kind === k.kind).map((c) => ({ ...c, tag: c.published || k.kind === 'pc' ? k.tag : '没发布', tone: k.tone }))
	})).filter((g) => g.items.length)
}

/** 首页能打开的栏目，转成 openColumn 认的样子 */
export function toOpenNode(column) {
	const type = column?.node_type
	const form = type === 'form' || type === 'flow_form'
	return {
		id: String(column?.id ?? column?.column_id ?? ''),
		column_id: column?.id ?? column?.column_id,
		name: column?.name || '',
		kind: form ? 'form' : type,
		formType: form ? (type === 'flow_form' ? 'flow' : 'normal') : null
	}
}

const TODO_TAGS = {
	approve: { text: '待审批', tone: 'red' }, handle: { text: '待办理', tone: 'red' }, notify: { text: '待确认', tone: 'orange' }
}

/** 一条待办：标签、点了去哪。跳法和「我的待办」列表一样 */
export function todoRow(row) {
	const back = String(row?.task_type || '').toLowerCase() === 'resubmit'
	const taskId = String(row?.task_id || row?.id || '')
	const instanceId = String(row?.instance_id || '')
	const systemId = row?.system_id || ''
	const recordId = String(row?.form_instance_id || '')
	return {
		key: `t${taskId || instanceId}`,
		columnId: String(row?.column_id || ''),
		recordId,
		initiatorId: row?.initiator_id ?? '',
		time: row?.started_at || row?.created_at || row?.updated_at || '',
		node: String(row?.current_node_name || row?.node_name || ''),
		values: row?.form_data && typeof row.form_data === 'object' ? row.form_data : null,
		tag: back ? { text: '被退回', tone: 'orange' } : TODO_TAGS[row?.node_kind] || TODO_TAGS.approve,
		params: {
			approvalType: back ? 2 : 1, mode: back ? 'initiated' : 'todo', instanceId, taskId: back ? '' : taskId,
			systemId, columnId: row?.column_id || '', recordId, approvalTag: row?.tag || ''
		}
	}
}

/** 每个系统有几件要做的：{ 系统号: 几件 } */
export function countBySystem(rows) {
	const out = {}
	for (const r of rows || []) {
		const id = String(r?.system_id || '')
		if (id) out[id] = (out[id] || 0) + 1
	}
	return out
}

/** 提交以后的几步：已经交了 → 现在到谁手里 → 最后。只说接口给的，不猜后面还有几关 */
export function nextSteps(flow, names = {}) {
	if (!flow) return []
	const people = (flow.pending_assignee_ids || []).map((id) => names[String(id)]).filter(Boolean)
	const who = people.length > 3 ? `${people.slice(0, 3).join('、')} 等 ${people.length} 人` : people.join('、')
	const steps = [{ title: '您已经提交', desc: '', on: true }]
	if (flow.status === 'running') {
		steps.push({ title: who ? `现在等 ${who} 处理` : '现在等人处理', desc: flow.current_node_name ? `这一步：${flow.current_node_name}` : '', on: false })
		steps.push({ title: '办完就结束', desc: '被退回的话，会出现在首页「现在要做的」里', on: false })
	} else if (flow.status === 'approved') steps.push({ title: '已经通过，不用再等', desc: '', on: true })
	return steps
}
