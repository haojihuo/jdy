/** 组织/成员字段：值解析、scope 过滤、展示工具（对齐 PC member/department-field-utils） */

export const ORG_MEMBER_TYPES = new Set(['member_picker', 'member_multi'])
export const ORG_DEPT_TYPES = new Set(['department_picker', 'department_multi'])

const MEMBER_AVATAR_COLORS = ['#f56c6c', '#e6a23c', '#409eff', '#67c23a', '#909399', '#9b59b6']

export function isMemberFieldType(type) {
	return ORG_MEMBER_TYPES.has(type)
}

export function isDeptFieldType(type) {
	return ORG_DEPT_TYPES.has(type)
}

export function isMemberMultiple(field) {
	return field?.type === 'member_multi'
}

export function isDeptMultiple(field) {
	return field?.type === 'department_multi'
}

export function getMemberSpecialSettings(field) {
	const ss = field?.specialSettings || {}
	return {
		buttonText: typeof ss.buttonText === 'string' && ss.buttonText.trim() ? ss.buttonText.trim() : '选择成员',
		scope: ss.scope || 'all_members',
		allowSelf: ss.allowSelf !== false,
		relatedDepartmentFieldId: String(ss.relatedDepartmentFieldId || ''),
		customScopeMembers: Array.isArray(ss.customScopeMembers) ? ss.customScopeMembers : [],
		defaultCurrentAccount: ss.defaultCurrentAccount === true,
		maxCount: Number.isFinite(Number(ss.maxCount)) && Number(ss.maxCount) > 0 ? Number(ss.maxCount) : null
	}
}

export function getDeptSpecialSettings(field) {
	const ss = field?.specialSettings || {}
	let maxCount = Number(ss.maxCount)
	if (!Number.isFinite(maxCount) || maxCount < 1) maxCount = 50
	if (maxCount > 500) maxCount = 500
	return {
		buttonText: typeof ss.buttonText === 'string' && ss.buttonText.trim() ? ss.buttonText.trim() : '选择部门',
		scope: ss.scope || 'all',
		maxCount,
		allowSelectParent: ss.allowSelectParent !== false,
		defaultCurrentDepartment: ss.defaultCurrentDepartment === true
	}
}

function parseJsonMaybe(text) {
	if (typeof text !== 'string') return null
	const trimmed = text.trim()
	if (!trimmed.startsWith('{') && !trimmed.startsWith('[')) return null
	try {
		return JSON.parse(trimmed)
	} catch (e) {
		return null
	}
}

function normalizeOrgItem(raw) {
	if (!raw || typeof raw !== 'object') return null
	const id = raw.id ?? raw.value
	const name = raw.name ?? raw.label ?? raw.display_name
	if (id === undefined || id === null || id === '') return null
	return {
		id: String(id),
		name: String(name || id),
		...(raw.path != null && raw.path !== '' ? { path: String(raw.path) } : {})
	}
}

/** 解析成员值：单选 null | {id,name}；多选 [] */
export function parseMemberValue(value, multiple) {
	if (multiple) {
		if (Array.isArray(value)) {
			return value.map((item) => {
				if (typeof item === 'string') {
					const parsed = parseJsonMaybe(item)
					if (parsed) return normalizeOrgItem(parsed)
					return { id: item, name: item }
				}
				return normalizeOrgItem(item)
			}).filter(Boolean)
		}
		if (typeof value === 'string' && value.trim()) {
			const parsed = parseJsonMaybe(value)
			if (Array.isArray(parsed)) return parseMemberValue(parsed, true)
			if (parsed) return [normalizeOrgItem(parsed)].filter(Boolean)
			return [{ id: value, name: value }]
		}
		return []
	}
	if (value === null || value === undefined || value === '') return null
	if (typeof value === 'string') {
		const parsed = parseJsonMaybe(value)
		if (parsed) return normalizeOrgItem(parsed)
		return { id: value, name: value }
	}
	return normalizeOrgItem(value)
}

/** 解析部门值 */
export function parseDeptValue(value, multiple) {
	return parseMemberValue(value, multiple)
}

export function normalizeMemberSubmitValue(field, raw) {
	const multiple = isMemberMultiple(field)
	const parsed = parseMemberValue(raw, multiple)
	if (multiple) {
		return parsed.map((item) => ({ id: String(item.id), name: String(item.name) }))
	}
	if (!parsed) return null
	return { id: String(parsed.id), name: String(parsed.name) }
}

export function normalizeDeptSubmitValue(field, raw) {
	const multiple = isDeptMultiple(field)
	const parsed = parseDeptValue(raw, multiple)
	if (multiple) {
		return parsed.map((item) => {
			const next = { id: String(item.id), name: String(item.name) }
			if (item.path) next.path = String(item.path)
			return next
		})
	}
	if (!parsed) return null
	const next = { id: String(parsed.id), name: String(parsed.name) }
	if (parsed.path) next.path = String(parsed.path)
	return next
}

export function isEmptyOrgValue(field, value) {
	if (isMemberFieldType(field?.type) || isDeptFieldType(field?.type)) {
		const multiple = isMemberMultiple(field) || isDeptMultiple(field)
		const parsed = isMemberFieldType(field?.type)
			? parseMemberValue(value, multiple)
			: parseDeptValue(value, multiple)
		if (multiple) return !parsed.length
		return !parsed
	}
	return false
}

export function memberDtoToValue(dto) {
	if (!dto) return null
	return {
		id: String(dto.id),
		name: String(dto.display_name || dto.name || dto.id)
	}
}

export function deptDtoToValue(node) {
	if (!node) return null
	return {
		id: String(node.id),
		name: String(node.name || node.id),
		path: node.path ? String(node.path) : String(node.name || node.id)
	}
}

export function avatarInitial(name) {
	const text = String(name || '').trim()
	if (!text) return '?'
	return text.slice(0, 1)
}

export function avatarColorFromName(name) {
	const text = String(name || '')
	let hash = 0
	for (let i = 0; i < text.length; i++) {
		hash = (hash * 31 + text.charCodeAt(i)) >>> 0
	}
	return MEMBER_AVATAR_COLORS[hash % MEMBER_AVATAR_COLORS.length]
}

export function flattenDeptTree(nodes, depth = 0, parentPath = '') {
	const list = []
	;(nodes || []).forEach((node) => {
		const path = node.path || (parentPath ? `${parentPath}/${node.name}` : node.name)
		list.push({ ...node, depth, path, children: node.children || [] })
		if (node.children?.length) {
			list.push(...flattenDeptTree(node.children, depth + 1, path))
		}
	})
	return list
}

export function collectDeptSubtreeIds(node) {
	const ids = new Set([String(node.id)])
	;(node.children || []).forEach((child) => {
		collectDeptSubtreeIds(child).forEach((id) => ids.add(id))
	})
	return ids
}

function findDeptNodeById(nodes, id) {
	const target = String(id)
	for (const node of nodes || []) {
		if (String(node.id) === target) return node
		const found = findDeptNodeById(node.children, target)
		if (found) return found
	}
	return null
}

/** 按 scope 裁剪部门树（对齐 PC filterDepartmentTreeByScope） */
export function filterDeptTreeByScope(tree, scope, primaryDeptId) {
	const items = Array.isArray(tree) ? tree : []
	if (scope === 'all' || !primaryDeptId) return items
	const node = findDeptNodeById(items, primaryDeptId)
	if (!node) {
		if (scope === 'current' || scope === 'current_and_sub') return []
		return items
	}
	if (scope === 'current') return [{ ...node, children: [] }]
	if (scope === 'current_and_sub') return [node]
	return items
}

/** custom 白名单：接口池 + schema 缺项合成候选 */
export function mergeCustomScopeMembers(apiMembers, customScopeMembers) {
	const allowed = (customScopeMembers || []).map((m) => normalizeOrgItem(m)).filter(Boolean)
	if (!allowed.length) return []
	const apiMap = new Map((apiMembers || []).map((m) => [String(m.id), m]))
	return allowed.map((item) => {
		const fromApi = apiMap.get(String(item.id))
		if (fromApi) return fromApi
		return {
			id: item.id,
			display_name: item.name,
			name: item.name
		}
	})
}

export function normalizeMemberIdentityIds(identity) {
	if (!identity) return new Set()
	if (identity instanceof Set) return identity
	if (Array.isArray(identity)) {
		return new Set(identity.map((id) => String(id)).filter(Boolean))
	}
	return new Set([String(identity)])
}

/** 判断成员是否为当前登录用户（比对 iam id / user_id） */
export function isSelfOrgMember(member, identity) {
	const ids = normalizeMemberIdentityIds(identity)
	if (!member || !ids.size) return false
	if (ids.has(String(member.id))) return true
	if (member.user_id != null && ids.has(String(member.user_id))) return true
	return false
}

function applyAllowSelfFilter(members, settings, identity) {
	if (settings.allowSelf === false) {
		const ids = normalizeMemberIdentityIds(identity)
		if (ids.size) {
			return (members || []).filter((m) => !isSelfOrgMember(m, ids))
		}
	}
	return members || []
}

/** 对齐 PC：all_members 且允许选自己时，不校验/不清已选值 */
export function shouldSkipMemberScopeValuePrune(settings) {
	const scope = settings?.scope || 'all_members'
	return scope === 'all_members' && settings?.allowSelf !== false
}

/** 构建成员候选池（含 custom 合成、scope、allowSelf） */
export function buildMemberScopePool(apiMembers, settings, formModel, fields, currentMemberIdentity, deptTree) {
	const scope = settings.scope || 'all_members'
	let list
	if (scope === 'custom') {
		list = mergeCustomScopeMembers(apiMembers, settings.customScopeMembers)
	} else {
		list = filterMembersByScope(apiMembers, settings, formModel, fields, currentMemberIdentity, deptTree)
		return list
	}
	return applyAllowSelfFilter(list, settings, currentMemberIdentity)
}

/** 剔除不在当前候选池内的已选值（可编辑态；只读跳过） */
export function pruneMemberValueByScope(value, multiple, allowedPool) {
	const allowedIds = new Set((allowedPool || []).map((m) => String(m.id)))
	if (multiple) {
		return parseMemberValue(value, true).filter((item) => allowedIds.has(String(item.id)))
	}
	const single = parseMemberValue(value, false)
	if (!single || !allowedIds.has(String(single.id))) return null
	return single
}

export function resolveLinkedDepartmentValue(formModel, relatedDepartmentFieldId) {
	if (!relatedDepartmentFieldId || !formModel) return null
	const raw = formModel[relatedDepartmentFieldId]
	if (!raw) return null
	if (Array.isArray(raw)) {
		return raw.map((item) => normalizeOrgItem(item)).filter(Boolean)
	}
	return normalizeOrgItem(raw)
}

/** custom 白名单：侧栏仅保留子树内至少有一名可选成员的部门（对齐 PC） */
export function buildCustomScopeDeptNavTree(fullTree, scopedMembers) {
	const members = scopedMembers || []
	if (!members.length) return []

	function pruneNode(node) {
		const subtreeIds = collectDeptSubtreeIds(node)
		const hasScoped = members.some((m) => memberInDepartments(m, subtreeIds))
		if (!hasScoped) return null
		const children = (node.children || [])
			.map((child) => pruneNode(child))
			.filter(Boolean)
		return { ...node, children }
	}

	return (fullTree || []).map((node) => pruneNode(node)).filter(Boolean)
}

/** 部门字段联动时，左侧导航只展示关联部门及其子树（对齐 PC org 侧栏） */
export function buildLinkedDeptNavTree(fullTree, linkedValue) {
	if (!linkedValue) return []
	const linkedList = Array.isArray(linkedValue) ? linkedValue : [linkedValue]
	const seen = new Set()
	const roots = []
	for (const dept of linkedList) {
		if (!dept?.id || seen.has(String(dept.id))) continue
		seen.add(String(dept.id))
		const node = findDeptNodeById(fullTree, dept.id)
		if (node) {
			roots.push(node)
		} else {
			roots.push({
				id: String(dept.id),
				name: String(dept.name || dept.id),
				children: []
			})
		}
	}
	return roots
}

function memberInDepartments(member, deptIds) {
	const idSet = new Set(Array.from(deptIds).map(String))
	if (member.primary_dept_id != null && idSet.has(String(member.primary_dept_id))) return true
	const departments = member.departments || []
	return departments.some((d) => idSet.has(String(d.dept_id)))
}

/** 按部门（含子部门）过滤成员 */
export function filterMembersByDeptId(members, deptId, deptTree) {
	if (!deptId) return Array.isArray(members) ? [...members] : []
	const node = findDeptNodeById(deptTree, deptId)
	if (!node) {
		const id = String(deptId)
		return (members || []).filter((m) => String(m.primary_dept_id) === id)
	}
	const deptIds = collectDeptSubtreeIds(node)
	return (members || []).filter((m) => memberInDepartments(m, deptIds))
}

/** 按姓名/工号本地搜索 */
export function filterMembersByKeyword(members, keyword) {
	const kw = String(keyword || '').trim().toLowerCase()
	if (!kw) return Array.isArray(members) ? [...members] : []
	return (members || []).filter((m) => {
		const name = String(m.display_name || m.name || '').toLowerCase()
		const empNo = String(m.employee_no || '').toLowerCase()
		return name.includes(kw) || empNo.includes(kw)
	})
}

/** 前端 scope 过滤成员列表 */
export function filterMembersByScope(members, settings, formModel, fields, currentMemberIdentity, deptTree) {
	let list = Array.isArray(members) ? [...members] : []
	const scope = settings.scope || 'all_members'

	if (scope === 'custom') {
		list = mergeCustomScopeMembers(list, settings.customScopeMembers)
	} else if (scope === 'by_department_field') {
		const linked = resolveLinkedDepartmentValue(formModel, settings.relatedDepartmentFieldId)
		if (!linked) return []
		const deptIds = new Set()
		const linkedList = Array.isArray(linked) ? linked : [linked]
		linkedList.forEach((dept) => {
			deptIds.add(String(dept.id))
			const node = findDeptNodeById(deptTree, dept.id)
			if (node) collectDeptSubtreeIds(node).forEach((id) => deptIds.add(id))
		})
		list = list.filter((m) => memberInDepartments(m, deptIds))
	}

	return applyAllowSelfFilter(list, settings, currentMemberIdentity)
}

export function isDeptNodeSelectable(node, allowSelectParent) {
	if (allowSelectParent) return true
	return !(node.children && node.children.length > 0)
}

/** 当前 scope 树内可点击选中的部门 id 集合 */
export function getSelectableDeptIds(scopedTree, allowSelectParent) {
	const ids = new Set()
	for (const node of flattenDeptTree(scopedTree)) {
		if (isDeptNodeSelectable(node, allowSelectParent)) {
			ids.add(String(node.id))
		}
	}
	return ids
}

/** 剔除不在当前 scope / allowSelectParent 内的已选值（可编辑态；只读跳过） */
export function pruneDeptValueByScope(value, multiple, scopedTree, allowSelectParent) {
	const allowedIds = getSelectableDeptIds(scopedTree, allowSelectParent)
	if (multiple) {
		return parseDeptValue(value, true).filter((item) => allowedIds.has(String(item.id)))
	}
	const single = parseDeptValue(value, false)
	if (!single || !allowedIds.has(String(single.id))) return null
	return single
}

export function formatMemberSubtitle(member) {
	const dept = member.primary_department_name
		|| (member.departments || []).find((d) => d.is_primary)?.dept_name
		|| (member.departments || [])[0]?.dept_name
		|| ''
	const parts = [dept, member.employee_no ? String(member.employee_no) : ''].filter(Boolean)
	return parts.join(' / ')
}
