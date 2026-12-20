export const TABLE_ROW_LIMIT_OPTIONS = [10, 25, 50, 100, 200]
export const TABLE_ROW_LIMIT_DEFAULT = 50
/** @deprecated 仅作响应解析缺省 fallback，请求 per_page 请用 coerceTableRowLimit */
export const DASHBOARD_TABLE_PAGE_SIZE = TABLE_ROW_LIMIT_DEFAULT

export function coerceTableRowLimit(raw) {
	const n = Number(raw)
	if (TABLE_ROW_LIMIT_OPTIONS.includes(n)) return n
	return TABLE_ROW_LIMIT_DEFAULT
}

const QUERY_TYPES = new Set(['metric', 'bar', 'line', 'pie', 'ranking', 'table', 'progress'])
const DETAIL_TYPES = new Set(['bar', 'line', 'pie', 'ranking'])

const TYPE_ALIAS = {
	text: 'text',
	richtext: 'text',
	'rich-text': 'text',
	文本: 'text',
	clock: 'clock',
	time: 'clock',
	datetime: 'clock',
	时间: 'clock',
	countdown: 'countdown',
	timer: 'countdown',
	counter: 'counter',
	计时计数: 'counter',
	metric: 'metric',
	indicator: 'metric',
	kpi: 'metric',
	stat: 'metric',
	number: 'metric',
	'metric-card': 'metric',
	'indicator-card': 'metric',
	指标卡: 'metric',
	filter: 'filter',
	筛选: 'filter',
	bar: 'bar',
	column: 'bar',
	'bar-chart': 'bar',
	'column-chart': 'bar',
	柱状图: 'bar',
	line: 'line',
	'line-chart': 'line',
	area: 'line',
	折线图: 'line',
	pie: 'pie',
	donut: 'pie',
	ring: 'pie',
	'pie-chart': 'pie',
	饼图: 'pie',
	ranking: 'ranking',
	rank: 'ranking',
	leaderboard: 'ranking',
	topn: 'ranking',
	排行榜: 'ranking',
	table: 'table',
	detail: 'table',
	'detail-table': 'table',
	list: 'table',
	明细表: 'table',
	progress: 'progress',
	gauge: 'progress',
	'progress-chart': 'progress',
	进度图: 'progress'
}

const DEFAULT_TITLES = {
	text: '文本',
	clock: '当前时间',
	countdown: '计时',
	counter: '计时计数',
	metric: '指标',
	filter: '筛选',
	bar: '柱状图',
	line: '折线图',
	pie: '饼图',
	ranking: '排行榜',
	table: '明细表',
	progress: '进度',
	unknown: '组件'
}

const DEFAULT_CARD_RADIUS = 16

const THEME_PRESETS = {
	default: {
		canvasBackground: '#eef3fb',
		fontColor: '#1f2937'
	},
	dark: {
		canvasBackground: '#0f172a',
		fontColor: '#e5e7eb'
	}
}

const EMPTY_MESSAGES = {
	scope: '缺少栏目信息',
	unpublished: '仪表盘尚未发布',
	noWidgets: '尚未配置组件'
}

function toNumber(value, fallback) {
	const num = Number(value)
	return Number.isFinite(num) ? num : fallback
}

function normalizeSortOrder(value) {
	const text = String(value || '').toLowerCase()
	if (text === 'desc' || text === 'descending' || text === 'descend') return 'desc'
	if (text === 'asc' || text === 'ascending' || text === 'ascend') return 'asc'
	return ''
}

function parseMaybeJson(value) {
	if (typeof value !== 'string') return value
	try {
		return JSON.parse(value)
	} catch {
		return null
	}
}

function isDashboardShape(value) {
	if (!value || typeof value !== 'object' || Array.isArray(value)) return false
	return value.pageType === 'dashboard' || Array.isArray(value.widgets)
}

function pickSchemaBody(payload) {
	const source = parseMaybeJson(payload)
	if (!source || typeof source !== 'object') return null
	if (source.schema) {
		const schema = parseMaybeJson(source.schema)
		if (schema && typeof schema === 'object') return schema
	}
	if (source.definition?.schema) {
		const schema = parseMaybeJson(source.definition.schema)
		if (schema && typeof schema === 'object') return schema
	}
	if (source.data?.schema) {
		const schema = parseMaybeJson(source.data.schema)
		if (schema && typeof schema === 'object') return schema
	}
	if (isDashboardShape(source)) return source
	return null
}

export function normalizeWidgetType(widget) {
	const raw = String(widget?.widgetType || widget?.type || widget?.rendererKey || '').trim()
	if (!raw) return 'unknown'
	if (TYPE_ALIAS[raw]) return TYPE_ALIAS[raw]
	const lower = raw.toLowerCase()
	if (TYPE_ALIAS[lower]) return TYPE_ALIAS[lower]
	if (lower.includes('filter') || raw.includes('筛选')) return 'filter'
	if (lower.includes('rank') || raw.includes('排行')) return 'ranking'
	if (lower.includes('pie') || lower.includes('donut') || lower.includes('ring') || raw.includes('饼')) return 'pie'
	if (lower.includes('line') || lower.includes('area') || raw.includes('折线')) return 'line'
	if (lower.includes('bar') || lower.includes('column') || raw.includes('柱')) return 'bar'
	if (lower.includes('metric') || lower.includes('indicator') || lower.includes('kpi') || raw.includes('指标')) return 'metric'
	if (lower.includes('progress') || lower.includes('gauge') || raw.includes('进度')) return 'progress'
	if (lower.includes('countdown') || lower.includes('timer') || raw.includes('计时')) return 'countdown'
	if (lower.includes('detail') || lower.includes('table') || raw.includes('明细')) return 'table'
	if (lower.includes('clock') || lower === 'time' || lower.includes('datetime') || raw.includes('时间')) return 'clock'
	if (lower.includes('text') || raw.includes('文本')) return 'text'
	return 'unknown'
}

function normalizeFieldRef(raw) {
	if (raw === undefined || raw === null || raw === '') return null
	if (typeof raw === 'string' || typeof raw === 'number') {
		const text = String(raw)
		return {
			fieldId: text,
			name: text,
			aggregation: '',
			alias: '',
			format: '',
			detailOnly: false,
			sort: ''
		}
	}
	if (typeof raw !== 'object') return null
	const fieldId = raw.fieldId || raw.field_id || raw.id || raw.code || raw.key || raw.name || ''
	const name = raw.name || raw.label || raw.fieldName || raw.field_name || raw.title || raw.alias || fieldId
	if (!fieldId && !name) return null
	return {
		fieldId: String(fieldId || name),
		name: String(name),
		fieldName: String(raw.fieldName || raw.field_name || name),
		fieldType: String(raw.fieldType || raw.field_type || ''),
		aggregation: raw.aggregation || raw.agg || '',
		alias: raw.alias || raw.displayName || '',
		format: raw.format || raw.displayFormat || raw.valueFormat || '',
		calculation: raw.calculation || '',
		detailOnly: !!(raw.detailOnly || raw.detail_only),
		sort: normalizeSortOrder(raw.sort || raw.order || raw.sortOrder || '')
	}
}

function mapFields(value) {
	if (!Array.isArray(value)) return []
	return value.map(normalizeFieldRef).filter(Boolean)
}

const NUMBER_FIELD_TYPES = new Set(['number', 'currency', 'percent', 'integer', 'float', 'decimal'])
const DATE_FIELD_TYPES = new Set(['date', 'datetime', 'time'])

function readFilterKindStyle(style = {}) {
	return String(style.filterKind || style.filter_kind || '').toLowerCase()
}

function readFilterFieldTypeStyle(style = {}) {
	return String(style.filterFieldType || style.filter_field_type || '').toLowerCase()
}

function resolveFilterKind(style) {
	const explicit = readFilterKindStyle(style)
	if (explicit === 'range' || explicit === 'time') return explicit
	if (explicit === 'dropdown') return 'dropdown'
	const fieldType = readFilterFieldTypeStyle(style)
	if (DATE_FIELD_TYPES.has(fieldType)) return 'time'
	if (NUMBER_FIELD_TYPES.has(fieldType)) return 'range'
	return 'dropdown'
}

function readFilterTargetsFromStyle(style = {}) {
	const raw = style.targetWidgetIds ?? style.target_widget_ids
	if (!Array.isArray(raw)) return []
	return raw.map((item) => String(item ?? '')).filter(Boolean)
}

function readFilterLinkMode(style = {}) {
	const raw = String(style.filterLinkMode ?? style.filter_link_mode ?? '').toLowerCase()
	return raw === 'linked' ? 'linked' : 'single'
}

function readLinkedFilterWidgetId(style = {}) {
	return String(style.linkedFilterWidgetId ?? style.linked_filter_widget_id ?? '')
}

export function readFilterTargets(widget) {
	if (!widget) return []
	const cached = widget.filterMeta?.targets
	if (Array.isArray(cached) && cached.length) return cached
	return readFilterTargetsFromStyle(widget.style || {})
}

export function readWidgetLinkMode(widget) {
	if (!widget) return 'single'
	if (widget.filterMeta?.linkMode === 'linked') return 'linked'
	return readFilterLinkMode(widget.style || {})
}

export function readWidgetLinkedParentId(widget) {
	const fromMeta = widget?.filterMeta?.linkedFilterWidgetId
	if (fromMeta) return String(fromMeta)
	return readLinkedFilterWidgetId(widget?.style || {})
}

function defaultFilterOperator(kind, binding) {
	const saved = binding?.filters?.[0]?.operator
	if (saved) return String(saved)
	return kind === 'dropdown' ? 'in' : 'between'
}

function normalizeStaticOptions(value) {
	if (!Array.isArray(value)) return []
	return value.map((item) => {
		if (item && typeof item === 'object') {
			if (item.value !== undefined || item.label !== undefined || item.name !== undefined || item.id !== undefined) {
				const optionValue = item.value ?? item.id ?? item.label ?? item.name
				return {
					value: String(optionValue ?? ''),
					label: String(item.label ?? item.name ?? optionValue ?? '')
				}
			}
			const keys = Object.keys(item).filter((key) => item[key] !== undefined && item[key] !== null && typeof item[key] !== 'object')
			if (keys.length) {
				const text = String(item[keys[0]])
				return { value: text, label: text }
			}
			return null
		}
		if (item === undefined || item === null || item === '') return null
		return { value: String(item), label: String(item) }
	}).filter((item) => item && item.value !== '')
}

function buildFilterMeta(widget, style, binding) {
	const kind = resolveFilterKind(style)
	const condition = Array.isArray(binding.filters) ? binding.filters[0] : null
	const dimension = normalizeFieldRef((binding.dimensions || [])[0] || condition)
	const fieldId = String(
		condition?.fieldId || condition?.field_id || dimension?.fieldId || dimension?.field_id || ''
	)
	return {
		kind,
		operator: defaultFilterOperator(kind, binding),
		fieldId,
		fieldName: dimension?.fieldName || dimension?.name || widget.title || '筛选',
		targets: readFilterTargetsFromStyle(style),
		linkMode: readFilterLinkMode(style),
		linkedFilterWidgetId: readLinkedFilterWidgetId(style),
		fieldType: readFilterFieldTypeStyle(style)
	}
}

function normalizePosition(position, index) {
	const source = position && typeof position === 'object' ? position : {}
	return {
		x: toNumber(source.x, 0),
		y: toNumber(source.y, index),
		w: toNumber(source.w, 60),
		h: toNumber(source.h, 20)
	}
}

function normalizeWidget(source, index) {
	if (!source || typeof source !== 'object') return null
	const widgetType = normalizeWidgetType(source)
	const style = source.style && typeof source.style === 'object' ? source.style : {}
	const binding = source.dataBinding || source.data_binding || {}
	const dimensions = mapFields(binding.dimensions)
	let metrics = mapFields(binding.metrics)
	let currentValueField = mapFields(
		Array.isArray(binding.currentValueField)
			? binding.currentValueField
			: (binding.currentValueField || binding.currentField ? [binding.currentValueField || binding.currentField] : [])
	)
	let targetValueField = mapFields(
		Array.isArray(binding.targetValueField)
			? binding.targetValueField
			: (binding.targetValueField || binding.targetField ? [binding.targetValueField || binding.targetField] : [])
	)
	if (widgetType === 'progress') {
		if (currentValueField.length || targetValueField.length) {
			metrics = [...currentValueField, ...targetValueField]
		} else if (metrics.length >= 2) {
			currentValueField = [metrics[0]]
			targetValueField = [metrics[1]]
			metrics = [...currentValueField, ...targetValueField]
		}
	}
	const fields = mapFields(binding.fields || binding.columns || binding.selectedFields || binding.detailFields)
	const title = source.title || source.name || DEFAULT_TITLES[widgetType] || '组件'
	return {
		widgetId: String(source.widgetId || source.id || `dw-${index}`),
		widgetType,
		rawType: String(source.widgetType || source.type || source.rendererKey || ''),
		title,
		content: source.content || source.text || style.content || '',
		position: normalizePosition(source.position, index),
		dataSource: source.dataSource || source.data_source || null,
		dataBinding: {
			dimensions,
			metrics,
			fields,
			filters: Array.isArray(binding.filters) ? binding.filters : [],
			filterMatchMode: binding.filterMatchMode === 'any' ? 'any' : 'all',
			currentValueField,
			targetValueField,
			targetValue: binding.targetValue ?? style.targetValue ?? style.target ?? null,
			sortField: binding.sortField || binding.sort_field || '',
			sortOrder: normalizeSortOrder(binding.sortOrder || binding.sort_order || ''),
			unit: binding.unit || style.unit || ''
		},
		style,
		unit: style.unit || binding.unit || '',
		displayLimit: toNumber(style.topN ?? style.rankLimit ?? style.limit, 0),
		countdownTarget: style.targetTime || style.deadline || style.endTime || source.targetTime || (widgetType === 'countdown' ? (source.content || '') : ''),
		filterMeta: widgetType === 'filter' ? buildFilterMeta({ ...source, title }, style, binding) : null,
		raw: source
	}
}

function normalizeGlobalSettings(raw) {
	const source = raw && typeof raw === 'object' ? raw : {}
	const autoRefresh = !!source.autoRefresh
	const rawInterval = Math.trunc(Number(source.refreshInterval))
	const refreshInterval = autoRefresh
		? ([60, 300, 600].includes(rawInterval) ? rawInterval : 60)
		: 0
	return {
		themePreset: source.themePreset || 'default',
		autoRefresh,
		refreshInterval,
		canvasBackground: source.canvasBackground || '',
		widgetFontColor: source.widgetFontColor || '',
		widgetBorderColor: source.widgetBorderColor || '',
		widgetRadius: source.widgetRadius,
		widgetShadow: source.widgetShadow,
		themeColor: source.themeColor || '',
		description: source.description || source.subtitle || '',
		// 统计范围（XJ）：空 = 没设置过的老看板。只用来显示说明，规则在网关（RT3 第三轮，OB）
		dataScope: source.dataScope ? String(source.dataScope) : ''
	}
}

export function parseDashboardSchema(payload, nodeName = '') {
	const raw = pickSchemaBody(payload)
	if (!raw) return null
	const widgets = (Array.isArray(raw.widgets) ? raw.widgets : [])
		.map((widget, index) => normalizeWidget(widget, index))
		.filter(Boolean)
	return {
		pageName: raw.pageName || raw.name || nodeName || '',
		pageDesc: raw.pageDesc || raw.description || raw.subtitle || raw.globalSettings?.description || '',
		globalSettings: normalizeGlobalSettings(raw.globalSettings),
		widgets
	}
}

function isDarkColor(color) {
	const match = String(color || '').trim().match(/^#([0-9a-f]{6})$/i)
	if (!match) return false
	const num = parseInt(match[1], 16)
	const red = (num >> 16) & 255
	const green = (num >> 8) & 255
	const blue = num & 255
	return (0.299 * red + 0.587 * green + 0.114 * blue) < 140
}

function matchPreset(preset) {
	const text = String(preset || '').toLowerCase()
	if (text.includes('dark') || String(preset || '').includes('深色')) return 'dark'
	return 'default'
}

export function resolveTheme(globalSettings = {}) {
	const preset = THEME_PRESETS[matchPreset(globalSettings.themePreset)]
	const canvasBackground = globalSettings.canvasBackground || preset.canvasBackground
	const dark = isDarkColor(canvasBackground) || matchPreset(globalSettings.themePreset) === 'dark'
	const shadowValue = globalSettings.widgetShadow
	const shadow = !(shadowValue === false || shadowValue === 0 || shadowValue === 'none' || shadowValue === 'false')
	const themePreset = String(globalSettings.themePreset || 'default')
	return {
		canvasBackground,
		fontColor: globalSettings.widgetFontColor || (dark ? '#e5e7eb' : preset.fontColor),
		borderColor: globalSettings.widgetBorderColor || (dark ? 'rgba(255,255,255,0.08)' : ''),
		radius: toNumber(globalSettings.widgetRadius, DEFAULT_CARD_RADIUS) || DEFAULT_CARD_RADIUS,
		shadow,
		cardBackground: dark ? '#1e293b' : '#ffffff',
		dark,
		themeColor: globalSettings.themeColor || '#2563eb',
		themePreset,
		builtin: themePreset !== 'custom'
	}
}

function finiteStyleNumber(value, fallback) {
	if (value === undefined || value === null || value === '') return fallback
	const num = Number(value)
	return Number.isFinite(num) ? num : fallback
}

export function resolveTextViewStyle(style = {}, theme = {}) {
	const fontSize = finiteStyleNumber(style.fontSize, 15)
	const weightNum = Number(style.fontWeight)
	const fontWeight = Number.isFinite(weightNum) ? Math.min(700, Math.max(400, weightNum)) : 400
	const align = style.align === 'left' || style.align === 'right' ? style.align : 'center'
	const rawPad = finiteStyleNumber(style.padding, 16)
	const background = !style.background || style.background === 'transparent' ? 'transparent' : style.background
	const hasFill = background !== 'transparent'
	const color = style.color || theme.fontColor || '#1f2937'
	const size = Math.min(40, Math.max(30, Math.round(fontSize * 1.6)))
	const padY = hasFill
		? Math.min(24, Math.max(16, Math.round(rawPad * 0.5)))
		: Math.min(16, Math.max(8, Math.round(rawPad * 0.35)))
	const radius = hasFill ? Math.min(20, Math.max(12, Math.round(finiteStyleNumber(style.borderRadius, 8) * 1.5))) : 0
	return {
		fontSize: `${size}rpx`,
		fontWeight: String(fontWeight),
		color,
		textAlign: align,
		justifyContent: align === 'left' ? 'flex-start' : align === 'right' ? 'flex-end' : 'center',
		padding: hasFill ? `${padY}rpx 28rpx` : `${padY}rpx 8rpx`,
		borderRadius: `${radius}rpx`,
		background,
		border: 'none',
		boxShadow: 'none',
		lineHeight: fontWeight >= 600 ? '1.4' : '1.55'
	}
}

export function resolveClockViewStyle(style = {}, theme = {}) {
	const fontSize = finiteStyleNumber(style.fontSize, 22)
	const align = style.align === 'left' || style.align === 'right' ? style.align : 'center'
	const background = !style.background || style.background === 'transparent' ? 'transparent' : style.background
	const hasFill = background !== 'transparent'
	const size = Math.min(52, Math.max(40, Math.round(fontSize * 1.8)))
	const radius = hasFill ? Math.min(20, Math.max(12, Math.round(finiteStyleNumber(style.borderRadius, 8) * 1.5))) : 0
	return {
		fontSize: `${size}rpx`,
		fontWeight: '700',
		color: style.color || theme.fontColor || '#1f2937',
		textAlign: align,
		justifyContent: align === 'left' ? 'flex-start' : align === 'right' ? 'flex-end' : 'center',
		padding: hasFill ? '16rpx 24rpx' : '12rpx 8rpx',
		borderRadius: `${radius}rpx`,
		background,
		border: 'none',
		boxShadow: 'none',
		lineHeight: '1.3'
	}
}

function isClearFill(value) {
	const text = String(value ?? '').trim().toLowerCase()
	return text === '' || text === 'transparent' || text === 'none' || text === 'rgba(0,0,0,0)' || text === 'rgba(0, 0, 0, 0)'
}

export function resolveCounterCardStyle(style = {}, theme = {}) {
	const fillMode = String(style.fillMode || '').trim().toLowerCase()
	const markedTransparent = fillMode === 'transparent' || fillMode === 'none'
		|| String(style.background || '').trim().toLowerCase() === 'transparent'
		|| String(style.fillColor || '').trim().toLowerCase() === 'transparent'
	let background = 'transparent'
	if (!markedTransparent && fillMode === 'color' && !isClearFill(style.fillColor)) {
		background = style.fillColor
	} else if (!markedTransparent && fillMode !== 'color' && style.background && !isClearFill(style.background)) {
		background = style.background
	}
	const showBorder = style.showBorder === true || style.showBorder === 'true' || style.showBorder === 1
	return {
		color: theme.fontColor || '#1f2937',
		background,
		borderRadius: `${DEFAULT_CARD_RADIUS}px`,
		border: showBorder ? `1px solid ${style.borderColor || theme.borderColor || '#e2e8f0'}` : 'none',
		boxShadow: background === 'transparent' || theme.shadow === false ? 'none' : '0 8rpx 24rpx rgba(31, 56, 88, 0.06)'
	}
}

export function resolveCounterPrimaryStyle(style = {}, theme = {}) {
	const fontSize = finiteStyleNumber(style.fontSize, 28)
	const align = style.align === 'left' || style.align === 'right' ? style.align : 'center'
	const size = Math.min(64, Math.max(44, Math.round(fontSize * 1.8)))
	return {
		fontSize: `${size}rpx`,
		fontWeight: '700',
		color: style.color || theme.fontColor || '#1f2937',
		textAlign: align,
		lineHeight: '1.2'
	}
}

export function resolveMetricCardStyle(style = {}, theme = {}) {
	return resolveCounterCardStyle(style, theme)
}

function resolveMetricDecimalPlaces(style = {}) {
	const raw = style.decimalPlaces
	if (raw === undefined || raw === null || raw === '' || raw === 'auto') return 'auto'
	const num = Number(raw)
	return Number.isFinite(num) ? Math.max(0, Math.min(4, num)) : 'auto'
}

export function resolveMetricViewStyle(style = {}, theme = {}, { compact = false } = {}) {
	const valueSize = finiteStyleNumber(style.valueSize, 30)
	const scale = compact ? 0.72 : 1
	const size = Math.min(72, Math.max(20, Math.round(valueSize * 1.8 * scale)))
	const color = style.fontColor || style.color || theme.fontColor || '#1f2937'
	return {
		color,
		valueSize: `${size}rpx`,
		labelSize: compact ? '22rpx' : '24rpx',
		textAlign: 'center'
	}
}

export function formatMetricValue(value, style = {}, metric = {}) {
	const calculation = String(metric.calculation || '').toLowerCase()
	const prefix = style.prefix || ''
	const suffix = style.suffix || ''
	if (calculation === 'ratio') return `${prefix}100%${suffix}`
	if (value === undefined || value === null || value === '') {
		return prefix ? `${prefix}-${suffix}` : '-'
	}
	const dp = resolveMetricDecimalPlaces(style)
	const num = Number(value)
	if (Number.isFinite(num)) {
		let body = dp === 'auto' ? trimNumber(num) : num.toFixed(dp)
		if (String(metric.format || '').toLowerCase().includes('percent')) {
			const scaled = Math.abs(num) <= 1 ? num * 100 : num
			body = dp === 'auto' ? trimNumber(scaled) : scaled.toFixed(dp)
			if (!suffix.includes('%')) body = `${body}%`
		}
		return `${prefix}${body}${suffix}`
	}
	const text = formatDashboardValue(value, metric.format || '')
	return text === '-' ? (prefix ? `${prefix}-${suffix}` : '-') : `${prefix}${text}${suffix}`
}

export function resolveEmptyMessage({ hasScope, schema }) {
	if (!hasScope) return EMPTY_MESSAGES.scope
	if (!schema) return EMPTY_MESSAGES.unpublished
	if (!(schema.widgets || []).length) return EMPTY_MESSAGES.noWidgets
	const visible = schema.widgets.filter((widget) => widget.widgetType !== 'filter')
	if (!visible.length) return '尚未配置展示组件'
	return ''
}

export function parseDashboardViewAccess(payload) {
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

export function widgetNeedsQuery(widget) {
	return QUERY_TYPES.has(widget?.widgetType)
}

export function canOpenDetail(widget) {
	return DETAIL_TYPES.has(widget?.widgetType)
}

function sameRow(left, right) {
	const tolerance = Math.max(2, Math.min(left.position.h, right.position.h) * 0.35)
	return Math.abs(left.position.y - right.position.y) <= tolerance
}

function isCompactMetric(widget) {
	return widget.widgetType === 'metric' && widget.position.w > 0 && widget.position.w <= 36
}

export function resolveFilterCardStyle(style = {}, theme = {}) {
	return resolveChartCardStyle(style, theme)
}

export function resolveChartCardStyle(style = {}, theme = {}) {
	const plotBackground = style.plotBackground
	const transparent = !plotBackground || plotBackground === 'transparent'
	const background = transparent ? (theme.cardBackground || '#ffffff') : plotBackground
	const showBorder = style.showBorder === true || style.showBorder === 'true' || style.showBorder === 1
	const radius = finiteStyleNumber(style.borderRadius, theme.radius || DEFAULT_CARD_RADIUS)
	return {
		color: style.fontColor || style.color || theme.fontColor || '#1f2937',
		background,
		borderRadius: `${radius}px`,
		border: showBorder ? `1px solid ${style.borderColor || theme.borderColor || '#e2e8f0'}` : 'none',
		boxShadow: transparent && theme.shadow !== false ? '0 8rpx 24rpx rgba(31, 56, 88, 0.06)' : 'none'
	}
}

export function buildMobileBlocks(widgets) {
	const sorted = [...(widgets || [])]
		.sort((left, right) => left.position.y - right.position.y || left.position.x - right.position.x)
	const blocks = []
	let buffer = []
	const flush = () => {
		if (!buffer.length) return
		if (buffer.length === 1) blocks.push({ type: 'widget', widget: buffer[0] })
		else blocks.push({ type: 'metric-row', widgets: buffer.slice() })
		buffer = []
	}
	sorted.forEach((widget) => {
		if (widget.widgetType === 'filter') {
			flush()
			blocks.push({ type: 'filter', widget })
			return
		}
		if (!isCompactMetric(widget)) {
			flush()
			blocks.push({ type: 'widget', widget })
			return
		}
		if (buffer.length && !sameRow(buffer[0], widget)) flush()
		buffer.push(widget)
	})
	flush()
	return blocks
}

export function emptyResult() {
	return {
		categories: [],
		series: [],
		items: [],
		columns: [],
		rows: [],
		summary: {},
		totals: {},
		pagination: {
			total: 0,
			current_page: 1,
			per_page: DASHBOARD_TABLE_PAGE_SIZE,
			last_page: 1
		},
		value: null,
		trend: null,
		target: null
	}
}

function isRecognizedData(data) {
	return Array.isArray(data.series)
		|| Array.isArray(data.categories)
		|| Array.isArray(data.labels)
		|| Array.isArray(data.items)
		|| Array.isArray(data.rows)
		|| Array.isArray(data.list)
		|| Array.isArray(data.records)
		|| Array.isArray(data.columns)
		|| data.value !== undefined
		|| data.current !== undefined
}

export function unwrapData(payload) {
	if (payload == null) return null
	if (Array.isArray(payload)) return payload
	if (typeof payload !== 'object') return null
	if (Array.isArray(payload.data) && !isRecognizedData(payload)) {
		if (
			payload.total !== undefined
			|| payload.pagination
			|| payload.meta
			|| payload.current_page
			|| payload.page
		) {
			return {
				rows: payload.data,
				columns: payload.columns,
				total: payload.total,
				pagination: payload.pagination || payload.meta,
				page: payload.current_page ?? payload.page,
				per_page: payload.per_page ?? payload.page_size
			}
		}
		return unwrapData(payload.data)
	}
	if (isRecognizedData(payload)) return payload
	if (payload.data !== undefined && typeof payload.data === 'object') return unwrapData(payload.data)
	if (payload.result && typeof payload.result === 'object') return unwrapData(payload.result)
	return payload
}

function readCategories(data) {
	if (Array.isArray(data.categories)) return data.categories.map((item) => String(item ?? ''))
	if (Array.isArray(data.labels)) return data.labels.map((item) => String(item ?? ''))
	if (Array.isArray(data.xAxis)) return data.xAxis.map((item) => String(item ?? ''))
	if (Array.isArray(data.xAxis?.data)) return data.xAxis.data.map((item) => String(item ?? ''))
	return []
}

function readNullableNumber(value) {
	if (value === null || value === undefined || value === '') return null
	const num = Number(value)
	return Number.isFinite(num) ? num : null
}

function readAggregateNumberList(list, allowNull = false) {
	if (!Array.isArray(list)) return []
	return list.map((raw) => {
		const num = readNullableNumber(raw)
		if (num === null) return allowNull ? null : 0
		return num
	})
}

function isAggregatePayload(data) {
	return !!data
		&& Array.isArray(data.categories)
		&& Array.isArray(data.series)
		&& data.series.some((item) => Array.isArray(item?.values) || Array.isArray(item?.data))
}

function parseAggregatePayload(data) {
	const categories = readCategories(data)
	const totals = data?.totals && typeof data.totals === 'object' ? data.totals : {}
	const series = Array.isArray(data.series)
		? data.series.map((item, index) => ({
			fieldId: String(item.fieldId || item.field_id || ''),
			name: String(item.name || item.label || `系列${index + 1}`),
			aggregation: String(item.aggregation || 'sum'),
			data: readAggregateNumberList(item.values ?? item.data, false),
			rawValues: Array.isArray(item.rawValues ?? item.raw_values)
				? readAggregateNumberList(item.rawValues ?? item.raw_values, true)
				: undefined,
			compareValues: Array.isArray(item.compareValues ?? item.compare_values)
				? readAggregateNumberList(item.compareValues ?? item.compare_values, true)
				: undefined,
			changePercents: Array.isArray(item.changePercents ?? item.change_percents)
				? readAggregateNumberList(item.changePercents ?? item.change_percents, true)
				: undefined,
			color: item.color || ''
		}))
		: []
	return {
		categories,
		series,
		totals,
		comparison: data.comparison || null
	}
}

function normalizeSeries(series) {
	if (!Array.isArray(series)) return []
	return series.map((item, index) => {
		if (Array.isArray(item)) {
			return { name: `系列${index + 1}`, data: item.map((raw) => Number(raw) || 0), color: '' }
		}
		const data = item?.data || item?.values || []
		return {
			fieldId: String(item?.fieldId || item?.field_id || ''),
			name: item?.name || item?.label || `系列${index + 1}`,
			data: (Array.isArray(data) ? data : []).map((raw) => Number(raw) || 0),
			rawValues: Array.isArray(item?.rawValues) ? readAggregateNumberList(item.rawValues, true) : undefined,
			changePercents: Array.isArray(item?.changePercents) ? readAggregateNumberList(item.changePercents, true) : undefined,
			color: item?.color || ''
		}
	})
}

function normalizeMetricItem(item, fallbackName = '') {
	if (item == null || typeof item !== 'object') {
		return { name: fallbackName || String(item ?? ''), value: item, trend: null, target: null }
	}
	return {
		name: item.name || item.label || item.title || fallbackName,
		value: item.value ?? item.current ?? item.amount ?? null,
		trend: item.trend ?? item.changeRate ?? item.change_rate ?? item.delta ?? null,
		target: item.target ?? item.targetValue ?? null
	}
}

function pickRowValue(row, field) {
	if (!row || !field) return undefined
	const keys = [field.alias, field.fieldId, field.name].filter(Boolean)
	for (const key of keys) {
		if (row[key] !== undefined && row[key] !== null) return row[key]
	}
	return undefined
}

function pickTrend(row, metric) {
	const keys = ['trend', 'changeRate', 'change_rate', 'delta', 'mom', 'yoy']
	if (metric?.fieldId) {
		keys.push(`${metric.fieldId}Trend`, `${metric.fieldId}_trend`, `${metric.fieldId}_change_rate`)
	}
	for (const key of keys) {
		if (row?.[key] !== undefined && row[key] !== null && row[key] !== '') return row[key]
	}
	return null
}

function rowsToWidgetResult(rows, widget) {
	const list = Array.isArray(rows) ? rows : []
	const dimensions = widget.dataBinding?.dimensions || []
	const metrics = widget.dataBinding?.metrics || []
	if (widget.widgetType === 'progress') {
		const row = list[0] || {}
		const currentField = widget.dataBinding?.currentValueField || metrics[0]
		const targetField = widget.dataBinding?.targetValueField
		return {
			items: [{
				name: widget.title,
				value: currentField ? pickRowValue(row, currentField) : row.value,
				target: targetField ? pickRowValue(row, targetField) : widget.dataBinding?.targetValue,
				trend: null
			}]
		}
	}
	if (widget.widgetType === 'metric') {
		if (metrics.length && list.length <= 1) {
			const row = list[0] || {}
			return {
				items: metrics.map((metric) => ({
					name: metric.alias || metric.name || widget.title,
					value: pickRowValue(row, metric),
					trend: pickTrend(row, metric),
					target: null
				}))
			}
		}
		if (metrics.length === 1 && dimensions.length) {
			return {
				items: list.map((row) => ({
					name: String(pickRowValue(row, dimensions[0]) ?? ''),
					value: pickRowValue(row, metrics[0]),
					trend: pickTrend(row, metrics[0]),
					target: null
				}))
			}
		}
	}
	const dimension = dimensions[0]
	const seriesDimension = dimensions[1]
	const metric = metrics[0] || { fieldId: 'value', name: '值', alias: '' }
	if (seriesDimension && dimension) {
		const categories = []
		const seriesMap = new Map()
		list.forEach((row) => {
			const category = String(pickRowValue(row, dimension) ?? '')
			const seriesName = String(pickRowValue(row, seriesDimension) ?? metric.name ?? '值')
			if (!categories.includes(category)) categories.push(category)
			if (!seriesMap.has(seriesName)) seriesMap.set(seriesName, new Map())
			seriesMap.get(seriesName).set(category, Number(pickRowValue(row, metric)) || 0)
		})
		const series = [...seriesMap.entries()].map(([name, values]) => ({
			name,
			data: categories.map((category) => values.get(category) || 0),
			color: ''
		}))
		return { categories, series, items: [] }
	}
	if (metrics.length > 1 && dimension) {
		return {
			categories: list.map((row) => String(pickRowValue(row, dimension) ?? '')),
			series: metrics.map((item) => ({
				name: item.alias || item.name,
				data: list.map((row) => Number(pickRowValue(row, item)) || 0),
				color: ''
			})),
			items: []
		}
	}
	const categories = list.map((row) => String(
		(dimension ? pickRowValue(row, dimension) : undefined) ?? row.name ?? row.label ?? ''
	))
	const data = list.map((row) => Number(
		(metrics[0] ? pickRowValue(row, metrics[0]) : undefined) ?? row.value ?? row.amount ?? 0
	) || 0)
	return {
		categories,
		series: [{ name: metric.alias || metric.name || widget.title || '值', data, color: '' }],
		items: categories.map((name, index) => ({ name, value: data[index], trend: null, target: null }))
	}
}

/**
 * table 专用接口（POST .../runtime-query/table）行数组：只认 items[]。
 * 与 bulk POST .../runtime-query 的 datasets[id].rows[] 不是同一 DTO，禁止混用。
 * items 缺失或非数组 → 0 行（与 PC loadDashboardTablePage 一致，不读 rows）。
 */
export function readTableItems(source = {}) {
	return Array.isArray(source?.items) ? source.items : []
}

/** @deprecated 语义同 readTableItems，table 路径禁止 fallback rows */
export function readTableRows(source = {}) {
	return readTableItems(source)
}

/** bulk / field-distinct / 本地预览等非 table 专用路径 */
export function readLegacyRowList(source = {}) {
	if (Array.isArray(source?.items)) return source.items
	if (Array.isArray(source?.rows)) return source.rows
	if (Array.isArray(source?.list)) return source.list
	if (Array.isArray(source?.records)) return source.records
	return []
}

/** 后端误用 bulk 字段名时标记（供诊断文案） */
export function detectTableContractViolation(source = {}) {
	const hasItems = Array.isArray(source?.items)
	const rowsLen = Array.isArray(source?.rows) ? source.rows.length : 0
	if (!hasItems && rowsLen > 0) return 'rows_only'
	if (hasItems && source.items.length === 0 && rowsLen > 0) return 'items_empty_rows_has_data'
	return ''
}

/** 与 PC hasTableDisplayFields 一致：仅 dimensions + metrics */
export function hasTableBindingFields(widget) {
	const binding = widget?.dataBinding || {}
	return (binding.dimensions || []).length + (binding.metrics || []).length > 0
}

export function isServerBoundWidget(widget) {
	const source = widget?.dataSource || {}
	return !!(source.sourceId || source.source_id || source.datasetId || source.dataset_id)
}

/** 明细表空态文案（对齐 widget-placeholder.vue table 区块） */
export function resolveTableEmptyText(widget, state = {}, options = {}) {
	const loading = Boolean(state.loading || options.formQueryLoading || options.tablePagedLoading)
	if (loading) return '加载中...'
	const pagedError = options.tablePagedError || state.error || ''
	if (pagedError) return pagedError
	if (!hasTableBindingFields(widget)) {
		return options.showConfigHints ? '请先选择展示字段' : '暂无数据'
	}
	if (options.formQueryError) return options.formQueryError
	if (isServerBoundWidget(widget)) {
		return isDataFactoryWidget(widget) ? '数据流暂无输出数据' : '暂无表单数据'
	}
	return '暂无数据'
}

function inferTableColumnsFromRows(rows = []) {
	const sample = rows.find((row) => row && typeof row === 'object' && !Array.isArray(row))
	if (!sample) return []
	return Object.keys(sample)
		.filter((key) => !key.startsWith('_') && key !== '__subforms')
		.map((key) => ({ fieldId: key, name: key }))
}

function parseTablePayload(data) {
	const source = Array.isArray(data) ? { items: data } : (data || {})
	const rows = readTableItems(source)
	const contractViolation = detectTableContractViolation(source)
	let columns = source.columns || source.fields || []
	if (!Array.isArray(columns) || !columns.length) {
		columns = inferTableColumnsFromRows(rows)
	}
	const pagination = (source.pagination && typeof source.pagination === 'object')
		? source.pagination
		: ((source.meta && typeof source.meta === 'object') ? source.meta : {})
	const perPage = toNumber(pagination.per_page ?? pagination.pageSize ?? pagination.page_size ?? source.per_page, DASHBOARD_TABLE_PAGE_SIZE)
		|| DASHBOARD_TABLE_PAGE_SIZE
	const total = toNumber(pagination.total ?? source.total ?? rows.length, rows.length)
	const rawItemsLength = Array.isArray(source.items) ? source.items.length : null
	const rawRowsLength = Array.isArray(source.rows) ? source.rows.length : null
	return {
		datasetId: String(source.dataset_id || source.datasetId || ''),
		columns: columns.map((column) => normalizeTableColumn(column)),
		rows,
		summary: source.summary && typeof source.summary === 'object' ? source.summary : {},
		lastUpdate: source.last_update_time || source.lastUpdateTime || source.last_update || source.lastUpdate || source.updated_at || '',
		hasMore: source.has_more === true || source.hasMore === true,
		rawItemsLength,
		rawRowsLength,
		contractViolation,
		pagination: {
			total,
			current_page: toNumber(source.page ?? pagination.current_page ?? pagination.page, 1),
			per_page: perPage,
			last_page: 1
		}
	}
}

/** 运行态诊断摘要（与 PC 抓包对照用） */
export function summarizeTableRuntime(result, widget, queryMeta = {}) {
	const binding = widget?.dataBinding || {}
	return {
		widgetId: widget?.widgetId || '',
		schemaSourceId: resolveDatasetId(widget),
		responseDatasetId: result?.datasetId || '',
		columnsLength: (result?.columns || []).length,
		itemsLength: (result?.rows || []).length,
		total: Number(result?.pagination?.total) || 0,
		rawItemsLength: result?.rawItemsLength ?? null,
		rawRowsLength: result?.rawRowsLength ?? null,
		contractViolation: result?.contractViolation || '',
		bindingFieldCount: (binding.dimensions || []).length + (binding.metrics || []).length,
		staticFilterCount: (binding.filters || []).length,
		requestFilters: Array.isArray(queryMeta.filters) ? queryMeta.filters : []
	}
}

export function summarizeAggregateRuntime(result, widget, queryMeta = {}) {
	return {
		widgetId: widget?.widgetId || '',
		schemaSourceId: resolveDatasetId(widget),
		responseDatasetId: result?.datasetId || '',
		categoriesLength: (result?.categories || []).length,
		seriesLength: (result?.series || []).length,
		requestFilters: Array.isArray(queryMeta.filters) ? queryMeta.filters : [],
		limit: queryMeta.limit ?? null
	}
}

export function listFilterLinkage(widgets, targetWidgetId) {
	return (widgets || [])
		.filter((item) => item.widgetType === 'filter')
		.map((item) => ({
			filterWidgetId: item.widgetId,
			filterTitle: item.title || item.widgetId,
			targets: readFilterTargets(item),
			includesTarget: readFilterTargets(item).includes(targetWidgetId)
		}))
}

export function formatTableEmptyHint(result, widget, queryMeta = {}, options = {}) {
	if (options.usePcEmptyOrder) {
		return resolveTableEmptyText(widget, { loading: options.loading, error: options.error }, options)
	}
	if (options.error) return options.error
	const summary = summarizeTableRuntime(result, widget, queryMeta)
	if (summary.contractViolation === 'rows_only') {
		return '暂无数据（接口误返 rows，table 契约要求 items[]）'
	}
	if (summary.contractViolation === 'items_empty_rows_has_data') {
		return '暂无数据（items 为空但 rows 有数，请后端改用 items）'
	}
	if (summary.columnsLength === 0 && summary.bindingFieldCount > 0) {
		return '暂无数据（接口未返回 columns）'
	}
	if (summary.total > 0 && summary.itemsLength === 0) {
		if (summary.rawItemsLength > 0) return `共 ${summary.total} 条，解析后无行（请检查 items 结构）`
		if (summary.rawRowsLength === 0 && summary.rawItemsLength === 0) {
			return `共 ${summary.total} 条，响应 items/rows 均为空`
		}
		return `共 ${summary.total} 条，当前窗口无展示数据`
	}
	if (summary.total === 0 && summary.staticFilterCount > 0) {
		return '暂无数据（可能存在组件静态过滤）'
	}
	if (isDataFactoryWidget(widget)) return '数据流暂无输出数据'
	const sourceType = String(widget?.dataSource?.sourceType || widget?.dataSource?.source_type || '').toLowerCase()
	if (sourceType === 'form') return '暂无表单数据'
	return '暂无数据'
}

export function compareWidgetRequestFilters(widgets, leftWidget, rightWidget, stateMap = {}) {
	const buildSide = (widget) => ({
		widgetId: widget?.widgetId || '',
		widgetType: widget?.widgetType || '',
		datasetId: resolveDatasetId(widget),
		effectiveDatasetId: effectiveWidgetDatasetId(widget),
		filters: collectPageFilters(widgets, widget, stateMap),
		filterLinkage: listFilterLinkage(widgets, widget?.widgetId)
	})
	const left = buildSide(leftWidget)
	const right = buildSide(rightWidget)
	return {
		left,
		right,
		sameDataset: left.datasetId === right.datasetId,
		filtersEqual: JSON.stringify(left.filters) === JSON.stringify(right.filters)
	}
}

export function diagnoseBarTableSplit(
	tableResult,
	barResult,
	tableWidget,
	barWidget,
	widgets,
	tableQueryMeta = {},
	barQueryMeta = {},
	stateMap = {}
) {
	const table = summarizeTableRuntime(tableResult, tableWidget, tableQueryMeta)
	const bar = summarizeAggregateRuntime(barResult, barWidget, barQueryMeta)
	const linkage = listFilterLinkage(widgets, tableWidget?.widgetId)
	const tableLinked = linkage.some((item) => item.includesTarget)
	const filterCompare = compareWidgetRequestFilters(widgets, tableWidget, barWidget, stateMap)
	const filtersSame = filterCompare.filtersEqual
		&& JSON.stringify(table.requestFilters) === JSON.stringify(bar.requestFilters)
	const sourceSame = table.schemaSourceId === bar.schemaSourceId
	const datasetSame = !table.responseDatasetId || !bar.responseDatasetId || table.responseDatasetId === bar.responseDatasetId
	const suspects = []
	if (!sourceSame) suspects.push('schema_sourceId 不一致')
	if (!datasetSame) suspects.push('response dataset_id 不一致')
	if (!tableLinked && filterCompare.right.filters.length === 0 && filterCompare.left.filters.length > 0) {
		suspects.push('【场景B】filter.targetWidgetIds 未含明细表 → 表 filters=[]、柱图有过滤')
	} else if (!filterCompare.filtersEqual) {
		suspects.push('HTTP filters 不同（含筛选未关联明细表或字段映射失败）')
	}
	if (!filterCompare.sameDataset) {
		suspects.push('【场景C】柱图与明细表 dataSource 不一致 → 映射字段可能不同或一侧为空')
	}
	if (!tableLinked) suspects.push('页面筛选未关联明细表 widgetId')
	if (table.staticFilterCount > 0) {
		suspects.push('明细表有静态 dataBinding.filters（不进 HTTP，服务端会额外过滤）')
	}
	if (bar.categoriesLength > 0 && table.total === 0) suspects.push('aggregate 有类目但 table total=0（非 Top N 所致，查 filters/dataset）')
	if (table.total > 0 && table.itemsLength === 0 && table.rawItemsLength > 0) suspects.push('items 有值但未解析到 rows')
	if (table.contractViolation) suspects.push(`table 契约违规: ${table.contractViolation}`)
	return { table, bar, linkage, filterCompare, filtersSame, sourceSame, datasetSame, suspects }
}

function normalizeTableColumn(column) {
	if (typeof column === 'string') return { fieldId: column, name: column, format: '', fieldType: '' }
	const fieldId = column.fieldId || column.field_id || column.code || column.key || column.name || ''
	const children = Array.isArray(column.children)
		? column.children.map((child) => normalizeTableColumn(child))
		: undefined
	return {
		fieldId: String(fieldId),
		fieldName: column.fieldName || column.field_name || column.name || fieldId,
		name: column.name || column.label || column.title || column.alias || column.fieldName || fieldId,
		alias: column.alias || '',
		format: column.format || column.displayFormat || '',
		fieldType: String(column.fieldType || column.field_type || ''),
		numberFormat: column.numberFormat || column.number_format || '',
		dateFormat: column.dateFormat || column.date_format || 'YYYY-MM-DD',
		children
	}
}

function mergeBindingOntoColumns(widget, columns = []) {
	const bindingMap = new Map()
	;[...(widget?.dataBinding?.dimensions || []), ...(widget?.dataBinding?.metrics || [])].forEach((field) => {
		if (!field?.fieldId) return
		bindingMap.set(String(field.fieldId), field)
	})
	const mergeOne = (column) => {
		const keys = [column.fieldId]
		if (column.parentId) keys.unshift(`${column.parentId}.${column.fieldId}`)
		let patch = null
		keys.forEach((key) => {
			if (bindingMap.has(key)) patch = { ...patch, ...bindingMap.get(key) }
		})
		if (!patch) return column
		return {
			...column,
			name: patch.alias || column.name,
			alias: patch.alias || column.alias,
			numberFormat: patch.numberFormat || patch.number_format || column.numberFormat,
			dateFormat: patch.dateFormat || patch.date_format || column.dateFormat,
			format: patch.format || column.format,
			fieldType: patch.fieldType || column.fieldType
		}
	}
	return columns.map((column) => {
		if (column.fieldType === 'subform' && Array.isArray(column.children)) {
			return {
				...column,
				children: column.children.map((child) => mergeOne({ ...child, parentId: column.fieldId }))
			}
		}
		return mergeOne(column)
	})
}

export function readEmbeddedSubformRows(row, containerFieldId) {
	if (!row || !containerFieldId) return []
	const bag = row.__subforms
	if (bag && typeof bag === 'object' && !Array.isArray(bag)) {
		const lines = bag[containerFieldId]
		if (Array.isArray(lines)) {
			return lines.filter((item) => item && typeof item === 'object')
		}
	}
	const nested = row[containerFieldId]
	if (Array.isArray(nested)) {
		return nested.filter((item) => item && typeof item === 'object')
	}
	return []
}

export function subformLineCountForRow(row, columns = []) {
	const subforms = columns.filter((col) => col.fieldType === 'subform')
	if (!subforms.length) return 1
	return Math.max(
		1,
		...subforms.map((col) => {
			const lines = readEmbeddedSubformRows(row, col.fieldId)
			return lines.length > 0 ? lines.length : 1
		})
	)
}

function tableColumnKind(fieldType = '') {
	const type = String(fieldType || '').toLowerCase()
	if (type === 'date' || type === 'daterange' || type === 'datetime') return 'date'
	if (type === 'number' || type === 'currency' || type === 'percent') return 'number'
	return 'text'
}

function padDatePart(value) {
	return String(value).padStart(2, '0')
}

export function formatTableDate(value, pattern = 'YYYY-MM-DD') {
	const text = String(value ?? '')
	const matched = text.match(/^(\d{4})[-/年](\d{1,2})[-/月]?(\d{1,2})?/)
	if (!matched) return text
	const year = matched[1]
	const month = padDatePart(Number(matched[2]))
	const day = padDatePart(Number(matched[3] || 1))
	const timeMatch = text.match(/(\d{1,2}):(\d{2})(?::(\d{2}))?/)
	const hour = padDatePart(Number(timeMatch?.[1] || 0))
	const minute = padDatePart(Number(timeMatch?.[2] || 0))
	const second = padDatePart(Number(timeMatch?.[3] || 0))
	return String(pattern)
		.replace('YYYY', year)
		.replace('MM', month)
		.replace('DD', day)
		.replace('HH', hour)
		.replace('mm', minute)
		.replace('ss', second)
		.replace('M', String(Number(month)))
		.replace('D', String(Number(day)))
}

function parseDashboardNumber(value) {
	if (value === null || value === undefined || value === '') return null
	const num = Number(value)
	return Number.isFinite(num) ? num : null
}

function formatTableNumber(value, decimalPlaces = 'auto') {
	const num = Number(value)
	if (!Number.isFinite(num)) return String(value ?? '—')
	if (decimalPlaces === 'auto') return trimNumber(num)
	return num.toFixed(Math.max(0, Math.min(4, Number(decimalPlaces) || 0)))
}

/** 成员/部门/客户等对象字段 → 展示文本（与 PC displayDashboardValue 对齐） */
export function displayDashboardValue(value) {
	if (value === null || value === undefined || value === '') return ''
	if (Array.isArray(value)) {
		return value.map((item) => displayDashboardValue(item)).filter(Boolean).join('、')
	}
	if (typeof value === 'object') {
		const record = value
		const candidateKeys = [
			'name', 'label', 'title', 'displayName',
			'departmentName', 'deptName', 'userName', 'nickName'
		]
		for (const key of candidateKeys) {
			const candidate = record[key]
			if (typeof candidate === 'string' || typeof candidate === 'number') return String(candidate)
		}
		if (typeof record.path === 'string' && record.path) return record.path
		return ''
	}
	return String(value)
}

export function formatTableCell(value, column = {}, widget = {}) {
	if (value === null || value === undefined || value === '') return '—'
	if (column.numberFormat === 'text') {
		const text = displayDashboardValue(value)
		return text || '—'
	}
	if (tableColumnKind(column.fieldType) === 'date') {
		const formatted = formatTableDate(value, column.dateFormat || 'YYYY-MM-DD')
		if (formatted && formatted !== String(value ?? '')) return formatted
		const fallback = displayDashboardValue(value)
		return fallback || '—'
	}
	const numeric = Number(value)
	if (!Number.isFinite(numeric)) {
		const text = displayDashboardValue(value)
		return text || '—'
	}
	const decimalPlaces = resolveChartDecimalPlaces(
		widget?.style?.decimalPlaces,
		column.calculation || '',
		column.numberFormat || column.fieldType
	)
	const format = column.numberFormat || (column.fieldType === 'percent' ? 'percent' : 'auto')
	if (format === 'percent' || column.fieldType === 'percent') {
		return `${formatTableNumber(numeric, decimalPlaces)}%`
	}
	if (format === 'currency') return `${formatTableNumber(numeric, decimalPlaces)}`
	return formatTableNumber(numeric, decimalPlaces)
}

/** 子表行单元格：兼容短 id 与 容器.子字段 两种 key */
export function readSubformCellValue(line, leaf) {
	if (!line || !leaf) return undefined
	const keys = [leaf.fieldId, leaf.name, leaf.alias].filter(Boolean)
	if (leaf.parentId) {
		keys.unshift(`${leaf.parentId}.${leaf.fieldId}`)
		if (leaf.fieldName) keys.push(`${leaf.parentId}.${leaf.fieldName}`)
	}
	for (const key of keys) {
		if (line[key] !== undefined && line[key] !== null) return line[key]
	}
	return undefined
}

export function formatTableLeafCell(row, leaf, lineIndex, widget) {
	if (!leaf.parentId) {
		return formatTableCell(readCell(row, leaf), leaf, widget)
	}
	const lines = readEmbeddedSubformRows(row, leaf.parentId)
	if (!lines.length) return lineIndex === 0 ? '—' : ''
	const line = lines[lineIndex]
	if (!line) return '—'
	return formatTableCell(readSubformCellValue(line, leaf), leaf, widget)
}

export function isDataFactoryWidget(widget) {
	const source = widget?.dataSource || {}
	const type = String(source.sourceType || source.source_type || '').toLowerCase()
	if (type === 'data_factory' || type === 'datafactory') return true
	const sourceId = String(source.sourceId || source.source_id || '')
	return sourceId.startsWith('data_factory:')
}

/** 与 PC effectiveWidgetDatasetId 一致 */
export function effectiveWidgetDatasetId(widget) {
	const source = widget?.dataSource || {}
	return String(source.sourceId ?? source.source_id ?? widget?.datasetId ?? '')
}

/** runtime-query bulk 预加载缓存（对齐 PC setRuntimeQueryDataset / getQueryDataset） */
const runtimeQueryDatasets = new Map()

export const DASHBOARD_RUNTIME_QUERY_POLL_MS = 60_000

export function clearRuntimeQueryDatasets() {
	runtimeQueryDatasets.clear()
}

function flattenRuntimeDatasetFields(fields, acc = []) {
	if (!Array.isArray(fields)) return acc
	fields.forEach((field) => {
		if (!field || typeof field !== 'object') return
		const fieldId = String(field.fieldId || field.field_id || field.id || '').trim()
		if (!fieldId) return
		acc.push({
			fieldId,
			fieldName: String(field.fieldName || field.field_name || field.name || fieldId),
			fieldType: String(field.fieldType || field.field_type || '')
		})
		if (Array.isArray(field.children)) flattenRuntimeDatasetFields(field.children, acc)
	})
	return acc
}

export function ingestRuntimeQueryPayload(payload) {
	const root = payload?.data || payload || {}
	const datasets = root.datasets && typeof root.datasets === 'object' ? root.datasets : {}
	Object.entries(datasets).forEach(([sourceId, dto]) => {
		if (!dto || typeof dto !== 'object') return
		const datasetId = String(dto.datasetId || dto.dataset_id || sourceId)
		const entry = {
			datasetId,
			lastUpdateTime: String(dto.last_update_time || dto.lastUpdateTime || dto.last_update || '').trim(),
			fields: flattenRuntimeDatasetFields(dto.fields || [])
		}
		runtimeQueryDatasets.set(String(sourceId), entry)
		runtimeQueryDatasets.set(datasetId, entry)
		const resolved = resolveDatasetId({ dataSource: dto.sourceType || dto.source_type
			? { sourceType: dto.sourceType || dto.source_type, sourceId: dto.datasetId || sourceId }
			: { sourceId: dto.datasetId || sourceId } })
		if (resolved) runtimeQueryDatasets.set(resolved, entry)
	})
}

export function getRuntimeQueryDataset(datasetKey) {
	if (!datasetKey) return null
	return runtimeQueryDatasets.get(String(datasetKey)) || null
}

function runtimeQueryFieldOptions(datasetId) {
	const keys = new Set([datasetId, effectiveWidgetDatasetId({ dataSource: { sourceId: datasetId } })].filter(Boolean))
	for (const key of keys) {
		const entry = getRuntimeQueryDataset(key)
		if (entry?.fields?.length) return entry.fields
	}
	return []
}

/** 明细表 data_factory：table 响应 → runtime dataset（无编辑器缓存） */
export function resolveDataFactoryLastUpdate(widget, tableResult = {}) {
	if (!isDataFactoryWidget(widget)) return ''
	const fromTable = String(tableResult?.lastUpdate || '').trim()
	if (fromTable) return fromTable
	const keys = [
		resolveDatasetId(widget),
		effectiveWidgetDatasetId(widget)
	].filter(Boolean)
	for (const key of keys) {
		const cached = getRuntimeQueryDataset(key)?.lastUpdateTime
		if (cached) return cached
	}
	return ''
}

export function resolveDashboardPollIntervalMs(settings = {}) {
	if (settings.autoRefresh) {
		const sec = Math.trunc(Number(settings.refreshInterval))
		if (Number.isFinite(sec) && sec > 0) return Math.max(5, sec) * 1000
		return DASHBOARD_RUNTIME_QUERY_POLL_MS
	}
	return DASHBOARD_RUNTIME_QUERY_POLL_MS
}

export function tableSummaryKey(leaf) {
	return leaf.parentId ? `${leaf.parentId}.${leaf.fieldId}` : leaf.fieldId
}

/** 服务端 summary 键：fieldId 或 parentId.childId，兼容短 id / 带点 id */
export function resolveTableSummaryRaw(summary = {}, leaf = {}) {
	if (!summary || typeof summary !== 'object') return undefined
	const keys = [
		tableSummaryKey(leaf),
		leaf.fieldId,
		leaf.parentId ? `${leaf.parentId}.${leaf.fieldId}` : '',
		leaf.parentName ? `${leaf.parentName}.${leaf.fieldId}` : ''
	].filter(Boolean)
	for (const key of keys) {
		const raw = summary[key]
		if (raw !== undefined && raw !== null && raw !== '') return raw
	}
	return undefined
}

export function tableColumnWidthPx(fieldType, column) {
	if (fieldType === 'subform' || column?.fieldType === 'subform') {
		const children = column?.children || []
		if (!children.length) return 180
		return Math.max(180, children.reduce((sum, child) => sum + tableColumnWidthPx(child.fieldType, child), 0) + 16)
	}
	const kind = tableColumnKind(fieldType)
	if (kind === 'date') return 148
	if (kind === 'number') return 108
	return 132
}

function sumParseableLeafColumn(rows, leaf) {
	let sum = 0
	let hasNumeric = false
	for (const row of rows) {
		if (!leaf.parentId) {
			const num = parseDashboardNumber(readCell(row, leaf))
			if (num === null) continue
			sum += num
			hasNumeric = true
			continue
		}
		for (const line of readEmbeddedSubformRows(row, leaf.parentId)) {
			const num = parseDashboardNumber(line[leaf.fieldId])
			if (num === null) continue
			sum += num
			hasNumeric = true
		}
	}
	return hasNumeric ? sum : null
}

export function buildTableExpandedBodyRows(rows, columns) {
	const hasSubform = columns.some((col) => col.fieldType === 'subform')
	const visualRows = []
	let visualIndex = 0
	rows.forEach((row, rowIndex) => {
		const lineCount = hasSubform ? subformLineCountForRow(row, columns) : 1
		for (let lineIndex = 0; lineIndex < lineCount; lineIndex += 1) {
			visualRows.push({
				row,
				rowIndex,
				lineIndex,
				lineCount,
				isFirstLine: lineIndex === 0,
				visualIndex: visualIndex++
			})
		}
	})
	return visualRows
}

export function buildTableSummaryCells(rows, leafColumns, summary = {}, widget) {
	const totals = new Map()
	leafColumns.forEach((leaf) => {
		if (String(leaf.fieldId).endsWith('.__empty')) return
		const key = tableSummaryKey(leaf)
		const raw = resolveTableSummaryRaw(summary, leaf)
		if (typeof raw === 'number' && Number.isFinite(raw)) {
			totals.set(key, raw)
			return
		}
		if (raw !== undefined && raw !== null && raw !== '' && Number.isFinite(Number(raw))) {
			totals.set(key, Number(raw))
			return
		}
		const local = sumParseableLeafColumn(rows, leaf)
		if (local !== null) totals.set(key, local)
	})
	const labelLeaf = leafColumns.find((leaf) => !totals.has(tableSummaryKey(leaf)))
	return leafColumns.map((leaf, index) => {
		const key = tableSummaryKey(leaf)
		if (totals.has(key)) {
			return { text: formatTableCell(totals.get(key), leaf, widget), leaf, index }
		}
		if (labelLeaf && tableSummaryKey(labelLeaf) === key) {
			return { text: '合计', leaf, index }
		}
		return { text: '', leaf, index }
	})
}

function metricFromPayload(data, widget) {
	if (Array.isArray(data.items) && data.items.length) {
		return { items: data.items.map((item) => normalizeMetricItem(item, widget.title)) }
	}
	if (data.value !== undefined || data.current !== undefined) {
		const value = data.value ?? data.current
		const trend = data.trend ?? data.changeRate ?? data.change_rate ?? null
		return {
			value,
			trend,
			target: data.target ?? data.targetValue ?? widget.dataBinding?.targetValue ?? null,
			items: [{
				name: widget.title,
				value,
				trend,
				target: data.target ?? data.targetValue ?? widget.dataBinding?.targetValue ?? null
			}]
		}
	}
	if (Array.isArray(data.series) && data.series.length && (!Array.isArray(data.categories) || data.categories.length <= 1)) {
		return {
			items: normalizeSeries(data.series).map((item) => ({
				name: item.name,
				value: item.data[0],
				trend: null,
				target: null
			}))
		}
	}
	return null
}

export function interpretWidgetData(payload, widget) {
	const data = unwrapData(payload)
	const base = emptyResult()
	if (data == null || !widget) return base
	if (widget.widgetType === 'table') {
		return { ...base, ...parseTablePayload(data) }
	}
	if (Array.isArray(data)) {
		return { ...base, ...rowsToWidgetResult(data, widget) }
	}
	if (widget.widgetType === 'metric' || widget.widgetType === 'progress') {
		const metric = metricFromPayload(data, widget)
		if (metric) return { ...base, ...metric }
	}
	if (isAggregatePayload(data)) {
		const parsed = parseAggregatePayload(data)
		const aggregateResult = {
			...base,
			...parsed,
			value: data.value ?? null,
			trend: data.trend ?? data.changeRate ?? data.change_rate ?? null,
			target: data.target ?? null
		}
		if (widget.widgetType === 'ranking') {
			aggregateResult.items = resolveRankItems(aggregateResult, widget)
		} else if (widget.widgetType === 'metric') {
			aggregateResult.items = buildMetricItemsFromAggregate(parsed, widget)
			if (aggregateResult.items.length === 1) {
				aggregateResult.value = aggregateResult.items[0].value
				aggregateResult.trend = aggregateResult.items[0].trend
			}
		} else if (widget.widgetType === 'progress') {
			const progress = progressFromAggregate(parsed, buildProgressAggregateInput(widget))
			if (progress) {
				return {
					...base,
					...progress,
					categories: parsed.categories,
					series: parsed.series,
					totals: parsed.totals
				}
			}
		}
		return aggregateResult
	}
	if (isRecognizedData(data) && (Array.isArray(data.series) || Array.isArray(data.categories) || Array.isArray(data.labels) || Array.isArray(data.items))) {
		const categories = readCategories(data)
		const series = normalizeSeries(data.series || data.datasets || [])
		let items = Array.isArray(data.items)
			? data.items.map((item) => normalizeMetricItem(item, widget.title))
			: []
		if (!items.length && (widget.widgetType === 'metric' || widget.widgetType === 'progress' || widget.widgetType === 'ranking')) {
			if (series.length === 1) {
				items = series[0].data.map((value, index) => ({
					name: categories[index] || series[0].name || widget.title,
					value,
					trend: null,
					target: null
				}))
			} else if (categories.length <= 1 && series.length) {
				items = series.map((item) => ({
					name: item.name,
					value: item.data[0],
					trend: null,
					target: null
				}))
			}
		}
		return {
			...base,
			categories,
			series,
			items,
			totals: data.totals && typeof data.totals === 'object' ? data.totals : {},
			value: data.value ?? null,
			trend: data.trend ?? data.changeRate ?? data.change_rate ?? null,
			target: data.target ?? null
		}
	}
	if (Array.isArray(data.items) || Array.isArray(data.rows) || Array.isArray(data.list) || Array.isArray(data.records)) {
		if ((Array.isArray(data.columns) && data.columns.length) || widget.widgetType === 'table') {
			return { ...base, ...parseTablePayload(data) }
		}
		const rows = readLegacyRowList(data)
		return { ...base, ...rowsToWidgetResult(rows, widget) }
	}
	return { ...base, ...rowsToWidgetResult([data], widget) }
}

const PIE_OTHERS_LABEL = '其他'
const PIE_MAX_SLICES = 10

export function mergePieChartSlices(categories, series, maxSlices = PIE_MAX_SLICES) {
	const list = Array.isArray(categories) ? categories : []
	const data = series?.[0]?.data || []
	if (list.length <= maxSlices) return { categories: list, series: series || [] }
	const ranked = list.map((name, index) => ({
		name: String(name ?? ''),
		value: Number(data[index]) || 0
	})).sort((a, b) => b.value - a.value)
	const top = ranked.slice(0, maxSlices - 1)
	const others = ranked.slice(maxSlices - 1)
	const otherSum = others.reduce((sum, item) => sum + item.value, 0)
	return {
		categories: top.map((item) => item.name).concat(PIE_OTHERS_LABEL),
		series: [{
			...(series?.[0] || {}),
			data: top.map((item) => item.value).concat(otherSum)
		}]
	}
}

export function resolveChartUnit(style = {}) {
	const unit = String(style.valueUnit || style.unit || 'auto').toLowerCase()
	return {
		unit,
		unitSuffix: style.customUnit || style.unitSuffix || ''
	}
}

export function resolveChartDecimalPlaces(decimalPlaces, calculation, unit) {
	const calc = normalizeMetricCalculation(calculation)
	if (decimalPlaces === undefined || decimalPlaces === null || decimalPlaces === '' || decimalPlaces === 'auto') {
		if (calc === 'ratio' || calc === 'mom' || calc === 'yoy' || unit === 'percent') return 2
		return 'auto'
	}
	const num = Number(decimalPlaces)
	return Number.isFinite(num) ? Math.max(0, Math.min(4, num)) : 'auto'
}

export function metricChangeFromSeries(series) {
	if (!Array.isArray(series?.changePercents) || !series.changePercents.length) return null
	const last = series.changePercents[series.changePercents.length - 1]
	if (last === null || last === undefined || last === '') return null
	return last
}

export function buildMetricItemsFromAggregate(parsed, widget) {
	const metrics = widget?.dataBinding?.metrics || []
	if (!metrics.length) return []
	return metrics.map((metric, index) => {
		const series = parsed.series?.find((item) => item.fieldId && item.fieldId === metric.fieldId)
			|| parsed.series?.[index]
		const values = series?.data || []
		const fieldId = metric.fieldId || series?.fieldId
		const total = fieldId ? parsed.totals?.[fieldId] : null
		let value = null
		if (values.length) {
			value = values.length === 1 ? values[0] : values[values.length - 1]
		} else if (total !== undefined && total !== null) {
			value = total
		}
		return {
			name: metric.alias || metric.fieldName || metric.name || widget.title,
			value,
			trend: metricChangeFromSeries(series),
			format: metric.format || '',
			calculation: metric.calculation || metric.advancedCalculation || ''
		}
	})
}

export function formatPiePercent(value, total) {
	const num = Number(value) || 0
	const sum = Number(total) || 0
	if (sum <= 0) return '0%'
	return `${Math.round((num / sum) * 100)}%`
}

export function formatChartValue(value, widget, options = {}) {
	const style = widget?.style || {}
	const metrics = widget?.dataBinding?.metrics || []
	const metric = options.metric || metrics[0] || {}
	const calculation = options.calculation || metric.calculation || metric.advancedCalculation || ''
	const { unit, unitSuffix } = resolveChartUnit(style)
	if (value === undefined || value === null || value === '') return '-'
	const num = Number(value)
	if (!Number.isFinite(num)) return String(value)
	const dp = resolveChartDecimalPlaces(style.decimalPlaces, calculation, unit)
	const body = dp === 'auto' ? trimNumber(num) : num.toFixed(dp)
	const calc = normalizeMetricCalculation(calculation)
	if ((calc === 'ratio' || calc === 'mom' || calc === 'yoy') && unit !== 'custom') return `${body}%`
	if (unit === 'none') return body
	if (unit === 'yuan') return `${body}元`
	if (unit === 'percent') return `${body}%`
	if (unit === 'custom' && unitSuffix) return `${body}${unitSuffix}`
	return body
}

export function seriesDisplayValues(series, calculation, totals = {}) {
	const calc = normalizeMetricCalculation(calculation)
	if (calc === 'mom' || calc === 'yoy') {
		if (Array.isArray(series?.changePercents) && series.changePercents.length) {
			return series.changePercents.map((value) => (value === null || value === undefined ? 0 : Number(value) || 0))
		}
		return (series?.data || []).map(() => 0)
	}
	const values = (series?.data || []).map((value) => Number(value) || 0)
	if (calc === 'ratio') {
		const fieldId = series?.fieldId || ''
		const total = Number(totals[fieldId] ?? totals[String(fieldId)] ?? 0)
		if (total > 0) return values.map((value) => (value / total) * 100)
	}
	return values
}

export function resolvePieCenterDisplay(widget, total) {
	const style = widget?.style || {}
	const pieType = String(style.pieType || 'pie').toLowerCase()
	const mode = String(style.pieCenterContent || style.centerContent || 'total').toLowerCase()
	const metric = widget?.dataBinding?.metrics?.[0]
	const metricName = metric?.alias || metric?.fieldName || metric?.name || '指标'
	if (pieType !== 'donut' || mode === 'none' || mode === 'empty') {
		return { show: false, main: '', sub: '' }
	}
	if (mode === 'metric') {
		return { show: true, main: metricName, sub: '' }
	}
	return {
		show: true,
		main: formatChartValue(total, widget, { metric }),
		sub: metricName
	}
}

export function resolvePieCenterLabel(widget, total) {
	return resolvePieCenterDisplay(widget, total).sub || resolvePieCenterDisplay(widget, total).main
}

export function resolveChartRenderOptions(widget, theme = {}) {
	const style = widget?.style || {}
	const showLegend = style.showLegend !== false && style.showLegend !== 'false'
	const barMode = String(style.barMode || 'normal').toLowerCase()
	const yAxisMin = style.yAxisMin ?? style.y_axis_min
	const yAxisMax = style.yAxisMax ?? style.y_axis_max
	const splitNumber = toNumber(style.yAxisSplitNumber ?? style.y_axis_split_number, 5)
	return {
		showLegend,
		showDataLabel: style.showDataLabel === true || style.showDataLabel === 'true'
			|| (widget?.widgetType === 'pie' && style.showDataLabel !== false && style.showDataLabel !== 'false'),
		barMode: barMode === 'stack' || barMode === 'percent_stack' ? barMode : 'normal',
		lineSmooth: style.lineSmooth !== false && style.lineSmooth !== 'false',
		lineArea: style.lineArea === true || style.lineArea === 'true',
		lineWidth: Math.min(4, Math.max(1, toNumber(style.lineWidth, 2))),
		linePoint: style.linePoint !== false && style.linePoint !== 'false',
		pieType: String(style.pieType || 'pie').toLowerCase() === 'donut' ? 'donut' : 'pie',
		pieLabelLayout: String(style.pieLabelLayout || 'outer'),
		fontColor: style.fontColor || theme.fontColor || '#64748b',
		yAxisMin,
		yAxisMax,
		splitNumber: splitNumber > 0 ? splitNumber : 5,
		percentAxis: barMode === 'percent_stack'
	}
}

export function resolveRankStyle(widget) {
	const style = String(widget?.style?.rankStyle || 'list').toLowerCase()
	if (style === 'podium' || style === 'bar') return style
	return 'list'
}

export function resolveRankPreviewLimit(widget) {
	const configured = resolveTopN(widget)
	return configured > 0 ? configured : 5
}

function applyPercentStack(series, categories) {
	if (!Array.isArray(series) || series.length <= 1) return series
	const count = categories.length
	const next = series.map((item) => ({ ...item, data: [...(item.data || [])] }))
	for (let index = 0; index < count; index += 1) {
		const sum = next.reduce((total, item) => total + (Number(item.data?.[index]) || 0), 0)
		if (sum <= 0) continue
		next.forEach((item) => {
			item.data[index] = ((Number(item.data?.[index]) || 0) / sum) * 100
		})
	}
	return next
}

function metricForSeries(metrics, seriesItem, index) {
	if (!Array.isArray(metrics) || !metrics.length) return {}
	return metrics[index]
		|| metrics.find((item) => item.fieldId && item.fieldId === seriesItem?.fieldId)
		|| metrics[0]
}

export function toChartModel(result, widget) {
	let categories = result?.categories || []
	let series = result?.series || []
	if (!categories.length || !series.length) {
		const items = result?.items || []
		if (!items.length) return { categories: [], series: [] }
		categories = items.map((item) => item.name || '')
		series = [{ name: widget?.title || '值', data: items.map((item) => Number(item.value) || 0), color: '' }]
	}
	const metrics = widget?.dataBinding?.metrics || []
	const totals = result?.totals || {}
	const barMode = String(widget?.style?.barMode || 'normal').toLowerCase()
	series = series.map((item, index) => {
		const metric = metricForSeries(metrics, item, index)
		const calculation = metric.calculation || metric.advancedCalculation || 'none'
		return {
			...item,
			name: item.name || metric.alias || metric.fieldName || metric.name || widget?.title || '值',
			data: seriesDisplayValues(item, calculation, totals),
			calculation
		}
	})
	if (widget?.widgetType === 'bar' && barMode === 'percent_stack' && series.length > 1) {
		series = applyPercentStack(
			series.map((item, index) => ({
				...item,
				data: (result?.series?.[index]?.data || item.data || []).map((value) => Number(value) || 0)
			})),
			categories
		)
	}
	if (widget?.widgetType === 'pie') {
		return mergePieChartSlices(categories, series.slice(0, 1))
	}
	return { categories, series }
}

function resolveSubformChildId(orderId, byChildId) {
	if (byChildId.has(orderId)) return byChildId.get(orderId)
	for (const [childId, column] of byChildId.entries()) {
		if (orderId === childId || orderId.endsWith(`.${childId}`)) return column
	}
	return undefined
}

export function orderTableColumns(widget, columns = []) {
	const style = widget?.style || {}
	const savedOrder = Array.isArray(style.detailFieldOrder)
		? style.detailFieldOrder.filter((key) => typeof key === 'string')
		: []
	const childOrders = style.subformFieldOrder && typeof style.subformFieldOrder === 'object'
		? style.subformFieldOrder
		: {}
	const byKey = new Map()
	columns.forEach((raw) => {
		const column = { ...raw, children: raw.children ? [...raw.children] : undefined }
		const key = column.fieldType === 'subform' ? `subform:${column.fieldId}` : column.fieldId
		if (key && !byKey.has(key)) byKey.set(key, column)
	})
	const result = []
	const used = new Set()
	const append = (key) => {
		const column = byKey.get(key)
		if (!column || used.has(key)) return
		used.add(key)
		if (column.fieldType === 'subform' && Array.isArray(column.children)) {
			const childOrder = Array.isArray(childOrders[column.fieldId])
				? childOrders[column.fieldId].filter((id) => typeof id === 'string')
				: []
			const byChildId = new Map(column.children.map((child) => [child.fieldId, child]))
			const children = childOrder
				.map((id) => resolveSubformChildId(id, byChildId))
				.filter(Boolean)
			const usedChildren = new Set(children.map((child) => child.fieldId))
			column.children.forEach((child) => {
				if (!usedChildren.has(child.fieldId)) children.push(child)
			})
			result.push({ ...column, children })
			return
		}
		result.push(column)
	}
	savedOrder.forEach((key) => append(key))
	if (!savedOrder.length) {
		const binding = widget?.dataBinding || {}
		;[...(binding.dimensions || []), ...(binding.metrics || [])].forEach((field) => {
			const fieldId = field?.fieldId
			if (!fieldId) return
			if (String(fieldId).includes('.')) append(`subform:${String(fieldId).split('.', 1)[0]}`)
			else append(String(fieldId))
		})
	}
	columns.forEach((column) => {
		append(column.fieldType === 'subform' ? `subform:${column.fieldId}` : column.fieldId)
	})
	return result
}

function bindingTableColumns(widget) {
	const source = [
		...(widget?.dataBinding?.dimensions || []),
		...(widget?.dataBinding?.metrics || []),
		...(widget?.dataBinding?.fields || [])
	].filter((field) => !field.detailOnly)
	if (!source.length) return []
	return source.map((field) => ({
		fieldId: String(field.fieldId || ''),
		name: field.alias || field.name || field.fieldId,
		format: field.format || '',
		fieldType: field.fieldType || (String(field.fieldId || '').includes('.') ? 'subform' : '')
	}))
}

export function flattenTableLeafColumns(columns = []) {
	const leaves = []
	columns.forEach((column) => {
		if (column.fieldType === 'subform' && Array.isArray(column.children) && column.children.length) {
			column.children.forEach((child) => {
				leaves.push({
					...child,
					parentId: column.fieldId,
					parentName: column.name || column.fieldId,
					headerName: child.name || child.fieldId
				})
			})
		} else if (column.fieldType === 'subform') {
			leaves.push({
				fieldId: `${column.fieldId}.__empty`,
				name: column.name || column.fieldId,
				headerName: column.name || column.fieldId,
				parentId: column.fieldId,
				fieldType: 'text'
			})
		} else {
			leaves.push({ ...column, headerName: column.name || column.fieldId })
		}
	})
	return leaves
}

export function resolveTableColumns(widget, result) {
	const fromResult = (result?.columns || []).map((column) => normalizeTableColumn(column))
	const ordered = orderTableColumns(widget, fromResult.length ? fromResult : bindingTableColumns(widget))
	return flattenTableLeafColumns(ordered)
}

function resolveTableDisplaySort(widget) {
	const style = widget?.style || {}
	return {
		sortField: String(style.sortField || style.sort_field || '').trim(),
		sortOrder: normalizeSortOrder(style.sortOrder || style.sort_order || 'desc') || 'desc'
	}
}

export function applyTableDisplaySort(rows, widget, leafColumns = []) {
	const list = Array.isArray(rows) ? [...rows] : []
	const { sortField, sortOrder } = resolveTableDisplaySort(widget)
	if (!sortField || !list.length) return list
	const column = leafColumns.find((item) => item.fieldId === sortField || item.name === sortField)
		|| { fieldId: sortField, name: sortField }
	const factor = sortOrder === 'asc' ? 1 : -1
	return list.sort((left, right) => {
		const a = readCell(left, column)
		const b = readCell(right, column)
		const na = Number(a)
		const nb = Number(b)
		if (Number.isFinite(na) && Number.isFinite(nb)) return (na - nb) * factor
		return String(a ?? '').localeCompare(String(b ?? ''), 'zh-CN') * factor
	})
}

export function buildTableViewModel(widget, result) {
	const rawColumns = (result?.columns || []).map((column) => normalizeTableColumn(column))
	const ordered = mergeBindingOntoColumns(widget, orderTableColumns(widget, rawColumns.length ? rawColumns : bindingTableColumns(widget)))
	const leafColumns = flattenTableLeafColumns(ordered)
	const rows = applyTableDisplaySort(result?.rows || [], widget, leafColumns)
	const bodyRows = buildTableExpandedBodyRows(rows, ordered)
	const summary = result?.summary && typeof result.summary === 'object' ? result.summary : {}
	return {
		columns: ordered,
		leafColumns,
		rows,
		bodyRows,
		summaryCells: buildTableSummaryCells(rows, leafColumns, summary, widget),
		summary,
		lastUpdate: resolveDataFactoryLastUpdate(widget, result),
		totalCount: result?.pagination?.total ?? rows.length,
		minWidth: leafColumns.reduce((sum, leaf) => sum + tableColumnWidthPx(leaf.fieldType, leaf), 0)
	}
}

function extractHexColor(value = '') {
	const matched = String(value).match(/#([0-9a-f]{6})\b/i)
	return matched ? `#${matched[1]}` : undefined
}

function isDarkHexColor(hex = '') {
	const matched = String(hex).match(/^#([0-9a-f]{6})$/i)
	if (!matched) return false
	const red = Number.parseInt(matched[1].slice(0, 2), 16)
	const green = Number.parseInt(matched[1].slice(2, 4), 16)
	const blue = Number.parseInt(matched[1].slice(4, 6), 16)
	return (red * 299 + green * 587 + blue * 114) / 1000 < 145
}

function isDarkTableSurface(background = '', fontHint = '') {
	const surfaceHex = extractHexColor(background)
	if (surfaceHex) return isDarkHexColor(surfaceHex)
	const fontHex = extractHexColor(fontHint)
	if (fontHex) return !isDarkHexColor(fontHex)
	return false
}

function mixHexToward(hex, toward, amount) {
	const matched = String(hex).match(/^#([0-9a-f]{6})$/i)
	if (!matched) return toward === 'white' ? '#242424' : '#f3f5f9'
	const target = toward === 'white' ? 255 : 0
	const parts = [0, 2, 4].map((offset) => {
		const channel = Number.parseInt(matched[1].slice(offset, offset + 2), 16)
		return Math.round(channel + (target - channel) * amount).toString(16).padStart(2, '0')
	})
	return `#${parts.join('')}`
}

export function resolveTableSurfaceColors(style = {}, theme = {}) {
	const card = resolveChartCardStyle(style, theme)
	const plotTransparent = !style.plotBackground || style.plotBackground === 'transparent'
	const canvasBackground = theme.canvasBackground || theme.cardBackground || '#ffffff'
	const surfaceSolid = plotTransparent ? canvasBackground : (style.plotBackground || card.background)
	const fontColor = style.fontColor || card.color || '#1f2937'
	const dark = isDarkTableSurface(surfaceSolid, fontColor)
	const surfaceHex = extractHexColor(surfaceSolid) || extractHexColor(canvasBackground)
	const headerModeRaw = String(style.headerBackgroundMode || 'auto').toLowerCase()
	const headerCustomRaw = style.headerBackground || style.header_background || ''
	const headerBackgroundMode = headerModeRaw === 'color' || (headerModeRaw !== 'auto' && headerCustomRaw)
		? 'color'
		: 'auto'
	const stickyOcclusionBackground = plotTransparent ? canvasBackground : surfaceSolid
	let headerSurfaceBackground = surfaceSolid
	let headerCellBackground = surfaceSolid
	if (plotTransparent) {
		headerSurfaceBackground = stickyOcclusionBackground
		headerCellBackground = 'transparent'
	} else if (headerBackgroundMode === 'color' && headerCustomRaw && headerCustomRaw !== 'transparent') {
		headerSurfaceBackground = headerCustomRaw
		headerCellBackground = headerCustomRaw
	} else {
		headerSurfaceBackground = surfaceSolid
		headerCellBackground = surfaceSolid
	}
	/** PC tableFreezeColumnBackground / tableStickyOcclusionBackground（实色表=表体底，透明表=画布） */
	const freezeColumnBackground = stickyOcclusionBackground
	const zebraBackground = plotTransparent
		? (dark ? 'rgb(255 255 255 / 8%)' : 'rgb(0 0 0 / 4%)')
		: (surfaceHex
			? (dark ? mixHexToward(surfaceHex, 'white', 0.14) : mixHexToward(surfaceHex, 'black', 0.04))
			: (dark ? '#242424' : '#f3f5f9'))
	const freezeZebraBase = plotTransparent ? canvasBackground : surfaceSolid
	const freezeZebraHex = extractHexColor(freezeZebraBase) || surfaceHex
	const freezeZebraBackground = freezeZebraHex
		? (dark ? mixHexToward(freezeZebraHex, 'white', 0.14) : mixHexToward(freezeZebraHex, 'black', 0.06))
		: (dark ? '#242424' : '#f3f5f9')
	return {
		borderColor: style.borderColor || theme.borderColor || '#d9e2ef',
		/** @deprecated 兼容旧引用，等同 headerSurfaceBackground */
		headerBackground: headerSurfaceBackground,
		headerSurfaceBackground,
		headerCellBackground,
		freezeColumnBackground,
		stickyOcclusionBackground,
		headerBackgroundMode,
		summaryBackground: stickyOcclusionBackground,
		zebraBackground,
		/** 兼容旧名，等同 freezeColumnBackground */
		stickyBackground: freezeColumnBackground,
		freezeZebraBackground,
		isDark: dark,
		plotTransparent,
		surfaceBackground: plotTransparent ? 'transparent' : surfaceSolid
	}
}

function readTableBoolStyle(style = {}, camelKey, snakeKey, defaultValue = true) {
	const raw = style[camelKey] ?? style[snakeKey]
	if (raw === false || raw === 'false' || raw === 0 || raw === '0') return false
	if (raw === true || raw === 'true' || raw === 1 || raw === '1') return true
	return defaultValue
}

function resolveWidgetStyle(widgetOrStyle = {}) {
	if (widgetOrStyle?.style && typeof widgetOrStyle.style === 'object') {
		return widgetOrStyle.style
	}
	return widgetOrStyle || {}
}

function readTableAutoScroll(style = {}) {
	const raw = style.autoScroll ?? style.auto_scroll
	return raw === true || raw === 'true' || raw === 1 || raw === '1'
}

function resolveTableAutoScrollSpeed(style = {}) {
	const value = String(style.autoScrollSpeed || style.auto_scroll_speed || 'normal').toLowerCase()
	return value === 'slow' || value === 'fast' ? value : 'normal'
}

/** 与 PC tableTextOverflowEffective：自动滚动时强制单行省略 */
export function resolveTableTextOverflowEffective(style = {}) {
	const autoScroll = readTableAutoScroll(style)
	if (autoScroll) return 'ellipsis'
	return String(style.textOverflow || 'ellipsis').toLowerCase() === 'wrap' ? 'wrap' : 'ellipsis'
}

export const TABLE_AUTO_SCROLL_FRAME_MS = 16
export const TABLE_AUTO_SCROLL_RESUME_MS = 5000
export const TABLE_AUTO_SCROLL_BOTTOM_HOLD_MS = 1000
export const TABLE_AUTO_SCROLL_SPEEDS = { slow: 18, normal: 36, fast: 72 }

export function resolveTableAutoScrollPxPerSecond(speed = 'normal') {
	return TABLE_AUTO_SCROLL_SPEEDS[speed] || TABLE_AUTO_SCROLL_SPEEDS.normal
}

export function resolveTableViewOptions(widget, theme = {}) {
	const style = resolveWidgetStyle(widget)
	const card = resolveChartCardStyle(style, theme)
	const surface = resolveTableSurfaceColors(style, theme)
	const autoScroll = readTableAutoScroll(style)
	const autoScrollSpeed = resolveTableAutoScrollSpeed(style)
	return {
		...card,
		...surface,
		showHeader: readTableBoolStyle(style, 'showHeader', 'show_header', true),
		// 与 PC 一致：默认显示序号，仅 style.showIndex === false 时关闭
		showIndex: readTableBoolStyle(style, 'showIndex', 'show_index', true),
		showSummary: style.showSummary !== false && style.showSummary !== 'false',
		showBorder: style.tableBorderVisible !== false && style.tableBorderVisible !== 'false',
		zebra: style.zebra !== false && style.zebra !== 'false',
		align: ['left', 'center', 'right'].includes(String(style.align || '').toLowerCase())
			? String(style.align).toLowerCase()
			: 'left',
		columnWidth: (() => {
			const mode = String(style.columnWidth || 'fit').toLowerCase()
			return mode === 'normal' ? 'normal' : 'fit'
		})(),
		rowHeight: Math.max(28, Math.min(56, toNumber(style.rowHeight, 32))),
		textOverflow: String(style.textOverflow || 'ellipsis').toLowerCase() === 'wrap' ? 'wrap' : 'ellipsis',
		textOverflowEffective: resolveTableTextOverflowEffective(style),
		autoScroll,
		autoScrollSpeed,
		autoScrollPxPerSecond: resolveTableAutoScrollPxPerSecond(autoScrollSpeed),
		freezeFirst: style.freezeFirst !== false && style.freezeFirst !== 'false',
		plotBackground: surface.plotTransparent ? 'transparent' : (style.plotBackground || card.background)
	}
}

export function readCell(row, column) {
	if (!row || !column) return undefined
	const keys = [column.fieldId, column.name, column.alias].filter(Boolean)
	for (const key of keys) {
		if (row[key] !== undefined && row[key] !== null) return row[key]
	}
	return undefined
}

export function formatDashboardValue(value, format = '') {
	if (value === undefined || value === null || value === '') return '-'
	if (typeof value === 'object') {
		try {
			return JSON.stringify(value)
		} catch {
			return '-'
		}
	}
	const text = String(value).trim()
	if (!text) return '-'
	const kind = String(format || '').toLowerCase()
	const numeric = /^-?\d+(\.\d+)?$/.test(text)
	if (kind.includes('percent') && numeric) {
		const num = Number(text)
		const scaled = Math.abs(num) <= 1 ? num * 100 : num
		return `${trimNumber(scaled)}%`
	}
	if (numeric && !kind.includes('text')) {
		if (!text.includes('.') && text.replace('-', '').length > 10) return text
		return trimNumber(Number(text))
	}
	return text
}

function trimNumber(num) {
	if (!Number.isFinite(num)) return '-'
	if (Math.abs(num - Math.round(num)) < 1e-9) return String(Math.round(num))
	return String(parseFloat(num.toFixed(2)))
}

export function formatTrend(trend) {
	if (trend === undefined || trend === null || trend === '') return null
	if (typeof trend === 'string' && /[%↑↓]/.test(trend)) {
		const up = !trend.includes('-') && !trend.includes('↓')
		return { up, text: trend }
	}
	const num = Number(trend)
	if (!Number.isFinite(num) || num === 0) return null
	const abs = Math.abs(num) <= 1 ? Math.abs(num) * 100 : Math.abs(num)
	return {
		up: num > 0,
		text: `${num > 0 ? '↑' : '↓'} ${trimNumber(abs)}%`
	}
}

export function resolveRankItems(result, widget) {
	if (Array.isArray(result?.items) && result.items.length && !result?.series?.length) {
		return result.items.map((item) => ({
			name: item.name || '-',
			value: item.value
		}))
	}
	const categories = result?.categories || []
	const series = result?.series?.[0]
	if (!series || !categories.length) return []
	const style = widget?.style || {}
	const metric = widget?.dataBinding?.metrics?.[0] || {}
	const calculation = normalizeMetricCalculation(metric.calculation || metric.advancedCalculation)
	const rankingSortBy = String(style.rankingSortBy || 'value').toLowerCase()
	const byChange = rankingSortBy === 'change' && (calculation === 'mom' || calculation === 'yoy')
	return categories.map((name, index) => {
		let value
		if (byChange) {
			value = series.changePercents?.[index] ?? series.data?.[index]
		} else if (calculation === 'mom' || calculation === 'yoy') {
			value = series.rawValues?.[index] ?? series.data?.[index]
		} else {
			value = series.data?.[index]
		}
		return {
			name: String(name ?? '-'),
			value
		}
	})
}

function metricCalc(metric) {
	return normalizeMetricCalculation(metric?.calculation || metric?.advancedCalculation || 'none')
}

function readProgressTargetConstant(widget) {
	const style = widget?.style || {}
	const binding = widget?.dataBinding || {}
	const raw = binding.targetValue ?? style.targetValue ?? style.target ?? null
	const num = Number(raw)
	return Number.isFinite(num) ? num : null
}

const PROGRESS_DATE_DIMENSION_TYPES = new Set([
	'date', 'datetime', 'daterange', 'date_range', 'date_time', 'time'
])

export function hasProgressDateDimension(widget) {
	const dimensions = widget?.dataBinding?.dimensions || []
	return dimensions.some((field) => {
		const type = String(field?.fieldType || field?.field_type || '').toLowerCase()
		return PROGRESS_DATE_DIMENSION_TYPES.has(type)
	})
}

/** PC aggregate series 顺序：[current0, current1, ..., target0, target1, ...] */
export function resolveProgressSeriesPair(result, currentMetrics, targetMetrics, index) {
	const currentMetric = currentMetrics[index]
	const targetMetric = targetMetrics[index] ?? targetMetrics[0] ?? null
	const targetIndex = targetMetrics[index] ? index : 0
	const currentSeries = result?.series?.[index]
		?? result?.series?.find((item) => item.fieldId && item.fieldId === currentMetric?.fieldId)
		?? null
	const targetSeries = targetMetric
		? (result?.series?.[currentMetrics.length + targetIndex]
			?? result?.series?.find((item) => item.fieldId && item.fieldId === targetMetric.fieldId))
		: null
	return { currentSeries, targetSeries, targetMetric }
}

export function summarizeProgressGrowthConfig(widget) {
	const style = widget?.style || {}
	const binding = widget?.dataBinding || {}
	const current = binding.currentValueField?.[0] || binding.metrics?.[0] || null
	const calc = metricCalc(current)
	const progressDisplay = String(style.progressDisplay || 'completion').toLowerCase()
	const showGrowth = progressDisplay === 'growth'
	const useGrowth = showGrowth && (calc === 'mom' || calc === 'yoy')
	return {
		widgetId: widget?.widgetId || '',
		progressDisplay,
		showGrowth,
		currentCalculation: calc,
		useGrowth,
		hasDateDimension: hasProgressDateDimension(widget),
		growthMisconfigured: showGrowth && calc !== 'mom' && calc !== 'yoy',
		missingDateDimension: showGrowth && (calc === 'mom' || calc === 'yoy') && !hasProgressDateDimension(widget),
		currentFieldId: current?.fieldId || '',
		dimensionCount: (binding.dimensions || []).length
	}
}

export function summarizeProgressAggregateRuntime(result) {
	const series = result?.series || []
	return {
		categoriesLength: (result?.categories || []).length,
		seriesLength: series.length,
		seriesFieldIds: series.map((item) => item.fieldId).filter(Boolean),
		hasComparison: Boolean(result?.comparison),
		firstSeries: series[0]
			? {
				fieldId: series[0].fieldId,
				hasRawValues: Array.isArray(series[0].rawValues),
				hasCompareValues: Array.isArray(series[0].compareValues),
				hasChangePercents: Array.isArray(series[0].changePercents)
			}
			: null
	}
}

export function formatProgressEmptyHint(widget, result) {
	const config = summarizeProgressGrowthConfig(widget)
	const runtime = summarizeProgressAggregateRuntime(result || {})
	if (!config.currentFieldId) return '暂无进度数据（未配置当前值字段）'
	if (config.growthMisconfigured) {
		return '暂无有效增长率（progressDisplay=growth 但当前值未设 mom/yoy）'
	}
	if (config.useGrowth && runtime.categoriesLength === 0) {
		return '暂无进度数据（aggregate 无 categories）'
	}
	// 缺 changePercents 时 PC 仍渲染条目（percent 为 —、条宽 0%），不整页空态
	return '暂无进度数据'
}

function buildProgressAggregateInput(widget) {
	const style = widget?.style || {}
	const binding = widget?.dataBinding || {}
	const currentMetrics = binding.currentValueField?.length
		? binding.currentValueField
		: (binding.metrics || []).slice(0, 1)
	const targetMetrics = binding.targetValueField || []
	return {
		dimensions: binding.dimensions || [],
		currentMetrics,
		targetMetrics,
		targetValue: readProgressTargetConstant(widget),
		limit: resolveProgressLimit(widget),
		showGrowth: String(style.progressDisplay || 'completion').toLowerCase() === 'growth'
	}
}

function readProgressSeriesValue(series, categoryIndex) {
	return readNullableNumber(
		series?.rawValues?.[categoryIndex]
		?? series?.values?.[categoryIndex]
		?? series?.data?.[categoryIndex]
	)
}

/** growth 条上百分比：formatNumber(decimalPlaces) + %，不走 formatProgressValue（与 PC widget-placeholder 一致） */
export function formatProgressPercentLabel(value, decimalPlaces = 0) {
	if (value === null || value === undefined || value === '') return '—'
	const num = Number(value)
	if (!Number.isFinite(num)) return '—'
	if (decimalPlaces === 'auto') return `${trimNumber(num)}%`
	const dp = Math.max(0, Math.min(4, Number(decimalPlaces) || 0))
	return `${num.toFixed(dp)}%`
}

/**
 * published progress growth：percent ← currentSeries.changePercents[i]；
 * current ← rawValues/values；target ← compareValues（均在 current 系列上）。
 * 不读 comparison{} / periods[]。
 */
export function progressFromAggregate(result, input = {}) {
	if (!result) return null
	const currentMetrics = (input.currentMetrics || []).filter((metric) => metric?.fieldId)
	const targetMetrics = (input.targetMetrics || []).filter((metric) => metric?.fieldId)
	if (!currentMetrics.length) return null
	const categories = result.categories?.length ? result.categories : ['数据']
	const totals = result.totals || {}
	const allItems = categories.flatMap((category, categoryIndex) => currentMetrics.map((currentMetric, index) => {
		const { currentSeries, targetSeries, targetMetric } = resolveProgressSeriesPair(
			result,
			currentMetrics,
			targetMetrics,
			index
		)
		const currentCalc = metricCalc(currentMetric)
		const useGrowth = Boolean(input.showGrowth) && (currentCalc === 'mom' || currentCalc === 'yoy')
		let current = readProgressSeriesValue(currentSeries, categoryIndex) ?? 0
		let target = 0
		if (targetMetric) {
			target = readNullableNumber(targetSeries?.data?.[categoryIndex]) ?? 0
		} else if (typeof input.targetValue === 'number' && Number.isFinite(input.targetValue)) {
			target = input.targetValue
		}
		if (currentCalc === 'ratio') {
			const total = Number(totals[currentMetric.fieldId] ?? 0)
			current = total ? (current / total) * 100 : 0
		}
		if (targetMetric && metricCalc(targetMetric) === 'ratio') {
			const total = Number(totals[targetMetric.fieldId] ?? 0)
			target = total ? (target / total) * 100 : 0
		}
		let percent = target > 0 ? Math.round((current / target) * 10000) / 100 : 0
		if (useGrowth) {
			current = readProgressSeriesValue(currentSeries, categoryIndex) ?? 0
			target = readNullableNumber(currentSeries?.compareValues?.[categoryIndex])
			percent = readNullableNumber(currentSeries?.changePercents?.[categoryIndex])
		} else if (!targetMetric && input.targetValue !== null && input.targetValue !== undefined) {
			target = input.targetValue
		}
		const currentFieldName = currentMetric.alias || currentMetric.fieldName || currentMetric.name || currentMetric.fieldId
		const targetFieldName = targetMetric?.alias || targetMetric?.fieldName || targetMetric?.name || targetMetric?.fieldId || '目标值'
		const hasMultipleMetrics = currentMetrics.length > 1 || targetMetrics.length > 1
		const groupName = (input.dimensions || []).length ? category : ''
		const name = hasMultipleMetrics
			? `${groupName ? `${groupName} · ` : ''}${currentFieldName}/${targetFieldName}`
			: groupName
		return {
			name,
			current,
			target: useGrowth ? target : (targetMetric ? target : input.targetValue),
			percent,
			currentFieldName,
			targetFieldName,
			isGrowth: useGrowth,
			effectiveMode: useGrowth ? 'growth' : 'completion',
			currentCalculation: useGrowth ? 'none' : currentCalc,
			targetCalculation: !useGrowth && targetMetric ? metricCalc(targetMetric) : 'none',
			percentCalculation: useGrowth ? currentCalc : 'none'
		}
	}))
	const limit = input.limit && input.limit > 0 ? input.limit : 0
	const items = limit > 0 ? allItems.slice(0, limit) : allItems
	const first = items[0] || {
		name: '',
		current: 0,
		target: 0,
		percent: 0,
		currentFieldName: currentMetrics[0].fieldName || currentMetrics[0].fieldId,
		targetFieldName: targetMetrics[0]?.fieldName || targetMetrics[0]?.fieldId || '目标值'
	}
	return {
		current: first.current,
		target: first.target,
		percent: first.percent,
		items,
		totalCount: allItems.length
	}
}

export function resolveProgressViewOptions(widget, theme = {}) {
	const style = resolveWidgetStyle(widget)
	const card = resolveChartCardStyle(style, theme)
	const plotTransparent = !style.plotBackground || style.plotBackground === 'transparent'
	const progressSurface = plotTransparent && theme.builtin
		? 'rgb(255 255 255 / 10%)'
		: (plotTransparent ? (theme.cardBackground || '#ffffff') : (style.plotBackground || card.background))
	return {
		...card,
		progressType: String(style.progressType || 'bar').toLowerCase() === 'ring' ? 'ring' : 'bar',
		progressDisplay: String(style.progressDisplay || 'completion').toLowerCase() === 'growth' ? 'growth' : 'completion',
		showPercent: style.showPercent !== false && style.showPercent !== 'false',
		showCurrentValue: style.showCurrentValue !== false && style.showCurrentValue !== 'false',
		showTargetValue: style.showTargetValue !== false && style.showTargetValue !== 'false',
		trackColor: style.trackColor || '#edf1f7',
		plotBackground: plotTransparent ? 'transparent' : (style.plotBackground || card.background),
		progressSurface,
		decimalPlaces: (() => {
			const raw = style.decimalPlaces
			if (raw === undefined || raw === null || raw === '') return 0
			return resolveChartDecimalPlaces(raw, '', 'none')
		})()
	}
}

export function formatProgressValue(value, widget, options = {}) {
	const style = widget?.style || {}
	const metric = options.metric || {}
	const decimalPlaces = options.decimalPlaces !== undefined
		? options.decimalPlaces
		: (style.decimalPlaces !== undefined && style.decimalPlaces !== null && style.decimalPlaces !== ''
			? style.decimalPlaces
			: 0)
	return formatChartValue(
		value,
		{ ...widget, style: { ...style, decimalPlaces, valueUnit: style.valueUnit || style.unit } },
		{
			metric,
			calculation: options.calculation || metric.calculation || metric.advancedCalculation || ''
		}
	)
}

export function resolveProgressResult(result, widget) {
	if (Array.isArray(result?.items) && result.items.length && result.items[0]?.currentFieldName) {
		return {
			items: result.items,
			totalCount: result.totalCount ?? result.items.length,
			current: result.current ?? result.items[0]?.current,
			target: result.target ?? result.items[0]?.target,
			percent: result.percent ?? result.items[0]?.percent
		}
	}
	const item = result?.items?.[0] || {}
	const current = Number(item.value ?? result?.value ?? 0)
	const targetRaw = item.target ?? result?.target ?? widget?.dataBinding?.targetValue
	const target = Number(targetRaw)
	const hasTarget = Number.isFinite(target) && target > 0
	const safeCurrent = Number.isFinite(current) ? current : 0
	const single = {
		name: item.name || widget?.title || '',
		current: safeCurrent,
		target: hasTarget ? target : null,
		percent: hasTarget ? Math.round((safeCurrent / target) * 10000) / 100 : 0,
		currentFieldName: widget?.dataBinding?.currentValueField?.[0]?.alias || widget?.title || '当前值',
		targetFieldName: widget?.dataBinding?.targetValueField?.[0]?.alias || '目标值',
		currentCalculation: 'none',
		targetCalculation: 'none'
	}
	return { items: [single], totalCount: 1, ...single }
}

/** @deprecated 使用 resolveProgressResult */
export function resolveProgress(result, widget) {
	return resolveProgressResult(result, widget)
}

export function parseFieldDistinctValues(payload, fieldId) {
	const data = unwrapData(payload)
	const rows = Array.isArray(data?.rows) ? data.rows : []
	const key = String(fieldId || '')
	if (key && rows.length) {
		const seen = new Set()
		const values = []
		rows.forEach((row) => {
			if (!row || typeof row !== 'object') return
			const raw = row[key]
			const text = raw === null || raw === undefined ? '' : String(raw).trim()
			if (!text || seen.has(text)) return
			seen.add(text)
			values.push(text)
		})
		return values.slice(0, 60).map((value) => ({ value, label: value }))
	}
	return parseDistinctOptions(payload)
}

export function parseDistinctOptions(payload) {
	const data = unwrapData(payload)
	if (Array.isArray(data)) return normalizeStaticOptions(data)
	if (!data || typeof data !== 'object') return []
	const list = data.values || data.options || data.list || data.records || data.items || []
	if (list.length) return normalizeStaticOptions(list)
	return []
}

export const FILTER_AND_HINT = '多个筛选条件同时生效，可能无数据'

export function hasOverlappingFilterTargets(widgets, widget) {
	if (!widget) return false
	const readTargets = (item) => {
		if (!item || item.widgetType !== 'filter') return []
		return readFilterTargets(item)
	}
	if (widget.widgetType === 'filter') {
		const targets = readTargets(widget)
		if (!targets.length) return false
		return (widgets || []).some((other) => {
			if (other.widgetType !== 'filter' || other.widgetId === widget.widgetId) return false
			return readTargets(other).some((id) => targets.includes(id))
		})
	}
	const count = (widgets || []).filter((other) => readTargets(other).includes(widget.widgetId)).length
	return count > 1
}

const VALUE_FREE_OPERATORS = new Set([
	'today',
	'yesterday',
	'this_week',
	'this_month',
	'this_quarter',
	'this_year',
	'is_empty',
	'is_not_empty'
])

const FILTER_OPERATORS = {
	dropdown: [
		['eq', '等于'],
		['neq', '不等于'],
		['in', '等于任意一个'],
		['not_in', '不等于任意一个'],
		['contains', '包含'],
		['not_contains', '不包含'],
		['is_empty', '为空'],
		['is_not_empty', '不为空']
	],
	range: [
		['between', '选择范围'],
		['eq', '等于'],
		['neq', '不等于'],
		['gt', '大于'],
		['gte', '大于等于'],
		['lt', '小于'],
		['lte', '小于等于'],
		['is_empty', '为空'],
		['is_not_empty', '不为空']
	],
	time: [
		['between', '选择范围'],
		['today', '今天'],
		['yesterday', '昨天'],
		['this_week', '本周'],
		['this_month', '本月'],
		['this_quarter', '本季'],
		['this_year', '本年'],
		['eq', '等于'],
		['gte', '不早于'],
		['lte', '不晚于'],
		['neq', '不等于'],
		['is_empty', '为空'],
		['is_not_empty', '不为空']
	]
}

export function operatorsForKind(kind) {
	const rows = FILTER_OPERATORS[kind] || FILTER_OPERATORS.dropdown
	return rows.map(([id, label]) => ({ id, label }))
}

export function filterOperatorLabel(kind, operator) {
	const item = operatorsForKind(kind).find((row) => row.id === operator)
	return item?.label || operator || '等于任意一个'
}

export function filterNeedsValue(operator) {
	return !VALUE_FREE_OPERATORS.has(String(operator || ''))
}

export function filterValues(values, operator) {
	const list = Array.isArray(values) ? values : []
	if (operator === 'between') {
		return [
			list[0] === null || list[0] === undefined ? '' : String(list[0]),
			list[1] === null || list[1] === undefined ? '' : String(list[1])
		]
	}
	return list
		.map((item) => (item === null || item === undefined ? '' : String(item)))
		.filter((item) => item !== '')
}

export function filterValueMode(operator) {
	if (!filterNeedsValue(operator)) return 'none'
	if (operator === 'between') return 'range'
	if (operator === 'in' || operator === 'not_in') return 'multi'
	return 'single'
}

export function filterConfigurationKey(widget) {
	const style = widget?.style || {}
	return JSON.stringify([
		widget?.dataBinding?.dimensions,
		widget?.dataBinding?.filters?.[0]?.fieldId || widget?.dataBinding?.filters?.[0]?.field_id,
		widget?.dataBinding?.filters?.[0]?.operator,
		readFilterKindStyle(style),
		readFilterFieldTypeStyle(style),
		readFilterTargetsFromStyle(style),
		readFilterLinkMode(style),
		readLinkedFilterWidgetId(style)
	])
}

function normalizeFilterOperator(operator, kind) {
	const list = operatorsForKind(kind)
	const id = String(operator || '')
	if (list.some((item) => item.id === id)) return id
	return kind === 'dropdown' ? 'in' : 'between'
}

export function readFilterRuntime(widget, stateMap = {}) {
	const configurationKey = filterConfigurationKey(widget)
	const kind = widget?.filterMeta?.kind || resolveFilterKind(widget?.style || {})
	const saved = stateMap?.[widget.widgetId]
	if (saved?.configurationKey === configurationKey) {
		const operator = normalizeFilterOperator(saved.operator, kind)
		return {
			widgetId: widget.widgetId,
			configurationKey,
			operator,
			values: filterValues(saved.values || [], operator)
		}
	}
	const defaultOperator = widget?.dataBinding?.filters?.[0]?.operator || widget?.filterMeta?.operator || ''
	return {
		widgetId: widget.widgetId,
		configurationKey,
		values: [],
		operator: normalizeFilterOperator(defaultOperator, kind)
	}
}

export function updateFilterRuntime(widgets, stateMap, change) {
	const widget = (widgets || []).find((item) => item.widgetId === change.widgetId && item.widgetType === 'filter')
	if (!widget || !stateMap) return
	const kind = widget.filterMeta?.kind || resolveFilterKind(widget.style || {})
	const operator = normalizeFilterOperator(change.operator, kind)
	stateMap[change.widgetId] = {
		widgetId: widget.widgetId,
		configurationKey: filterConfigurationKey(widget),
		operator,
		values: filterValues(change.values || [], operator)
	}
	listLinkedDescendantIds(widgets, change.widgetId).forEach((childId) => {
		const child = (widgets || []).find((item) => item.widgetId === childId && item.widgetType === 'filter')
		if (!child) return
		const current = readFilterRuntime(child, stateMap)
		stateMap[childId] = {
			...current,
			widgetId: childId,
			values: []
		}
	})
}

export function createEmptyFilterState(widget) {
	return readFilterRuntime(widget, {})
}

export function cloneFilterState(state) {
	return JSON.parse(JSON.stringify(state || { operator: 'in', values: [] }))
}

export function readFilterSourceField(widget) {
	const binding = widget?.dataBinding || {}
	const filters0 = Array.isArray(binding.filters) ? binding.filters[0] : null
	const dimensions0 = Array.isArray(binding.dimensions) ? binding.dimensions[0] : null
	const fieldId = String(
		filters0?.fieldId || filters0?.field_id || dimensions0?.fieldId || dimensions0?.field_id
		|| widget?.filterMeta?.fieldId || ''
	)
	if (!fieldId) return null
	const fieldType = readFilterFieldTypeStyle(widget?.style || {})
		|| widget?.filterMeta?.fieldType
		|| 'text'
	return {
		fieldId,
		fieldName: dimensions0?.fieldName || dimensions0?.field_name || dimensions0?.name
			|| widget?.filterMeta?.fieldName || fieldId,
		fieldType: typeof fieldType === 'string' && fieldType ? fieldType : 'text'
	}
}

function collectDatasetFieldOptions(datasetId, widgets) {
	const fields = []
	const seen = new Set()
	;(widgets || []).forEach((widget) => {
		if (resolveDatasetId(widget) !== datasetId) return
		const refs = [
			...(widget.dataBinding?.dimensions || []),
			...(widget.dataBinding?.metrics || []),
			...(widget.dataBinding?.fields || [])
		]
		refs.forEach((ref) => {
			if (!ref?.fieldId) return
			const fieldType = ref.fieldType || ref.field_type || ''
			const key = `${ref.fieldId}\0${fieldType}`
			if (seen.has(key)) return
			seen.add(key)
			fields.push({
				fieldId: String(ref.fieldId),
				fieldName: String(ref.fieldName || ref.name || ref.fieldId),
				fieldType: String(fieldType)
			})
		})
	})
	return fields
}

export function findMappedFilterField(source, targetDatasetId, widgets) {
	if (!source?.fieldId) return null
	const fieldType = source.fieldType || 'text'
	const runtimeFields = targetDatasetId ? runtimeQueryFieldOptions(targetDatasetId) : []
	const fields = runtimeFields.length
		? runtimeFields
		: (targetDatasetId ? collectDatasetFieldOptions(targetDatasetId, widgets) : [])
	const matchType = (field) => !field.fieldType || !fieldType || field.fieldType === fieldType
	const strict = fields.find((field) => field.fieldId === source.fieldId && matchType(field))
		|| (source.fieldName
			? fields.find((field) => field.fieldName === source.fieldName && matchType(field))
			: null)
	if (strict) return strict
	const byId = fields.find((field) => field.fieldId === source.fieldId)
	if (byId) {
		return {
			fieldId: byId.fieldId,
			fieldName: byId.fieldName || source.fieldName || source.fieldId,
			fieldType: fieldType
		}
	}
	return {
		fieldId: source.fieldId,
		fieldName: source.fieldName || source.fieldId,
		fieldType
	}
}

export function isFilterActive(condition) {
	if (!condition?.fieldId) return false
	const values = Array.isArray(condition.value) ? condition.value : []
	return !filterNeedsValue(condition.operator) || values.some((value) => String(value) !== '')
}

export function mappedRuntimeFilter(widget, datasetId, stateMap, widgets) {
	const source = readFilterSourceField(widget)
	if (!source) return null
	const mapped = findMappedFilterField(source, datasetId, widgets)
	const runtime = readFilterRuntime(widget, stateMap)
	const values = filterNeedsValue(runtime.operator)
		? filterValues(runtime.values || [], runtime.operator)
		: []
	const condition = {
		fieldId: mapped?.fieldId || source.fieldId,
		operator: runtime.operator,
		value: values
	}
	return isFilterActive(condition) ? condition : null
}

export function collectPageFilters(widgets, targetWidget, stateMap) {
	if (targetWidget?.widgetType === 'filter') return []
	const sourceId = effectiveWidgetDatasetId(targetWidget)
	const datasetId = sourceId.includes(':') ? sourceId : (resolveDatasetId(targetWidget) || sourceId)
	return (widgets || []).flatMap((widget) => {
		if (widget.widgetType !== 'filter') return []
		const targets = readFilterTargets(widget)
		if (!targets.includes(targetWidget.widgetId)) return []
		const condition = mappedRuntimeFilter(widget, datasetId, stateMap, widgets)
		return condition ? [condition] : []
	})
}

export function isFilterStateActive(widget, stateMap) {
	if (!readFilterSourceField(widget)?.fieldId) return false
	const runtime = readFilterRuntime(widget, stateMap)
	return !filterNeedsValue(runtime.operator) || (runtime.values || []).some((value) => String(value) !== '')
}

export function listLinkedDescendantIds(filterWidgets, parentId) {
	const result = []
	const walk = (id) => {
		;(filterWidgets || []).forEach((widget) => {
			if (readWidgetLinkMode(widget) === 'linked' && readWidgetLinkedParentId(widget) === id) {
				result.push(widget.widgetId)
				walk(widget.widgetId)
			}
		})
	}
	walk(parentId)
	return result
}

export function collectCascadeFilters(widget, filterWidgets, stateMap, targetDatasetId, widgets) {
	if (readWidgetLinkMode(widget) !== 'linked') return []
	const conds = []
	const seen = new Set()
	let parentId = readWidgetLinkedParentId(widget)
	while (parentId && !seen.has(parentId)) {
		seen.add(parentId)
		const parent = (filterWidgets || []).find((item) => item.widgetId === parentId)
		if (!parent) break
		const pageFilter = mappedRuntimeFilter(parent, targetDatasetId, stateMap, widgets)
		if (pageFilter) {
			conds.push({
				fieldId: pageFilter.fieldId,
				operator: pageFilter.operator,
				value: pageFilter.value
			})
		}
		if (readWidgetLinkMode(parent) !== 'linked') break
		parentId = readWidgetLinkedParentId(parent)
	}
	return conds
}

export function resolveDatasetId(widget) {
	const source = widget?.dataSource
	if (!source || typeof source !== 'object') return ''
	const sourceId = String(source.sourceId ?? source.source_id ?? '')
	if (sourceId.includes(':')) return sourceId
	const type = String(source.sourceType || source.source_type || '')
	if (type && sourceId) return `${type}:${sourceId}`
	return sourceId
}

export function distinctDatasetsForFilter(filterWidget, widgets) {
	const datasets = []
	readFilterTargets(filterWidget).forEach((id) => {
		const target = (widgets || []).find((item) => item.widgetId === id)
		const datasetId = resolveDatasetId(target) || resolveDatasetId(filterWidget)
		if (datasetId && !datasets.includes(datasetId)) datasets.push(datasetId)
	})
	return datasets
}

export function pruneFilterValues(state, options) {
	if (!state) return state
	const mode = filterValueMode(state.operator)
	if (mode !== 'multi' && mode !== 'single') return state
	const allowed = new Set((options || []).map((item) => String(item.value)))
	if (!allowed.size) return state
	return {
		...state,
		values: (state.values || []).filter((value) => allowed.has(String(value)))
	}
}

export function toggleMultiValue(values, value, optionCount) {
	const current = (values || []).map((item) => String(item)).filter((item) => item !== '')
	const text = String(value)
	const next = current.includes(text) ? current.filter((item) => item !== text) : current.concat(text)
	if (optionCount > 0 && next.length >= optionCount) return []
	return next
}

function isLimitEnabled(widget) {
	const raw = widget?.style?.limitEnabled
	return raw === true || raw === 'true' || raw === 1 || raw === '1'
}

function normalizeMetricCalculation(calculation) {
	const text = String(calculation || '').toLowerCase()
	if (text === 'mom' || text === 'month_over_month') return 'mom'
	if (text === 'yoy' || text === 'year_over_year') return 'yoy'
	return text
}

export function resolveChartLimit(widget) {
	const type = widget?.widgetType
	if (type === 'pie') return 0
	if (!isLimitEnabled(widget)) return 0
	const raw = Number(widget?.style?.limit ?? widget?.style?.topN)
	const fallback = type === 'line' ? 8 : 6
	return Number.isFinite(raw) && raw > 0 ? Math.trunc(raw) : fallback
}

export function resolveTopN(widget) {
	if (!isLimitEnabled(widget)) return 0
	const raw = Number(widget?.style?.topN ?? widget?.style?.limit)
	return Number.isFinite(raw) && raw > 0 ? Math.trunc(raw) : 10
}

export function resolveProgressLimit(widget) {
	if (!isLimitEnabled(widget)) return 0
	const raw = Number(widget?.style?.limit)
	return Number.isFinite(raw) && raw > 0 ? Math.trunc(raw) : 8
}

export function resolveAggregateLimit(widget) {
	const type = widget?.widgetType
	if (type === 'metric') return 0
	if (type === 'pie') return 0
	if (type === 'ranking') return resolveTopN(widget)
	if (type === 'progress') return resolveProgressLimit(widget)
	return resolveChartLimit(widget)
}

export function resolveAggregateSort(widget) {
	const type = widget?.widgetType
	const style = widget?.style || {}
	const metrics = widget?.dataBinding?.metrics || []
	const sortOrder = normalizeSortOrder(style.sortOrder || widget?.dataBinding?.sortOrder || 'desc') || 'desc'
	if (type === 'pie') return 'metric_desc'
	if (type === 'bar' || type === 'line') {
		const hasComparison = metrics.some((item) => {
			const calc = normalizeMetricCalculation(item.calculation || item.advancedCalculation)
			return calc === 'mom' || calc === 'yoy'
		})
		if (hasComparison) return 'period_asc'
	}
	if (type === 'ranking') {
		const rankingSortBy = String(style.rankingSortBy || '')
		const rankingCalculation = normalizeMetricCalculation(
			metrics[0]?.calculation || metrics[0]?.advancedCalculation || style.rankingCalculation
		)
		const byChange = rankingSortBy === 'change' && (rankingCalculation === 'mom' || rankingCalculation === 'yoy')
		if (byChange) return sortOrder === 'asc' ? 'change_asc' : 'change_desc'
		return sortOrder === 'asc' ? 'metric_asc' : 'metric_desc'
	}
	if (type === 'progress') {
		const progressSort = String(style.sort ?? style.chartSort ?? 'metric_desc')
		return !progressSort || progressSort === 'default' ? 'metric_desc' : progressSort
	}
	const chartSort = String(style.sort ?? style.chartSort ?? 'metric_desc')
	return !chartSort || chartSort === 'default' ? 'metric_desc' : chartSort
}

/** 明细表排序仅作用于已取到的 N 条展示层，不参与取数窗口 */
export function resolveTableSort(widget) {
	void widget
	return {}
}

export function collectRefreshWidgetIds(widgets, filterWidgets, changedWidgetId = '') {
	const ids = new Set()
	const addTargets = (filterWidget) => {
		readFilterTargets(filterWidget).forEach((id) => ids.add(id))
	}
	if (changedWidgetId) {
		const changed = (filterWidgets || []).find((item) => item.widgetId === changedWidgetId)
		if (changed) addTargets(changed)
		listLinkedDescendantIds(filterWidgets, changedWidgetId).forEach((childId) => {
			const child = (filterWidgets || []).find((item) => item.widgetId === childId)
			if (child) addTargets(child)
		})
	}
	if (!ids.size) {
		;(filterWidgets || []).forEach((widget) => addTargets(widget))
	}
	return (widgets || []).filter((widget) => ids.has(widget.widgetId) && widgetNeedsQuery(widget)).map((widget) => widget.widgetId)
}

export function buildPageList(current, total) {
	const page = Number(current) || 1
	const last = Number(total) || 1
	if (last <= 6) return Array.from({ length: last }, (_, index) => index + 1)
	const start = Math.max(2, page - 1)
	const end = Math.min(last - 1, page + 1)
	const list = [1]
	if (start > 2) list.push('...')
	for (let cursor = start; cursor <= end; cursor += 1) list.push(cursor)
	if (end < last - 1) list.push('...')
	list.push(last)
	return list
}

export function formatDateTime(date) {
	const pad = (value) => String(value).padStart(2, '0')
	return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}
