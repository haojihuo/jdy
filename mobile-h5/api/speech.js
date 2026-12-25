import request from '@/utils/core/request.js'

/**
 * 语音转文字（ai-service /speech/*，网关 /api/v1/ai-generator 透传），和电脑端 service/api/voice-input.ts 同一个接口。
 * 录音是 16 kHz、16 位、单声道的 WAV（base64），一段最长 60 秒；用量按时长记在套餐的「语音转文字」（分钟）上。
 */

const BASE = '/api/v1/ai-generator/speech'
const JSON_HEADER = { 'content-type': 'application/json' }
const STATUS_TTL = 30000

const unwrap = (body) => (body && typeof body === 'object' && 'data' in body ? body.data : body)

let statusCache = null
let statusPending = null

/** 上一次问到的状态（不发请求）；30 秒内有效，没有回 null */
export function peekSpeechStatus() {
	return statusCache && Date.now() - statusCache.at < STATUS_TTL ? statusCache.value : null
}

/** 现在能不能用、本月用了多少。一张表单上可能有十几个开了语音输入的字段，同时问只发一次 */
export function fetchSpeechStatus() {
	const cached = peekSpeechStatus()
	if (cached) return Promise.resolve(cached)
	if (!statusPending) {
		statusPending = request({ url: `${BASE}/status`, method: 'GET', header: JSON_HEADER, timeout: 15000 })
			.then((body) => {
				const value = unwrap(body)
				statusCache = { at: Date.now(), value }
				return value
			})
			.finally(() => {
				statusPending = null
			})
	}
	return statusPending
}

/** 用掉了额度 / 被拒以后，下一次重新问 */
export function forgetSpeechStatus() {
	statusCache = null
}

/**
 * 识别一段录音。
 * @param key 这一段录音的号：网络抖动重发时带同一个，服务端不会重复识别、重复计时（放在请求体里，网关不转发 Idempotency-Key 头）
 */
export function recognizeSpeech(audio, context, key) {
	return request({
		url: `${BASE}/recognize`,
		method: 'POST',
		data: { audio, key, context },
		header: JSON_HEADER,
		timeout: 45000
	}).then(unwrap)
}
