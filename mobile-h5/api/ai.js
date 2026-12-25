import request from '@/utils/core/request.js'
import { withApproverCheck, withMentions } from './ai-composer.js' // E4：@ 的人、发布前核实审批人

/**
 * AI 搭建工作台（ai-service，经网关 /api/v1/ai-generator/* 代理）。
 *
 * 契约与 PC 端 `vueweb/src/service/api/ai-studio.ts` 一致：
 *  - 响应体是 `{ data }`（列表接口是 `{ data, meta }`），没有 code 字段，这里统一剥一层
 *  - 开回合的接口（澄清 / 目录 / 对话）回 202 + `{ session, turn, started }`，过程在事件流里，
 *    小程序没有 EventSource，用 `GET sessions/{id}/events?after=` 轮询（见 utils/ai/studio.js）
 *  - 套餐额度不够时 PlanGate 返回 403 AI_NOT_IN_PLAN / 409 AI_QUOTA_EXCEEDED，错误对象带 `code`
 */

const BASE = '/api/v1/ai-generator'
const JSON_HEADER = { 'content-type': 'application/json' }

const unwrap = (body) => (body && typeof body === 'object' && 'data' in body ? body.data : body)

function get(path, params, timeout = 20000) {
	const query = params
		? Object.keys(params)
			.filter((k) => params[k] !== undefined && params[k] !== null && params[k] !== '')
			.map((k) => `${encodeURIComponent(k)}=${encodeURIComponent(params[k])}`)
			.join('&')
		: ''
	return request({
		url: `${BASE}${path}${query ? `?${query}` : ''}`,
		method: 'GET',
		header: JSON_HEADER,
		timeout
	}).then(unwrap)
}

function post(path, data = {}, timeout = 60000) {
	return request({
		url: `${BASE}${path}`,
		method: 'POST',
		data,
		header: JSON_HEADER,
		timeout
	}).then(unwrap)
}

function del(path, timeout = 20000) {
	return request({ url: `${BASE}${path}`, method: 'DELETE', header: JSON_HEADER, timeout }).then(unwrap)
}

// G2：统一点数模式下点数不够是 billing 的 402 QUOTA_EXCEEDED（data.meter = points），ai-service 原样透传
export const QUOTA_ERROR_CODES = ['AI_QUOTA_EXCEEDED', 'AI_NOT_IN_PLAN', 'QUOTA_EXCEEDED']

/** 是不是「点数不够 / 套餐不含 AI」这类要引导去套餐页的错误 */
export const isQuotaError = (error) => !!error && QUOTA_ERROR_CODES.includes(error.code)

// ---------- 统一点数（G2；billing /api/v1/billing/points/*，和电脑端费用中心「点数」页同一个数） ----------

/** billing 的信封是 { code: 'OK', message, data }，request.js 认的是数字 200，这里自己拆 */
function billingGet(path, params) {
	const query = params
		? Object.keys(params)
			.filter((k) => params[k] !== undefined && params[k] !== null && params[k] !== '')
			.map((k) => `${encodeURIComponent(k)}=${encodeURIComponent(params[k])}`)
			.join('&')
		: ''
	return request({
		url: `/api/v1/billing${path}${query ? `?${query}` : ''}`,
		method: 'GET',
		header: JSON_HEADER,
		timeout: 15000,
		raw: true
	}).then((body) => {
		if (body && typeof body === 'object' && 'code' in body) {
			if (body.code === 'OK' || body.code === 'ok') return body.data
			throw Object.assign(new Error(body.message || '请求失败'), { code: body.code, body })
		}
		return body
	})
}

/** 点数概览：mode=false 表示没开统一点数（老口径） */
export const fetchPointsOverview = () => billingGet('/points/overview')

/** 点数明细（冻结 / 扣点 / 退回 / 买的 / 送的），倒序：{ items, total, page, limit } */
export const fetchPointsEvents = (params = {}) => billingGet('/points/events', params)

/** 价目表：{ prices: [{ action, name, unit, points, label, billable, active }], packs, mode } */
export const fetchPointsPrices = () => billingGet('/points/prices')

/** 套餐目录：点数模式下每个版本带 monthly_points（每月送多少点） */
export const fetchBillingCatalog = () => billingGet('/catalog')

const nonNeg = (v) => {
	const n = Number(v)
	return Number.isFinite(n) && n > 0 ? n : 0
}

/** billing 给的 ISO 时间 → n 月 j 日（直接取字符串，不受手机时区影响） */
const resetLabel = (iso) => {
	const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || ''))
	return m ? `${Number(m[2])} 月 ${Number(m[3])} 日` : ''
}

/** 点数钱包 → 和 ai-service /quota 同形的额度对象（多带 points_mode 等几项） */
export function pointsQuotaFrom(p) {
	const unlimited = !!(p.unlimited || p.exempt)
	const available = nonNeg(p.available)
	const used = nonNeg(p.month_used)
	const total = available + used
	const now = new Date()
	return {
		period: `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`,
		limit: unlimited ? 0 : total,
		used,
		remaining: unlimited ? -1 : available,
		percent: unlimited || total <= 0 ? 0 : Math.min(100, Math.round((used / total) * 100)),
		unlimited,
		in_plan: true,
		enforced: !unlimited,
		warn: !unlimited && !!p.low,
		exhausted: !unlimited && (!!p.empty || available <= 0),
		resets_at_label: resetLabel(p.monthly && p.monthly.resets_at),
		tokens_per_point: 1000,
		points_mode: true,
		available,
		plan_limit: p.monthly ? Number(p.monthly.limit) : 0,
		plan_left: nonNeg(p.monthly && p.monthly.remaining),
		pack_left: nonNeg(p.pack_remaining),
		held: nonNeg(p.held),
		by_action: Array.isArray(p.by_action) ? p.by_action : [],
		month_refunded: Number(p.month_refunded || 0)
	}
}

/**
 * 点数不够（402 QUOTA_EXCEEDED，meter = points）→ { need, available, gap }；不是这类错误返回 null。
 * available 优先用 billing 回包里的 limit - used，调用方可以再拿 points/overview 的「现在可用」覆盖
 */
export function pointsShortage(error) {
	if (!error || error.code !== 'QUOTA_EXCEEDED') return null
	const body = error.body && typeof error.body === 'object' ? error.body : {}
	const d = body.data && typeof body.data === 'object' ? body.data : {}
	if (d.meter && d.meter !== 'points') return null
	const need = nonNeg(d.points != null ? d.points : d.need)
	const available = Math.max(0, nonNeg(d.limit) - nonNeg(d.used))
	return { need, available, gap: Math.max(0, need - available) }
}

/**
 * 额度类错误要弹的框：点数模式说清「这次要 X 点、可用 Y 点、还差 Z 点」，引导去买点数；
 * 其他（老口径的 AI_QUOTA_EXCEEDED / AI_NOT_IN_PLAN）保持原来的标题和说法。
 * @returns {Promise<{ title: string, content: string, confirmText: string }>}
 */
export async function quotaModal(error, legacyConfirm = '看点数') {
	const s = pointsShortage(error)
	if (!s) {
		return {
			title: error && error.code === 'AI_NOT_IN_PLAN' ? '当前套餐不含 AI 功能' : 'AI 点数不足',
			content: (error && error.message) || '',
			confirmText: legacyConfirm
		}
	}
	try {
		const p = await fetchPointsOverview()
		if (p && p.mode && !p.unlimited) {
			s.available = nonNeg(p.available)
			s.gap = Math.max(0, s.need - s.available)
		}
	} catch (e) {
		// 问不到就用回包里的数
	}
	const fmt = (n) => Math.round(n).toLocaleString('zh-CN')
	return {
		title: '点数不够',
		content: `这次要 ${fmt(s.need)} 点、可用 ${fmt(s.available)} 点、还差 ${fmt(s.gap)} 点。这次没有扣点。买点数包或升级套餐后再试（企业管理员在电脑上打开「费用中心 → 点数」购买）。`,
		confirmText: '去买点数'
	}
}

/** 统一弹「点数不够」框，点确定去「AI 点数」页（那里有买点数的说明） */
export async function showQuotaModal(error, legacyConfirm = '看点数') {
	const m = await quotaModal(error, legacyConfirm)
	uni.showModal({
		title: m.title,
		content: m.content,
		confirmText: m.confirmText,
		cancelText: '知道了',
		success: (res) => {
			if (res.confirm) uni.navigateTo({ url: '/pages/ai/points' })
		}
	})
}

// ---------- 权限 ----------

/** 我的 AI 权限：{ role, can: { read, write, publish, ... } }。任何登录成员都能调 */
export const fetchAiAccess = () => get('/acl/me')

// ---------- 额度 ----------

/**
 * 额度：G2 起统一点数模式下读点数钱包（billing points/overview，和电脑端费用中心、AI 工作台角标同一个数）；
 * 没开点数模式 / 问不到时照旧读 ai-service 的 /quota（老口径）
 */
export const fetchAiQuota = async () => {
	try {
		const p = await fetchPointsOverview()
		if (p && p.mode) return pointsQuotaFrom(p)
	} catch (e) {
		// 走老口径
	}
	return get('/quota')
}

/**
 * 用量明细（一行 = 一次模型调用），倒序分页：{ data: [...], meta: { current_page, last_page, per_page, total, tokens_per_point } }
 * @param {{ period?: string, scene?: string, page?: number, per_page?: number }} params
 */
export function fetchAiLedger(params = {}) {
	const query = Object.keys(params)
		.filter((k) => params[k] !== undefined && params[k] !== null && params[k] !== '')
		.map((k) => `${encodeURIComponent(k)}=${encodeURIComponent(params[k])}`)
		.join('&')
	return request({
		url: `${BASE}/quota/ledger${query ? `?${query}` : ''}`,
		method: 'GET',
		header: { 'content-type': 'application/json' },
		timeout: 20000
	}).then((body) => ({
		data: Array.isArray(body && body.data) ? body.data : [],
		meta: (body && body.meta) || {}
	}))
}

/** 企业套餐中心总览（网关 overlay PlanCenterBridgeController，只读）：subscription / current_plan / catalog / usage / contact / bridge */
export const fetchPlanOverview = () =>
	request({ url: '/api/v1/plan-center/overview', method: 'GET', header: { 'content-type': 'application/json' }, timeout: 20000 })

// ---------- 会话 ----------

/** 只列工作台会话（mode=studio），按更新时间倒序 */
export const fetchStudioSessions = (params = {}) =>
	get('/sessions', { mode: 'studio', per_page: params.per_page || 50, phase: params.phase })

export const createStudioSession = (input) =>
	withMentions(input.intent_text || '', (extra) =>
		post(
			'/sessions',
			{
				intent_text: input.intent_text,
				system_name: input.system_name || undefined,
				mode: 'studio',
				...extra
			},
			120000
		)
	)

export const fetchStudioView = (sessionId) => get(`/sessions/${sessionId}/studio`)

/** conversation=1：只回人话（状态行 / 深度思考 / AI 说的话），不带模型原始 JSON */
export const fetchStudioMessages = (sessionId) => get(`/sessions/${sessionId}/messages`, { conversation: 1 })

export const archiveStudioSession = (sessionId) => del(`/sessions/${sessionId}`)

// ---------- 需求确认 ----------

export const generateStudioClarify = (sessionId, supplement) =>
	supplement ? withMentions(supplement, (extra) => post(`/sessions/${sessionId}/clarify`, { supplement, ...extra })) : post(`/sessions/${sessionId}/clarify`, {})

/** 答案值是选项 key；用户自填用 `custom:<文本>`。confirm=true 时服务端复核后直接规划目录 */
export const answerStudioClarify = (sessionId, input) =>
	post(`/sessions/${sessionId}/clarify/answers`, {
		selected_module_keys: input.selected_module_keys,
		answers: input.answers || {},
		confirm: input.confirm === true
	})

export const adoptStudioRecommended = (sessionId, confirm) =>
	post(`/sessions/${sessionId}/clarify/adopt-recommended`, { confirm: confirm === true })

// ---------- 目录 ----------

export const generateStudioOutline = (sessionId) => post(`/sessions/${sessionId}/outline`)

export const confirmStudioStage = (sessionId) => post(`/sessions/${sessionId}/confirm`, {}, 60000)

// ---------- 回合事件 ----------

export const fetchStudioEvents = (sessionId, after) =>
	get(`/sessions/${sessionId}/events`, { after: Math.max(0, Number(after) || 0) })

// ---------- 流水线 ----------

export const startStudioPipeline = (sessionId) => post(`/sessions/${sessionId}/pipeline/start`)
export const fetchStudioPipelineStatus = (sessionId) => get(`/sessions/${sessionId}/pipeline/status`)
export const stopStudioPipeline = (sessionId) => post(`/sessions/${sessionId}/pipeline/stop`)
/** 检查建议：不用管 / 找回 / 一键修，都不扣点 */
export const dismissStudioReview = (sessionId, keys) => post(`/sessions/${sessionId}/review/dismiss`, { keys }, 30000)
export const restoreStudioReview = (sessionId) => post(`/sessions/${sessionId}/review/restore`, {}, 30000)
export const fixStudioReview = (sessionId, keys) => post(`/sessions/${sessionId}/review/fix`, { keys }, 60000)
/** 有问题的先不建：拿掉并逐条记下来，不会发布 */
export const skipStudioBroken = (sessionId) => post(`/sessions/${sessionId}/review/skip`, {}, 60000)
export const autofixStudioPipeline = (sessionId) => post(`/sessions/${sessionId}/pipeline/autofix`, {}, 300000)

// ---------- 对话修改 ----------

export const chatStudio = (sessionId, text) => withMentions(text, (extra) => post(`/sessions/${sessionId}/chat`, { text, ...extra }, 300000))
export const fetchStudioPendingProposal = (sessionId) => get(`/sessions/${sessionId}/proposals/pending`)
export const answerStudioProposal = (sessionId, proposalId, answers) =>
	post(`/sessions/${sessionId}/proposals/${proposalId}/answer`, { answers }, 300000)
export const acceptStudioProposal = (sessionId, proposalId) =>
	post(`/sessions/${sessionId}/proposals/${proposalId}/accept`, {}, 120000)
export const rejectStudioProposal = (sessionId, proposalId) =>
	post(`/sessions/${sessionId}/proposals/${proposalId}/reject`, {}, 30000)

// ---------- 待确认操作（AI 要动数据 / 规则时先出一张卡，人点了才执行） ----------

export const fetchStudioActions = (sessionId) => get(`/sessions/${sessionId}/actions`)
export const fetchStudioAction = (sessionId, actionId) => get(`/sessions/${sessionId}/actions/${actionId}`)
export const confirmStudioAction = (sessionId, actionId) => post(`/sessions/${sessionId}/actions/${actionId}/confirm`, {}, 120000)
export const rejectStudioAction = (sessionId, actionId) => post(`/sessions/${sessionId}/actions/${actionId}/reject`, {}, 30000)

// ---------- 发布 / 同步 ----------

/** 202：网关队列里跑，拿 run.id 去 fetchStudioPublishStatus 轮询 */
export const publishStudio = (sessionId, options = {}) =>
	withApproverCheck(sessionId, (extra) => post(`/sessions/${sessionId}/publish`, { demo_data: options.demo_data === true, ...extra }, 60000))

export const syncStudio = (sessionId) => withApproverCheck(sessionId, (extra) => post(`/sessions/${sessionId}/sync`, extra, 60000))

/** 不传 kind 看发布 / 同步；kind=demo 看演示数据那一趟 */
export const fetchStudioPublishStatus = (sessionId, kind) =>
	get(`/sessions/${sessionId}/import`, kind ? { kind } : undefined)
