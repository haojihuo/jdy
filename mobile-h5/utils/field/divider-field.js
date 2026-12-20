/** 分割线字段 specialSettings（对齐 PC designer-divider.vue） */

import { normalizeSpecialSettingsObject } from './upload-field.js'

export const DIVIDER_STYLE_TYPES = [
	'jd-line-01',
	'jd-dashed-02',
	'jd-solid-03',
	'jd-heavy-04',
	'jd-left-border-08',
	'jd-gradient-slash-09',
	'jd-arrow-10',
	'jd-center-decor-11',
	'jd-ribbon-12',
	'jd-diamond-13'
]

const LEGACY_STYLE_TYPE_MAP = {
	solid: 'jd-line-01',
	dashed: 'jd-dashed-02',
	'left-border': 'jd-left-border-08',
	center: 'jd-center-decor-11',
	gradient: 'jd-gradient-slash-09',
	ribbon: 'jd-ribbon-12'
}

const LEGACY_DIVIDER_STYLE_MAP = {
	ribbon_title: 'jd-ribbon-12',
	rounded_title: 'jd-center-decor-11',
	basic_title: 'jd-line-01'
}

const LEGACY_LINE_COLOR_DEFAULTS = new Set(['#cfd6df', '#c8ced6', '#909399'])
const LEGACY_TITLE_COLOR_DEFAULTS = new Set(['#1e293b', '#111827'])

function normalizeDividerSettings(raw) {
	const ss = normalizeSpecialSettingsObject(raw)
	if (ss.style_type && !ss.styleType) ss.styleType = ss.style_type
	if (ss.line_color && !ss.lineColor) ss.lineColor = ss.line_color
	if (ss.title_color && !ss.titleColor) ss.titleColor = ss.title_color
	if (ss.margin_top != null && ss.marginTop == null) ss.marginTop = ss.margin_top
	if (ss.margin_bottom != null && ss.marginBottom == null) ss.marginBottom = ss.margin_bottom
	if (ss.background_color && !ss.backgroundColor) ss.backgroundColor = ss.background_color
	return ss
}

function resolveStyleType(ss) {
	const style = String(ss.styleType ?? '').trim()
	if (DIVIDER_STYLE_TYPES.includes(style)) return style
	const mapped = LEGACY_STYLE_TYPE_MAP[style]
	if (mapped) return mapped
	const legacy = String(ss.dividerStyle ?? '').trim()
	return LEGACY_DIVIDER_STYLE_MAP[legacy] ?? 'jd-line-01'
}

function parseHexColor(color) {
	const hex = String(color || '').replace('#', '').trim()
	if (!/^[\da-fA-F]{3,8}$/.test(hex)) return null
	if (hex.length === 3 || hex.length === 4) {
		return {
			r: Number.parseInt(`${hex[0]}${hex[0]}`, 16),
			g: Number.parseInt(`${hex[1]}${hex[1]}`, 16),
			b: Number.parseInt(`${hex[2]}${hex[2]}`, 16)
		}
	}
	if (hex.length === 6 || hex.length === 8) {
		return {
			r: Number.parseInt(hex.slice(0, 2), 16),
			g: Number.parseInt(hex.slice(2, 4), 16),
			b: Number.parseInt(hex.slice(4, 6), 16)
		}
	}
	return null
}

function toAlphaColor(color, alpha, fallback = '#2080f0') {
	const rgb = parseHexColor(color) || parseHexColor(fallback)
	if (!rgb) return fallback
	const safeAlpha = Math.min(1, Math.max(0, alpha))
	return `rgba(${rgb.r}, ${rgb.g}, ${rgb.b}, ${safeAlpha})`
}

function resolveLineColor(input) {
	const raw = String(input ?? '').trim()
	if (!raw) return '#2080f0'
	if (LEGACY_LINE_COLOR_DEFAULTS.has(raw.toLowerCase())) return '#2080f0'
	return raw
}

function resolveTitleColor(input) {
	const raw = String(input ?? '').trim()
	if (!raw) return '#5b7cf2'
	if (LEGACY_TITLE_COLOR_DEFAULTS.has(raw.toLowerCase())) return '#5b7cf2'
	return raw
}

export function getDividerSpecialSettings(field) {
	const ss = normalizeDividerSettings(field?.specialSettings ?? field?.special_settings)
	const styleType = resolveStyleType(ss)
	let marginTop = Number(ss.marginTop)
	let marginBottom = Number(ss.marginBottom)
	// 移动端默认不留额外上下空隙；仅 specialSettings 显式配置时生效（如上下边距 20）
	if (!Number.isFinite(marginTop)) marginTop = 0
	if (!Number.isFinite(marginBottom)) marginBottom = 0
	const align = ss.align === 'center' || ss.align === 'right' ? ss.align : 'left'
	const lineColor = resolveLineColor(ss.lineColor)
	const titleColor = resolveTitleColor(ss.titleColor)
	const label = String(field?.title || field?.label || '').trim() || '分割线'
	return {
		styleType,
		lineColor,
		titleColor,
		align,
		marginTop,
		marginBottom,
		backgroundColor: String(ss.backgroundColor ?? 'transparent'),
		label,
		cssVars: {
			'--fd-divider-line': lineColor,
			'--fd-divider-soft': toAlphaColor(lineColor, 0.2),
			'--fd-divider-medium': toAlphaColor(lineColor, 0.55),
			'--fd-divider-strong': lineColor,
			'--fd-divider-text': titleColor,
			'--fd-divider-fade-70': toAlphaColor(lineColor, 0.7),
			'--fd-divider-fade-35': toAlphaColor(lineColor, 0.35),
			'--fd-divider-fade-10': toAlphaColor(lineColor, 0.1),
			'--fd-divider-fade-05': toAlphaColor(lineColor, 0.05),
			'--fd-divider-fade-40': toAlphaColor(lineColor, 0.4),
			'--fd-divider-bg-color': String(ss.backgroundColor ?? 'transparent'),
			'--fd-divider-mt': `${Math.max(0, marginTop)}px`,
			'--fd-divider-mb': `${Math.max(0, marginBottom)}px`
		}
	}
}
