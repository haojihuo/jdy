/** defaultFormula / custom 默认值共用的 model 值判定与类型转换 */

export function coerceDefaultValueByFieldType(raw, fieldType) {
	const type = String(fieldType || '')
	if (type === 'checkbox' || type === 'multi_select') {
		if (Array.isArray(raw)) return raw.map(String)
		const text = String(raw ?? '').trim()
		if (!text) return []
		return text.split(/[,，]/).map((s) => s.trim()).filter(Boolean)
	}
	if (type === 'number') {
		if (raw === '' || raw === null || raw === undefined) return ''
		const n = Number(raw)
		return Number.isFinite(n) ? n : ''
	}
	if (type === 'date_range') {
		return Array.isArray(raw) ? raw : []
	}
	if (raw === null || raw === undefined) return ''
	return raw
}

export function hasEffectiveModelValueForCustomDefault(value) {
	if (value === undefined) return false
	if (value === null) return false
	if (typeof value === 'string') return value.trim() !== ''
	if (Array.isArray(value)) return value.length > 0
	if (typeof value === 'number') return Number.isFinite(value)
	if (typeof value === 'boolean') return true
	if (typeof value === 'object') return true
	return true
}
