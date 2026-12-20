const DATE_PATTERN = /^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/

const OPERATORS_BY_FIELD_TYPE = {
	number: ['equals', 'notEquals', 'gt', 'gte', 'lt', 'lte', 'empty', 'notEmpty'],
	date: ['equals', 'notEquals', 'gte', 'lte', 'empty', 'notEmpty'],
	boolean: ['equals', 'notEquals', 'empty', 'notEmpty'],
	json: ['contains', 'notContains', 'empty', 'notEmpty'],
	string: ['equals', 'notEquals', 'contains', 'notContains', 'empty', 'notEmpty']
}

function resolveFieldTypeKey(fieldType = 'string') {
	const type = String(fieldType || 'string').toLowerCase()
	if (type.includes('json')) return 'json'
	if (type.includes('bool')) return 'boolean'
	if (type.includes('date') || type.includes('time')) return 'date'
	if (type.includes('number') || type.includes('int') || type.includes('decimal')) return 'number'
	return 'string'
}

function normalizeOperatorForFieldType(operator, fieldType = 'string') {
	const op = normalizeOperator(operator)
	const allowed = OPERATORS_BY_FIELD_TYPE[resolveFieldTypeKey(fieldType)] || OPERATORS_BY_FIELD_TYPE.string
	return allowed.includes(op) ? op : allowed[0]
}

function normalizeOperator(operator) {
	const map = {
		eq: 'equals',
		ne: 'notEquals',
		'==': 'equals',
		'!=': 'notEquals',
		not_equals: 'notEquals',
		include: 'contains',
		not_include: 'notContains',
		is_empty: 'empty',
		isempty: 'empty',
		is_not_empty: 'notEmpty',
		isnotempty: 'notEmpty',
		gt: 'gt',
		gte: 'gte',
		ge: 'gte',
		lt: 'lt',
		lte: 'lte',
		le: 'lte'
	}
	const key = String(operator || 'equals').trim()
	const lower = key.toLowerCase()
	return map[lower] || map[key] || lower
}

function rawCellText(value) {
	if (value === undefined || value === null) return ''
	if (typeof value === 'object') {
		try {
			return JSON.stringify(value)
		} catch {
			return String(value)
		}
	}
	return String(value)
}

function isBlank(value) {
	return rawCellText(value).trim() === ''
}

function parseNumericValue(value) {
	const text = rawCellText(value).trim()
	if (!text || text === '-') return NaN
	const num = Number(text)
	return Number.isFinite(num) ? num : NaN
}

function isNumericOperator(operator) {
	const op = normalizeOperator(operator)
	return ['gt', 'gte', 'lt', 'lte', 'equals', 'notEquals'].includes(op)
}

function shouldCompareAsNumber(leftValue, rightValue, operator) {
	if (!isNumericOperator(operator)) return false
	return Number.isFinite(parseNumericValue(leftValue)) && Number.isFinite(parseNumericValue(rightValue))
}

function parseDateParts(value) {
	const text = rawCellText(value).trim()
	if (!text) return null
	const match = text.match(DATE_PATTERN)
	if (!match) {
		const time = Date.parse(text.replace(/-/g, '/'))
		return Number.isFinite(time) ? { time, hasTime: /\d{1,2}:\d{1,2}/.test(text) } : null
	}
	const [, y, m, d, hh, mm, ss] = match
	const time = Date.parse(`${y}/${m}/${d} ${hh || '0'}:${mm || '0'}:${ss || '0'}`)
	if (!Number.isFinite(time)) return null
	return {
		time,
		hasTime: hh !== undefined && hh !== ''
	}
}

function compareValues(leftValue, rightValue, operator, fieldType = 'string') {
	const op = normalizeOperator(operator)
	const leftText = rawCellText(leftValue)
	const rightText = rawCellText(rightValue)
	let type = String(fieldType || 'string').toLowerCase()

	if (op === 'empty') return isBlank(leftValue)
	if (op === 'notEmpty') return !isBlank(leftValue)

	if (shouldCompareAsNumber(leftValue, rightValue, op)) {
		type = 'number'
	}

	if (type.includes('date') || type.includes('time')) {
		const leftDate = parseDateParts(leftValue)
		const rightDate = parseDateParts(rightValue)
		if (!leftDate || !rightDate) {
			if (op === 'notEquals') return true
			return false
		}
		const leftTime = leftDate.hasTime ? leftDate.time : new Date(leftDate.time).setHours(0, 0, 0, 0)
		const rightTime = rightDate.hasTime ? rightDate.time : new Date(rightDate.time).setHours(0, 0, 0, 0)
		if (op === 'equals') return leftTime === rightTime
		if (op === 'notEquals') return leftTime !== rightTime
		if (op === 'gte') return leftTime >= rightTime
		if (op === 'lte') return leftTime <= rightTime
		return false
	}

	if (type.includes('number') || type.includes('int') || type.includes('decimal')) {
		const leftNum = Number(leftText)
		const rightNum = Number(rightText)
		const comparable = Number.isFinite(leftNum) && Number.isFinite(rightNum)
		if (!comparable) {
			if (op === 'notEquals') return true
			return false
		}
		if (op === 'equals') return leftNum === rightNum
		if (op === 'notEquals') return leftNum !== rightNum
		if (op === 'gt') return leftNum > rightNum
		if (op === 'gte') return leftNum >= rightNum
		if (op === 'lt') return leftNum < rightNum
		if (op === 'lte') return leftNum <= rightNum
		return false
	}

	if (type.includes('bool')) {
		const leftBool = leftText === 'true' || leftText === '1' || leftValue === true
		const rightBool = rightText === 'true' || rightText === '1' || rightValue === true
		if (op === 'equals') return leftBool === rightBool
		if (op === 'notEquals') return leftBool !== rightBool
		return false
	}

	if (type.includes('json')) {
		if (op === 'contains') return leftText.includes(rightText)
		if (op === 'notContains') return !leftText.includes(rightText)
		return false
	}

	if (op === 'contains') return leftText.includes(rightText)
	if (op === 'notContains') return !leftText.includes(rightText)
	if (op === 'equals') return leftText === rightText
	if (op === 'notEquals') return leftText !== rightText
	return leftText.localeCompare(rightText, 'zh-CN') === 0
}

function normalizeCondition(raw = {}, fallbackField = '') {
	const field = raw.field || raw.fieldName || raw.column || fallbackField || ''
	return {
		field,
		fieldCode: raw.fieldCode || '',
		operator: normalizeOperator(raw.operator),
		value: raw.value ?? raw.matchValue ?? ''
	}
}

function normalizeLegacyRule(raw = {}) {
	if (Array.isArray(raw.conditions) && raw.conditions.length) {
		const mode = raw.mode || (raw.matchMode === 'any' ? 'independent' : 'joint')
		const applyScope = raw.applyScope || (mode === 'joint' ? 'row' : 'column')
		return {
			mode,
			applyScope,
			color: raw.color || raw.backgroundColor || raw.background || '',
			colorEnabled: raw.colorEnabled !== false && !!(raw.color || raw.backgroundColor || raw.background),
			conditions: raw.conditions.map((item) => normalizeCondition(item)).filter((item) => item.field)
		}
	}

	const legacyConditions = raw.colorConditions || raw.filterRules || []
	if (legacyConditions.length) {
		const mode = raw.matchMode === 'any' ? 'independent' : 'joint'
		return {
			mode,
			applyScope: raw.applyScope || (mode === 'joint' ? 'row' : 'column'),
			color: raw.color || raw.backgroundColor || '',
			colorEnabled: raw.colorEnabled !== false && !!(raw.color || raw.backgroundColor),
			conditions: legacyConditions.map((item) => normalizeCondition(item)).filter((item) => item.field)
		}
	}

	const field = raw.field || raw.fieldName || raw.column || ''
	if (!field) return null

	return {
		mode: raw.matchMode === 'any' ? 'independent' : 'joint',
		applyScope: raw.applyScope || 'column',
		color: raw.color || raw.backgroundColor || raw.background || '',
		colorEnabled: raw.colorEnabled !== false && !!(raw.color || raw.backgroundColor || raw.background),
		conditions: [normalizeCondition(raw, field)]
	}
}

/**
 * 加载 schema 时不传 availableColumns，避免 columns 为空误删条件。
 */
export function normalizeColorRules(rawRules = [], availableColumns) {
	const list = Array.isArray(rawRules) ? rawRules : []
	const available = Array.isArray(availableColumns)
		? new Set(availableColumns.map((col) => col?.name).filter(Boolean))
		: null

	return list
		.map((item) => normalizeLegacyRule(item))
		.filter(Boolean)
		.map((rule) => {
			let conditions = rule.conditions.filter((condition) => condition.field)
			if (available) {
				conditions = conditions.filter((condition) => available.has(condition.field))
			}
			const mode = rule.mode === 'independent' ? 'independent' : 'joint'
			const applyScope = mode === 'joint'
				? 'row'
				: (rule.applyScope === 'row' ? 'row' : 'column')
			return {
				...rule,
				mode,
				applyScope,
				conditions
			}
		})
		.filter((rule) => rule.conditions.length > 0)
}

function getFieldType(fieldName, columnTypeMap = {}) {
	return columnTypeMap[fieldName] || 'string'
}

function matches(row, condition, columnTypeMap) {
	if (!condition.field) return false
	let fieldType = getFieldType(condition.field, columnTypeMap)
	const rawOperator = normalizeOperator(condition.operator)
	if (shouldCompareAsNumber(row?.[condition.field], condition.value, rawOperator)) {
		fieldType = 'number'
	}
	const operator = normalizeOperatorForFieldType(condition.operator, fieldType)
	return compareValues(row?.[condition.field], condition.value, operator, fieldType)
}

function ruleMatchesRow(rule, row, columnTypeMap) {
	const conditions = (rule.conditions || []).filter((condition) => condition.field)
	if (!conditions.length) return false
	return rule.mode === 'joint'
		? conditions.every((condition) => matches(row, condition, columnTypeMap))
		: conditions.some((condition) => matches(row, condition, columnTypeMap))
}

export function createCellColorResolver(colorRules = [], columns = []) {
	const normalized = normalizeColorRules(colorRules, columns)
	const ordered = [...normalized].reverse().filter((rule) => rule.colorEnabled && rule.color)
	const columnTypeMap = Object.fromEntries(
		(columns || []).map((col) => [col.name, col.type || 'string'])
	)

	return {
		resolveRowBackground(row) {
			if (!row) return ''
			for (const rule of ordered) {
				if (rule.mode === 'joint' || rule.applyScope === 'row') {
					if (ruleMatchesRow(rule, row, columnTypeMap)) {
						return rule.color
					}
				}
			}
			return ''
		},
		resolveColumnValueColor(row, fieldName) {
			if (!row || !fieldName) return ''
			for (const rule of ordered) {
				if (rule.mode === 'joint' || rule.applyScope === 'row') continue
				const conditions = (rule.conditions || []).filter((condition) => condition.field)
				if (conditions.some((condition) => (
					condition.field === fieldName && matches(row, condition, columnTypeMap)
				))) {
					return rule.color
				}
			}
			return ''
		}
	}
}

export function resolveCellBackgroundStyle(row, _fieldName, colorRules = [], columns = []) {
	const resolver = createCellColorResolver(colorRules, columns)
	const backgroundColor = resolver.resolveRowBackground(row)
	return backgroundColor ? { backgroundColor } : null
}

export function collectColorRuleFields(colorRules = []) {
	const fields = new Set()
	normalizeColorRules(colorRules).forEach((rule) => {
		;(rule.conditions || []).forEach((condition) => {
			if (condition.field) fields.add(condition.field)
		})
	})
	return fields
}

export function isColorRuleField(fieldName, colorRules = []) {
	return collectColorRuleFields(colorRules).has(fieldName)
}
