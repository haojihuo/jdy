/** 数据列表页的纯函数：值怎么显示、哪些行能改能删 */
import { normalizeMultiSelectValue, resolveOptionLabelByValue } from '../form-runtime/field-options.js'

const CHOICE_TYPES = new Set(['radio', 'select', 'checkbox', 'multi_select'])
const ORG_TYPES = new Set(['member_picker', 'member_multi', 'department_picker', 'department_multi'])
/** 卡片上不显示的字段（图片、子表、分割线等放不进一行字） */
const HIDDEN_IN_CARD = new Set(['divider', 'tabs', 'subform', 'rich_text', 'attachment', 'image_upload', 'query', 'signature'])
/** 拿来搜的字段：存的就是人看到的字 */
const KEYWORD_TYPES = new Set([
	'input_text', 'textarea', 'number', 'date_time', 'serial_number', 'radio', 'select', 'checkbox', 'multi_select',
	'member_picker', 'member_multi', 'department_picker', 'department_multi', 'select_data'
])

function byOrder(a, b) {
	return (Number(a?.order) || 0) - (Number(b?.order) || 0)
}

function rootFields(fields) {
	return (Array.isArray(fields) ? fields : [])
		.filter((f) => f && f.code && !(f.parentId ?? f.parent_id) && f.visible !== false)
		.sort(byOrder)
}

export function cardFields(fields, limit = 4) {
	return rootFields(fields).filter((f) => !HIDDEN_IN_CARD.has(f.type)).slice(0, limit)
}

export function keywordFields(fields) {
	const list = rootFields(fields).filter((f) => KEYWORD_TYPES.has(f.type))
	const types = {}
	list.forEach((f) => { types[f.code] = f.type })
	return { ids: list.map((f) => f.code), types }
}

function parseMaybeJson(v) {
	if (typeof v !== 'string' || !/^\s*[[{]/.test(v)) return v
	try {
		return JSON.parse(v)
	} catch {
		return v
	}
}

function plainText(v) {
	if (v === null || v === undefined || v === '') return ''
	if (typeof v === 'boolean') return v ? '是' : '否'
	if (Array.isArray(v)) return v.map(plainText).filter(Boolean).join('、')
	if (typeof v === 'object') {
		if (v.displaySnapshot && typeof v.displaySnapshot === 'object') {
			return Object.values(v.displaySnapshot).map(plainText).filter(Boolean).join(' ')
		}
		const named = v.name ?? v.label ?? v.title ?? v.text
		if (named !== undefined && named !== null && named !== '') return String(named)
		if (v.start || v.end) return [v.start, v.end].filter(Boolean).join(' 至 ')
		if (v.value !== undefined) return plainText(v.value)
		return ''
	}
	return String(v)
}

/** 去掉浮点尾巴：0.07*100 不显示成 7.000000000000001 */
function trimFloat(n) {
	return String(Number(n.toFixed(10)))
}

function formatNumber(field, v) {
	const raw = v && typeof v === 'object' ? v.value : v
	if (raw === null || raw === undefined || raw === '') return ''
	const n = Number(raw)
	if (!Number.isFinite(n)) return String(raw)
	const ss = field?.specialSettings || {}
	const isPercent = ss.numberFormat === 'percent'
	const keep = ss.keepDecimalDigits === true
	const precision = Math.min(6, Math.max(0, Number(ss.precision) || 0))
	const scaled = isPercent ? n * 100 : n
	let text = keep ? scaled.toFixed(precision) : trimFloat(scaled)
	if (!isPercent && ss.showThousandsSeparator === true) {
		const [int, dec] = text.split('.')
		text = int.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (dec ? `.${dec}` : '')
	}
	return isPercent ? `${text}%` : text
}

/** 一个字段在卡片上显示成什么字；没有值返回空 */
export function formatCardValue(field, raw) {
	if (raw === null || raw === undefined || raw === '') return ''
	const type = field?.type
	if (type === 'number') return formatNumber(field, raw)
	if (CHOICE_TYPES.has(type)) {
		const list = type === 'radio' || type === 'select' ? [plainText(raw)] : normalizeMultiSelectValue(parseMaybeJson(raw))
		return list.map((v) => resolveOptionLabelByValue(field, v)).filter(Boolean).join('、')
	}
	if (type === 'date_range') {
		const v = parseMaybeJson(raw)
		if (Array.isArray(v)) return v.filter(Boolean).join(' 至 ')
		return plainText(v)
	}
	if (ORG_TYPES.has(type) || type === 'select_data') return plainText(parseMaybeJson(raw))
	return plainText(raw)
}

export function readAccess(payload) {
	const d = payload?.data || payload?.access || payload || {}
	return {
		canCreate: d.can_create === true,
		canRead: d.can_read === true,
		canMutate: d.can_mutate === true,
		scope: String(d.data_scope || '')
	}
}

const FLOW_TEXT = {
	running: '审批中',
	approved: '已通过',
	rejected: '已驳回',
	returned: '被退回',
	revoked: '已撤回',
	cancelled: '已取消',
	paused: '已暂停'
}

/** 卡片右上角的状态：{ text, tone } */
export function rowStatus(row, flow) {
	if (row?.status === 'draft') return { text: '草稿', tone: 'gray' }
	if (!flow) return null
	const text = FLOW_TEXT[flow.status]
	if (!text) return null
	const tone = { running: 'blue', approved: 'green', rejected: 'red', returned: 'orange', revoked: 'gray', cancelled: 'gray', paused: 'gray' }[flow.status]
	return { text, tone }
}

/**
 * 这一行能做什么（和电脑端同一套规则）
 *  - edit：直接进表单改（普通表单，或还是草稿）
 *  - resubmit：流程表单被退回 / 撤回，而且是我发起的，去审批详情里改完重交
 *  - removeDraft：删草稿。已提交的数据不在手机上删，免得误点
 */
export function rowActions(row, { access, isFlow, flow, mine }) {
	const draft = row?.status === 'draft'
	const canMutate = access?.canMutate === true
	const edit = canMutate && (draft || !isFlow)
	const resubmit = isFlow && !draft && mine === true && ['returned', 'revoked'].includes(flow?.status)
	return { edit, resubmit, removeDraft: canMutate && draft }
}

export function formatRowTime(iso) {
	if (!iso) return ''
	const d = new Date(iso)
	if (Number.isNaN(d.getTime())) return String(iso)
	const p = (n) => String(n).padStart(2, '0')
	const year = d.getFullYear() === new Date().getFullYear() ? '' : `${d.getFullYear()}-`
	return `${year}${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`
}
