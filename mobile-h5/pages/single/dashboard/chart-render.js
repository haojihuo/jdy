export const CHART_COLORS = ['#3b82f6', '#22c55e', '#f59e0b', '#ef4444', '#8b5cf6', '#06b6d4', '#ec4899', '#64748b']

export const CHART_COLOR_PALETTES = {
	platform: ['#4f46e5', '#06b6d4', '#16a34a', '#f59e0b', '#ef4444', '#a855f7', '#ec4899', '#64748b', '#14b8a6', '#f97316', '#84cc16', '#6366f1'],
	business: ['#8dd3c7', '#ffffb3', '#bebada', '#fb8072', '#80b1d3', '#fdb462', '#b3de69', '#fccde5', '#d9d9d9', '#bc80bd', '#ccebc5', '#ffed6f'],
	cool: ['#4e79a7', '#f28e2b', '#e15759', '#76b7b2', '#59a14f', '#edc948', '#b07aa1', '#ff9da7', '#9c755f', '#bab0ab', '#86bcb6', '#d37295'],
	warm: ['#1b9e77', '#d95f02', '#7570b3', '#e7298a', '#66a61e', '#e6ab02', '#a6761d', '#666666', '#66c2a5', '#e78ac3', '#a6d854', '#ffd92f'],
	tech: ['#003f5c', '#2f4b7c', '#665191', '#a05195', '#d45087', '#f95d6a', '#ff7c43', '#ffa600', '#7a5195', '#bc5090', '#ef5675', '#ffb000'],
	nature: ['#a6cee3', '#1f78b4', '#b2df8a', '#33a02c', '#fb9a99', '#e31a1c', '#fdbf6f', '#ff7f00', '#cab2d6', '#6a3d9a', '#ffff99', '#b15928'],
	vivid: ['#e41a1c', '#377eb8', '#4daf4a', '#984ea3', '#ff7f00', '#ffff33', '#a65628', '#f781bf', '#999999', '#00a6d6', '#00b894', '#ff5f52'],
	muted: ['#577590', '#f4a261', '#e76f51', '#81b29a', '#6a994e', '#e9c46a', '#b5838d', '#f28482', '#a98467', '#b8b0ab', '#a8dadc', '#cdb4db'],
	minimal: ['#111827', '#374151', '#6b7280', '#2563eb', '#10b981', '#f59e0b', '#1f2937', '#4b5563', '#9ca3af', '#d1d5db', '#60a5fa', '#34d399'],
	'warm-vibrant': ['#ef4444', '#f97316', '#eab308', '#22c55e', '#3b82f6', '#a855f7', '#dc2626', '#fb923c', '#facc15', '#16a34a', '#2563eb', '#9333ea'],
	'business-steady': ['#2563eb', '#0891b2', '#059669', '#d97706', '#7c3aed', '#64748b', '#1d4ed8', '#0e7490', '#047857', '#b45309', '#6d28d9', '#475569'],
	'future-tech': ['#00e5ff', '#2979ff', '#7c4dff', '#00e676', '#ffea00', '#ff4081', '#00b0ff', '#651fff', '#00c853', '#ffd600', '#ff1744', '#d500f9'],
	contrast: ['#0f172a', '#e11d48', '#2563eb', '#16a34a', '#f59e0b', '#7c3aed', '#0891b2', '#be123c', '#f97316', '#a855f7', '#84cc16', '#06b6d4'],
	'office-mist': ['#2563eb', '#0ea5e9', '#14b8a6', '#3b82f6', '#06b6d4', '#0284c7', '#22d3ee', '#64748b'],
	'ops-teal': ['#0d9488', '#059669', '#2563eb', '#14b8a6', '#0ea5e9', '#047857', '#38bdf8', '#115e59'],
	graphite: ['#3b82f6', '#22d3ee', '#8b5cf6', '#60a5fa', '#06b6d4', '#a78bfa', '#38bdf8', '#6366f1'],
	'human-sand': ['#c2410c', '#65a30d', '#64748b', '#ea580c', '#4d7c0f', '#94a3b8', '#b45309', '#3f6212'],
	'analysis-violet': ['#4f46e5', '#7c3aed', '#2563eb', '#06b6d4', '#6366f1', '#8b5cf6', '#0ea5e9', '#4338ca'],
	'clear-contrast': ['#0f172a', '#2563eb', '#dc2626', '#16a34a', '#ca8a04', '#7c3aed', '#0891b2', '#ea580c']
}

export function resolveChartPalette(schemeKey) {
	const key = String(schemeKey || 'platform').toLowerCase()
	return CHART_COLOR_PALETTES[key] || CHART_COLOR_PALETTES.platform
}

function round(value) {
	return Math.round(Number(value) * 10) / 10
}

function escapeXml(value) {
	return String(value ?? '')
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
}

export function formatAxis(value) {
	const num = Number(value)
	if (!Number.isFinite(num)) return ''
	const abs = Math.abs(num)
	if (abs >= 10000) {
		const wan = abs / 10000
		const text = Math.abs(wan - Math.round(wan)) < 1e-6 ? String(Math.round(wan)) : String(parseFloat(wan.toFixed(1)))
		return `${num < 0 ? '-' : ''}${text}万`
	}
	if (Math.abs(num - Math.round(num)) < 1e-6) return String(Math.round(num))
	return String(parseFloat(num.toFixed(1)))
}

function shortLabel(value) {
	const text = String(value ?? '')
	return text.length > 6 ? `${text.slice(0, 6)}…` : text
}

function labelStep(count) {
	if (count <= 6) return 1
	if (count <= 12) return 2
	return Math.ceil(count / 6)
}

const NICE_STEPS = [1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10]
const HUMAN_INTERVALS = [1, 2, 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000]

function nice(value, round) {
	const num = Number(value)
	if (!Number.isFinite(num) || num === 0) return 0
	const sign = num < 0 ? -1 : 1
	const abs = Math.abs(num)
	const exponent = Math.floor(Math.log10(abs))
	const exp10 = Math.pow(10, Number.isFinite(exponent) ? exponent : 0)
	const fraction = abs / exp10
	if (round) {
		for (let index = NICE_STEPS.length - 1; index >= 0; index -= 1) {
			if (NICE_STEPS[index] <= fraction) return sign * NICE_STEPS[index] * exp10
		}
		return sign * exp10
	}
	for (let index = 0; index < NICE_STEPS.length; index += 1) {
		if (NICE_STEPS[index] >= fraction) return sign * NICE_STEPS[index] * exp10
	}
	return sign * 10 * exp10
}

function parseAxisBound(value) {
	if (value === undefined || value === null || value === '') return undefined
	const num = Number(value)
	return Number.isFinite(num) ? num : undefined
}

function shouldValueAxisIncludeZero(dataMin, dataMax, chartKind = 'line') {
	if (dataMin < 0) return true
	if (dataMax <= 0) return true
	if (dataMin === 0) return true
	const span = dataMax - dataMin
	if (span <= 0) return true
	const base = Math.max(Math.abs(dataMax), Math.abs(dataMin), 1)
	const floorRatio = dataMin / Math.max(dataMax, 1)
	if (chartKind === 'bar') {
		return floorRatio < 0.08
	}
	if (floorRatio < 0.12) return true
	return span / base >= 0.5
}

function refineInterval(span, splitNumber) {
	const rough = span / splitNumber
	if (!Number.isFinite(rough) || rough <= 0) return 1
	let best = nice(rough, false)
	if (rough >= 8) {
		for (const candidate of HUMAN_INTERVALS) {
			if (candidate < rough * 0.75 || candidate > rough * 1.6) continue
			const count = span / candidate
			if (count >= splitNumber - 1 && count <= splitNumber + 2) {
				best = candidate
				break
			}
		}
	}
	return best || 1
}

function buildAxisTickValues(min, max, interval) {
	if (!Number.isFinite(interval) || interval <= 0) return [min, max]
	const ticks = []
	const limit = 12
	let value = min
	while (value <= max + interval * 0.0001 && ticks.length < limit) {
		ticks.push(Number(parseFloat(value.toFixed(10))))
		value += interval
	}
	if (!ticks.length) return [min, max]
	if (ticks[ticks.length - 1] < max) ticks.push(max)
	return ticks
}

export function resolveValueAxisOptions(options = {}) {
	const splitNumber = Math.max(2, Number(options.splitNumber) || 5)
	const chartKind = String(options.chartKind || 'line').toLowerCase() === 'bar' ? 'bar' : 'line'
	return {
		splitNumber,
		yAxisMin: parseAxisBound(options.yAxisMin),
		yAxisMax: parseAxisBound(options.yAxisMax),
		percentMode: options.percentMode === true,
		chartKind
	}
}

export function computeValueAxisExtent(values, options = {}) {
	const axisOptions = resolveValueAxisOptions(options)
	const splitNumber = axisOptions.splitNumber
	if (axisOptions.percentMode) {
		const min = axisOptions.yAxisMin ?? 0
		const max = axisOptions.yAxisMax ?? 100
		const interval = nice((max - min) / splitNumber, false) || 20
		const tickValues = buildAxisTickValues(min, max, interval)
		return { min, max, interval, tickValues }
	}

	const finite = (values || [])
		.map((raw) => Number(raw))
		.filter((value) => Number.isFinite(value))
	if (!finite.length) {
		return { min: 0, max: 100, interval: 20, tickValues: [0, 20, 40, 60, 80, 100] }
	}

	let dataMin = Math.min(...finite)
	let dataMax = Math.max(...finite)
	if (axisOptions.yAxisMin !== undefined && axisOptions.yAxisMax !== undefined) {
		const min = axisOptions.yAxisMin
		const max = axisOptions.yAxisMax
		const interval = nice((max - min) / splitNumber, false) || 1
		return {
			min,
			max,
			interval,
			tickValues: buildAxisTickValues(min, max, interval)
		}
	}

	const includeZero = shouldValueAxisIncludeZero(dataMin, dataMax, axisOptions.chartKind)
	const span = Math.max(dataMax - dataMin, 0)
	const padding = span > 0 ? span * 0.1 : Math.max(Math.abs(dataMax), 1) * 0.05
	let minBound = includeZero ? Math.min(0, dataMin) : dataMin - padding
	let maxBound = dataMax + padding
	if (axisOptions.yAxisMin !== undefined) minBound = axisOptions.yAxisMin
	if (axisOptions.yAxisMax !== undefined) maxBound = axisOptions.yAxisMax
	if (includeZero && dataMin >= 0 && axisOptions.yAxisMin === undefined) minBound = 0

	if (minBound === maxBound) {
		if (maxBound === 0) maxBound = 1
		else if (maxBound > 0) minBound = includeZero ? 0 : maxBound * 0.9
		else maxBound = 0
	}

	let interval = refineInterval(maxBound - minBound, splitNumber)
	if (!interval || interval <= 0) interval = 1
	let niceMin = Math.floor(minBound / interval) * interval
	let niceMax = Math.ceil(maxBound / interval) * interval
	if (includeZero && dataMin >= 0 && axisOptions.yAxisMin === undefined) niceMin = 0
	while ((niceMax - niceMin) / interval < splitNumber) niceMax += interval

	const tickValues = buildAxisTickValues(niceMin, niceMax, interval)
	return {
		min: niceMin,
		max: niceMax,
		interval,
		tickValues
	}
}

export function layoutCartesian(categories, series, width, height, axisOptions = {}) {
	const pad = { l: 72, r: 24, t: 28, b: 52 }
	const plotW = Math.max(width - pad.l - pad.r, 1)
	const plotH = Math.max(height - pad.t - pad.b, 1)
	const values = (series || []).flatMap((item) => (item.data || []).map((raw) => Number(raw) || 0))
	const axis = computeValueAxisExtent(values, axisOptions)
	const yMin = axis.min
	const yMax = axis.max
	const span = yMax - yMin || 1
	const count = Math.max((categories || []).length, 1)
	const xAt = (index) => pad.l + (count === 1 ? plotW / 2 : (plotW * index) / (count - 1))
	const yAt = (value) => pad.t + ((yMax - (Number(value) || 0)) / span) * plotH
	const ticks = axis.tickValues.map((value) => ({
		value,
		y: yAt(value)
	}))
	return { pad, plotW, plotH, xAt, yAt, ticks, count, yMin, yMax }
}

function colorAt(colors, index, fallback) {
	const palette = colors?.length ? colors : CHART_COLORS
	return fallback || palette[index % palette.length]
}

function linePathPoints(layout, data, smooth) {
	const coords = (data || []).map((raw, index) => ({
		x: layout.xAt(index),
		y: layout.yAt(raw)
	}))
	if (!coords.length) return ''
	if (!smooth || coords.length < 3) {
		return coords.map((point) => `${round(point.x)},${round(point.y)}`).join(' ')
	}
	let path = `M ${round(coords[0].x)} ${round(coords[0].y)}`
	for (let index = 1; index < coords.length; index += 1) {
		const prev = coords[index - 1]
		const current = coords[index]
		const cx = (prev.x + current.x) / 2
		path += ` Q ${round(cx)} ${round(prev.y)} ${round(current.x)} ${round(current.y)}`
	}
	return path
}

export function buildLineSvg({
	categories = [],
	series = [],
	colors = CHART_COLORS,
	width = 640,
	height = 360,
	fontColor = '#64748b',
	smooth = true,
	area = false,
	lineWidth = 2,
	showPoint = true,
	formatTick = formatAxis,
	axisOptions = {}
} = {}) {
	const layout = layoutCartesian(categories, series, width, height, axisOptions)
	const parts = [`<rect width="${width}" height="${height}" fill="transparent"/>`]
	const strokeWidth = Math.min(4, Math.max(1, Number(lineWidth) || 2))
	layout.ticks.forEach((tick) => {
		parts.push(`<line x1="${layout.pad.l}" y1="${round(tick.y)}" x2="${width - layout.pad.r}" y2="${round(tick.y)}" stroke="#e5e7eb" stroke-width="1"/>`)
		parts.push(`<text x="8" y="${round(tick.y + 6)}" fill="${fontColor}" font-size="20">${escapeXml(formatTick(tick.value))}</text>`)
	})
	series.forEach((item, seriesIndex) => {
		const color = colorAt(colors, seriesIndex, item.color)
		const coords = (item.data || []).map((raw, index) => ({
			x: layout.xAt(index),
			y: layout.yAt(raw)
		}))
		if (!coords.length) return
		if (area) {
			const baseline = layout.yAt(0)
			const areaPoints = coords.map((point) => `${round(point.x)},${round(point.y)}`).join(' ')
			parts.push(`<polygon points="${areaPoints} ${round(coords[coords.length - 1].x)},${round(baseline)} ${round(coords[0].x)},${round(baseline)}" fill="${color}" fill-opacity="0.12" stroke="none"/>`)
		}
		if (smooth && coords.length >= 3) {
			parts.push(`<path d="${linePathPoints(layout, item.data, true)}" fill="none" stroke="${color}" stroke-width="${strokeWidth * 2}" stroke-linejoin="round" stroke-linecap="round"/>`)
		} else {
			const points = coords.map((point) => `${round(point.x)},${round(point.y)}`).join(' ')
			parts.push(`<polyline fill="none" stroke="${color}" stroke-width="${strokeWidth * 2}" stroke-linejoin="round" stroke-linecap="round" points="${points}"/>`)
		}
		if (showPoint) {
			coords.forEach((point) => {
				parts.push(`<circle cx="${round(point.x)}" cy="${round(point.y)}" r="7" fill="#ffffff" stroke="${color}" stroke-width="3"/>`)
			})
		}
	})
	const step = labelStep(categories.length)
	categories.forEach((label, index) => {
		if (index % step !== 0 && index !== categories.length - 1) return
		parts.push(`<text x="${round(layout.xAt(index))}" y="${height - 16}" text-anchor="middle" fill="${fontColor}" font-size="20">${escapeXml(shortLabel(label))}</text>`)
	})
	return `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}">${parts.join('')}</svg>`
}

export function layoutPie(series, categories) {
	const data = (series?.[0]?.data || []).map((raw) => Math.max(Number(raw) || 0, 0))
	const total = data.reduce((sum, value) => sum + value, 0)
	let angle = -Math.PI / 2
	const slices = data.map((value, index) => {
		const sweep = total > 0 ? (value / total) * Math.PI * 2 : 0
		const start = angle
		const end = angle + sweep
		angle = end
		return {
			value,
			index,
			start,
			end,
			name: categories?.[index] || ''
		}
	})
	return { slices, total }
}

function donutSlice(cx, cy, outer, inner, start, end) {
	const large = end - start > Math.PI ? 1 : 0
	const point = (radius, angle) => [cx + radius * Math.cos(angle), cy + radius * Math.sin(angle)]
	const outerStart = point(outer, start)
	const outerEnd = point(outer, end)
	const innerEnd = point(inner, end)
	const innerStart = point(inner, start)
	return [
		`M ${round(outerStart[0])} ${round(outerStart[1])}`,
		`A ${round(outer)} ${round(outer)} 0 ${large} 1 ${round(outerEnd[0])} ${round(outerEnd[1])}`,
		`L ${round(innerEnd[0])} ${round(innerEnd[1])}`,
		`A ${round(inner)} ${round(inner)} 0 ${large} 0 ${round(innerStart[0])} ${round(innerStart[1])}`,
		'Z'
	].join(' ')
}

function pieSlicePath(cx, cy, outer, inner, start, end, pieType) {
	if (pieType === 'pie' || inner <= 0) {
		const large = end - start > Math.PI ? 1 : 0
		const outerStart = [cx + outer * Math.cos(start), cy + outer * Math.sin(start)]
		const outerEnd = [cx + outer * Math.cos(end), cy + outer * Math.sin(end)]
		return [
			`M ${round(cx)} ${round(cy)}`,
			`L ${round(outerStart[0])} ${round(outerStart[1])}`,
			`A ${round(outer)} ${round(outer)} 0 ${large} 1 ${round(outerEnd[0])} ${round(outerEnd[1])}`,
			'Z'
		].join(' ')
	}
	return donutSlice(cx, cy, outer, inner, start, end)
}

export function buildPieSvg({
	categories = [],
	series = [],
	colors = CHART_COLORS,
	size = 360,
	fontColor = '#1f2937',
	showCenter = true,
	centerMain = '',
	centerSub = '',
	centerLabel = '合计',
	pieType = 'donut'
} = {}) {
	const { slices } = layoutPie(series, categories)
	const cx = size / 2
	const cy = size / 2
	const outer = size * 0.42
	const inner = pieType === 'pie' ? 0 : outer * 0.64
	const parts = [`<rect width="${size}" height="${size}" fill="transparent"/>`]
	slices.forEach((slice) => {
		if (slice.end - slice.start <= 0.001) return
		const color = colorAt(colors, slice.index)
		parts.push(`<path d="${pieSlicePath(cx, cy, outer, inner, slice.start, slice.end, pieType)}" fill="${color}"/>`)
	})
	const mainText = centerMain || centerLabel || ''
	if (pieType !== 'pie' && showCenter && mainText) {
		parts.push(`<text x="${cx}" y="${centerSub ? cy - 2 : cy + 6}" text-anchor="middle" fill="${fontColor}" font-size="40" font-weight="700">${escapeXml(mainText)}</text>`)
		if (centerSub) {
			parts.push(`<text x="${cx}" y="${cy + 32}" text-anchor="middle" fill="#94a3b8" font-size="22">${escapeXml(centerSub)}</text>`)
		}
	}
	return `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 ${size} ${size}">${parts.join('')}</svg>`
}

export function svgToDataUri(svg) {
	return `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(svg)}`
}

function setFill(ctx, color) {
	if (typeof ctx.setFillStyle === 'function') ctx.setFillStyle(color)
	else ctx.fillStyle = color
}

function setStroke(ctx, color) {
	if (typeof ctx.setStrokeStyle === 'function') ctx.setStrokeStyle(color)
	else ctx.strokeStyle = color
}

function setWidth(ctx, width) {
	if (typeof ctx.setLineWidth === 'function') ctx.setLineWidth(width)
	else ctx.lineWidth = width
}

function setFont(ctx, size) {
	if (typeof ctx.setFontSize === 'function') ctx.setFontSize(size)
	else ctx.font = `${size}px sans-serif`
}

function setAlign(ctx, align) {
	if (typeof ctx.setTextAlign === 'function') ctx.setTextAlign(align)
	else ctx.textAlign = align
}

export function drawLineCanvas(ctx, {
	categories = [],
	series = [],
	colors = CHART_COLORS,
	width = 320,
	height = 200,
	fontColor = '#64748b',
	smooth = true,
	area = false,
	lineWidth = 2,
	showPoint = true,
	formatTick = formatAxis,
	axisOptions = {}
} = {}) {
	const layout = layoutCartesian(categories, series, width, height, axisOptions)
	layout.ticks.forEach((tick) => {
		setStroke(ctx, '#e5e7eb')
		setWidth(ctx, 1)
		ctx.beginPath()
		ctx.moveTo(layout.pad.l, tick.y)
		ctx.lineTo(width - layout.pad.r, tick.y)
		ctx.stroke()
		setFill(ctx, fontColor)
		setFont(ctx, 10)
		setAlign(ctx, 'left')
		ctx.fillText(formatTick(tick.value), 4, tick.y + 3)
	})
	series.forEach((item, seriesIndex) => {
		const color = colorAt(colors, seriesIndex, item.color)
		const coords = (item.data || []).map((raw, index) => ({
			x: layout.xAt(index),
			y: layout.yAt(raw)
		}))
		if (!coords.length) return
		if (area) {
			const baseline = layout.yAt(0)
			ctx.beginPath()
			ctx.moveTo(coords[0].x, coords[0].y)
			coords.slice(1).forEach((point) => ctx.lineTo(point.x, point.y))
			ctx.lineTo(coords[coords.length - 1].x, baseline)
			ctx.lineTo(coords[0].x, baseline)
			ctx.closePath()
			setFill(ctx, color)
			if (typeof ctx.setGlobalAlpha === 'function') ctx.setGlobalAlpha(0.12)
			ctx.fill()
			if (typeof ctx.setGlobalAlpha === 'function') ctx.setGlobalAlpha(1)
		}
		setStroke(ctx, color)
		setWidth(ctx, Math.min(4, Math.max(1, Number(lineWidth) || 2)))
		ctx.beginPath()
		ctx.moveTo(coords[0].x, coords[0].y)
		if (smooth && coords.length >= 3) {
			for (let index = 1; index < coords.length; index += 1) {
				const prev = coords[index - 1]
				const current = coords[index]
				const cx = (prev.x + current.x) / 2
				ctx.quadraticCurveTo(cx, prev.y, current.x, current.y)
			}
		} else {
			coords.slice(1).forEach((point) => ctx.lineTo(point.x, point.y))
		}
		ctx.stroke()
		if (showPoint) {
			coords.forEach((point) => {
				ctx.beginPath()
				setFill(ctx, '#ffffff')
				ctx.arc(point.x, point.y, 3.5, 0, Math.PI * 2)
				ctx.fill()
				ctx.beginPath()
				setFill(ctx, color)
				ctx.arc(point.x, point.y, 2, 0, Math.PI * 2)
				ctx.fill()
			})
		}
	})
	const step = labelStep(categories.length)
	setFill(ctx, fontColor)
	setFont(ctx, 10)
	setAlign(ctx, 'center')
	categories.forEach((label, index) => {
		if (index % step !== 0 && index !== categories.length - 1) return
		ctx.fillText(shortLabel(label), layout.xAt(index), height - 8)
	})
	if (typeof ctx.draw === 'function') ctx.draw()
}

export function drawPieCanvas(ctx, {
	categories = [],
	series = [],
	colors = CHART_COLORS,
	size = 180,
	fontColor = '#1f2937',
	holeColor = '#ffffff',
	showCenter = true,
	centerMain = '',
	centerSub = '',
	centerLabel = '合计',
	pieType = 'donut'
} = {}) {
	const { slices } = layoutPie(series, categories)
	const cx = size / 2
	const cy = size / 2
	const outer = size * 0.42
	const inner = pieType === 'pie' ? 0 : outer * 0.64
	slices.forEach((slice) => {
		if (slice.end - slice.start <= 0.001) return
		ctx.beginPath()
		ctx.moveTo(cx, cy)
		ctx.arc(cx, cy, outer, slice.start, slice.end)
		ctx.closePath()
		setFill(ctx, colorAt(colors, slice.index))
		ctx.fill()
	})
	if (inner > 0) {
		ctx.beginPath()
		ctx.arc(cx, cy, inner, 0, Math.PI * 2)
		setFill(ctx, holeColor)
		ctx.fill()
	}
	const mainText = centerMain || centerLabel || ''
	if (pieType !== 'pie' && showCenter && mainText) {
		setAlign(ctx, 'center')
		setFill(ctx, fontColor)
		setFont(ctx, 16)
		ctx.fillText(mainText, cx, centerSub ? cy - 2 : cy + 4)
		if (centerSub) {
			setFill(ctx, '#94a3b8')
			setFont(ctx, 11)
			ctx.fillText(centerSub, cx, cy + 16)
		}
	}
	if (typeof ctx.draw === 'function') ctx.draw()
}
