/** 对齐 PC api/auto-message.ts — 套餐等自动消息模板清洗 */

export function normalizeAutoTemplateContent(content) {
	let raw = String(content || '')
	if (!raw.trim()) return raw

	raw = raw
		.replace(/\{\{\s*platformName\s*\}\}/gi, '津点云平台')
		.replace(/\{\{\s*enterpriseName\s*\}\}/gi, '您的企业')
		.replace(/企业：您的企业\n?/g, '')
		.replace(/[^\S\n]*未确认处理[：:][^\n]*/g, '')
		.replace(/[^\S\n]*24\s*小时未确认[^\n]*/gi, '')
		.replace(/\n{3,}/g, '\n\n')
		.trim()

	return raw
}

const PACKAGE_AUTO_TITLES = ['套餐到期提醒', '套餐宽限提醒']

export function isPackageAutoRow(row) {
	if (!row || typeof row !== 'object') return false

	const typeHint = [
		row.autotypes,
		row.autotype,
		row.types,
		row.type
	]
		.map((v) => String(v || '').trim())
		.join(' ')

	if (/package_expiry|package_grace/i.test(typeHint)) return true

	const title = String(row.title || '').trim()
	return PACKAGE_AUTO_TITLES.includes(title)
}

export function shouldNormalizeAutoTemplateContent(row, rawContent) {
	const text = String(rawContent || '')
	return (
		isPackageAutoRow(row)
		|| /\{\{|\}\}|24\s*小时未确认|未确认处理/.test(text)
	)
}
