import { fetchMyTaskCount, fetchMyTasks } from '@/api/approval.js'

export const APPROVAL_HOME_BADGE_SEED_KEY = 'approval_home_badge_seed'

/** 列表页返回首页时写入，供首页立即展示角标 */
export function saveApprovalHomeBadgeSeed({ todoCount = 0, ccUnreadCount = 0 } = {}) {
	try {
		uni.setStorageSync(APPROVAL_HOME_BADGE_SEED_KEY, {
			todoCount: Math.max(0, Math.floor(Number(todoCount) || 0)),
			ccUnreadCount: Math.max(0, Math.floor(Number(ccUnreadCount) || 0))
		})
	} catch {
		// ignore
	}
}

function parseHomeBadgeSeed(raw) {
	if (!raw || typeof raw !== 'object') return null
	return {
		todoCount: Math.max(0, Math.floor(Number(raw.todoCount) || 0)),
		ccUnreadCount: Math.max(0, Math.floor(Number(raw.ccUnreadCount) || 0))
	}
}

/** 读取列表写入的角标（不清除），供首页 onShow 同步展示 */
export function peekApprovalHomeBadgeSeed() {
	try {
		return parseHomeBadgeSeed(uni.getStorageSync(APPROVAL_HOME_BADGE_SEED_KEY))
	} catch {
		return null
	}
}

/** 读取并清除列表带入的角标；无缓存时返回 null */
export function consumeApprovalHomeBadgeSeed() {
	try {
		const seed = parseHomeBadgeSeed(uni.getStorageSync(APPROVAL_HOME_BADGE_SEED_KEY))
		uni.removeStorageSync(APPROVAL_HOME_BADGE_SEED_KEY)
		return seed
	} catch {
		return null
	}
}

/** 角标最大显示 99，超出显示 99+ */
export function formatApprovalBadgeCount(count) {
	const num = Number(count)
	if (!Number.isFinite(num) || num <= 0) return ''
	return num > 99 ? '99+' : String(Math.floor(num))
}

function pickCount(data, keys = []) {
	if (data == null) return null
	if (typeof data === 'number') {
		return Number.isFinite(data) ? Math.floor(data) : null
	}
	if (typeof data !== 'object') return null
	for (const key of keys) {
		const raw = data[key]
		const num = Number(raw)
		if (Number.isFinite(num) && num >= 0) {
			return Math.floor(num)
		}
	}
	return null
}

function unwrapList(payload) {
	if (Array.isArray(payload)) return payload
	if (Array.isArray(payload?.items)) return payload.items
	if (Array.isArray(payload?.list)) return payload.list
	if (Array.isArray(payload?.data)) return payload.data
	return []
}

function parseListTotal(payload) {
	const total = pickCount(payload, ['total', 'count', 'total_count'])
	if (total != null) return total
	const nested = payload?.data
	if (nested && typeof nested === 'object' && !Array.isArray(nested)) {
		const nestedTotal = pickCount(nested, ['total', 'count', 'total_count'])
		if (nestedTotal != null) return nestedTotal
	}
	return null
}

function resolveSystemIds(systems = []) {
	return systems.map((item) => item.id || item.system_id).filter(Boolean).join(',')
}

async function fetchCcUnreadCountFallback(systemIds = '') {
	const params = {
		status: 'all',
		task_type: 'cc',
		is_read: 0,
		page: 1,
		page_size: 1
	}
	if (systemIds) {
		params.system_ids = systemIds
	}

	const payload = await fetchMyTasks(params)
	const total = parseListTotal(payload)
	if (total != null) return total

	return unwrapList(payload).filter((row) => {
		if (row?.read_at) return false
		return Number(row?.is_read ?? 0) === 0
	}).length
}

/**
 * 首页 / 列表 Tab 角标：我的待办总数 + 抄送未读数
 */
export async function loadApprovalNavBadges({ accessibleSystems = [] } = {}) {
	let todoCount = 0
	let ccUnreadCount = 0

	try {
		const countPayload = await fetchMyTaskCount()
		todoCount = pickCount(countPayload, ['count', 'total', 'pending_count', 'todo_count']) ?? 0

		ccUnreadCount = pickCount(countPayload, [
			'cc_unread_count',
			'cc_unread',
			'unread_cc_count',
			'cc_count_unread'
		]) ?? 0
	} catch {
		todoCount = 0
		ccUnreadCount = 0
	}

	if (ccUnreadCount <= 0) {
		try {
			const systemIds = resolveSystemIds(accessibleSystems)
			if (systemIds) {
				ccUnreadCount = await fetchCcUnreadCountFallback(systemIds)
			}
		} catch {
			ccUnreadCount = 0
		}
	}

	return {
		todoCount: Math.max(0, todoCount),
		ccUnreadCount: Math.max(0, ccUnreadCount)
	}
}

export function buildApprovalBadgeChangeLines(current = {}, next = {}) {
	const lines = []
	const curTodo = Math.max(0, Math.floor(Number(current.todoCount) || 0))
	const nextTodo = Math.max(0, Math.floor(Number(next.todoCount) || 0))
	const curCc = Math.max(0, Math.floor(Number(current.ccUnreadCount) || 0))
	const nextCc = Math.max(0, Math.floor(Number(next.ccUnreadCount) || 0))

	if (curTodo !== nextTodo) {
		lines.push(`我的待办：${curTodo} → ${nextTodo}`)
	}
	if (curCc !== nextCc) {
		lines.push(`抄送未读：${curCc} → ${nextCc}`)
	}
	return lines
}
