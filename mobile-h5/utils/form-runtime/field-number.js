export function isPercentNumberFormat(field) {
	return field?.specialSettings?.numberFormat === 'percent'
}

export function getNumberFieldConfig(field) {
	const ss = field?.specialSettings || {}
	const isPercent = isPercentNumberFormat(field)
	const showThousandsSeparator = ss.showThousandsSeparator === true && !isPercent
	const useFormatted = showThousandsSeparator || isPercent
	const keepDecimalDigits = ss.keepDecimalDigits === true
	let precision = Number(ss.precision)
	if (!Number.isFinite(precision) || precision < 0) precision = 0
	if (precision > 6) precision = 6

	const placeholderRaw = ss.placeholder
	const placeholder = typeof placeholderRaw === 'string' && placeholderRaw.trim()
		? placeholderRaw.trim()
		: (isPercent ? '请输入百分比' : '请输入数字')

	return {
		isPercent,
		showThousandsSeparator,
		useFormatted,
		keepDecimalDigits,
		precision,
		placeholder
	}
}

function isNumberText(text) {
	return /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(text)
}

/** 0.0290 → 0.029、-0 → 0；整数末尾的零保留 */
function trimNumberText(text) {
	const negative = text.startsWith('-')
	const [integer, fraction = ''] = text.replace(/^[+-]/, '').split('.')
	const whole = integer.replace(/^0+/, '') || '0'
	const decimal = fraction.replace(/0+$/, '')
	if (whole === '0' && !decimal) return '0'
	return `${negative ? '-' : ''}${whole}${decimal ? `.${decimal}` : ''}`
}

/** 按文本移动小数点（对齐 PC number-text.ts）：直接乘除 100 会带出 28.999999999999996 这样的误差 */
export function shiftNumberText(value, places) {
	const text = String(value).trim()
	if (!isNumberText(text)) return text
	const exponential = /^(.+?)e([+-]?\d+)$/i.exec(text)
	if (exponential) return String(Number(`${exponential[1]}e${Number(exponential[2]) + places}`))
	const sign = text.startsWith('-') ? '-' : ''
	const [integer, fraction = ''] = text.replace(/^[+-]/, '').split('.')
	const digits = integer + fraction
	const point = integer.length + places
	if (point <= 0) return trimNumberText(`${sign}0.${'0'.repeat(-point)}${digits}`)
	if (point >= digits.length) return trimNumberText(`${sign}${digits}${'0'.repeat(point - digits.length)}`)
	return trimNumberText(`${sign}${digits.slice(0, point)}.${digits.slice(point)}`)
}

/** 展示用：按小数位四舍五入（逢五远离零）并补零 */
function fixNumberTextDecimals(text, precision) {
	if (!isNumberText(text) || /e/i.test(text)) return text
	const negative = text.startsWith('-')
	const [integer, fraction = ''] = text.replace(/^[+-]/, '').split('.')
	const digits = `0${integer}${fraction.slice(0, precision).padEnd(precision, '0')}`.split('')
	if (fraction[precision] >= '5') {
		let at = digits.length - 1
		while (digits[at] === '9') digits[at--] = '0'
		digits[at] = String(Number(digits[at]) + 1)
	}
	const all = digits.join('')
	const whole = all.slice(0, all.length - precision).replace(/^0+(?=\d)/, '') || '0'
	const body = precision > 0 ? `${whole}.${all.slice(all.length - precision)}` : whole
	return `${negative && /[1-9]/.test(body) ? '-' : ''}${body}`
}

/** 存的是比值（0.29），显示成百分数（29）；小数位只影响显示 */
export function toPercentDisplayNumber(value, precision, keepDecimalDigits) {
	if (value === '' || value === null || value === undefined) return ''
	const text = String(value).trim()
	if (!isNumberText(text)) return ''
	const display = shiftNumberText(text, 2)
	return keepDecimalDigits && Number.isFinite(precision) ? fixNumberTextDecimals(display, precision) : display
}

/** 百分数（29）换回比值（0.29）；存储值不按小数位舍入 */
export function toPercentModelNumber(displayValue) {
	const text = String(displayValue ?? '').replace(/%/g, '').trim()
	if (!text) return ''
	if (!isNumberText(text)) return displayValue
	return Number(shiftNumberText(text, -2))
}

/** 上下箭头：在原值上加减，允许减到负数；按原值的小数位收口，避免 2.3 - 1 变成 1.2999999999999998 */
export function stepNumberValue(field, modelValue, delta) {
	const text = String(modelValue ?? '').trim()
	const percent = isPercentNumberFormat(field)
	const current = isNumberText(text) ? (percent ? shiftNumberText(text, 2) : text) : '0'
	const decimals = /e/i.test(current) ? 0 : (current.split('.')[1] || '').length
	const sum = Number(current) + delta
	const next = decimals > 0 && decimals <= 20 ? Number(sum.toFixed(decimals)) : sum
	return percent ? Number(shiftNumberText(String(next), -2)) : next
}

export function formatThousandsDisplay(value, precision, keepDecimalDigits) {
	if (value === '' || value === null || value === undefined) return ''
	const n = Number(value)
	if (!Number.isFinite(n)) return String(value)
	const options = keepDecimalDigits
		? { minimumFractionDigits: precision, maximumFractionDigits: precision }
		: { maximumFractionDigits: 20 }
	return n.toLocaleString('en-US', options)
}

export function parseThousandsInput(text) {
	const cleaned = String(text ?? '').replace(/,/g, '').trim()
	if (!cleaned) return ''
	const n = Number(cleaned)
	return Number.isFinite(n) ? n : text
}

export function formatNumberForDisplay(field, modelValue) {
	const cfg = getNumberFieldConfig(field)
	if (modelValue === '' || modelValue === null || modelValue === undefined) return ''
	if (cfg.isPercent) {
		return toPercentDisplayNumber(modelValue, cfg.precision, cfg.keepDecimalDigits)
	}
	if (cfg.showThousandsSeparator) {
		return formatThousandsDisplay(modelValue, cfg.precision, cfg.keepDecimalDigits)
	}
	return String(modelValue)
}

/** 只读展示：设了「保留小数位数」就按位数显示（和电脑端一致）；没设时抹掉 17.391299999999998 这类计算误差。不改存储值 */
export function formatNumberReadonlyText(field, modelValue) {
	const cfg = getNumberFieldConfig(field)
	if (modelValue === '' || modelValue === null || modelValue === undefined) return ''
	const raw = String(modelValue).trim()
	if (!isNumberText(raw) || /e/i.test(raw)) return formatNumberForDisplay(field, modelValue)
	const digits = raw.replace(/^[+-]?0*\.?0*/, '').replace('.', '').length
	const value = digits > 15 ? Number(Number(raw).toPrecision(15)) : modelValue
	if (!cfg.isPercent && !cfg.showThousandsSeparator && cfg.keepDecimalDigits) return fixNumberTextDecimals(String(value), cfg.precision)
	return formatNumberForDisplay(field, value)
}

export function parseNumberFromDisplay(field, displayText) {
	const cfg = getNumberFieldConfig(field)
	const text = String(displayText ?? '').trim()
	if (!text) return ''
	if (cfg.isPercent) {
		return toPercentModelNumber(text)
	}
	if (cfg.showThousandsSeparator) {
		return parseThousandsInput(text)
	}
	const n = Number(text)
	return Number.isFinite(n) ? n : text
}

export function normalizeNumberValue(value) {
	if (value === '' || value === null || value === undefined) return null
	const n = Number(value)
	return Number.isFinite(n) ? n : value
}
