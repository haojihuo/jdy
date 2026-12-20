const MODE_BY_APPROVAL_TYPE = {
	'1': 'todo',
	'2': 'initiated',
	'3': 'done',
	'4': 'cc'
}

/** 列表页导航栏标题（详情页顶栏与上一级保持一致） */
const LIST_TITLE_BY_APPROVAL_TYPE = {
	'1': '我的待办',
	'2': '我发起的',
	'3': '我的已办',
	'4': '抄送我的'
}

const LIST_TITLE_BY_MODE = {
	todo: LIST_TITLE_BY_APPROVAL_TYPE['1'],
	initiated: LIST_TITLE_BY_APPROVAL_TYPE['2'],
	done: LIST_TITLE_BY_APPROVAL_TYPE['3'],
	cc: LIST_TITLE_BY_APPROVAL_TYPE['4']
}

const LIST_PATH_BY_MODE = {
	todo: '/pages/approval/list?approvalType=1',
	initiated: '/pages/approval/list?approvalType=2',
	done: '/pages/approval/list?approvalType=3',
	cc: '/pages/approval/list?approvalType=4'
}

function pickFirst(options = {}, keys = []) {
	for (const key of keys) {
		const value = options[key]
		if (value !== undefined && value !== null && String(value).trim() !== '') {
			return String(value).trim()
		}
	}
	return ''
}

/**
 * 解析审批详情页入参（对齐 PC query：id + systemId + taskId? + mode）
 * @returns {{ instanceId: string, systemId: string, taskId: string, mode: string, approvalType: string, columnId: string, recordId: string, isRead: string }}
 */
export function parseApprovalDetailQuery(options = {}) {
	const instanceId = pickFirst(options, [
		'instanceId',
		'instance_id',
		'approvalInstance_id',
		'id'
	])
	const systemId = pickFirst(options, ['systemId', 'system_id'])
	const taskId = pickFirst(options, [
		'taskId',
		'task_id',
		'toId',
		'approvalTo_id'
	])
	const approvalType = pickFirst(options, ['approvalType']) || '1'
	const mode = pickFirst(options, ['mode']) || MODE_BY_APPROVAL_TYPE[approvalType] || 'todo'
	const columnId = pickFirst(options, ['columnId', 'column_id'])
	const recordId = pickFirst(options, ['recordId', 'record_id'])
	const isRead = String(options.isRead ?? options.is_read ?? '0')

	if (!instanceId) {
		throw new Error('缺少 instanceId')
	}
	if (!systemId) {
		throw new Error('缺少 systemId')
	}
	if ((mode === 'todo' || mode === 'done' || mode === 'cc') && !taskId) {
		throw new Error('缺少 taskId')
	}
	if (mode === 'initiated' && taskId) {
		// 发起详情不带 task_id 调实例接口
	}

	return {
		instanceId,
		systemId,
		taskId: mode === 'initiated' ? '' : taskId,
		mode,
		approvalType,
		columnId,
		recordId,
		isRead
	}
}

export function getApprovalListPathByMode(mode) {
	return LIST_PATH_BY_MODE[mode] || LIST_PATH_BY_MODE.todo
}

export function mapApprovalTypeToMode(type) {
	return MODE_BY_APPROVAL_TYPE[String(type)] || 'todo'
}

export function getApprovalListNavTitle({ approvalType, mode } = {}) {
	const byType = LIST_TITLE_BY_APPROVAL_TYPE[String(approvalType || '')]
	if (byType) return byType
	const byMode = LIST_TITLE_BY_MODE[String(mode || '')]
	return byMode || '审批详情'
}
