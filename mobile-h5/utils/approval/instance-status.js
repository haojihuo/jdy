/**
 * 审批实例 status 展示（对齐 PC status-badge.vue + status-groups.ts）
 */

/** 列表徽标 —— 与 PC status-badge.vue 一致 */
export const APPROVAL_INSTANCE_STATUS_META = {
	running: { label: '审批中', color: '#E6A23C', bg: '#FDF6EC', border: '#F5DAB1' },
	pending: { label: '审批中', color: '#E6A23C', bg: '#FDF6EC', border: '#F5DAB1' },
	approved: { label: '已完成', color: '#67C23A', bg: '#F0F9EB', border: '#E1F3D8' },
	done: { label: '已完成', color: '#67C23A', bg: '#F0F9EB', border: '#E1F3D8' },
	rejected: { label: '已拒绝', color: '#F56C6C', bg: '#FEF0F0', border: '#FDE2E2' },
	returned: { label: '已退回', color: '#E6A23C', bg: '#FDF6EC', border: '#F5DAB1' },
	revoked: { label: '已撤回', color: '#909399', bg: '#F4F4F5', border: '#E9E9EB' },
	cancelled: { label: '已取消', color: '#909399', bg: '#F4F4F5', border: '#E9E9EB' },
	paused: { label: '已暂停', color: '#909399', bg: '#F4F4F5', border: '#E9E9EB' }
}

/** 已办列表「结果」—— 任务 action，不是 instance status */
export const TASK_ACTION_LABEL = {
	approve: '已同意',
	auto_approve: '自动通过',
	reject: '已拒绝'
}

export const FINISHED_APPROVAL_STATUSES = ['approved', 'rejected', 'revoked', 'cancelled']

export function normalizeApprovalInstanceStatus(status) {
	const key = String(status || '').trim().toLowerCase()
	return key === 'canceled' ? 'cancelled' : key
}

export function getApprovalInstanceStatusLabel(status) {
	const key = normalizeApprovalInstanceStatus(status)
	if (APPROVAL_INSTANCE_STATUS_META[key]) {
		return APPROVAL_INSTANCE_STATUS_META[key].label
	}
	return key || '-'
}

export function getApprovalInstanceStatusColor(status) {
	const key = normalizeApprovalInstanceStatus(status)
	return APPROVAL_INSTANCE_STATUS_META[key]?.color || '#909399'
}

export function getApprovalInstanceStatusBadgeStyle(status) {
	const key = normalizeApprovalInstanceStatus(status)
	const meta = APPROVAL_INSTANCE_STATUS_META[key] || {
		label: key || '-',
		color: '#909399',
		bg: '#F4F4F5',
		border: '#E9E9EB'
	}
	return {
		color: meta.color,
		backgroundColor: meta.bg,
		borderColor: meta.border
	}
}

/** 详情页印章 + 时间轴图标目录 */
export const APPROVAL_TIMELINE_IMAGE_BASE = '/static/images/approval-timeline'

/**
 * 详情页流程状态图标（static/images/approval-timeline/img-*.svg）
 * 图标下方灰色小字用 getApprovalInstanceStatusLabel(status)
 *
 * 已有：审批中(spz) 已退回(yth) 已暂停(yzt) 已完成(ywc) 已拒绝(yjj) 已撤回(ych) 已取消(yqx)
 * 缺失：未开始(wks) —— 暂用 img-spz 兜底；img-yth2 为退回备用稿未启用
 */
export const APPROVAL_INSTANCE_STATUS_ICON = {
	running: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-spz.svg`,
	pending: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-spz.svg`,
	returned: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-yth.svg`,
	paused: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-yzt.svg`,
	approved: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-ywc.svg`,
	done: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-ywc.svg`,
	rejected: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-yjj.svg`,
	revoked: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-ych.svg`,
	cancelled: `${APPROVAL_TIMELINE_IMAGE_BASE}/img-yqx.svg`
}

/** @deprecated 使用 APPROVAL_INSTANCE_STATUS_ICON */
export const APPROVAL_INSTANCE_STATUS_STAMP = APPROVAL_INSTANCE_STATUS_ICON

/** @deprecated 请用 getApprovalInstanceStatusStampPath */
export function getApprovalInstanceStatusImageKey(status) {
	const key = normalizeApprovalInstanceStatus(status)
	const stamp = APPROVAL_INSTANCE_STATUS_ICON[key]
	if (stamp === APPROVAL_INSTANCE_STATUS_ICON.approved) return '2'
	if (stamp === APPROVAL_INSTANCE_STATUS_ICON.rejected) return '3'
	if (stamp === APPROVAL_INSTANCE_STATUS_ICON.revoked) return '4'
	if (stamp === APPROVAL_INSTANCE_STATUS_ICON.running) return '1'
	return '0'
}

export function getApprovalInstanceStatusIconPath(status) {
	const key = normalizeApprovalInstanceStatus(status)
	return APPROVAL_INSTANCE_STATUS_ICON[key] || `${APPROVAL_TIMELINE_IMAGE_BASE}/img-spz.svg`
}

/** @deprecated 使用 getApprovalInstanceStatusIconPath */
export function getApprovalInstanceStatusStampPath(status) {
	return getApprovalInstanceStatusIconPath(status)
}

/** 详情侧栏「流程状态」文案：已办不展示 instance.status（改展示 task.action） */
export function shouldShowDetailFlowStatus(detailMode) {
	return detailMode !== 'done'
}

const LEGACY_STATUS_IMAGE_KEY_MAP = {
	'0': 'running',
	'1': 'running',
	'2': 'approved',
	'3': 'rejected',
	'4': 'revoked'
}

function resolveRawInstanceStatusKey(instance = {}) {
	const raw =
		instance.status ||
		instance.instance_status ||
		instance.flow_status ||
		''
	if (String(raw).trim()) {
		const key = normalizeApprovalInstanceStatus(raw)
		if (APPROVAL_INSTANCE_STATUS_META[key] || APPROVAL_INSTANCE_STATUS_ICON[key]) {
			return key
		}
		if (LEGACY_STATUS_IMAGE_KEY_MAP[key]) {
			return LEGACY_STATUS_IMAGE_KEY_MAP[key]
		}
		if (key) return key
	}

	// 仅在没有字符串 status 时，才读旧版数字 current_status（避免 1=进行中 覆盖已拒绝等终态）
	const legacy = String(instance.current_status ?? '').trim()
	if (LEGACY_STATUS_IMAGE_KEY_MAP[legacy]) {
		return LEGACY_STATUS_IMAGE_KEY_MAP[legacy]
	}
	return ''
}

function inferStatusFromTaskAction(myTask = null, instance = {}) {
	const action = String(
		myTask?.action || myTask?.task_action || instance.task_action || ''
	).toLowerCase()
	if (action === 'reject' || action === 'rejected') return 'rejected'
	if (action === 'approve' || action === 'auto_approve' || action === 'approved') {
		return 'approved'
	}
	return ''
}

/** 详情页 instance.status 解析（流程状态图标 + 下方文案） */
export function resolveDetailInstanceStatus(instance = {}, detailMode = 'todo', myTask = null) {
	let key = resolveRawInstanceStatusKey(instance)
	const inProgress = key === 'running' || key === 'pending' || !key

	if (detailMode === 'done' || detailMode === 'cc') {
		const fromAction = inferStatusFromTaskAction(myTask, instance)
		// 已办/抄送：实例仍显示进行中但任务已有结果时，以任务 action 纠正（对齐侧栏「审批结果」）
		if (fromAction && inProgress) return fromAction
		if (!key && fromAction) return fromAction
		if (!key) return 'approved'
	}

	if (!key) return 'running'
	return key
}

/** @deprecated 使用 resolveDetailInstanceStatus */
export function resolveDoneDetailInstanceStatus(instance = {}, myTask = null) {
	return resolveDetailInstanceStatus(instance, 'done', myTask)
}

/** 详情标题行 StatusBadge：仅发起详情 */
export function shouldShowDetailStatusInTitle(detailMode) {
	return detailMode === 'initiated'
}

/** 解析详情「当前节点」文案（对齐 PC resolveCurrentNode） */
export function resolveDetailCurrentNode(instance = {}, detailMode = 'todo', myTask = null) {
	if (detailMode === 'done' || detailMode === 'cc') {
		const taskNode = myTask?.node_name || myTask?.node_id
		if (String(taskNode || '').trim()) return String(taskNode).trim()
	}
	const nodeRuns = instance.node_runs || []
	const currentNodeId = instance.current_node_id || ''
	const run = nodeRuns.find((item) => String(item.node_id) === String(currentNodeId))
	if (run?.node_name) return run.node_name
	const status = normalizeApprovalInstanceStatus(instance.status || instance.instance_status)
	if (status === 'approved') return '流程结束'
	if (status === 'rejected') return '已拒绝'
	return currentNodeId || instance.current_node_name || '-'
}

export function isTerminalApprovalStatus(status) {
	const key = normalizeApprovalInstanceStatus(status)
	return FINISHED_APPROVAL_STATUSES.includes(key)
}

export function isAwaitingInitiatorApprovalStatus(status) {
	const key = normalizeApprovalInstanceStatus(status)
	return key === 'returned' || key === 'paused'
}

/** 已办/抄送 Tab「审批中」：running + returned + paused */
export function isInProgressApprovalTabGroup(status) {
	const key = normalizeApprovalInstanceStatus(status)
	return ['running', 'returned', 'paused', 'pending'].includes(key)
}

export function getTaskActionLabel(action) {
	const key = String(action || '').trim().toLowerCase()
	return TASK_ACTION_LABEL[key] || ''
}

/**
 * 列表徽标 status 来源（对齐 PC 四列表）
 * @param {'1'|'2'|'3'|'4'} listType
 */
export function resolveListBadgeStatus(row = {}, listType = '1') {
	if (listType === '2') {
		return row.status || row.instance_status || row.flow_status || 'running'
	}

	const instanceStatus = row.instance_status || row.status || row.flow_status || ''
	if (listType === '3') {
		if (instanceStatus) return instanceStatus
		const action = String(row.action || row.task_action || '').toLowerCase()
		return action === 'reject' || action === 'rejected' ? 'rejected' : 'approved'
	}

	// 待办 / 抄送
	return instanceStatus || 'running'
}

/** 节点副标题：current_node_name → current_node_id → status 兜底 */
export function resolveApprovalNodeSubtitle(options = {}) {
	const currentNodeName = options.currentNodeName || options.current_node_name || ''
	if (String(currentNodeName).trim()) return String(currentNodeName).trim()

	const nodeName = options.nodeName || options.node_name || ''
	if (String(nodeName).trim()) return String(nodeName).trim()

	const currentNodeId = options.currentNodeId || options.current_node_id || ''
	if (String(currentNodeId).trim()) return String(currentNodeId).trim()

	const key = normalizeApprovalInstanceStatus(options.status)
	const fallbackMap = {
		approved: '流程结束',
		rejected: '已拒绝',
		returned: '已退回',
		revoked: '已撤回',
		cancelled: '已终止',
		paused: '流程卡住'
	}
	return fallbackMap[key] || ''
}

/** 我发起的：returned / paused 需处理提示 */
export function getInitiatedStatusHint(status) {
	const key = normalizeApprovalInstanceStatus(status)
	if (key === 'returned') return '已退回，改完可重新提交'
	if (key === 'paused') return '流程卡住，请联系管理员处理，或撤回后重新提交'
	return ''
}
