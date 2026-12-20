import {
	normalizeDateTypeFormat,
	formatDateTimeNow,
	pad2
} from './date-time.js'

export { normalizeDateTypeFormat, formatDateTimeNow }

/** month | date | datetime */
export function resolveDateTimePickerKind(format) {
	const fmt = normalizeDateTypeFormat(format)
	if (fmt === 'YYYY-MM') return 'month'
	if (fmt === 'YYYY-MM-DD') return 'date'
	return 'datetime'
}

/** monthrange | daterange | datetimerange */
export function resolveDateRangePickerKind(format) {
	const fmt = normalizeDateTypeFormat(format)
	if (fmt === 'YYYY-MM') return 'monthrange'
	if (fmt === 'YYYY-MM-DD') return 'daterange'
	return 'datetimerange'
}

export function getDateRangeDefaultPlaceholder(format, edge) {
	const isDatetime = resolveDateRangePickerKind(format) === 'datetimerange'
	if (edge === 'start') return isDatetime ? '开始时间' : '开始日期'
	return isDatetime ? '结束时间' : '结束日期'
}

export function resolveDateRangeStartPlaceholder(field) {
	const raw = field?.specialSettings?.startPlaceholder
	if (typeof raw === 'string' && raw.trim()) return raw.trim()
	return getDateRangeDefaultPlaceholder(field?.specialSettings?.format, 'start')
}

export function resolveDateRangeEndPlaceholder(field) {
	const raw = field?.specialSettings?.endPlaceholder
	if (typeof raw === 'string' && raw.trim()) return raw.trim()
	return getDateRangeDefaultPlaceholder(field?.specialSettings?.format, 'end')
}

export function normalizeDateRangeValue(value) {
	return Array.isArray(value) ? value.map((v) => String(v)) : []
}

export function coerceDateRangeValue(value) {
	if (Array.isArray(value)) {
		return value.map((v) => String(v))
	}
	if (typeof value === 'string' && value.includes('~')) {
		const parts = value.split('~').map((s) => s.trim()).filter(Boolean)
		return parts.length === 2 ? parts : []
	}
	return []
}

export function resolveDateRangeInitialValue(field) {
	if (field.type !== 'date_range') return []
	const custom = field.specialSettings?.defaultValue
	if (Array.isArray(custom) && custom.length === 2) {
		return custom.map((v) => String(v))
	}
	return []
}

export function getDateTimePlaceholder(field) {
	const raw = field?.specialSettings?.placeholder
	if (typeof raw === 'string' && raw.trim()) return raw.trim()
	const kind = resolveDateTimePickerKind(field?.specialSettings?.format)
	return kind === 'datetime' ? '请选择日期时间' : '请选择日期'
}

export function resolveDateTimeInitialValue(field) {
	if (field.type !== 'date_time') return ''
	const ss = field.specialSettings || {}
	const mode = String(ss.defaultMode ?? 'custom')
	if (mode !== 'linkage' && mode !== 'formula') {
		const custom = ss.defaultValue
		if (mode === 'custom' && custom != null && String(custom).trim() !== '') {
			return String(custom)
		}
	}
	if (ss.defaultCurrentTime === true) {
		return formatDateTimeNow(ss.format)
	}
	return ''
}

export function splitDateTimeValue(value, format) {
	const fmt = normalizeDateTypeFormat(format)
	const text = String(value || '').trim()
	if (!text) return { datePart: '', timePart: '' }
	if (fmt === 'YYYY-MM' || fmt === 'YYYY-MM-DD') {
		return { datePart: text, timePart: '' }
	}
	const spaceIndex = text.indexOf(' ')
	if (spaceIndex < 0) return { datePart: text, timePart: '' }
	const datePart = text.slice(0, spaceIndex)
	let timePart = text.slice(spaceIndex + 1)
	if (fmt === 'YYYY-MM-DD HH:mm') {
		timePart = timePart.slice(0, 5)
	} else {
		timePart = timePart.slice(0, 8)
	}
	return { datePart, timePart }
}

export function combineDateTimeParts(datePart, timePart, format) {
	const fmt = normalizeDateTypeFormat(format)
	if (!datePart) return ''
	if (fmt === 'YYYY-MM' || fmt === 'YYYY-MM-DD') return datePart
	if (!timePart) return datePart
	if (fmt === 'YYYY-MM-DD HH:mm') {
		return `${datePart} ${timePart.slice(0, 5)}`
	}
	const normalizedTime = timePart.length >= 8
		? timePart.slice(0, 8)
		: `${timePart}:00`.slice(0, 8)
	return `${datePart} ${normalizedTime}`
}

export function getDatePickerFields(format) {
	return normalizeDateTypeFormat(format) === 'YYYY-MM' ? 'month' : 'day'
}

const DATETIME_YEAR_MIN = 1970
const DATETIME_YEAR_MAX = 2100

function buildDatetimeYearRange() {
	const years = []
	for (let y = DATETIME_YEAR_MIN; y <= DATETIME_YEAR_MAX; y += 1) {
		years.push(String(y))
	}
	return years
}

function buildDatetimeMonthRange() {
	return Array.from({ length: 12 }, (_, i) => pad2(i + 1))
}

function daysInMonth(year, month) {
	return new Date(year, month, 0).getDate()
}

function buildDatetimeDayRange(year, month) {
	const total = daysInMonth(year, month)
	return Array.from({ length: total }, (_, i) => pad2(i + 1))
}

function buildDatetimeHourRange() {
	return Array.from({ length: 24 }, (_, i) => pad2(i))
}

function buildDatetimeMinuteRange() {
	return Array.from({ length: 60 }, (_, i) => pad2(i))
}

function buildDatetimeSecondRange() {
	return Array.from({ length: 60 }, (_, i) => pad2(i))
}

export function dateTimeFormatHasSeconds(format) {
	return normalizeDateTypeFormat(format) === 'YYYY-MM-DD HH:mm:ss'
}

export function dateTimeFormatHasTime(format) {
	const fmt = normalizeDateTypeFormat(format)
	return fmt === 'YYYY-MM-DD HH:mm' || fmt === 'YYYY-MM-DD HH:mm:ss'
}

export function buildDateTimeMultiSelectorRange(format, indices) {
	if (!dateTimeFormatHasTime(format)) return []

	const years = buildDatetimeYearRange()
	let yearIdx = Number(indices?.[0])
	if (!Number.isFinite(yearIdx) || yearIdx < 0) {
		yearIdx = years.indexOf(String(new Date().getFullYear()))
	}
	if (yearIdx < 0) yearIdx = 0

	const months = buildDatetimeMonthRange()
	let monthIdx = Number(indices?.[1])
	if (!Number.isFinite(monthIdx) || monthIdx < 0) monthIdx = new Date().getMonth()
	if (monthIdx > 11) monthIdx = 11

	const year = Number(years[yearIdx])
	const month = Number(months[monthIdx])
	const days = buildDatetimeDayRange(year, month)
	let dayIdx = Number(indices?.[2])
	if (!Number.isFinite(dayIdx) || dayIdx < 0) dayIdx = 0
	if (dayIdx >= days.length) dayIdx = days.length - 1

	const range = [
		years,
		months,
		days,
		buildDatetimeHourRange(),
		buildDatetimeMinuteRange()
	]
	if (dateTimeFormatHasSeconds(format)) {
		range.push(buildDatetimeSecondRange())
	}
	return range
}

export function dateTimeValueToMultiSelectorIndices(value, format) {
	if (!dateTimeFormatHasTime(format)) return [0, 0, 0, 0, 0]

	const { datePart, timePart } = splitDateTimeValue(value, format)
	const years = buildDatetimeYearRange()
	const parts = (datePart || '').split('-')
	const y = Number(parts[0]) || new Date().getFullYear()
	const m = Number(parts[1]) || (new Date().getMonth() + 1)
	const d = Number(parts[2]) || new Date().getDate()

	let yearIdx = years.indexOf(String(y))
	if (yearIdx < 0) yearIdx = 0
	const monthIdx = Math.max(0, Math.min(11, m - 1))
	const days = buildDatetimeDayRange(Number(years[yearIdx]), m)
	let dayIdx = days.indexOf(pad2(d))
	if (dayIdx < 0) dayIdx = 0

	const timeParts = (timePart || '00:00:00').split(':')
	const hourIdx = Math.max(0, Math.min(23, Number(timeParts[0]) || 0))
	const minIdx = Math.max(0, Math.min(59, Number(timeParts[1]) || 0))
	const indices = [yearIdx, monthIdx, dayIdx, hourIdx, minIdx]
	if (dateTimeFormatHasSeconds(format)) {
		indices.push(Math.max(0, Math.min(59, Number(timeParts[2]) || 0)))
	}
	return indices
}

export function clampDateTimeMultiSelectorIndices(indices, range) {
	const next = [...(indices || [])]
	for (let i = 0; i < range.length; i += 1) {
		const max = Math.max(0, (range[i]?.length ?? 1) - 1)
		let val = Number(next[i])
		if (!Number.isFinite(val) || val < 0) val = 0
		if (val > max) val = max
		next[i] = val
	}
	return next
}

export function multiSelectorIndicesToDateTime(indices, format, range) {
	const safe = clampDateTimeMultiSelectorIndices(indices, range)
	const y = range[0]?.[safe[0]] ?? '1970'
	const m = range[1]?.[safe[1]] ?? '01'
	const d = range[2]?.[safe[2]] ?? '01'
	const h = range[3]?.[safe[3]] ?? '00'
	const min = range[4]?.[safe[4]] ?? '00'
	if (dateTimeFormatHasSeconds(format)) {
		const s = range[5]?.[safe[5]] ?? '00'
		return `${y}-${m}-${d} ${h}:${min}:${s}`
	}
	return `${y}-${m}-${d} ${h}:${min}`
}
