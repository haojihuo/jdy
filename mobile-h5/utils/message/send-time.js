function parseDateValue(value) {
	if (!value) return null
	const direct = new Date(value)
	if (!Number.isNaN(direct.getTime())) return direct
	const normalized = new Date(String(value).replace(/\//g, '-'))
	return Number.isNaN(normalized.getTime()) ? null : normalized
}

/** 列表时间展示：今天 / 昨天 / M/D HH:mm */
export function formatMessageSendTime(value) {
	const date = parseDateValue(value)
	if (!date) return String(value || '')

	const now = new Date()
	const startToday = new Date(now.getFullYear(), now.getMonth(), now.getDate())
	const startYesterday = new Date(startToday)
	startYesterday.setDate(startYesterday.getDate() - 1)

	const hh = String(date.getHours()).padStart(2, '0')
	const mm = String(date.getMinutes()).padStart(2, '0')
	const hm = `${hh}:${mm}`

	if (date >= startToday) return `今天 ${hm}`
	if (date >= startYesterday && date < startToday) return `昨天 ${hm}`
	if (date.getFullYear() === now.getFullYear()) {
		return `${date.getMonth() + 1}/${date.getDate()} ${hm}`
	}
	return `${date.getFullYear()}/${date.getMonth() + 1}/${date.getDate()} ${hm}`
}

/** 详情绝对时间（对齐 PC toLocaleString） */
export function formatMessageDetailSendTime(value) {
	const date = parseDateValue(value)
	if (!date) return String(value || '')
	try {
		return date.toLocaleString('zh-CN', { hour12: false })
	} catch {
		return String(value || '')
	}
}
