import { formatApprovalDateTime, formatPlatformUserName } from '@/utils/approval/list-display.js'
import { getTaskActionLabel } from '@/utils/approval/instance-status.js'

/** tone → 时间轴颜色（对齐 PC Element Plus type） */
export const TIMELINE_TONE_COLOR = {
	start: '#409EFF',
	ok: '#67C23A',
	bad: '#F56C6C',
	warn: '#E6A23C'
}

/** 本地图标路径（static/images/approval-timeline/） */
export const TIMELINE_ICON_PATH = {
	promotion: '/static/images/approval-timeline/promotion.svg',
	check: '/static/images/approval-timeline/check.svg',
	'magic-stick': '/static/images/approval-timeline/magic-stick.svg',
	close: '/static/images/approval-timeline/close.svg',
	'refresh-left': '/static/images/approval-timeline/refresh-left.svg',
	refresh: '/static/images/approval-timeline/refresh.svg',
	switch: '/static/images/approval-timeline/switch.svg',
	'circle-plus': '/static/images/approval-timeline/circle-plus.svg',
	remove: '/static/images/approval-timeline/remove.svg',
	'more-filled': '/static/images/approval-timeline/more-filled.svg'
}

const ACTION_VIEW = {
	approve: { label: '审批通过', tone: 'ok', icon: 'check' },
	auto_approve: { label: '自动通过', tone: 'ok', icon: 'magic-stick' },
	reject: { label: '已拒绝', tone: 'bad', icon: 'close' },
	rollback: { label: '已退回', tone: 'warn', icon: 'refresh-left' },
	resubmit: { label: '重新提交', tone: 'start', icon: 'refresh' },
	transfer: { label: '已转交', tone: 'warn', icon: 'switch' }
}

function signLabel(mode) {
	const map = {
		before: '前加签',
		after: '后加签',
		parallel: '新增负责人'
	}
	return map[String(mode || '')] || '加签'
}

function nodeOf(task) {
	return task?.node_name || task?.node_id || '-'
}

function resolveActionView(action) {
	const key = String(action || '')
	return ACTION_VIEW[key] || { label: key, tone: 'warn', icon: 'more-filled' }
}

function appendComment(base, comment) {
	const text = String(comment ?? '').trim()
	if (!text) return base
	return base ? `${base}；意见：${text}` : `意见：${text}`
}

function resolveSignatureFileId(source) {
	if (!source || typeof source !== 'object') return ''
	return source.signature_file_id ?? source.signatureFileId ?? ''
}

function readRecordTargetIds(record) {
	if (!record || typeof record !== 'object') return []
	const batch = record.assignee_ids ?? record.target_ids ?? record.assigneeIds ?? record.targetIds
	if (Array.isArray(batch) && batch.length) {
		return [...new Set(batch.filter((id) => id != null))]
	}
	const single = record.assignee_id ?? record.target_id ?? record.assigneeId ?? record.targetId
	if (single != null) return [single]
	return []
}

function resolveAddSignActorId(record, byId) {
	if (record?.actor_id != null) return record.actor_id
	if (record?.actorId != null) return record.actorId
	const host = record?.task_id ? byId.get(record.task_id) : undefined
	if (!host && record?.taskId) return byId.get(record.taskId)?.assignee_id
	return host?.assignee_id
}

function resolveAddSignNodeLabel(record, byId) {
	if (record?.node_name) return record.node_name
	const hostTaskId = record?.task_id ?? record?.taskId
	const host = hostTaskId ? byId.get(hostTaskId) : undefined
	if (host?.node_name) return host.node_name
	return record?.node_id || '-'
}

function resolveAddSignMode(record, tasks, byId) {
	const mode = record?.sign_mode ?? record?.signMode
	if (mode) return String(mode)
	const parentTaskId = record?.task_id ?? record?.taskId
	if (parentTaskId) {
		const child = tasks.find((task) => task.parent_task_id === parentTaskId && task.sign_mode)
		if (child?.sign_mode) return String(child.sign_mode)
	}
	const at = String(record?.created_at ?? record?.at ?? '').slice(0, 19)
	const actorId = resolveAddSignActorId(record, byId)
	const child = tasks.find((task) => {
		if (!task.sign_mode || String(task.created_at || '').slice(0, 19) !== at) return false
		const host = task.parent_task_id ? byId.get(task.parent_task_id) : undefined
		return actorId == null || host?.assignee_id === actorId
	})
	return child?.sign_mode ? String(child.sign_mode) : ''
}

function collectAddSignTargetIdsByActorTime(record, tasks, byId) {
	const at = String(record?.created_at ?? record?.at ?? '').slice(0, 19)
	if (!at) return []
	const actorId = resolveAddSignActorId(record, byId)
	let children = tasks.filter(
		(task) => task.sign_mode && String(task.created_at || '').slice(0, 19) === at
	)
	if (actorId != null) {
		const actorMatched = children.filter((task) => {
			const host = task.parent_task_id ? byId.get(task.parent_task_id) : undefined
			return host?.assignee_id === actorId
		})
		if (actorMatched.length) children = actorMatched
	}
	return [...new Set(children.map((task) => task.assignee_id).filter((id) => id != null))]
}

function collectAddSignTargetIds(record, tasks, byId) {
	const direct = readRecordTargetIds(record)
	if (direct.length) return direct

	const parentTaskId = record?.task_id ?? record?.taskId
	if (parentTaskId) {
		const mode = resolveAddSignMode(record, tasks, byId)
		let children = tasks.filter((task) => task.parent_task_id === parentTaskId && task.sign_mode)
		if (mode) children = children.filter((task) => task.sign_mode === mode)
		const at = String(record?.created_at ?? record?.at ?? '')
		if (at) {
			const prefix = at.slice(0, 19)
			const narrowed = children.filter((task) => String(task.created_at || '').slice(0, 19) === prefix)
			if (narrowed.length) children = narrowed
		}
		if (children.length) {
			return [...new Set(children.map((task) => task.assignee_id).filter((id) => id != null))]
		}
	}

	return collectAddSignTargetIdsByActorTime(record, tasks, byId)
}

function addSignBatchKey(group) {
	const at = String(group.at || '').slice(0, 19)
	return `${group.actorId}|${group.nodeLabel}|${String(group.mode || '')}|${at}`
}

function isSameAddSignBatch(a, b) {
	const atA = String(a.at || '').slice(0, 19)
	const atB = String(b.at || '').slice(0, 19)
	if (!atA || !atB || atA !== atB) return false
	return a.actorId === b.actorId && a.nodeLabel === b.nodeLabel
}

/** 同一次加签可能拆成多条 add_signs（每人一条 assignee_id），需合并为一条 */
function normalizeAddSignRecords(addSigns, tasks, byId) {
	const grouped = new Map()
	for (const record of addSigns) {
		if (!record || typeof record !== 'object') continue
		const actorId = resolveAddSignActorId(record, byId)
		const nodeLabel = resolveAddSignNodeLabel(record, byId)
		const mode = resolveAddSignMode(record, tasks, byId)
		const at = String(record.created_at || record.at || '')
		const key = `${actorId}|${nodeLabel}|${mode}|${String(at).slice(0, 19)}`
		const targetIds = collectAddSignTargetIds(record, tasks, byId)
		const existing = grouped.get(key)
		if (existing) {
			existing.targetIds = [...new Set([...existing.targetIds, ...targetIds])]
			if (!existing.mode && mode) existing.mode = mode
			if (!existing.comment && record.comment) existing.comment = record.comment
			if (!existing.signatureFileId) {
				existing.signatureFileId = resolveSignatureFileId(record)
			}
			continue
		}
		grouped.set(key, {
			at,
			actorId,
			nodeLabel,
			mode,
			targetIds,
			comment: record.comment || '',
			signatureFileId: resolveSignatureFileId(record)
		})
	}
	return [...grouped.values()]
}

function buildAddSignTimelineItem({ at, actorId, nodeLabel, mode, targetIds, comment, signatureFileId }, name) {
	const targets = targetIds.map((id) => name(id)).filter(Boolean).join('、') || '-'
	return {
		at,
		time: formatApprovalDateTime(at),
		headline: `${name(actorId)} / ${nodeLabel}`,
		description: appendComment(`${signLabel(mode)}给 ${targets}`, comment),
		badge: '加签',
		badgeTone: 'warn',
		tone: 'warn',
		icon: 'circle-plus',
		signatureFileId,
		comment
	}
}

/** 从加签子任务合并为批次（对齐 PC：一次加签 → 一条，多人用顿号） */
function buildAddSignGroupsFromTasks(tasks, byId) {
	const groups = new Map()
	for (const task of tasks) {
		if (!task.sign_mode) continue
		const host = task.parent_task_id ? byId.get(task.parent_task_id) : undefined
		const actorId = host?.assignee_id
		const at = task.created_at || ''
		const key = `${task.parent_task_id}|${task.sign_mode}|${String(at).slice(0, 19)}|${nodeOf(task)}`
		if (!groups.has(key)) {
			groups.set(key, {
				at,
				actorId,
				nodeLabel: nodeOf(task),
				mode: String(task.sign_mode),
				targetIds: [],
				comment: '',
				signatureFileId: ''
			})
		}
		const group = groups.get(key)
		if (task.assignee_id != null) group.targetIds.push(task.assignee_id)
	}
	return [...groups.values()].map((group) => ({
		...group,
		targetIds: [...new Set(group.targetIds)]
	}))
}

/** 合并 tasks 批次与 add_signs 批次：PC 是合并展示，不是二选一 */
function mergeAddSignGroups(taskGroups, signGroups) {
	const merged = new Map()
	for (const group of taskGroups) {
		merged.set(addSignBatchKey(group), { ...group, targetIds: [...group.targetIds] })
	}
	for (const group of signGroups) {
		const exact = merged.get(addSignBatchKey(group))
		if (exact) {
			exact.targetIds = [...new Set([...exact.targetIds, ...group.targetIds])]
			if (!exact.mode && group.mode) exact.mode = group.mode
			exact.comment = exact.comment || group.comment
			exact.signatureFileId = exact.signatureFileId || group.signatureFileId
			continue
		}
		const fuzzy = [...merged.values()].find((item) => isSameAddSignBatch(item, group))
		if (fuzzy) {
			fuzzy.targetIds = [...new Set([...fuzzy.targetIds, ...group.targetIds])]
			if (!fuzzy.mode && group.mode) fuzzy.mode = group.mode
			fuzzy.comment = fuzzy.comment || group.comment
			fuzzy.signatureFileId = fuzzy.signatureFileId || group.signatureFileId
			continue
		}
		if (group.targetIds.length) {
			merged.set(addSignBatchKey(group), { ...group, targetIds: [...group.targetIds] })
		}
	}
	return [...merged.values()]
}

export function approvalTimelineItemType(tone) {
	if (tone === 'ok') return 'success'
	if (tone === 'bad') return 'danger'
	if (tone === 'warn') return 'warning'
	return 'primary'
}

export function getTimelineIconPath(icon) {
	return TIMELINE_ICON_PATH[icon] || TIMELINE_ICON_PATH['more-filled']
}

/** 底部动作区图标（与轨迹同形，灰色描边） */
export const FOOTER_ACTION_ICON = {
	rollback: 'refresh-left',
	transfer: 'switch',
	addsign: 'circle-plus'
}

const TIMELINE_ICON_PATH_MUTED = {
	'refresh-left': '/static/images/approval-timeline/refresh-left-muted.svg',
	switch: '/static/images/approval-timeline/switch-muted.svg',
	'circle-plus': '/static/images/approval-timeline/circle-plus-muted.svg'
}

export function getFooterActionIconPath(actionKey) {
	const icon = FOOTER_ACTION_ICON[actionKey] || 'more-filled'
	return TIMELINE_ICON_PATH_MUTED[icon] || getTimelineIconPath(icon)
}

export function getTimelineToneColor(tone) {
	return TIMELINE_TONE_COLOR[tone] || TIMELINE_TONE_COLOR.start
}

/** 已办详情「我的处理结果」（对齐 PC approvalResultLabel） */
export function approvalResultLabel(action) {
	return getTaskActionLabel(action) || '-'
}

function resolveHistoryBadge(action, task, name) {
	const key = String(action || '')
	if (key === 'approve') {
		return { badge: '已通过', badgeTone: 'ok', description: '审批通过' }
	}
	if (key === 'auto_approve') {
		return {
			badge: '已通过',
			badgeTone: 'ok',
			description: task?.comment ? `自动通过（${task.comment}）` : '自动通过'
		}
	}
	if (key === 'reject') {
		return { badge: '已拒绝', badgeTone: 'bad', description: '已拒绝' }
	}
	if (key === 'rollback') {
		return { badge: '已退回', badgeTone: 'warn', description: '已退回' }
	}
	if (key === 'transfer') {
		return {
			badge: '已转交',
			badgeTone: 'warn',
			description: task?.transferred_to ? `已转交给 ${name(task.transferred_to)}` : '已转交'
		}
	}
	if (key === 'resubmit') {
		return { badge: '重新提交', badgeTone: 'warn', description: '重新提交' }
	}
	const view = resolveActionView(key)
	return {
		badge: view.label,
		badgeTone: view.tone === 'ok' ? 'ok' : view.tone === 'bad' ? 'bad' : 'warn',
		description: view.label
	}
}

/**
 * 历史记录（对齐 PC buildApprovalTimeline，移动端卡片展示）
 * @returns {Array<{ time: string, headline: string, description: string, badge: string, badgeTone: string, tone: string, icon: string, signatureFileId?: string, comment?: string }>}
 */
export function buildApprovalTimelineItems(instance, userNameMap = {}) {
	const items = []
	const name = (id) => formatPlatformUserName(userNameMap, id)

	if (instance?.initiator_id != null) {
		items.push({
			time: formatApprovalDateTime(instance.started_at || instance.created_at),
			headline: `${name(instance.initiator_id)} / 发起提交`,
			description: '提交申请，发起流程',
			badge: '发起',
			badgeTone: 'start',
			tone: 'start',
			icon: 'promotion'
		})
	}

	const tasks = instance?.tasks || []
	const byId = new Map(tasks.map((task) => [task.id, task]))
	const middle = []

	// 加签：tasks 子任务合并 + add_signs 合并（对齐 PC，非二选一）
	const addSigns = Array.isArray(instance?.add_signs) ? instance.add_signs : []
	const taskGroups = buildAddSignGroupsFromTasks(tasks, byId)
	const signGroups = addSigns.length ? normalizeAddSignRecords(addSigns, tasks, byId) : []
	for (const entry of mergeAddSignGroups(taskGroups, signGroups)) {
		middle.push(buildAddSignTimelineItem(entry, name))
	}

	for (const task of tasks) {
		if (String(task.status || '').toLowerCase() !== 'done' || !task.action) continue
		const action = String(task.action)
		const view = resolveActionView(action)
		const badgeView = resolveHistoryBadge(action, task, name)
		const who = task.sign_mode
			? `${name(task.assignee_id)}（${signLabel(task.sign_mode)}）`
			: name(task.assignee_id)
		middle.push({
			at: task.completed_at || '',
			time: formatApprovalDateTime(task.completed_at),
			headline: `${who} / ${nodeOf(task)}`,
			description: appendComment(badgeView.description, task.comment),
			badge: badgeView.badge,
			badgeTone: badgeView.badgeTone,
			tone: view.tone,
			icon: view.icon,
			signatureFileId: resolveSignatureFileId(task),
			comment: task.comment || ''
		})
	}

	middle.sort((a, b) => String(a.at).localeCompare(String(b.at)))
	items.push(...middle.map(({ at, ...rest }) => rest))

	if (String(instance?.status || '').toLowerCase() === 'revoked') {
		items.push({
			time: formatApprovalDateTime(instance.ended_at),
			headline: `${name(instance.initiator_id)} / 发起人撤回`,
			description: '已撤回',
			badge: '已撤回',
			badgeTone: 'warn',
			tone: 'warn',
			icon: 'remove'
		})
	}

	return items
}
