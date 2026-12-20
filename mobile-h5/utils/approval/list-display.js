import { onSessionReset } from '@/store/user.js'
import { fetchSystemColumnList } from '@/api/system-column.js'
import { fetchAllMembersCached } from '@/utils/org/org-service.js'

function unwrapItems(payload) {
	if (Array.isArray(payload)) return payload
	if (Array.isArray(payload?.items)) return payload.items
	if (Array.isArray(payload?.list)) return payload.list
	if (Array.isArray(payload?.data)) return payload.data
	return []
}

/** 可访问系统 id → 系统名 */
export function buildApprovalSystemNameMap(systems = []) {
	const map = {}
	for (const system of systems) {
		const id = String(system.id ?? system.system_id ?? '')
		if (!id) continue
		map[id] = system.name || system.title || system.system_name || ''
	}
	return map
}

/** 审批列表时间（本地时区，对齐 PC 东八区展示） */
/** 流程版本号展示为 V1/V2；无版本或历史数据未记录时返回空串 */
export function formatApprovalFlowVersion(version) {
	const n = Number(version)
	if (!Number.isFinite(n) || n <= 0) return ''
	return `V${n}`
}

export function formatApprovalDateTime(value) {
	if (!value) return ''
	const text = String(value).trim()
	// 审批接口给的「2026-12-15 20:27:52」不带时区，其实是 UTC；当成本地时间会早 8 小时。和电脑端一样统一显示北京时间
	const hasZone = /(?:[zZ]|[+-]\d{2}:?\d{2})$/.test(text)
	const date = new Date(hasZone ? text : `${text.replace(' ', 'T')}Z`)
	if (Number.isNaN(date.getTime())) return text
	const bj = new Date(date.getTime() + 8 * 3600 * 1000)
	const pad = (n) => String(n).padStart(2, '0')
	return `${bj.getUTCFullYear()}-${pad(bj.getUTCMonth() + 1)}-${pad(bj.getUTCDate())} ${pad(bj.getUTCHours())}:${pad(bj.getUTCMinutes())}:${pad(bj.getUTCSeconds())}`
}

export function formatPlatformUserName(userNameMap, userId) {
	if (userId == null || userId === '') return ''
	return userNameMap[String(userId)] || `用户#${userId}`
}

let platformUserNameMapLoaded = false
let platformUserNameMapCache = {}
/** @type {Promise<Record<string, string>>|null} */
let platformUserNameMapPromise = null

function mergeMembersIntoMap(map, members = []) {
	for (const member of members) {
		const name = String(member.display_name || member.name || member.user_name || '').trim()
		if (!name) continue
		if (member.user_id != null && member.user_id !== '') {
			map[String(member.user_id)] = name
		}
		if (member.id != null && member.id !== '') {
			map[String(member.id)] = name
		}
	}
	return map
}

/**
 * 组织成员 user_id / iam id → display_name（全量分页，会话内只拉一次）
 * @param {Record<string, string>} [cache]
 */
export async function loadPlatformUserNameMap(cache = {}) {
	if (platformUserNameMapLoaded) {
		return { ...platformUserNameMapCache, ...cache }
	}
	if (platformUserNameMapPromise) {
		await platformUserNameMapPromise
		return { ...platformUserNameMapCache, ...cache }
	}

	platformUserNameMapPromise = (async () => {
		const map = { ...cache }
		const members = await fetchAllMembersCached()
		mergeMembersIntoMap(map, members)
		platformUserNameMapCache = map
		platformUserNameMapLoaded = true
		platformUserNameMapPromise = null
		return map
	})()

	return platformUserNameMapPromise
}

/** 每个 systemId 的 columns 接口会话内只请求一次 */
const systemColumnPayloadCache = new Map()
/** @type {Map<string, Promise<any>>} */
const systemColumnFetchInflight = new Map()
/** 审批接口随单据带回来的栏目名。有它就不必再查栏目列表——那个接口普通员工没权限，每次都白回一个 403 */
const knownColumnNames = new Map()

/** 记下审批接口返回里的栏目名（待办、已办、我发起的、详情都带 column_name） */
export function rememberApprovalColumnNames(rows = []) {
	for (const row of rows) {
		const name = String(row?.column_name ?? '').trim()
		if (name && row.system_id && row.column_id) knownColumnNames.set(`${row.system_id}:${row.column_id}`, name)
	}
}

// 换人 / 换企业：人名和栏目名都不能沿用上一个人的
onSessionReset(() => {
	platformUserNameMapLoaded = false
	platformUserNameMapCache = {}
	platformUserNameMapPromise = null
	systemColumnPayloadCache.clear()
	systemColumnFetchInflight.clear()
	knownColumnNames.clear()
})

async function fetchSystemColumnsCached(systemId) {
	const sid = String(systemId)
	if (systemColumnPayloadCache.has(sid)) {
		return systemColumnPayloadCache.get(sid)
	}
	if (systemColumnFetchInflight.has(sid)) {
		return systemColumnFetchInflight.get(sid)
	}

	const promise = fetchSystemColumnList(sid)
		.then((payload) => {
			systemColumnPayloadCache.set(sid, payload)
			systemColumnFetchInflight.delete(sid)
			return payload
		})
		.catch((err) => {
			systemColumnFetchInflight.delete(sid)
			throw err
		})

	systemColumnFetchInflight.set(sid, promise)
	return promise
}

/**
 * (systemId, columnId) → 栏目名
 * @param {{ systemId: string|number, columnId: string|number }[]} pairs
 * @param {Record<string, string>} [cache]
 */
export async function loadApprovalColumnNameMap(pairs = [], cache = {}) {
	const map = { ...cache }
	const bySystem = new Map()

	for (const pair of pairs) {
		const systemId = String(pair.systemId ?? '')
		const columnId = String(pair.columnId ?? '')
		if (!systemId || !columnId) continue
		const key = `${systemId}:${columnId}`
		if (!map[key] && knownColumnNames.has(key)) map[key] = knownColumnNames.get(key)
		if (map[key]) continue
		if (!bySystem.has(systemId)) bySystem.set(systemId, new Set())
		bySystem.get(systemId).add(columnId)
	}

	await Promise.all(
		[...bySystem.keys()].map(async (systemId) => {
			try {
				const payload = await fetchSystemColumnsCached(systemId)
				const columns = unwrapItems(payload)
				const needed = bySystem.get(systemId)
				for (const column of columns) {
					const columnId = String(column.id ?? column.column_id ?? '')
					if (!needed.has(columnId)) continue
					map[`${systemId}:${columnId}`] = column.name || column.title || ''
				}
			} catch {
				// 单个系统栏目拉取失败不影响其它系统
			}
		})
	)

	return map
}

/**
 * 将审批列表 raw 行补全为展示字段（对齐 PC form-display / initiated/index.vue）
 * @param {'default'|'initiated'} [options.listKind]
 */
export function enrichApprovalListItems(items = [], maps = {}, options = {}) {
	const { columnNameMap = {}, userNameMap = {}, systemNameMap = {} } = maps
	const listKind = options.listKind || 'default'

	return items.map((item) => {
		const systemId = String(item.systemId || '')
		const columnId = String(item.columnId || '')
		const columnKey = `${systemId}:${columnId}`
		const instanceId = item.instance_id || ''
		const initiatorId = item._initiator_id

		const project_name = columnNameMap[columnKey]
			|| (instanceId ? `审批 #${instanceId}` : '')
		const applicant = listKind === 'initiated'
			? ''
			: formatPlatformUserName(userNameMap, initiatorId)

		const pendingIds = item._pending_assignee_ids || []
		const current_handlers = pendingIds.length
			? pendingIds.map((id) => formatPlatformUserName(userNameMap, id)).join('、')
			: '-'

		const system_name = systemNameMap[systemId] || (systemId ? `系统#${systemId}` : '')
		const start_time = formatApprovalDateTime(item._raw_time || item.start_time)

		return {
			...item,
			project_name,
			applicant,
			start_time,
			_system_name: system_name,
			_current_handlers: current_handlers
		}
	})
}
