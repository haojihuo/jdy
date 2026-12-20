import { getH5DeployPath } from './h5-url.js'

/** PC 二维码 / Cube 入口 purpose，与 UniApp 路由一一对应 */
export const UNIAPP_ENTRY_PURPOSE = {
	SYSTEM_ENTRY: 'system_entry',
	CREATE: 'create',
	VIEW_SINGLE: 'view_single',
	VIEW_LIST: 'view_list'
}

const FORM_ENTRY_PATH = '/pages/single/form/page'
const FORM_LIST_PATH = '/pages/single/form/list'
const COLUMN_LIST_PATH = '/pages/column/list'

/**
 * 将 query 值还原为明文（最多解码 2 层，兼容 PC / 路由重复 encode）
 */
export function normalizeQueryValue(value) {
	if (value === undefined || value === null) return ''
	let text = String(value)
	for (let i = 0; i < 2; i += 1) {
		if (!/%[0-9A-Fa-f]{2}/.test(text)) break
		try {
			const decoded = decodeURIComponent(text.replace(/\+/g, ' '))
			if (decoded === text) break
			text = decoded
		} catch {
			break
		}
	}
	return text
}

function filterQueryEntries(params = {}) {
	return Object.entries(params).filter(
		([, value]) => value !== undefined && value !== null && String(value).trim() !== ''
	)
}

/** 解析 query 字符串（每个 key/value 先 decode 一次） */
export function parseRouteQuery(search = '') {
	const query = {}
	const text = String(search || '').replace(/^\?/, '')
	if (!text) return query
	text.split('&').forEach((part) => {
		if (!part) return
		const eq = part.indexOf('=')
		const rawKey = eq >= 0 ? part.slice(0, eq) : part
		const rawValue = eq >= 0 ? part.slice(eq + 1) : ''
		let key = rawKey
		let value = rawValue
		try {
			key = decodeURIComponent(rawKey)
		} catch {
			key = rawKey
		}
		try {
			value = decodeURIComponent(rawValue)
		} catch {
			value = rawValue
		}
		if (key) query[key] = value
	})
	return query
}

/** 解析 H5 hash 路由：#/pages/...?... */
export function parseHashRoute(hash = '') {
	const raw = String(hash || '').replace(/^#/, '').trim()
	if (!raw.startsWith('/pages/')) return null
	const qIndex = raw.indexOf('?')
	const path = qIndex >= 0 ? raw.slice(0, qIndex) : raw
	const search = qIndex >= 0 ? raw.slice(qIndex + 1) : ''
	return { path, query: parseRouteQuery(search) }
}

/** 规范化 hash 路由 query（兼容 PC 二次 encode） */
export function normalizeHashRoute(hash = '') {
	const parsed = parseHashRoute(hash)
	if (!parsed) return ''
	const normalizedQuery = {}
	for (const [key, value] of Object.entries(parsed.query)) {
		normalizedQuery[key] = normalizeQueryValue(value)
	}
	return buildQueryPath(parsed.path, normalizedQuery)
}

/** onLoad options 统一规范化 */
export function normalizeRouteOptions(options = {}) {
	const normalized = {}
	for (const [key, value] of Object.entries(options || {})) {
		if (value === undefined || value === null || String(value) === '') continue
		normalized[key] = normalizeQueryValue(value)
	}
	return normalized
}

/**
 * H5：合并 onLoad options 与地址栏 hash query（uni 路由偶发丢参时兜底）
 */
export function mergeLaunchOptionsFromHash(options = {}) {
	const merged = { ...(options || {}) }

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location?.hash) {
		const parsed = parseHashRoute(window.location.hash)
		if (parsed?.query) {
			for (const [key, value] of Object.entries(parsed.query)) {
				const current = merged[key]
				if (current === undefined || current === null || String(current).trim() === '') {
					merged[key] = value
				}
			}
		}
	}
	// #endif

	return merged
}

/** 字段码固定 qrType */
export const FIELD_CODE_QR_TYPE = 'field'

/** 是否为字段码入口 */
export function isFieldCodeLaunchParams(params = {}) {
	return normalizeQueryValue(params.qrType ?? params.qr_type ?? '') === FIELD_CODE_QR_TYPE
}

/** 字段码 URL：原有表单参数 + qrType + shortCode */
export function pickFieldCodeRouteParams(params = {}) {
	const entry = pickEntryFormRouteParams(params)
	const shortCode = normalizeQueryValue(params.shortCode ?? params.short_code ?? '')
	if (!shortCode) return entry
	return {
		...entry,
		qrType: FIELD_CODE_QR_TYPE,
		shortCode
	}
}

/** 入口码 URL 参数（不含 qrType / shortCode） */
export function pickEntryFormRouteParams(params = {}) {
	const picked = {
		systemId: normalizeQueryValue(params.systemId ?? params.system_id ?? ''),
		columnId: normalizeQueryValue(params.columnId ?? params.column_id ?? ''),
		mode: normalizeQueryValue(params.mode ?? ''),
		recordId: normalizeQueryValue(params.recordId ?? params.record_id ?? ''),
		kind: normalizeQueryValue(params.kind ?? ''),
		formType: normalizeQueryValue(params.formType ?? params.form_type ?? ''),
		source: normalizeQueryValue(params.source ?? ''),
		title: normalizeQueryValue(params.title ?? ''),
		fixture: normalizeQueryValue(params.fixture ?? '')
	}
	const result = {}
	for (const [key, value] of Object.entries(picked)) {
		if (value !== '') result[key] = value
	}
	return result
}

/**
 * H5：按入口类型写回地址栏 hash（字段码=原参数+qrType+shortCode，入口码不含字段码参数）
 */
export function syncFormRouteHashToUrl(launchParams = {}) {
	// #ifdef H5
	if (typeof window === 'undefined' || !window.location) return false
	const parsed = parseHashRoute(window.location.hash)
	if (!parsed?.path?.startsWith('/pages/')) return false

	const queryParams = isFieldCodeLaunchParams(launchParams)
		? pickFieldCodeRouteParams(launchParams)
		: pickEntryFormRouteParams(launchParams)
	const normalized = buildQueryPath(parsed.path, queryParams)
	const current = String(window.location.hash || '').replace(/^#/, '')
	if (!normalized || normalized === current) return false

	const url = new URL(window.location.href)
	url.hash = normalized
	window.history.replaceState(window.history.state, '', url.toString())
	return true
	// #endif
	return false
}

/**
 * H5：将 hash 内 query 修正为单次 encode 并写回地址栏（不依赖 PC 端）
 */
export function syncNormalizedHashToUrl() {
	// #ifdef H5
	if (typeof window === 'undefined' || !window.location) return false
	const current = String(window.location.hash || '').replace(/^#/, '')
	if (!current.startsWith('/pages/')) return false
	const normalized = normalizeHashRoute(window.location.hash)
	if (!normalized || normalized === current) return false
	const url = new URL(window.location.href)
	url.hash = normalized
	window.history.replaceState(window.history.state, '', url.toString())
	return true
	// #endif
	return false
}

/**
 * uni.navigateTo / redirectTo 用页面路径（值不预 encode，避免 H5 路由再次编码成 %25）
 */
export function buildUniappPageUrl(path, params = {}) {
	const normalizedPath = path.startsWith('/') ? path : `/${path}`
	const pairs = filterQueryEntries(params).map(([key, value]) => [
		String(key),
		normalizeQueryValue(value)
	])
	if (!pairs.length) return normalizedPath
	const query = pairs.map(([key, value]) => `${key}=${value}`).join('&')
	return `${normalizedPath}?${query}`
}

/**
 * 拼装 hash 内路径（每个 value 仅 encodeURIComponent 一次，避免 %25 二次编码）
 */
export function buildQueryPath(path, params = {}) {
	const normalizedPath = path.startsWith('/') ? path : `/${path}`
	const pairs = filterQueryEntries(params).map(([key, value]) => [
		String(key),
		normalizeQueryValue(value)
	])
	if (!pairs.length) return normalizedPath
	const query = pairs
		.map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(value)}`)
		.join('&')
	return `${normalizedPath}?${query}`
}

/**
 * 拼装 H5 完整入口 URL：{origin}{deployPath}/?cid=…#/pages/…?…
 */
export function buildUniappH5Url({
	origin = '',
	deployPath = '',
	cid = '',
	hashPath = ''
} = {}) {
	if (!hashPath) return ''
	const baseOrigin = String(origin || '').replace(/\/+$/, '')
	const basePath = deployPath ? `${baseOrigin}${deployPath}/` : `${baseOrigin}/`
	const cidPart = cid ? `?cid=${encodeURIComponent(String(cid))}` : ''
	const hash = hashPath.startsWith('/') ? hashPath : `/${hashPath}`
	return `${basePath}${cidPart}#${hash}`
}

/**
 * 按 purpose 生成 hash 路由（不含 origin / cid）
 */
export function buildUniappEntryHashPath(purpose, params = {}) {
	const systemId = params.systemId ?? params.system_id ?? ''
	const columnId = params.columnId ?? params.column_id ?? ''
	const recordId = params.recordId ?? params.record_id ?? ''
	const systemName = normalizeQueryValue(
		params.systemName ?? params.system_name ?? params.menuTitle ?? ''
	)
	const title = normalizeQueryValue(params.title ?? '')
	const kind = params.kind || 'form'
	const formType = params.formType ?? params.form_type ?? 'normal'
	const source = params.source || 'cube'

	switch (purpose) {
		case UNIAPP_ENTRY_PURPOSE.SYSTEM_ENTRY:
			if (!systemId) return ''
			return buildQueryPath(COLUMN_LIST_PATH, {
				systemId,
				systemName: systemName || title || undefined
			})
		case UNIAPP_ENTRY_PURPOSE.CREATE:
			if (!systemId || !columnId) return ''
			return buildQueryPath(FORM_ENTRY_PATH, {
				systemId,
				columnId,
				mode: 'create',
				kind,
				formType,
				source,
				title: title || undefined
			})
		case UNIAPP_ENTRY_PURPOSE.VIEW_SINGLE:
			if (!systemId || !columnId || !recordId) return ''
			return buildQueryPath(FORM_ENTRY_PATH, {
				systemId,
				columnId,
				mode: 'view',
				recordId,
				kind,
				formType,
				source,
				title: title || undefined
			})
		case UNIAPP_ENTRY_PURPOSE.VIEW_LIST:
			if (!systemId || !columnId) return ''
			return buildQueryPath(FORM_LIST_PATH, {
				systemId,
				columnId,
				title: title || undefined
			})
		default:
			return ''
	}
}

/**
 * PC 生成二维码完整 URL
 * @param {string} purpose - UNIAPP_ENTRY_PURPOSE.*
 * @param {Object} params - 须含 cid；业务字段 systemId / columnId / recordId 等
 * @param {Object} [h5Base] - { origin, deployPath }；H5 内可省略，自动取当前站点
 */
export function buildUniappQrUrl(purpose, params = {}, h5Base = {}) {
	const cid = params.cid ?? params.companyId ?? ''
	const hashPath = buildUniappEntryHashPath(purpose, params)
	if (!hashPath || !cid) return ''

	let origin = h5Base.origin ?? ''
	let deployPath = h5Base.deployPath ?? ''

	// #ifdef H5
	if (!origin && typeof window !== 'undefined' && window.location) {
		origin = window.location.origin
	}
	if (deployPath === '' && typeof window !== 'undefined') {
		deployPath = getH5DeployPath()
	}
	// #endif

	return buildUniappH5Url({ origin, deployPath, cid, hashPath })
}
