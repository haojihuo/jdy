import {
	fetchStudioEvents,
	fetchStudioPipelineStatus,
	fetchStudioPublishStatus
} from '@/api/ai.js'

/**
 * AI 搭建工作台在小程序这头的「跟进」工具：
 *  - 回合事件流轮询（小程序没有 EventSource，先用 events?after= 每秒拉一次）
 *  - 流水线进度轮询
 *  - 发布 / 同步 / 演示数据 run 轮询
 *  - 相位 → 四步进度条的映射、时间格式化
 */

export const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

/** 简易取消令牌：页面卸载时置 aborted，所有轮询循环看到就退出 */
export const createAbort = () => ({ aborted: false })

/** 工作台相位 → 小程序四步进度条 */
export const PHASE_STEP = {
	drafting: 'clarify',
	clarified: 'blueprint',
	outlined: 'blueprint',
	generating: 'blueprint',
	needs_fix: 'blueprint',
	ready: 'blueprint',
	published: 'publish',
	archived: 'publish'
}

export const STAGE_PROGRESS_TEXT = {
	fields: '正在生成表单字段',
	relations: '正在打通表单关联',
	artifacts: '正在配置流转、打印模板与报表',
	precheck: '正在逐项自检',
	import: '正在发布',
	outline: '正在规划目录',
	clarify: '正在理解需求',
	intent: '正在理解需求'
}

export const TURN_LABEL = {
	clarify: '理解需求',
	review: '复核需求',
	outline: '规划目录',
	chat: '处理你的修改',
	pipeline: '生成系统',
	publish: '发布到系统'
}

/** 空的直播回合状态 */
export const emptyTurn = () => ({
	id: '',
	kind: '',
	label: '',
	status: 'idle',
	message: null,
	statusLines: [],
	thinking: '',
	items: [],
	progress: null,
	says: [],
	result: null,
	lastEventId: 0
})

/**
 * 把一条回合事件折叠进直播状态（与 PC 端 use-turn.ts 的状态机一致，去掉了 JSON 逐字部分）。
 */
export function applyTurnEvent(turn, event) {
	if (turn.id && event.turn_id !== turn.id) return
	turn.lastEventId = Math.max(turn.lastEventId, Number(event.id) || 0)
	const p = event.payload || {}

	switch (event.event) {
		case 'begin':
			turn.status = 'running'
			if (p.kind) turn.kind = String(p.kind)
			if (p.label) turn.label = String(p.label)
			break
		case 'status': {
			const key = String(p.key || '')
			const state = p.state === 'done' || p.state === 'failed' ? p.state : 'running'
			if (state === 'running') {
				turn.statusLines.forEach((l) => {
					if (l.key !== key && l.state === 'running') l.state = 'done'
				})
			}
			const existing = turn.statusLines.find((l) => l.key === key)
			if (existing) {
				existing.text = String(p.text ?? existing.text)
				existing.state = state
			} else {
				turn.statusLines.push({ key, text: String(p.text || ''), state })
			}
			break
		}
		case 'thinking_delta':
			turn.thinking += String(p.text || '')
			break
		case 'item_done':
			turn.items.push({
				stage: String(p.stage || ''),
				key: String(p.key || ''),
				name: String(p.name || p.key || ''),
				kind: String(p.kind || ''),
				ok: p.ok !== false
			})
			break
		case 'progress':
			turn.progress = p
			break
		case 'say':
			turn.says.push({ id: p.message_id, text: String(p.text || '') })
			break
		case 'done':
			turn.status = 'done'
			turn.result = p
			turn.statusLines.forEach((l) => {
				l.state = 'done'
			})
			break
		case 'failed':
			turn.status = 'failed'
			turn.message = String(p.message || '生成失败')
			turn.statusLines.forEach((l) => {
				if (l.state === 'running') l.state = 'failed'
			})
			break
		default:
			break
	}
}

/**
 * 跟着一个回合轮询到结束。
 *
 * @param {number} sessionId
 * @param {object} next 服务端返回的 turn（status=running）
 * @param {object} live reactive 的直播状态（emptyTurn() 的结构）
 * @param {object} opts { abort, onEvent, intervalMs }
 * @returns {Promise<object|null>} 结束时的 turn；超时 / 取消为 null
 */
export async function followTurn(sessionId, next, live, opts = {}) {
	const abort = opts.abort || createAbort()
	const interval = opts.intervalMs || 1000
	Object.assign(live, emptyTurn(), {
		id: next.id,
		kind: next.kind,
		label: next.label,
		status: next.status,
		message: next.message
	})

	let after = Math.max(0, (Number(next.first_event_id) || 0) - 1)
	const deadline = Date.now() + 25 * 60 * 1000
	let idleRounds = 0

	while (Date.now() < deadline && !abort.aborted) {
		await sleep(interval)
		if (abort.aborted) return null

		const page = await fetchStudioEvents(sessionId, after).catch(() => null)
		if (!page) continue

		const events = Array.isArray(page.events) ? page.events : []
		events.forEach((event) => {
			applyTurnEvent(live, event)
			after = Math.max(after, Number(event.id) || 0)
			if (opts.onEvent) opts.onEvent(event)
		})

		const current = page.turn || null
		const running = current && current.id === live.id && current.status === 'running'

		if (current && current.id === live.id) {
			live.message = current.message
			if (current.status !== 'running') live.status = current.status
		}

		if (events.length === 0) {
			idleRounds += 1
			if (!running && idleRounds >= 2) return current
		} else {
			idleRounds = 0
			if (!running && (live.status === 'done' || live.status === 'failed')) return current
		}
	}

	if (!abort.aborted && live.status === 'running') {
		live.status = 'failed'
		live.message = live.message || '等待超时，请下拉刷新查看结果'
	}
	return null
}

/**
 * 轮询流水线进度直到 done / failed。每次拿到进度都回调 onProgress。
 */
export async function pollPipeline(sessionId, opts = {}) {
	const abort = opts.abort || createAbort()
	const deadline = Date.now() + 30 * 60 * 1000

	while (Date.now() < deadline && !abort.aborted) {
		await sleep(opts.intervalMs || 2000)
		if (abort.aborted) return null

		const status = await fetchStudioPipelineStatus(sessionId).catch(() => null)
		if (!status) continue

		if (opts.onProgress) opts.onProgress(status.progress || null)

		if (status.progress && status.progress.status === 'failed') {
			throw new Error(status.progress.message || '生成失败')
		}
		if (status.done) return status
	}

	if (abort.aborted) return null
	throw new Error('等待生成超时，请稍后重新进入查看进度')
}

/**
 * 等一趟发布 / 同步 run 跑到终态（网关队列里跑，每 2 秒看一次）。
 */
export async function waitForRun(sessionId, runId, opts = {}) {
	const abort = opts.abort || createAbort()
	const deadline = Date.now() + 30 * 60 * 1000
	let last = null

	while (Date.now() < deadline && !abort.aborted) {
		await sleep(opts.intervalMs || 2000)
		if (abort.aborted) return last

		const status = await fetchStudioPublishStatus(sessionId).catch(() => null)
		const run = status && status.run
		if (!run || run.id !== runId) continue

		last = run
		if (opts.onTick) opts.onTick(run)
		if (run.finished) return run
	}

	if (last) return last
	throw new Error('发布超时，请稍后重新进入查看结果')
}

/**
 * 等发布后链上的演示数据 run：先等它出现（最多 1 分钟），再等它跑完。
 */
export async function waitForDemoRun(sessionId, afterRunId, opts = {}) {
	const abort = opts.abort || createAbort()
	const appearBy = Date.now() + 60 * 1000
	const deadline = Date.now() + 30 * 60 * 1000
	let last = null

	while (Date.now() < deadline && !abort.aborted) {
		await sleep(opts.intervalMs || 2000)
		if (abort.aborted) return last

		const status = await fetchStudioPublishStatus(sessionId, 'demo').catch(() => null)
		const run = status && status.run
		if (!run || run.id <= afterRunId) {
			if (Date.now() > appearBy) return last
			continue
		}
		last = run
		if (opts.onTick) opts.onTick(run)
		if (run.finished) return run
	}
	return last
}

/** ISO 时间 → 「刚刚 / 5 分钟前 / 昨天 14:20 / 10-16」 */
export function formatRelativeTime(iso) {
	if (!iso) return ''
	const d = new Date(String(iso).replace(' ', 'T'))
	if (Number.isNaN(d.getTime())) return ''
	const diff = Date.now() - d.getTime()
	const minute = 60 * 1000
	if (diff < minute) return '刚刚'
	if (diff < 60 * minute) return `${Math.floor(diff / minute)} 分钟前`
	if (diff < 24 * 60 * minute) return `${Math.floor(diff / (60 * minute))} 小时前`
	const pad = (n) => String(n).padStart(2, '0')
	if (diff < 48 * 60 * minute) return `昨天 ${pad(d.getHours())}:${pad(d.getMinutes())}`
	return `${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/** 列表项 → 首页「AI 智造动态」缓存用的精简结构 */
export function toFeedSession(summary, extra = {}) {
	const phase = summary.phase || 'drafting'
	const feedPhase = phase === 'published' ? 'published' : phase === 'ready' || phase === 'outlined' || phase === 'clarified' ? 'ready' : 'clarified'
	return {
		id: summary.id,
		name: summary.system_name || summary.title || String(summary.intent_text || '').slice(0, 16) || '新建业务系统',
		domain: summary.domain || '通用业务专家',
		phase: feedPhase,
		phaseLabel: summary.phase_label || summary.stage_label || '',
		updatedAt: formatRelativeTime(summary.updated_at),
		summary: summary.intent_text || '',
		formsCount: 0,
		flowsCount: 0,
		dashboardsCount: 0,
		printsCount: 0,
		...extra
	}
}
