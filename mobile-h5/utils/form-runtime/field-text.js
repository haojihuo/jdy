export function getInputTextPlaceholder(field) {
	const raw = field?.specialSettings?.placeholder ?? field?.placeholder
	return typeof raw === 'string' && raw.trim() ? raw.trim() : '请输入'
}

export function getInputTextMaxLength(field) {
	const raw = field?.specialSettings?.maxLength ?? field?.maxLength
	const n = Number(raw)
	return Number.isFinite(n) && n > 0 ? n : undefined
}

export function getTextareaPlaceholder(field) {
	const raw = field?.specialSettings?.placeholder
	return typeof raw === 'string' && raw.trim() ? raw.trim() : '请输入'
}

export function getTextareaRows(field) {
	const raw = Number(field?.specialSettings?.rows)
	if (Number.isFinite(raw) && raw >= 2 && raw <= 20) return raw
	return 4
}
