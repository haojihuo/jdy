const WEEKDAYS = ['星期日', '星期一', '星期二', '星期三', '星期四', '星期五', '星期六']
const COUNTER_MODES = new Set(['day_up', 'time_up', 'countdown', 'number_up', 'number_down'])
const STEP_PERIODS = new Set(['minute', 'hour', 'day', 'week', 'month'])
const PERIOD_MS = {
	minute: 60 * 1000,
	hour: 60 * 60 * 1000,
	day: 24 * 60 * 60 * 1000,
	week: 7 * 24 * 60 * 60 * 1000
}
const PERIOD_LABELS = {
	minute: '每分钟',
	hour: '每小时',
	day: '每天',
	week: '每周',
	month: '每月'
}

function pad(value) {
	return String(value).padStart(2, '0')
}

function readBool(style, keys, fallback) {
	for (const key of keys) {
		if (style?.[key] === undefined || style?.[key] === null || style?.[key] === '') continue
		return style[key] === true || style[key] === 'true' || style[key] === 1
	}
	return fallback
}

function readNumber(value, fallback) {
	if (value === undefined || value === null || value === '') return fallback
	const num = Number(value)
	return Number.isFinite(num) ? num : fallback
}

export function readBeijingParts(timestamp) {
	const beijing = new Date(timestamp + 8 * 60 * 60 * 1000)
	return {
		year: beijing.getUTCFullYear(),
		month: beijing.getUTCMonth() + 1,
		day: beijing.getUTCDate(),
		hour: beijing.getUTCHours(),
		minute: beijing.getUTCMinutes(),
		second: beijing.getUTCSeconds(),
		weekday: beijing.getUTCDay()
	}
}

function formatTimeText(parts, hour12, showSeconds) {
	let hour = parts.hour
	let suffix = ''
	if (hour12) {
		suffix = hour < 12 ? ' 上午' : ' 下午'
		hour = hour % 12 || 12
	}
	const body = showSeconds
		? `${pad(hour)}:${pad(parts.minute)}:${pad(parts.second)}`
		: `${pad(hour)}:${pad(parts.minute)}`
	return `${body}${suffix}`
}

export function formatBeijingClock(timestamp, style = {}) {
	const parts = readBeijingParts(timestamp)
	const format = style.clockFormat || 'datetime'
	const hour12 = style.hour12 === true || style.hour12 === 'true'
	const showSeconds = style.showSeconds !== false && style.showSeconds !== 'false'
	const time = formatTimeText(parts, hour12, showSeconds)
	const iso = `${parts.year}-${pad(parts.month)}-${pad(parts.day)}`
	const slash = `${parts.year}/${pad(parts.month)}/${pad(parts.day)}`
	const cn = `${parts.year}年${pad(parts.month)}月${pad(parts.day)}日`
	const monthDay = `${pad(parts.month)}月${pad(parts.day)}日`
	const week = WEEKDAYS[parts.weekday]
	switch (format) {
		case 'time':
			return time
		case 'date':
			return iso
		case 'full':
			return `${iso} ${week} ${time}`
		case 'slash_date':
			return slash
		case 'slash_datetime':
			return `${slash} ${time}`
		case 'slash_full':
			return `${slash} ${week} ${time}`
		case 'cn_date':
			return cn
		case 'cn_datetime':
			return `${cn} ${time}`
		case 'cn_full':
			return `${cn} ${week} ${time}`
		case 'cn_md_time':
			return `${monthDay} ${time}`
		case 'cn_md_full':
			return `${monthDay} ${week} ${time}`
		case 'datetime':
		default:
			return `${iso} ${time}`
	}
}

export function parseLocalDateTime(value) {
	const text = String(value || '').trim()
	if (!text) return null
	const match = text.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?/)
	if (!match) {
		const parsed = Date.parse(text)
		return Number.isFinite(parsed) ? parsed : null
	}
	return new Date(
		Number(match[1]),
		Number(match[2]) - 1,
		Number(match[3]),
		Number(match[4] || 0),
		Number(match[5] || 0),
		Number(match[6] || 0)
	).getTime()
}

function startOfLocalDay(timestamp) {
	const date = new Date(timestamp)
	return new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime()
}

export function formatDurationText(ms) {
	const total = Math.max(0, Math.floor(ms / 1000))
	const days = Math.floor(total / 86400)
	const hours = Math.floor((total % 86400) / 3600)
	const minutes = Math.floor((total % 3600) / 60)
	const seconds = total % 60
	return `${days}天 ${pad(hours)}:${pad(minutes)}:${pad(seconds)}`
}

function formatGroupedInteger(value, useThousands) {
	const text = String(Math.round(value))
	if (!useThousands) return text
	return text.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
}

function wrapText(prefix, body, suffix) {
	return `${prefix || ''}${body}${suffix || ''}`
}

export function countElapsedPeriods(startAt, now, stepPeriod) {
	const start = parseLocalDateTime(startAt)
	if (start == null || now < start) return 0
	if (stepPeriod === 'month') {
		const startDate = new Date(start)
		const nowDate = new Date(now)
		let months = (nowDate.getFullYear() - startDate.getFullYear()) * 12 + (nowDate.getMonth() - startDate.getMonth())
		const anchor = new Date(startDate.getTime())
		anchor.setMonth(anchor.getMonth() + months)
		if (anchor.getTime() > now) months -= 1
		return Math.max(0, months)
	}
	const period = PERIOD_MS[stepPeriod] || PERIOD_MS.day
	return Math.floor((now - start) / period)
}

export function readCounterConfig(style = {}, widgetType = 'counter') {
	const mode = widgetType === 'countdown'
		? 'countdown'
		: (COUNTER_MODES.has(style.counterMode) ? style.counterMode : 'day_up')
	const stepPeriod = STEP_PERIODS.has(style.counterStepPeriod) ? style.counterStepPeriod : 'day'
	const targetRaw = style.counterTargetValue
	const targetNumber = targetRaw === undefined || targetRaw === null || targetRaw === '' ? null : Number(targetRaw)
	return {
		mode,
		startMode: style.counterStartMode === 'on_save' ? 'on_save' : 'specified',
		startPending: style.counterStartPending === true || style.counterStartPending === 'true',
		startAt: style.counterStartAt || '',
		targetAt: style.counterTargetAt || '',
		initialValue: readNumber(style.counterInitialValue, 0),
		targetValue: Number.isFinite(targetNumber) ? targetNumber : null,
		stepValue: Math.abs(readNumber(style.counterStepValue, 1)),
		stepPeriod,
		onReachTarget: style.counterOnReach === 'continue' ? 'continue' : 'stop',
		expiredMessage: style.counterExpiredMessage || '已到期',
		displayFormat: ['currency', 'percent', 'number'].includes(style.counterDisplayFormat) ? style.counterDisplayFormat : 'number',
		prefix: style.counterPrefix || '',
		suffix: style.counterSuffix || '',
		decimalPlaces: Math.max(0, readNumber(style.decimalPlaces ?? style.counterDecimalPlaces, 0)),
		useThousands: readBool(style, ['useThousands', 'counterUseThousands'], true),
		showRuleHint: readBool(style, ['showRuleHint', 'counterShowRuleHint'], true)
	}
}

function formatNumeric(value, config) {
	const fixed = config.decimalPlaces > 0 ? value.toFixed(config.decimalPlaces) : formatGroupedInteger(value, false)
	const [intPart, fraction] = fixed.split('.')
	const grouped = config.useThousands ? formatGroupedInteger(Number(intPart), true) : intPart
	let body = fraction !== undefined ? `${grouped}.${fraction}` : grouped
	if (config.displayFormat === 'percent') body = `${body}%`
	let prefix = config.prefix
	if (config.displayFormat === 'currency' && !prefix) prefix = '¥'
	return wrapText(prefix, body, config.suffix)
}

function emptyResult(config, extra = {}) {
	return {
		primaryText: wrapText(config.prefix, '—', config.suffix),
		secondaryText: '',
		ruleHint: '',
		refreshMs: 1000,
		expired: false,
		pending: false,
		...extra
	}
}

export function computeCounter(config, now) {
	const pendingModes = new Set(['day_up', 'time_up', 'number_up', 'number_down'])
	if (config.startMode === 'on_save' && config.startPending && pendingModes.has(config.mode)) {
		return {
			primaryText: wrapText(config.prefix, '保存后开始', config.suffix),
			secondaryText: '',
			ruleHint: '',
			refreshMs: 0,
			expired: false,
			pending: true
		}
	}

	if (config.mode === 'day_up') {
		const start = parseLocalDateTime(config.startAt)
		if (start == null) return emptyResult(config, { refreshMs: 60000 })
		const startDay = startOfLocalDay(start)
		const nowDay = startOfLocalDay(now)
		let days = nowDay < startDay ? 0 : Math.floor((nowDay - startDay) / PERIOD_MS.day) + 1
		const hasTarget = config.targetValue != null && config.targetValue >= 1
		if (hasTarget && config.onReachTarget === 'stop') days = Math.min(days, config.targetValue)
		const dayText = formatGroupedInteger(days, config.useThousands)
		return {
			primaryText: hasTarget ? `${config.prefix}${dayText}` : wrapText(config.prefix, dayText, config.suffix),
			secondaryText: hasTarget ? `/ ${formatGroupedInteger(config.targetValue, config.useThousands)} 天` : '天',
			ruleHint: config.showRuleHint ? '每天 +1' : '',
			refreshMs: 60000,
			expired: false,
			pending: false
		}
	}

	if (config.mode === 'time_up') {
		const start = parseLocalDateTime(config.startAt)
		if (start == null) return emptyResult(config)
		const elapsed = Math.max(0, now - start)
		return {
			primaryText: wrapText(config.prefix, formatDurationText(elapsed), config.suffix),
			secondaryText: '',
			ruleHint: '',
			refreshMs: 1000,
			expired: false,
			pending: false
		}
	}

	if (config.mode === 'countdown') {
		const target = parseLocalDateTime(config.targetAt)
		if (target == null) return emptyResult(config)
		if (now >= target) {
			return {
				primaryText: wrapText(config.prefix, config.expiredMessage || '已到期', config.suffix),
				secondaryText: '',
				ruleHint: '',
				refreshMs: 1000,
				expired: true,
				pending: false
			}
		}
		return {
			primaryText: wrapText(config.prefix, formatDurationText(target - now), config.suffix),
			secondaryText: '',
			ruleHint: '',
			refreshMs: 1000,
			expired: false,
			pending: false
		}
	}

	const periods = countElapsedPeriods(config.startAt, now, config.stepPeriod)
	if (parseLocalDateTime(config.startAt) == null) return emptyResult(config, { refreshMs: config.stepPeriod === 'minute' ? 1000 : 60000 })
	let value = config.mode === 'number_down'
		? config.initialValue - periods * config.stepValue
		: config.initialValue + periods * config.stepValue
	if (config.mode === 'number_up' && config.onReachTarget === 'stop' && config.targetValue != null) {
		value = Math.min(value, config.targetValue)
	}
	if (config.mode === 'number_down') {
		const floor = config.onReachTarget === 'stop' ? (config.targetValue ?? 0) : 0
		value = Math.max(value, floor)
	}
	const sign = config.mode === 'number_down' ? '-' : '+'
	const stepText = config.decimalPlaces > 0 ? config.stepValue.toFixed(config.decimalPlaces) : String(config.stepValue)
	return {
		primaryText: formatNumeric(value, config),
		secondaryText: '',
		ruleHint: config.showRuleHint ? `${PERIOD_LABELS[config.stepPeriod] || '每天'} ${sign}${stepText}${config.suffix}` : '',
		refreshMs: config.stepPeriod === 'minute' ? 1000 : 60000,
		expired: false,
		pending: false
	}
}
