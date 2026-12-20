import {
	normalizeColorRules,
	isColorRuleField
} from './color-rules.js'

const EMPTY_MESSAGES = {
	scope: '缺少栏目信息',
	unpublished: '聚合页尚未发布',
	noSource: '尚未选择数据源',
	noFields: '尚未选择展示字段',
	noData: '暂无数据'
}

function isAggregateSchemaShape(value) {
	if (!value || typeof value !== 'object') return false
	return !!(value.pageType || value.pageName || value.source || value.selectedFields || value.columns)
}

function pickSchemaBody(payload) {
	if (!payload || typeof payload !== 'object') return null
	if (payload.schema && typeof payload.schema === 'object') {
		return payload.schema
	}
	if (payload.definition?.schema && typeof payload.definition.schema === 'object') {
		return payload.definition.schema
	}
	if (payload.data?.schema && typeof payload.data.schema === 'object') {
		return payload.data.schema
	}
	if (isAggregateSchemaShape(payload)) {
		return payload
	}
	return null
}

export function createEmptyAggregateSchema(nodeName = '') {
	return {
		pageName: nodeName || '',
		source: null,
		sourceType: 'data_factory',
		columns: [],
		selectedFields: [],
		colorRules: [],
		tableDisplay: normalizeTableDisplay()
	}
}

export function parseAggregateSchema(payload, nodeName = '') {
	const raw = pickSchemaBody(payload)
	if (!raw || typeof raw !== 'object') return null

	const columns = Array.isArray(raw.columns) ? raw.columns : []
	const selectedFields = Array.isArray(raw.selectedFields)
		? raw.selectedFields.filter(Boolean)
		: []
	const visibleColumns = resolveDisplayColumns({ columns, selectedFields })
	const colorRules = normalizeColorRules(
		Array.isArray(raw.colorRules) ? raw.colorRules : [],
		visibleColumns
	)
	const tableDisplay = normalizeTableDisplay(raw.tableDisplay)

	return {
		pageName: raw.pageName || nodeName || '',
		source: normalizeSource(raw.source),
		sourceType: raw.sourceType || 'data_factory',
		columns,
		selectedFields,
		colorRules,
		tableDisplay
	}
}

function normalizeSource(raw) {
	if (!raw || typeof raw !== 'object') return null
	const flowId = raw.flowId ?? raw.flow_id ?? ''
	return {
		...raw,
		flowId: flowId !== '' && flowId !== undefined && flowId !== null ? String(flowId) : ''
	}
}

function isColumnSelected(col, selected) {
	const name = col?.name || ''
	const code = col?.code || ''
	return (name && selected.has(name)) || (code && selected.has(code))
}

export function resolveDisplayColumns(schema) {
	if (!schema) return []
	const selected = new Set((schema.selectedFields || []).filter(Boolean))
	// AI 生成的聚合页只写了 selectedFields、columns 为空：按字段名兜底成字符串列，否则整页显示「尚未选择展示字段」
	if (!(schema.columns || []).length && selected.size) {
		return [...selected].map((name) => ({ code: String(name), name: String(name), type: 'string' }))
	}
	return (schema.columns || [])
		.filter((col) => isColumnSelected(col, selected))
		.map((col) => ({
			code: col.code || col.name,
			name: col.name || col.code,
			type: col.type || 'string'
		}))
		.filter((col) => col.name)
}

export function formatCellValue(value) {
	if (value === undefined || value === null || value === '') return '-'
	if (typeof value === 'object') {
		try {
			return JSON.stringify(value)
		} catch {
			return String(value)
		}
	}
	return String(value)
}

const DATE_TIME_MIDNIGHT = /^(\d{4}[-/]\d{1,2}[-/]\d{1,2})[\sT](?:00:00:00|0:00(?::00)?)$/

function formatNumericDisplay(text) {
	if (!/^-?\d+(\.\d+)?$/.test(text)) return null
	const num = Number(text)
	if (!Number.isFinite(num)) return null
	if (Number.isInteger(num) || Math.abs(num - Math.round(num)) < 1e-9) {
		return String(Math.round(num))
	}
	return String(parseFloat(num.toFixed(4)))
}

function formatDateDisplay(text) {
	const midnightMatch = text.match(DATE_TIME_MIDNIGHT)
	if (midnightMatch) {
		return midnightMatch[1].replace(/\//g, '-')
	}
	const normalized = text.match(/^(\d{4}-\d{2}-\d{2})\s+\d{2}:\d{2}:\d{2}$/)
	if (normalized) return normalized[1]
	return text
}

export function formatDisplayValue(value, fieldType = 'string') {
	if (value === undefined || value === null || value === '') return '-'
	if (typeof value === 'object') return formatCellValue(value)

	const type = String(fieldType || 'string').toLowerCase()
	const text = String(value).trim()
	if (!text) return '-'

	if (type.includes('date') || type.includes('time') || DATE_TIME_MIDNIGHT.test(text)) {
		return formatDateDisplay(text)
	}

	if (type.includes('number') || type.includes('int') || type.includes('decimal')) {
		return formatNumericDisplay(text) || text
	}

	const numericText = formatNumericDisplay(text)
	if (numericText !== null && (text.includes('.') || type.includes('decimal'))) {
		return numericText
	}

	return text
}

function normalizeTableDisplay(raw = {}) {
	const source = raw && typeof raw === 'object' ? raw : {}
	const density = ['standard', 'compact', 'loose'].includes(source.density)
		? source.density
		: 'standard'
	const align = ['left', 'center', 'right'].includes(source.align)
		? source.align
		: 'left'
	return { density, align }
}

export {
	normalizeColorRules,
	createCellColorResolver,
	resolveCellBackgroundStyle,
	isColorRuleField
} from './color-rules.js'

export function filterRowsByKeyword(rows, columns, keyword) {
	const text = String(keyword || '').trim().toLowerCase()
	if (!text) return rows
	return (rows || []).filter((row) => {
		return (columns || []).some((col) => {
			const value = formatCellValue(row?.[col.name]).toLowerCase()
			return value.includes(text)
		})
	})
}

export function filterRowsByTab(rows, fieldName, tabValue) {
	if (!fieldName || !tabValue || tabValue === '全部') return rows
	return (rows || []).filter((row) => formatCellValue(row?.[fieldName]) === tabValue)
}

const MAX_TAG_FILTER_OPTIONS = 10

function isDateLikeField(col) {
	const type = String(col?.type || '').toLowerCase()
	const name = String(col?.name || '')
	return type.includes('date') || type.includes('time') || /日期|时间/.test(name)
}

function isNumericColumn(col, rows = []) {
	const type = String(col?.type || '').toLowerCase()
	if (
		type.includes('number')
		|| type.includes('int')
		|| type.includes('decimal')
		|| type.includes('float')
	) {
		return true
	}

	let numericCount = 0
	let sampleCount = 0
	for (const row of (rows || []).slice(0, 30)) {
		const num = parseComparableNumber(row?.[col.name])
		if (num !== null) {
			numericCount += 1
			sampleCount += 1
			continue
		}
		if (formatCellValue(row?.[col.name]) !== '-') {
			sampleCount += 1
		}
	}
	return sampleCount > 0 && numericCount / sampleCount >= 0.8
}

function collectFieldOptions(rows, fieldName) {
	const values = new Set()
	;(rows || []).forEach((row) => {
		const value = formatCellValue(row?.[fieldName])
		if (value && value !== '-') values.add(value)
	})
	return ['全部', ...Array.from(values)]
}

/** 仅低基数分类字段用标签；数值/日期/高基数不用标签（避免成绩等每个值一个按钮） */
export function isTagFilterField(col, rows = []) {
	if (!col || isDateLikeField(col) || isNumericColumn(col, rows)) return false

	const type = String(col?.type || '').toLowerCase()
	const name = String(col?.name || '')
	const categoricalByName = /性别|等级|是否|状态|类型|类别|部门|班级/.test(name)
	const categoricalByType = type.includes('bool')
	if (!categoricalByName && !categoricalByType) return false

	const options = collectFieldOptions(rows, col.name)
	const optionCount = options.length - 1
	return optionCount > 0 && optionCount <= MAX_TAG_FILTER_OPTIONS
}

export function buildFilterGroups(columns, rows) {
	const groups = []
	;(columns || []).forEach((col) => {
		if (isDateLikeField(col)) {
			groups.push({
				type: 'dateRange',
				field: col.name,
				label: col.name
			})
			return
		}
		if (isNumericColumn(col, rows)) {
			groups.push({
				type: 'numberRange',
				field: col.name,
				label: col.name
			})
			return
		}
		if (isTagFilterField(col, rows)) {
			groups.push({
				type: 'tags',
				field: col.name,
				label: col.name,
				options: collectFieldOptions(rows, col.name)
			})
		}
	})
	return groups
}

export function createEmptySheetFilters(groups = []) {
	const filters = {
		tags: {},
		dateRanges: {},
		numberRanges: {}
	}
	groups.forEach((group) => {
		if (group.type === 'tags') {
			filters.tags[group.field] = '全部'
		}
		if (group.type === 'dateRange') {
			filters.dateRanges[group.field] = { start: '', end: '' }
		}
		if (group.type === 'numberRange') {
			filters.numberRanges[group.field] = { min: '', max: '' }
		}
	})
	return filters
}

export function cloneSheetFilters(filters = {}) {
	return {
		tags: { ...(filters.tags || {}) },
		dateRanges: Object.fromEntries(
			Object.entries(filters.dateRanges || {}).map(([key, value]) => [key, { ...value }])
		),
		numberRanges: Object.fromEntries(
			Object.entries(filters.numberRanges || {}).map(([key, value]) => [key, { ...value }])
		)
	}
}

function parseComparableDate(value) {
	const text = formatCellValue(value)
	if (text === '-') return null
	const time = Date.parse(text.replace(/-/g, '/'))
	return Number.isFinite(time) ? time : null
}

function parseDateBoundary(value, boundary = 'start') {
	if (!value) return null
	const date = new Date(String(value).replace(/-/g, '/'))
	if (Number.isNaN(date.getTime())) return null
	if (boundary === 'end') {
		date.setHours(23, 59, 59, 999)
	} else {
		date.setHours(0, 0, 0, 0)
	}
	return date.getTime()
}

function parseComparableNumber(value) {
	const text = formatCellValue(value)
	if (text === '-') return null
	const num = Number(text)
	return Number.isFinite(num) ? num : null
}

export function applySheetFilters(rows, filters = {}) {
	let list = rows || []
	const tags = filters.tags || {}
	Object.keys(tags).forEach((field) => {
		list = filterRowsByTab(list, field, tags[field])
	})

	const dateRanges = filters.dateRanges || {}
	Object.keys(dateRanges).forEach((field) => {
		const { start, end } = dateRanges[field] || {}
		const startTime = parseDateBoundary(start, 'start')
		const endTime = parseDateBoundary(end, 'end')
		if (!startTime && !endTime) return
		list = list.filter((row) => {
			const time = parseComparableDate(row?.[field])
			if (time === null) return false
			if (startTime && time < startTime) return false
			if (endTime && time > endTime) return false
			return true
		})
	})

	const numberRanges = filters.numberRanges || {}
	Object.keys(numberRanges).forEach((field) => {
		const { min, max } = numberRanges[field] || {}
		const minNum = min !== '' && min !== undefined && min !== null ? Number(min) : null
		const maxNum = max !== '' && max !== undefined && max !== null ? Number(max) : null
		if (!Number.isFinite(minNum) && !Number.isFinite(maxNum)) return
		list = list.filter((row) => {
			const num = parseComparableNumber(row?.[field])
			if (num === null) return false
			if (Number.isFinite(minNum) && num < minNum) return false
			if (Number.isFinite(maxNum) && num > maxNum) return false
			return true
		})
	})

	return list
}

export function mergeSheetFilterStructure(filters = {}, groups = []) {
	const template = createEmptySheetFilters(groups)
	const merged = cloneSheetFilters(template)
	Object.keys(merged.tags).forEach((field) => {
		if (filters.tags?.[field] !== undefined) {
			merged.tags[field] = filters.tags[field]
		}
	})
	Object.keys(merged.dateRanges).forEach((field) => {
		const range = filters.dateRanges?.[field]
		if (range) {
			merged.dateRanges[field] = { ...merged.dateRanges[field], ...range }
		}
	})
	Object.keys(merged.numberRanges).forEach((field) => {
		const range = filters.numberRanges?.[field]
		if (range) {
			merged.numberRanges[field] = { ...merged.numberRanges[field], ...range }
		}
	})
	return merged
}

export function hasActiveSheetFilters(filters = {}, groups = []) {
	for (const group of groups || []) {
		if (group.type === 'tags') {
			const value = filters.tags?.[group.field] ?? '全部'
			if (value !== '全部') return true
		}
		if (group.type === 'dateRange') {
			const range = filters.dateRanges?.[group.field] || {}
			if (range.start || range.end) return true
		}
		if (group.type === 'numberRange') {
			const range = filters.numberRanges?.[group.field] || {}
			const min = range.min
			const max = range.max
			if (min !== '' && min !== undefined && min !== null) return true
			if (max !== '' && max !== undefined && max !== null) return true
		}
	}
	return false
}

function findColumnByPattern(columns, pattern, excludePattern) {
	return (columns || []).find((col) => {
		const name = String(col?.name || '')
		if (excludePattern && excludePattern.test(name)) return false
		return pattern.test(name)
	})
}

export function buildSortOptions(columns = []) {
	const options = []
	const createField = findColumnByPattern(columns, /创建/, null)
	const scoreField = findColumnByPattern(columns, /总分|分数/, null)
	const dateField = findColumnByPattern(columns, /考试|日期|时间/, /创建/)

	if (createField) {
		options.push({
			id: `${createField.name}:desc`,
			label: '创建时间',
			field: createField.name,
			order: 'desc'
		})
	}

	if (scoreField) {
		options.push({
			id: `${scoreField.name}:asc`,
			label: '总分 升序',
			field: scoreField.name,
			order: 'asc'
		})
		options.push({
			id: `${scoreField.name}:desc`,
			label: '总分 降序',
			field: scoreField.name,
			order: 'desc'
		})
	}

	if (dateField) {
		options.push({
			id: `${dateField.name}:asc`,
			label: `${dateField.name} 升序`,
			field: dateField.name,
			order: 'asc'
		})
		options.push({
			id: `${dateField.name}:desc`,
			label: `${dateField.name} 降序`,
			field: dateField.name,
			order: 'desc'
		})
	}

	if (!options.length && columns.length) {
		const first = columns[0]
		options.push({
			id: `${first.name}:desc`,
			label: `${first.name} 降序`,
			field: first.name,
			order: 'desc'
		})
	}

	return options
}

function compareSortValues(left, right) {
	const leftText = formatCellValue(left)
	const rightText = formatCellValue(right)
	if (leftText === '-' && rightText === '-') return 0
	if (leftText === '-') return 1
	if (rightText === '-') return -1

	const leftDate = Date.parse(leftText.replace(/-/g, '/'))
	const rightDate = Date.parse(rightText.replace(/-/g, '/'))
	if (Number.isFinite(leftDate) && Number.isFinite(rightDate)) {
		return leftDate - rightDate
	}

	const leftNum = Number(leftText)
	const rightNum = Number(rightText)
	if (Number.isFinite(leftNum) && Number.isFinite(rightNum)) {
		return leftNum - rightNum
	}

	return leftText.localeCompare(rightText, 'zh-CN')
}

export function sortAggregateRows(rows, sortOption) {
	const list = Array.isArray(rows) ? [...rows] : []
	if (!sortOption?.field) return list
	const factor = sortOption.order === 'asc' ? 1 : -1
	list.sort((a, b) => compareSortValues(a?.[sortOption.field], b?.[sortOption.field]) * factor)
	return list
}

export function parseOutputDataPayload(payload) {
	let data = payload
	if (payload?.data && typeof payload.data === 'object') {
		if (payload.ok === true || payload.data.columns || payload.data.rows || payload.data.pagination) {
			data = payload.data
		}
	}
	if (!data || typeof data !== 'object') {
		data = {}
	}
	const columns = Array.isArray(data.columns) ? data.columns : []
	const rows = Array.isArray(data.rows) ? data.rows : []
	const pagination = data.pagination || {}
	const perPage = Number(pagination.per_page ?? pagination.pageSize ?? 20)
	return {
		columns,
		rows,
		pagination: {
			total: Number(pagination.total ?? rows.length ?? 0),
			current_page: Number(pagination.current_page ?? pagination.page ?? 1),
			per_page: Math.min(Math.max(perPage, 1), 100),
			last_page: Number(pagination.last_page ?? 0) || undefined
		}
	}
}

export function resolveEmptyMessage({ hasScope, schema, displayColumns }) {
	if (!hasScope) return EMPTY_MESSAGES.scope
	if (!schema) return EMPTY_MESSAGES.unpublished
	if (!schema.source?.flowId) return EMPTY_MESSAGES.noSource
	if (!displayColumns.length) return EMPTY_MESSAGES.noFields
	return ''
}

export function parseAggregateViewAccess(payload) {
	const data = payload?.data || payload?.access || payload || {}
	if (!data || typeof data !== 'object') return false
	if (data.can_read === true || data.canRead === true) return true
	if (data.can_create === true || data.canCreate === true) return true
	if (data.can_mutate === true || data.canMutate === true) return true
	const scope = String(data.data_scope ?? data.dataScope ?? '').trim()
	return scope.length > 0
}

export function parseIsSuperAdmin(payload) {
	const data = payload?.data || payload?.access || payload || {}
	return data.is_super_admin === true || data.isSuperAdmin === true
}

const DATE_PICKER_START_YEAR = 1970

export function parseFilterDateParts(value) {
	const text = String(value || '').trim()
	const match = text.match(/^(\d{4})-(\d{1,2})-(\d{1,2})/)
	if (!match) {
		const now = new Date()
		return {
			year: now.getFullYear(),
			month: now.getMonth() + 1,
			day: now.getDate()
		}
	}
	return {
		year: Number(match[1]),
		month: Number(match[2]),
		day: Number(match[3])
	}
}

export function formatFilterDateParts(year, month, day) {
	return `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`
}

export function buildFilterDatePickerColumns(year, month) {
	const endYear = new Date().getFullYear() + 5
	const years = []
	for (let y = DATE_PICKER_START_YEAR; y <= endYear; y += 1) {
		years.push(String(y))
	}
	const months = Array.from({ length: 12 }, (_, index) => String(index + 1).padStart(2, '0'))
	const safeYear = Number(year) || new Date().getFullYear()
	const safeMonth = Number(month) || 1
	const daysInMonth = new Date(safeYear, safeMonth, 0).getDate()
	const days = Array.from({ length: daysInMonth }, (_, index) => String(index + 1).padStart(2, '0'))
	return { years, months, days }
}

export function datePartsToPickerIndices(parts, columns) {
	const yearIdx = Math.max(0, columns.years.indexOf(String(parts.year)))
	const monthIdx = Math.max(0, Math.min(11, parts.month - 1))
	const dayIdx = Math.max(0, Math.min(columns.days.length - 1, parts.day - 1))
	return [yearIdx, monthIdx, dayIdx]
}

export function pickerIndicesToDateString(indices, columns) {
	const year = Number(columns.years[indices[0]] || new Date().getFullYear())
	const month = Number(columns.months[indices[1]] || 1)
	const day = Number(columns.days[indices[2]] || 1)
	return formatFilterDateParts(year, month, day)
}

export function normalizeFilterDatePickerIndices(indices, columns) {
	const year = Number(columns.years[indices[0]] || new Date().getFullYear())
	const month = Number(columns.months[indices[1]] || 1)
	const nextColumns = buildFilterDatePickerColumns(year, month)
	const nextIndices = [...indices]
	nextIndices[2] = Math.min(nextIndices[2], nextColumns.days.length - 1)
	return { indices: nextIndices, columns: nextColumns }
}
