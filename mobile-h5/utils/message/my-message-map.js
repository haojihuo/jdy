/**
 * 对齐 PC src/views/message-service/api/my-message.ts
 * 列表/详情展示用 mapMyMessageItem 后的 content、source
 */

import { formatMessageSendTime } from '@/utils/message/send-time.js'
import {
	isPackageAutoRow,
	normalizeAutoTemplateContent,
	shouldNormalizeAutoTemplateContent
} from '@/utils/message/auto-message.js'

function pickString(value) {
	if (value === undefined || value === null) return ''
	return String(value).trim()
}

function toBool(value) {
	if (value === true || value === 1 || value === '1') return true
	if (value === false || value === 0 || value === '0') return false
	return !!value
}

/** 对齐 shared/need-confirm.ts — 收件箱 id */
export function pickInboxMessageId(row) {
	if (!row || typeof row !== 'object') return ''

	const direct = pickString(row.id ?? row.messageId ?? row.message_id)
	if (direct) return direct

	const cid = row.cid ?? row.company_id ?? 0
	const recordid = row.recordid ?? row.record_id ?? row.recordId
	if (recordid !== undefined && recordid !== null && pickString(recordid) !== '') {
		return `${cid}_${recordid}`
	}

	return ''
}

/** 对齐 shared/push-level.ts — normal 详情不展示标签 */
function resolvePushLevel(row) {
	const level = row.sendgrade ?? row.sendGrade ?? row.level ?? row.priority ?? row.pushlevel
	const raw = String(level || '').trim().toLowerCase()
	if (raw === 'urgent' || raw === '紧急' || raw === '3') return 'urgent'
	if (raw === 'important' || raw === '重要' || raw === '2') return 'important'
	return 'normal'
}

function resolveConfirmStatus(needConfirm, confirmed) {
	if (!needConfirm) return 'none'
	return confirmed ? 'confirmed' : 'pending'
}

function resolveStatusText({ needConfirm, confirmed, read }) {
	const labels = [read ? '已读' : '未读']
	if (needConfirm) {
		labels.push(confirmed ? '已确认' : '待确认')
	}
	return labels.join(' ')
}

/**
 * 是否需要「确认已读」— 仅认接口显式字段（对齐 PC need-confirm，不用标题/套餐类型推断）
 */
function resolveNeedConfirmFromRow(row) {
	if (row.needConfirm !== undefined && row.needConfirm !== null && row.needConfirm !== '') {
		return toBool(row.needConfirm)
	}
	if (row.need_confirm !== undefined && row.need_confirm !== null && row.need_confirm !== '') {
		return toBool(row.need_confirm)
	}
	if (row.needconfirm !== undefined && row.needconfirm !== null && row.needconfirm !== '') {
		return toBool(row.needconfirm)
	}
	return false
}

function resolveConfirmed(row) {
	if (row.confirmed !== undefined && row.confirmed !== null) return toBool(row.confirmed)
	if (row.confirmend !== undefined && row.confirmend !== null) return toBool(row.confirmend)
	if (row.confirm_end !== undefined && row.confirm_end !== null) return toBool(row.confirm_end)
	return false
}

/**
 * 对齐 PC resolveOrigin — 与当前 Tab 无关，只从 row 推断
 * @returns {'platform'|'company'}
 */
export function resolveOrigin(row) {
	const explicit = pickString(row.origin).toLowerCase()
	if (explicit === 'platform') return 'platform'
	if (explicit === 'company' || explicit === 'enterprise') return 'company'

	const autoTypes = pickString(row.autotypes ?? row.autotype ?? row.types)
	if (/package_expiry|package_grace/i.test(autoTypes)) return 'platform'
	if (isPackageAutoRow(row)) return 'platform'

	const sourceText = pickString(row.source)
	if (/平台/.test(sourceText)) return 'platform'
	if (/企业/.test(sourceText)) return 'company'

	const cid = row.cid ?? row.company_id
	if (cid === 0 || cid === '0') return 'platform'

	const title = pickString(row.title)
	const content = pickString(row.content ?? row.result)
	if (/平台|津点云|套餐/.test(`${title}${content}`)) return 'platform'

	if (cid !== undefined && cid !== null && pickString(cid) !== '' && pickString(cid) !== '0') {
		return 'company'
	}

	return 'platform'
}

/** 对齐 PC resolveSourceText / mqtt resolveMqttSource */
export function resolveSourceText(origin, row) {
	const explicit = pickString(row?.source)
	if (explicit) return explicit
	if (origin === 'platform') return '平台推送'
	if (origin === 'company') return '企业推送'
	return '站内信'
}

function resolveDisplayContent(row, title) {
	const rawContent = pickString(row.content ?? row.result) || title
	if (!shouldNormalizeAutoTemplateContent(row, rawContent)) {
		return rawContent
	}
	return normalizeAutoTemplateContent(rawContent) || rawContent
}

function resolveSendTime(row) {
	return (
		row.sendTime
		?? row.send_time
		?? row.sendtime
		?? row.timer
		?? row.createdAt
		?? row.created_at
		?? ''
	)
}

function pickProcessRequirementFromRow(row) {
	return pickString(
		row.processRequirement
		?? row.process_requirement
		?? row.requirement
		?? row.dealrequire
		?? row.deal_requirement
		?? row.handle_requirement
	)
}

/**
 * 处理要求（对齐 PC detail-dialog 3.2）
 * 阅读即可 | 需要去处理 | 需确认 | 需要去处理，需确认
 */
export function resolveProcessRequirementText(item, options = {}) {
	const source = item && typeof item === 'object' ? item : {}
	const explicit = pickProcessRequirementFromRow(source)
	if (explicit) return explicit

	const actionUrl = pickString(
		options.actionUrl ?? source.actionUrl ?? source.processUrl ?? source.process_url
	)
	const needConfirm = options.needConfirm ?? source.needConfirm

	const parts = []
	if (actionUrl) parts.push('需要去处理')
	if (needConfirm) parts.push('需确认')
	if (!parts.length) return '阅读即可'
	return parts.join('，')
}

export function shouldShowProcessRequirement(item) {
	return resolveProcessRequirementText(item) !== '阅读即可'
}

function buildMessageItemFromRow(row, id, uiTab = 'platform') {
	const origin = resolveOrigin(row)
	const title = pickString(row.title) || '站内信'
	const content = resolveDisplayContent(row, title)
	const source = resolveSourceText(origin, row)
	const sendTime = resolveSendTime(row)
	let needConfirm = resolveNeedConfirmFromRow(row)
	if (isPackageAutoRow(row)) {
		needConfirm = false
	}
	const confirmed = resolveConfirmed(row)
	const read = toBool(row.read ?? row.used)
	const actionUrl = pickString(
		row.actionUrl ?? row.action_url ?? row.sendurl ?? row.send_url ?? row.processUrl ?? row.process_url
	)
	const processRequirement = resolveProcessRequirementText(
		{ needConfirm, actionUrl },
		{ needConfirm, actionUrl }
	)

	return {
		id,
		tab: uiTab,
		origin,
		title,
		content,
		time: formatMessageSendTime(sendTime),
		sendTime: String(sendTime || ''),
		source,
		category: source,
		priority: resolvePushLevel(row),
		coverImage: pickString(
			row.imageUrl ?? row.image_url ?? row.image ?? row.coverImage ?? row.cover_url ?? row.img
		),
		actionUrl,
		processUrl: actionUrl,
		needConfirm,
		confirmed,
		read,
		confirmStatus: resolveConfirmStatus(needConfirm, confirmed),
		statusText: resolveStatusText({ needConfirm, confirmed, read }),
		needProcess: !!actionUrl,
		processRequirement,
		createdAt: String(sendTime || ''),
		type: pickString(row.msgtype ?? row.type ?? row.types) || 'system'
	}
}

/**
 * @param {unknown} raw
 * @param {'platform'|'enterprise'} [uiTab]
 */
export function mapMyMessageItem(raw, uiTab = 'platform') {
	if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null
	const row = raw
	const id = pickInboxMessageId(row)
	if (!id) return null
	return buildMessageItemFromRow(row, id, uiTab)
}
