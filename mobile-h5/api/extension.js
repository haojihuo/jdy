import request from '@/utils/core/request.js'

/** 扩展的使用面（ai-service /tools/*，网关 /api/v1/ai-generator 透传），和电脑端 service/api/ai-tools.ts 同一组接口 */
const BASE = '/api/v1/ai-generator/tools'
const JSON_HEADER = { 'content-type': 'application/json' }

/** 这里回 401 只在按钮旁说一句，不弹提示、不踢去登录页：人正在填的表不能因为识别丢了 */
const call = (method, path, data, timeout = 20000) => request({ url: `${BASE}${path}`, method, data, header: JSON_HEADER, timeout, ignoreUnauthorized: true })
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

const POLL_FIRST = 600
const POLL_MAX = 1500
/** 后端 10 分钟没结果会把运行标成失败，这里多等一会儿 */
const POLL_LIMIT = 12 * 60 * 1000

let batch = null

/**
 * 查一个扩展现在能不能用 → { ext, item }；ext 是后台的开关和名字，旧后台没有就是 null。
 * 一张表单上好几个一起问，只发一次请求。
 */
export function resolveExtension(toolId, version) {
	const key = `${toolId}:${version ?? 0}`
	if (!batch) {
		const refs = new Map()
		batch = {
			refs,
			promise: sleep(0).then(async () => {
				batch = null
				const body = await call('POST', '/resolve', { refs: [...refs.values()] })
				const items = Array.isArray(body?.data) ? body.data : []
				return { ext: body?.meta?.ext || null, byKey: new Map([...refs.keys()].map((k, i) => [k, items[i]])) }
			})
		}
	}
	batch.refs.set(key, { tool_id: toolId, version })
	return batch.promise.then(({ ext, byKey }) => ({ ext, item: byKey.get(key) || { available: false, reason: null, tool: null, definition: null } }))
}

/**
 * 运行一次，等到结果才返回。慢的（分步、隐患识别）服务端先受理再轮询，每轮询到一次回调一次进度。
 * @param alive 返回 false 就不再等（离开了页面），结果给 null
 */
export async function runExtension(toolId, body, { onProgress, alive = () => true } = {}) {
	const { data } = await call('POST', `/${toolId}/run`, body, 180000)
	if (data?.async !== true) return data
	const started = Date.now()
	let wait = POLL_FIRST
	let failures = 0
	while (alive()) {
		await sleep(wait)
		wait = Math.min(POLL_MAX, wait + 300)
		let run
		try {
			run = (await call('GET', `/runs/${data.run_id}`)).data
			failures = 0
		} catch (error) {
			// 偶尔断一下不等于运行失败，连着 5 次才放弃
			failures += 1
			if (failures >= 5 || error?.message === 'Unauthorized') throw error
			continue
		}
		onProgress?.({ steps: run.steps || [], total: run.steps_total || data.steps_total || 0 })
		if (run.status === 'succeeded' && run.result) return run.result
		if (run.status === 'failed') throw Object.assign(new Error(run.error || ''), { code: run.error_code || 'TOOL_RUN_FAILED', reason: run.reason, statusCode: 200 })
		if (Date.now() - started > POLL_LIMIT) throw Object.assign(new Error(''), { code: 'TOOL_TIMEOUT', statusCode: 200 })
	}
	return null
}

/** 用没用上、改了哪几项。只是记录，失败不打扰人 */
export const sendExtensionFeedback = (runId, body) => call('POST', `/runs/${runId}/feedback`, body).catch(() => undefined)
