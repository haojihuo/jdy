import request from '@/utils/core/request.js'
import { getCrontabApiBaseUrl } from '@/utils/core/config.js'
import { formatMessageSendTime } from '@/utils/message/send-time.js'
import { mapMyMessageItem } from '@/utils/message/my-message-map.js'

export { formatMessageSendTime }

const BADGE_KEYS = ['attention', 'unreadOnly', 'unread_only', 'pendingConfirm', 'pending_confirm']

function toCount(value) {
	const count = Number(value)
	if (!Number.isFinite(count) || count < 0) return 0
	return Math.floor(count)
}

function toBool(value) {
	if (value === true || value === 1 || value === '1') return true
	if (value === false || value === 0 || value === '0') return false
	return !!value
}

function hasBadgeFields(source) {
	if (!source || typeof source !== 'object') return false
	return BADGE_KEYS.some((key) => source[key] !== undefined && source[key] !== null && source[key] !== '')
}

function pickBadgeSource(body) {
	if (!body || typeof body !== 'object') return {}
	const data = body.data
	if (data && typeof data === 'object' && !Array.isArray(data)) {
		if (hasBadgeFields(data)) return data
		if (data.data && typeof data.data === 'object' && hasBadgeFields(data.data)) return data.data
	}
	return body
}

function assertCrontabResponse(body, fallbackMessage = '请求失败') {
	if (!body || typeof body !== 'object') {
		throw new Error(fallbackMessage)
	}
	if (body.ok === false) {
		throw new Error(body.message || body.msg || body.error || fallbackMessage)
	}
	if (!Object.prototype.hasOwnProperty.call(body, 'code')) return
	const code = Number(body.code)
	if (code === 200 || code === 0 || code === 1) return
	if (Array.isArray(body.list) || body.total !== undefined) return
	if (hasBadgeFields(pickBadgeSource(body))) return
	throw new Error(body.message || body.msg || fallbackMessage)
}

function unwrapCrontabData(body) {
	if (!body || typeof body !== 'object') return body
	if (body.data !== undefined && body.data !== null && typeof body.data === 'object' && !Array.isArray(body.data)) {
		return body.data
	}
	return body
}

async function crontabPost(action, data = {}) {
	const body = await request({
		url: `${getCrontabApiBaseUrl()}/Api.${action}`,
		method: 'POST',
		header: {
			'content-type': 'application/json'
		},
		data,
		raw: true,
		// 消息中心是独立服务，它拒绝 token 不代表平台登录态失效（如测试环境 token 在正式消息中心无效）
		ignoreUnauthorized: true
	})
	assertCrontabResponse(body)
	return unwrapCrontabData(body)
}

function pickListPayload(payload) {
	const source = payload && typeof payload === 'object' ? payload : {}
	const list = Array.isArray(source.list)
		? source.list
		: Array.isArray(source.data)
			? source.data
			: []
	return {
		list,
		total: toCount(source.total ?? source.count ?? list.length)
	}
}

function buildListBody({
	page = 1,
	pageSize = 20,
	origin = 'platform',
	attention = 'all',
	keyword = '',
	days,
	cid
} = {}) {
	const body = {
		page,
		page_size: pageSize,
		origin,
		attention
	}

	const kw = String(keyword || '').trim()
	if (kw) body.keyword = kw

	if (days === 7 || days === 30) {
		body.days = days
	}

	if (origin === 'company') {
		const companyId = cid === undefined || cid === null ? '' : String(cid).trim()
		if (!companyId) {
			throw new Error('缺少企业信息，无法加载企业消息')
		}
		body.cid = companyId
	}

	return body
}

/** UI Tab enterprise → API company */
export function toMessageOrigin(uiTab) {
	return uiTab === 'enterprise' ? 'company' : 'platform'
}

/** UI Chip → API attention */
export function toMessageAttention(filterKey) {
	if (filterKey === 'unread') return 'unread_only'
	if (filterKey === 'pending') return 'pending_confirm'
	return 'all'
}

/** 兼容 attention / unread_only / pending_confirm */
export function normalizeMessageBadge(body) {
	const source = pickBadgeSource(body)
	return {
		attention: toCount(source.attention),
		unreadOnly: toCount(source.unreadOnly ?? source.unread_only),
		pendingConfirm: toCount(source.pendingConfirm ?? source.pending_confirm)
	}
}

/**
 * 全局待处理数。铃铛展示 attention。
 * @param {string} [cid]
 */
export async function fetchMessageBadge(cid) {
	const data = {}
	const companyId = cid === undefined || cid === null ? '' : String(cid).trim()
	if (companyId) data.cid = companyId

	const body = await request({
		url: `${getCrontabApiBaseUrl()}/Api.mymessagebadge`,
		method: 'POST',
		header: {
			'content-type': 'application/json'
		},
		data,
		raw: true,
		ignoreUnauthorized: true
	})
	assertCrontabResponse(body, '获取消息数量失败')
	const source = pickBadgeSource(body)
	if (source.attention === undefined || source.attention === null || source.attention === '') {
		throw new Error(body.message || body.msg || '获取消息数量失败')
	}
	return normalizeMessageBadge(body)
}

/**
 * @param {Object} params
 * @param {'platform'|'company'} params.origin
 * @param {'all'|'unread_only'|'pending_confirm'} params.attention
 */
export async function fetchMessageList(params = {}) {
	const {
		page = 1,
		pageSize = 20,
		origin = 'platform',
		attention = 'all',
		keyword = '',
		days,
		cid,
		uiTab
	} = params

	const payload = await crontabPost(
		'mymessagelist',
		buildListBody({ page, pageSize, origin, attention, keyword, days, cid })
	)
	const { list, total } = pickListPayload(payload)
	const tab = uiTab || (origin === 'company' ? 'enterprise' : 'platform')

	return {
		list: list
			.map((row) => mapMyMessageItem(row, tab))
			.filter(Boolean),
		total
	}
}

export {
	mapMyMessageItem,
	pickInboxMessageId,
	resolveProcessRequirementText,
	shouldShowProcessRequirement
} from '@/utils/message/my-message-map.js'
export { normalizeAutoTemplateContent } from '@/utils/message/auto-message.js'

/** page_size=1，只取 total（Tab 角标） */
export async function fetchMessageListTotal(params = {}) {
	const { total } = await fetchMessageList({
		...params,
		page: 1,
		pageSize: 1
	})
	return total
}

/** 对齐 PC isMyMessageMutationSuccess：updated===0 且 ok!==false 视为成功 */
export function isMyMessageMutationSuccess(data) {
	if (data === undefined || data === null) return true
	if (typeof data !== 'object') return true
	if (Object.prototype.hasOwnProperty.call(data, 'updated')) {
		return data.ok !== false
	}
	if (data.ok === false) return false
	return true
}

export async function markMessagesRead(ids = []) {
	const list = (ids || []).map((id) => String(id).trim()).filter(Boolean)
	if (!list.length) return { ok: true, updated: 0 }
	const payload = await crontabPost('mymessagemarkread', { ids: list })
	if (!isMyMessageMutationSuccess(payload)) {
		throw new Error('标记已读失败，请稍后重试')
	}
	return payload
}

/** POST Api.mymessagemarkconfirm — 同时已读 + 已确认 */
export async function markMessagesConfirm(ids = []) {
	const list = (ids || []).map((id) => String(id).trim()).filter(Boolean)
	if (!list.length) return { ok: true, updated: 0 }
	const payload = await crontabPost('mymessagemarkconfirm', { ids: list })
	if (!isMyMessageMutationSuccess(payload)) {
		throw new Error('确认失败，请稍后重试')
	}
	return payload
}
