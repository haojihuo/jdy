import { getOrgDeptTree, getOrgMembers } from '@/api/org.js'
import {
	memberDtoToValue,
	deptDtoToValue,
	buildMemberScopePool
} from '@/utils/field/org-field.js'
import { onSessionReset, useUserStore } from '@/store/user.js'

let deptTreeCache = null
let deptTreePromise = null

const membersCache = new Map()
const membersInflight = new Map()

let currentMemberCache = null
let currentMemberPromise = null

function membersCacheKey(params) {
	return JSON.stringify({
		page: params.page || 1,
		page_size: params.page_size || 50,
		dept_id: params.dept_id ?? '',
		keyword: params.keyword ?? ''
	})
}

/** 部门树：全页会话级缓存 + 并发合并 */
export function fetchDeptTreeCached(options = {}) {
	if (options.refresh) {
		deptTreeCache = null
		deptTreePromise = null
	}
	if (deptTreeCache) return Promise.resolve(deptTreeCache)
	if (deptTreePromise) return deptTreePromise
	deptTreePromise = getOrgDeptTree(options.includeMemberCount ? { include_member_count: 1 } : {})
		.then((res) => {
			const items = res?.items || res || []
			deptTreeCache = Array.isArray(items) ? items : []
			deptTreePromise = null
			return deptTreeCache
		})
		.catch((err) => {
			deptTreePromise = null
			throw err
		})
	return deptTreePromise
}

/** 成员列表：按 query 缓存 + 并发合并 */
export function fetchMembersCached(params = {}, options = {}) {
	const key = membersCacheKey(params)
	if (!options.refresh && membersCache.has(key)) {
		return Promise.resolve(membersCache.get(key))
	}
	if (membersInflight.has(key)) return membersInflight.get(key)

	const promise = getOrgMembers({
		page: params.page || 1,
		page_size: params.page_size || 50,
		dept_id: params.dept_id,
		keyword: params.keyword,
		permission_level: params.permission_level
	})
		.then((res) => {
			const data = {
				items: Array.isArray(res?.items) ? res.items : [],
				total: Number(res?.total) || 0,
				page: Number(res?.page) || 1,
				page_size: Number(res?.page_size) || 50
			}
			membersCache.set(key, data)
			membersInflight.delete(key)
			return data
		})
		.catch((err) => {
			membersInflight.delete(key)
			throw err
		})

	membersInflight.set(key, promise)
	return promise
}

/** 分页拉取全部成员（全选等场景：有多少拉多少） */
export async function fetchAllMembersCached(params = {}) {
	const pageSize = 100
	let page = 1
	let all = []
	let total = Infinity
	while (all.length < total) {
		const res = await fetchMembersCached({ ...params, page, page_size: pageSize })
		all = all.concat(res.items || [])
		total = res.total || all.length
		if (!res.items?.length) break
		page += 1
		if (page > 200) break
	}
	return all
}

/** 拉取当前查询条件下、经 scope 过滤后的全部可选成员 */
export async function fetchAllMembersInScope(settings, context = {}) {
	const {
		formModel = {},
		fields = [],
		currentMemberIdentity = null,
		deptTree = [],
		deptId = '',
		keyword = '',
		members = null
	} = context

	const all = Array.isArray(members)
		? members
		: await fetchAllMembersCached({
			dept_id: deptId || undefined,
			keyword: keyword || undefined
		})
	return buildMemberScopePool(
		all,
		settings,
		formModel,
		fields,
		currentMemberIdentity || getCurrentMemberIdentityIds(),
		deptTree
	)
}

function matchCurrentUser(member, userInfo) {
	if (!member || !userInfo) return false

	// auth/me 的 user_id 只比对 org member.user_id，不能与 member.id(iam) 混比
	const loginUserId = userInfo.user_id ?? userInfo.userId ?? userInfo.uid
	if (loginUserId != null && loginUserId !== '' && member.user_id != null) {
		if (String(member.user_id) === String(loginUserId)) return true
	}

	const iamUserId = userInfo.iam_user_id
	if (iamUserId != null && iamUserId !== '') {
		if (String(member.id) === String(iamUserId)) return true
	}

	// userInfo.id 与 user_id 不同时才视为 iam id（避免 207 误命中 id=207 的他人）
	const genericId = userInfo.id
	if (
		genericId != null
		&& genericId !== ''
		&& String(genericId) !== String(loginUserId ?? '')
	) {
		if (String(member.id) === String(genericId)) return true
	}

	const name = userInfo.name || userInfo.username || userInfo.realname || userInfo.nickname
	if (name) {
		const display = String(member.display_name || member.name || '')
		if (display === String(name)) return true
	}

	return false
}

function cacheCurrentMemberDto(matched) {
	if (!matched) {
		currentMemberCache = null
		return null
	}
	currentMemberCache = memberDtoToValue(matched)
	if (matched.user_id != null) {
		currentMemberCache._userId = String(matched.user_id)
	}
	if (matched.primary_dept_id) {
		currentMemberCache._primaryDeptId = String(matched.primary_dept_id)
		currentMemberCache._primaryDeptName = matched.primary_department_name || ''
	}
	return currentMemberCache
}

/** 登录态兜底：仅当有 iam id 时使用；禁止把 user_id 当成 member.id 提交 */
function buildCurrentMemberFromUserInfo(userInfo) {
	if (!userInfo) return null
	const loginUserId = userInfo.user_id ?? userInfo.userId ?? userInfo.uid
	const iamId = userInfo.iam_user_id
		?? (userInfo.id != null && String(userInfo.id) !== String(loginUserId ?? '') ? userInfo.id : null)
	const name = userInfo.name || userInfo.username || userInfo.realname || userInfo.nickname
	if (!iamId || !name) return null
	currentMemberCache = {
		id: String(iamId),
		name: String(name)
	}
	if (loginUserId != null && loginUserId !== '') {
		currentMemberCache._userId = String(loginUserId)
	}
	const deptId = userInfo.primary_dept_id ?? userInfo.primaryDeptId
	const deptName = userInfo.primary_department_name || userInfo.primary_dept_name || userInfo.dept_name || ''
	if (deptId) {
		currentMemberCache._primaryDeptId = String(deptId)
		currentMemberCache._primaryDeptName = String(deptName || deptId)
	}
	return currentMemberCache
}

/** 分页查找当前用户，命中即停（避免为默认值拉全量成员） */
async function findCurrentMemberInOrgPages(userInfo) {
	const pageSize = 100
	for (let page = 1; page <= 100; page += 1) {
		const res = await fetchMembersCached({ page, page_size: pageSize })
		const items = res.items || []
		const matched = items.find((m) => matchCurrentUser(m, userInfo))
		if (matched) return matched
		const total = Number(res.total) || 0
		if (!items.length || page * pageSize >= total) break
	}
	return null
}

/** 当前用户身份 id 集合（iam id + user_id），供 allowSelf 过滤 */
export function getCurrentMemberIdentityIds() {
	const ids = new Set()
	if (currentMemberCache?.id) ids.add(String(currentMemberCache.id))
	if (currentMemberCache?._userId) ids.add(String(currentMemberCache._userId))
	const userStore = useUserStore()
	const ui = userStore.userInfo
	if (ui) {
		const loginUserId = ui.user_id ?? ui.userId ?? ui.uid
		if (loginUserId != null && loginUserId !== '') ids.add(String(loginUserId))
		if (ui.iam_user_id != null && ui.iam_user_id !== '') ids.add(String(ui.iam_user_id))
		if (
			ui.id != null
			&& ui.id !== ''
			&& String(ui.id) !== String(loginUserId ?? '')
		) {
			ids.add(String(ui.id))
		}
	}
	return ids
}

/** 当前登录成员（iam_user_id + 主部门） */
export function fetchCurrentMemberCached(options = {}) {
	if (!options.refresh && currentMemberCache) {
		return Promise.resolve(currentMemberCache)
	}
	if (currentMemberPromise) return currentMemberPromise

	const userStore = useUserStore()
	const resolveCurrent = (items) => {
		const matched = Array.isArray(items)
			? items.find((m) => matchCurrentUser(m, userStore.userInfo))
			: null
		return cacheCurrentMemberDto(matched) || buildCurrentMemberFromUserInfo(userStore.userInfo)
	}

	const loader = Array.isArray(options.members)
		? Promise.resolve(options.members)
		: findCurrentMemberInOrgPages(userStore.userInfo)

	currentMemberPromise = loader
		.then((result) => {
			currentMemberPromise = null
			if (result && typeof result === 'object' && result.id && (result.display_name || result.name)) {
				return cacheCurrentMemberDto(result) || buildCurrentMemberFromUserInfo(userStore.userInfo)
			}
			return resolveCurrent(result)
		})
		.catch((err) => {
			currentMemberPromise = null
			throw err
		})

	return currentMemberPromise
}

export function getCachedDeptTree() {
	return deptTreeCache
}

export function clearOrgServiceCache() {
	deptTreeCache = null
	deptTreePromise = null
	membersCache.clear()
	membersInflight.clear()
	currentMemberCache = null
	currentMemberPromise = null
}

onSessionReset(clearOrgServiceCache)

export function getPrimaryDeptFromCurrentMember() {
	if (!currentMemberCache) return null
	return {
		id: currentMemberCache._primaryDeptId || '',
		name: currentMemberCache._primaryDeptName || '',
		path: currentMemberCache._primaryDeptName || ''
	}
}

export { memberDtoToValue, deptDtoToValue }
