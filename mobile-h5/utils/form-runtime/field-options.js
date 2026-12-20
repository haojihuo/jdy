import { RUNTIME_OPTION_FALLBACK_COLORS } from './constants.js'

function readOptionColor(option) {
	const raw = option?.color ?? option?.optionColor ?? option?.option_color ?? option?.textColor
	if (raw == null || raw === '') return undefined
	return String(raw).trim() || undefined
}

export function normalizeRadioOption(option, index) {
	const label = String(option?.label ?? '').trim() || `选项${index + 1}`
	const value = String(option?.value ?? '').trim() || label
	const color = readOptionColor(option)
	return color ? { label, value, color } : { label, value }
}

function readFieldSpecialSettings(field) {
	const ss = field?.specialSettings ?? field?.special_settings
	if (!ss || typeof ss !== 'object') return {}
	return ss
}

export function getRuntimeOptions(field) {
	const raw = readFieldSpecialSettings(field).options
	if (!Array.isArray(raw) || !raw.length) return []
	return raw.map(normalizeRadioOption)
}

export function isRuntimeOptionColorEnabled(field) {
	const ss = readFieldSpecialSettings(field)
	const flag = ss.enableOptionColor ?? ss.enable_option_color
	return flag === true || flag === 'true' || flag === 1
}

export function findRuntimeOptionIndex(field, value) {
	const text = String(value ?? '').trim()
	if (!text) return -1
	const options = getRuntimeOptions(field)
	let idx = options.findIndex((opt) => opt.value === text)
	if (idx < 0) idx = options.findIndex((opt) => opt.label === text)
	return idx
}

export function hasRuntimeOptionColors(field) {
	if (isRuntimeOptionColorEnabled(field)) return true
	return getRuntimeOptions(field).some((opt) => !!opt.color)
}

export function shouldApplyOptionColor(field, { readonly = false } = {}) {
	if (!hasRuntimeOptionColors(field)) return false
	if (readonly && field.type === 'checkbox') return false
	return true
}

export function buildRuntimeOptionDisplaySegments(field, values, options = {}) {
	const list = normalizeMultiSelectValue(values)
	return list.map((value) => ({
		value: String(value),
		label: resolveOptionLabelByValue(field, value),
		style: resolveRuntimeOptionLabelStyleByValue(field, value, options)
	}))
}

export function resolveRuntimeOptionLabelStyle(field, index, options = {}) {
	if (!shouldApplyOptionColor(field, options)) return {}
	const list = getRuntimeOptions(field)
	const opt = list[index]
	const color = opt?.color || RUNTIME_OPTION_FALLBACK_COLORS[index % RUNTIME_OPTION_FALLBACK_COLORS.length]
	return { color }
}

export function resolveRuntimeOptionLabelStyleByValue(field, value, options = {}) {
	const idx = findRuntimeOptionIndex(field, value)
	if (idx < 0) return {}
	return resolveRuntimeOptionLabelStyle(field, idx, options)
}

export function resolveSelectDisplayStyle(field, value) {
	const text = String(value ?? '').trim()
	if (!text) return { color: '#b8bec9' }
	const custom = resolveRuntimeOptionLabelStyleByValue(field, value)
	return custom.color ? custom : { color: '#1f2937' }
}

export function getChoiceDirection(field) {
	return field?.specialSettings?.direction === 'horizontal' ? 'horizontal' : 'vertical'
}

export function getSelectPlaceholder(field) {
	const raw = field?.specialSettings?.placeholder
	return typeof raw === 'string' && raw.trim() ? raw.trim() : '请选择'
}

export function resolveOptionLabelByValue(field, value) {
	const text = String(value ?? '').trim()
	if (!text) return ''
	const idx = findRuntimeOptionIndex(field, value)
	if (idx < 0) return text
	return getRuntimeOptions(field)[idx]?.label || text
}

export function formatSelectReadonlyDisplay(field, value) {
	const text = String(value ?? '').trim()
	if (!text) return getSelectPlaceholder(field)
	return resolveOptionLabelByValue(field, text)
}

export function formatMultiSelectReadonlyDisplay(field, values) {
	const list = normalizeMultiSelectValue(values)
	if (!list.length) return getSelectPlaceholder(field)
	return list.map((v) => resolveOptionLabelByValue(field, v)).join('、')
}

export function normalizeMultiSelectValue(value) {
	if (Array.isArray(value)) return value.map((v) => String(v))
	const raw = String(value ?? '').trim()
	if (!raw) return []
	return raw.split(/[,，]/).map((s) => s.trim()).filter(Boolean)
}

export function isChoiceArrayType(type) {
	return type === 'checkbox' || type === 'multi_select'
}

export function isChoiceScalarType(type) {
	return type === 'radio' || type === 'select'
}
