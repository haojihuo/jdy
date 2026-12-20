/**
 * 待办详情动作区显隐（对齐 PC todo-detail canAct）
 */
export function resolveCanAct(instance, taskId, detailMode, task) {
	if (detailMode !== 'todo' || !instance) return false
	const status = String(instance.status || instance.instance_status || '').toLowerCase()
	if (status !== 'running') return false
	if (!taskId) return false
	const taskStatus = String(task?.status || task?.task_status || '').toLowerCase()
	return taskStatus === 'pending'
}

/**
 * 待办详情次要操作（退回 / 转交 / 加签），顺序对齐 PC 侧栏动作区
 * @returns {Array<{ key: 'rollback'|'transfer'|'addsign', label: string, icon: string }>}
 */
export function buildTodoSecondaryActions({
	canRollback = false,
	canTransfer = false,
	canAddSign = false,
	rollbackLabel = '退回'
} = {}) {
	const actions = []
	if (canRollback) {
		actions.push({ key: 'rollback', label: rollbackLabel || '退回', icon: 'refresh-left' })
	}
	if (canTransfer) {
		actions.push({ key: 'transfer', label: '转交', icon: 'switch' })
	}
	if (canAddSign) {
		actions.push({ key: 'addsign', label: '加签', icon: 'circle-plus' })
	}
	return actions
}

/** 待办主按钮文案（对齐 PC todo-detail 动作区） */
export const TODO_PRIMARY_ACTION_LABELS = {
	approve: '同意',
	reject: '拒绝',
	signApprove: '签字同意'
}

/** POST /tasks/{id}/actions 主操作 action 值 */
export const TASK_PRIMARY_ACTION = {
	approve: 'approve',
	reject: 'reject'
}

/** 发起详情是否展示表单下方操作区 */
export function resolveInitiatedFormActions({ detailMode, instance } = {}) {
	if (detailMode !== 'initiated' || !instance) {
		return { showSaveResubmit: false, showRevoke: false }
	}
	const status = String(instance.status || instance.instance_status || '').toLowerCase()
	const showSaveResubmit = status === 'returned' || status === 'revoked'
	const showRevoke = !showSaveResubmit && instance.can_revoke === true
	return { showSaveResubmit, showRevoke }
}
