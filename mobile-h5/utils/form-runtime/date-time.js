/** 运行态 date_time 格式（form-runtime / defaults 共用） */

export const ALLOWED_DATE_TIME_FORMATS = new Set([
	'YYYY-MM',
	'YYYY-MM-DD',
	'YYYY-MM-DD HH:mm',
	'YYYY-MM-DD HH:mm:ss'
])

export function pad2(n) {
	return String(n).padStart(2, '0')
}

export function normalizeDateTypeFormat(format) {
	const v = String(format || '').trim()
	return ALLOWED_DATE_TIME_FORMATS.has(v) ? v : 'YYYY-MM-DD'
}

export function formatDateTimeNow(format, now = new Date()) {
	const fmt = normalizeDateTypeFormat(format)
	const y = now.getFullYear()
	const m = pad2(now.getMonth() + 1)
	const d = pad2(now.getDate())
	const h = pad2(now.getHours())
	const min = pad2(now.getMinutes())
	const s = pad2(now.getSeconds())
	if (fmt === 'YYYY-MM') return `${y}-${m}`
	if (fmt === 'YYYY-MM-DD') return `${y}-${m}-${d}`
	if (fmt === 'YYYY-MM-DD HH:mm') return `${y}-${m}-${d} ${h}:${min}`
	return `${y}-${m}-${d} ${h}:${min}:${s}`
}
