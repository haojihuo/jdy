/** 消息中心配置、字段映射与状态判断（数据来自 api/message.js → crontab Api.mymessagelist） */

import { SINGLE_FORM_PATH, buildRuntimeFormUrl } from '@/api/form.js'
import { getCloudApiUrl } from '@/utils/core/config.js'

export { SINGLE_FORM_PATH, buildRuntimeFormUrl }

/** 顶部 Tab：平台消息 / 企业消息 */
export const messageTabs = [
	{ key: 'enterprise', label: '企业消息' },
	{ key: 'platform', label: '平台消息' }
]

/** 筛选 Tab：全部 / 未读 / 待确认 */
export const filterTabs = [
	{ key: 'all', label: '全部' },
	{ key: 'unread', label: '未读' },
	{ key: 'pending', label: '待确认' }
]

/** 时间范围（对接 mymessagelist.days：不传 / 7 / 30） */
export const timeRangeOptions = [
	{ key: 'all', label: '全部' },
	{ key: 'last7days', label: '近7天', days: 7 },
	{ key: 'last30days', label: '近30天', days: 30 }
]

/** 优先级样式映射 */
export const priorityMap = {
	urgent: { text: '紧急', type: 'urgent' },
	important: { text: '重要', type: 'important' },
	normal: { text: '普通', type: 'normal' }
}

/** 确认状态样式映射 */
export const confirmStatusMap = {
	pending: { text: '待确认', type: 'pending' },
	confirmed: { text: '已确认', type: 'confirmed' },
	none: { text: '无需确认', type: 'none' }
}

/**
 * 消息字段说明（联调参考）：
 * id, tab, title, time, content, priority, category, categoryKey
 * coverImage     封面图，可选
 * source         来源
 * sendTime       发送时间展示文案
 * processRequirement  处理要求
 * needConfirm    是否需要确认已读
 * needProcess    是否展示「去处理」
 * processUrl     去处理跳转地址（可为完整 runtime/form URL）
 * processParams  结构化跳转参数（联调优先，见 buildRuntimeFormUrl）
 * read           是否已读
 * confirmStatus  pending | confirmed | none
 * status         列表筛选：pending | read | unread
 * statusText     列表底部状态文案
 * createdAt      ISO 时间，供时间筛选
 */
function parseQueryString(search = '') {
	const query = {}
	const text = String(search || '').replace(/^\?/, '')
	if (!text) return query
	text.split('&').forEach((part) => {
		if (!part) return
		const [rawKey, rawValue = ''] = part.split('=')
		const key = decodeURIComponent(rawKey || '')
		if (!key) return
		query[key] = decodeURIComponent(rawValue)
	})
	return query
}

/** 消息「去处理」：优先 processParams，兼容 runtime 旧路径与完整 processUrl */
export function resolveMessageProcessUrl(message) {
	if (!message) return ''

	if (message.processParams?.systemId && message.processParams?.columnId) {
		return buildRuntimeFormUrl({
			...message.processParams,
			source: message.processParams.source || 'message'
		})
	}

	const raw = String(message.actionUrl || message.processUrl || '').trim()
	if (!raw) return ''
	if (/^javascript:/i.test(raw)) return ''

	const normalized = raw.startsWith('/') ? raw : `/${raw}`
	const [pathPart, searchPart = ''] = normalized.split('?')
	const path = pathPart.startsWith('/') ? pathPart : `/${pathPart}`

	if (path === SINGLE_FORM_PATH) {
		return normalized
	}

	if (path === '/pages/runtime/form/index' || path === '/pages/runtime/form') {
		const query = parseQueryString(searchPart)
		return buildRuntimeFormUrl({
			systemId: query.systemId || '',
			columnId: query.columnId || '',
			recordId: query.recordId || '',
			mode: query.mode || 'create',
			kind: query.kind || '',
			formType: query.formType || '',
			source: query.source || 'message',
			title: query.title || ''
		})
	}

	return normalized
}

/** 列表/详情封面：有值才展示；相对路径拼 CLOUD_API_URL */
export function resolveMessageCoverUrl(coverImage) {
	const raw = String(coverImage || '').trim()
	if (!raw || raw === 'null' || raw === 'undefined') return ''
	if (/^https?:\/\//i.test(raw) || /^data:/i.test(raw) || /^blob:/i.test(raw)) return raw
	if (raw.startsWith('/assets/') || raw.startsWith('assets/')) {
		return raw.startsWith('/') ? raw : `/${raw}`
	}
	if (raw.startsWith('/static/') || raw.startsWith('static/')) {
		return raw.startsWith('/') ? raw : `/${raw}`
	}
	const cloudUrl = getCloudApiUrl()
	return raw.startsWith('/') ? cloudUrl + raw : `${cloudUrl}/${raw}`
}

/**
 * 消息是否已处理完毕（不再计入首页角标）
 * - 无需确认：已读即可
 * - 需确认：必须已读且已确认
 */
/** 是否仍需用户确认：needConfirm && !confirmed */
export function isMessagePendingConfirm(item) {
	return !!(item?.needConfirm && !item?.confirmed)
}

/**
 * 列表底部状态小标签（可同时展示「已读 + 待确认」）
 * key: unread | read | pending | confirmed
 */
export function getMessageStatusTags(item) {
	if (!item) return []
	const tags = [
		item.read
			? { key: 'read', text: '已读' }
			: { key: 'unread', text: '未读' }
	]
	if (item.needConfirm) {
		tags.push(
			item.confirmed
				? { key: 'confirmed', text: '已确认' }
				: { key: 'pending', text: '待确认' }
		)
	}
	return tags
}

export function getMessageStatusLabels(item) {
	return getMessageStatusTags(item).map((tag) => tag.text)
}

export function isMessageComplete(item) {
	if (!item?.read) return false
	if (!item?.needConfirm) return true
	return !!item.confirmed
}

/** 未读或未确认（同一条同时满足只计 1） */
export function isMessageNeedsAttention(item) {
	return !isMessageComplete(item)
}

export function countNeedsAttention(items) {
	return items.filter(isMessageNeedsAttention).length
}
