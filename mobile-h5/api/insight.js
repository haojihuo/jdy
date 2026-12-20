import request from '@/utils/core/request.js'
import { useUserStore } from '@/store/user.js'
import { getApiBaseUrl } from '@/utils/core/config.js'

/**
 * AI 问数（ai-service insight/*，经网关 /api/v1/ai-generator/insight/* 代理）。
 *
 * 契约与 PC 端 `vueweb/src/service/api/ai-insight.ts` 一致：
 *  - 响应体 `{ data }`，这里统一剥一层
 *  - 提问走 SSE（`chat/stream`）：H5 用 fetch + ReadableStream 逐块收；小程序用 `wx.request({ enableChunked: true })`；
 *    收不到块时退化为非流式 `chat`（一次返回整轮）
 *  - 报告在队列里生成：`POST reports` 201 queued，轮询 `reports/{id}` 到 done / failed
 */

const BASE = '/api/v1/ai-generator/insight'
const JSON_HEADER = { 'content-type': 'application/json' }

const unwrap = (body) => (body && typeof body === 'object' && 'data' in body ? body.data : body)

function get(path, params, timeout = 20000) {
	const query = params
		? Object.keys(params)
			.filter((k) => params[k] !== undefined && params[k] !== null && params[k] !== '')
			.map((k) => `${encodeURIComponent(k)}=${encodeURIComponent(params[k])}`)
			.join('&')
		: ''
	return request({ url: `${BASE}${path}${query ? `?${query}` : ''}`, method: 'GET', header: JSON_HEADER, timeout }).then(unwrap)
}

function post(path, data = {}, timeout = 60000) {
	return request({ url: `${BASE}${path}`, method: 'POST', data, header: JSON_HEADER, timeout }).then(unwrap)
}

function del(path) {
	return request({ url: `${BASE}${path}`, method: 'DELETE', header: JSON_HEADER, timeout: 20000 }).then(unwrap)
}

// ---------- 系统 ----------

/** 能问数的系统：只有 AI 托管（工作台发布）的系统 */
export const fetchInsightSystems = () => get('/systems')
export const fetchInsightSemantics = (systemAppId) => get(`/systems/${systemAppId}/semantics`)

// ---------- 会话 ----------

export const fetchInsightSessions = (systemAppId) => get('/sessions', systemAppId ? { system: systemAppId } : undefined)
export const createInsightSession = (systemAppId, title) =>
	post('/sessions', { system_app_id: systemAppId, title: title || undefined }, 30000)
export const fetchInsightSession = (sessionId) => get(`/sessions/${sessionId}`)
export const deleteInsightSession = (sessionId) => del(`/sessions/${sessionId}`)
export const fetchInsightTurns = (sessionId) => get(`/sessions/${sessionId}/turns`)
export const fetchInsightTurn = (sessionId, turnId) => get(`/sessions/${sessionId}/turns/${turnId}`)

/** 非流式提问：一次跑完整轮（可能要一两分钟） */
export const askInsight = (sessionId, question) => post(`/sessions/${sessionId}/chat`, { question }, 300000)

export const cancelInsightTurn = (sessionId, turnId) => post(`/sessions/${sessionId}/turns/${turnId}/cancel`, {}, 15000)

// ---------- 流式提问 ----------

/**
 * UTF-8 增量解码：块边界可能切在一个多字节字符中间，剩余字节留到下一块。
 * 小程序真机不保证有 TextDecoder，这里自己实现。
 */
function createUtf8Decoder() {
	let pending = []
	return (chunk) => {
		const bytes = pending.concat(Array.from(new Uint8Array(chunk)))
		pending = []
		let out = ''
		let i = 0
		while (i < bytes.length) {
			const b = bytes[i]
			let need = 0
			let cp = 0
			if (b < 0x80) {
				cp = b
			} else if (b >= 0xc0 && b < 0xe0) {
				need = 1
				cp = b & 0x1f
			} else if (b >= 0xe0 && b < 0xf0) {
				need = 2
				cp = b & 0x0f
			} else if (b >= 0xf0) {
				need = 3
				cp = b & 0x07
			} else {
				i += 1
				continue
			}
			if (need > 0 && i + need >= bytes.length) {
				// 多字节字符没收全，留到下一块
				pending = bytes.slice(i)
				break
			}
			for (let k = 1; k <= need; k += 1) cp = (cp << 6) | (bytes[i + k] & 0x3f)
			i += need + 1
			if (cp > 0xffff) {
				cp -= 0x10000
				out += String.fromCharCode(0xd800 + (cp >> 10), 0xdc00 + (cp & 0x3ff))
			} else {
				out += String.fromCharCode(cp)
			}
		}
		return out
	}
}

/** 把 SSE 文本流切成帧：`event: xxx\ndata: {...}\n\n` */
function createSseParser(onFrame) {
	let buffer = ''
	const handleFrame = (frame) => {
		let event = ''
		let data = ''
		frame.split('\n').forEach((line) => {
			if (line.startsWith(':')) return
			if (line.startsWith('event:')) event = line.slice(6).trim()
			else if (line.startsWith('data:')) data += line.slice(5).trim()
		})
		if (!event || !data) return
		let payload = null
		try {
			payload = JSON.parse(data)
		} catch (e) {
			return
		}
		onFrame(event, payload)
	}
	return {
		push(text) {
			buffer += text.replace(/\r\n?/g, '\n')
			const frames = buffer.split('\n\n')
			buffer = frames.pop() || ''
			frames.forEach(handleFrame)
		},
		flush() {
			if (buffer.trim()) handleFrame(buffer)
			buffer = ''
		}
	}
}

/**
 * 流式提问。
 *
 * handlers: onTurn({turn_id}) / onIntent / onThinking(delta) / onStep(step) / onAnswer(delta) / onAnswerReset /
 *           onEvidence(steps) / onFollowUps(items) / onDone(turn) / onCancelled(turn) / onError(message)
 *
 * @returns {{ promise: Promise<boolean>, abort: Function }}
 *   promise resolve true = 收到过块（真正流式），false = 没收到任何块（代理把流攒住了 / 基础库不支持），
 *   这时调用方应退化到 askInsight；reject = HTTP 错误（错误对象带 statusCode / code）。
 */
export function streamInsight(sessionId, question, handlers = {}) {
	const userStore = useUserStore()
	const header = { ...JSON_HEADER, accept: 'text/event-stream' }
	if (userStore.token) header.Authorization = `Bearer ${userStore.token}`

	const decode = createUtf8Decoder()
	let gotChunk = false
	let finished = false
	let task = null

	const parser = createSseParser((event, payload) => {
		if (handlers.onEvent) handlers.onEvent(event)
		switch (event) {
			case 'turn':
				if (handlers.onTurn) handlers.onTurn(payload)
				break
			case 'intent':
				if (handlers.onIntent) handlers.onIntent(payload)
				break
			case 'thinking':
				if (handlers.onThinking) handlers.onThinking(String((payload && payload.delta) || ''))
				break
			case 'step':
				if (handlers.onStep) handlers.onStep(payload)
				break
			case 'answer':
				if (handlers.onAnswer) handlers.onAnswer(String((payload && payload.delta) || ''))
				break
			case 'answer_reset':
				if (handlers.onAnswerReset) handlers.onAnswerReset()
				break
			case 'evidence':
				if (handlers.onEvidence) handlers.onEvidence((payload && payload.steps) || [])
				break
			case 'follow_ups':
				if (handlers.onFollowUps) handlers.onFollowUps((payload && payload.items) || [])
				break
			case 'done':
				finished = true
				if (handlers.onDone) handlers.onDone(payload && payload.turn)
				break
			case 'cancelled':
				finished = true
				if (handlers.onCancelled) handlers.onCancelled(payload && payload.turn)
				break
			case 'error':
				finished = true
				if (handlers.onError) handlers.onError(String((payload && payload.message) || '查询失败'))
				break
			default:
				break
		}
	})

	// #ifdef H5
	// 手机浏览器：fetch + ReadableStream 逐块读（uni.request 在 H5 是 XHR，没有 onChunkReceived，
	// 只能等整个响应结束）。不支持 body 流的老浏览器退回 res.text() 一次性解析。
	if (typeof fetch === 'function' && typeof AbortController !== 'undefined') {
		const controller = new AbortController()
		const h5Promise = (async () => {
			let res
			try {
				res = await fetch(`${getApiBaseUrl()}${BASE}/sessions/${sessionId}/chat/stream`, {
					method: 'POST',
					headers: header,
					body: JSON.stringify({ question }),
					signal: controller.signal,
					cache: 'no-store'
				})
			} catch (e) {
				if (e && e.name === 'AbortError') return gotChunk
				throw new Error('网络请求失败')
			}
			if (res.status >= 400) {
				let body = null
				try {
					body = await res.json()
				} catch (e) {
					body = null
				}
				const message = (body && (body.message || body.msg)) || `请求失败（${res.status}）`
				throw Object.assign(new Error(message), {
					statusCode: res.status,
					code: body && typeof body.code === 'string' ? body.code : undefined,
					body
				})
			}
			const textDecoder = typeof TextDecoder !== 'undefined' ? new TextDecoder('utf-8') : null
			if (res.body && typeof res.body.getReader === 'function') {
				const reader = res.body.getReader()
				try {
					for (;;) {
						const { value, done } = await reader.read()
						if (done) break
						if (!value || !value.byteLength) continue
						gotChunk = true
						parser.push(textDecoder ? textDecoder.decode(value, { stream: true }) : decode(value.buffer.slice(value.byteOffset, value.byteOffset + value.byteLength)))
					}
				} catch (e) {
					if (e && e.name === 'AbortError') return gotChunk
					if (!gotChunk) throw new Error('网络请求失败')
				}
				if (textDecoder) parser.push(textDecoder.decode())
				parser.flush()
				return gotChunk || finished
			}
			const text = await res.text()
			if (text.includes('event:')) {
				parser.push(text)
				parser.flush()
				return finished
			}
			return false
		})()
		return {
			promise: h5Promise,
			abort() {
				controller.abort()
			}
		}
	}
	// #endif

	const promise = new Promise((resolve, reject) => {
		task = uni.request({
			url: `${getApiBaseUrl()}${BASE}/sessions/${sessionId}/chat/stream`,
			method: 'POST',
			data: { question },
			header,
			timeout: 300000,
			enableChunked: true,
			responseType: 'arraybuffer',
			success(res) {
				if (res.statusCode >= 400) {
					let body = res.data
					if (body instanceof ArrayBuffer) {
						try {
							body = JSON.parse(decode(body))
						} catch (e) {
							body = null
						}
					}
					const message = (body && (body.message || body.msg)) || `请求失败（${res.statusCode}）`
					reject(Object.assign(new Error(message), {
						statusCode: res.statusCode,
						code: body && typeof body.code === 'string' ? body.code : undefined,
						body
					}))
					return
				}
				// 没有逐块回调的环境：整个响应体一次到齐，这里按 SSE 文本补解析一遍
				if (!gotChunk && res.data) {
					const text = res.data instanceof ArrayBuffer ? decode(res.data) : String(res.data)
					if (text.includes('event:')) {
						parser.push(text)
						parser.flush()
						resolve(finished)
						return
					}
					resolve(false)
					return
				}
				parser.flush()
				resolve(true)
			},
			fail(err) {
				if (err && /abort/i.test(String(err.errMsg || ''))) {
					resolve(gotChunk)
					return
				}
				reject(new Error((err && err.errMsg) || '网络请求失败'))
			}
		})

		if (task && typeof task.onChunkReceived === 'function') {
			task.onChunkReceived((res) => {
				gotChunk = true
				const buf = res && (res.data || res)
				if (!(buf instanceof ArrayBuffer)) return
				parser.push(decode(buf))
			})
		}
	})

	return {
		promise,
		abort() {
			if (task && typeof task.abort === 'function') task.abort()
		}
	}
}

// ---------- 报告 ----------

export const fetchInsightReports = (systemAppId) => get('/reports', systemAppId ? { system: systemAppId } : undefined)
export const fetchInsightReport = (reportId) => get(`/reports/${reportId}`)
export const deleteInsightReport = (reportId) => del(`/reports/${reportId}`)

/** 201 + queued；之后轮询 fetchInsightReport */
export const createInsightReport = (input) =>
	post(
		'/reports',
		{
			system_app_id: input.system_app_id,
			prompt: input.prompt,
			title: input.title || undefined,
			session_id: input.session_id || undefined
		},
		30000
	)

export const regenerateInsightReport = (reportId, prompt) => post(`/reports/${reportId}/regenerate`, prompt ? { prompt } : {}, 30000)

/**
 * 下载报告 Word 到本地临时文件（带 Authorization），返回 { tempFilePath, filename }。
 * 传 downloader 时服务端按下载人重新渲染封皮，要等几秒。
 */
export function downloadInsightReportDocx(report, downloader) {
	const userStore = useUserStore()
	const header = {}
	if (userStore.token) header.Authorization = `Bearer ${userStore.token}`
	const params = ['format=docx']
	if (downloader) params.push(`downloader=${encodeURIComponent(downloader)}`)
	return new Promise((resolve, reject) => {
		uni.downloadFile({
			url: `${getApiBaseUrl()}${BASE}/reports/${report.id}/export?${params.join('&')}`,
			header,
			timeout: 120000,
			success(res) {
				if (res.statusCode !== 200) {
					reject(Object.assign(new Error(res.statusCode === 409 ? '报告还没有生成完成' : `下载失败（${res.statusCode}）`), { statusCode: res.statusCode }))
					return
				}
				resolve({ tempFilePath: res.tempFilePath, filename: `${report.title || 'report'}.docx` })
			},
			fail(err) {
				reject(new Error((err && err.errMsg) || '下载失败'))
			}
		})
	})
}
