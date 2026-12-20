import { useUserStore } from '@/store/user.js'
import { redirectToLogin, isPublicPage, resolveLaunchPagePath } from '@/router/guard.js'
import { getApiBaseUrl } from '@/utils/core/config.js'

let handling401 = false

/** uni 的原始报错是「request:fail」这类英文，用户看不懂 */
export function networkErrorText(err) {
	return /timeout/i.test(String(err?.errMsg || ''))
		? '网络太慢，没有等到回应，请稍后再试'
		: '网络连接不上，请检查网络后再试'
}

function toFormBody(data) {
	if (!data || typeof data !== 'object') return data
	return Object.keys(data)
		.filter((key) => data[key] !== undefined && data[key] !== null)
		.map((key) => `${encodeURIComponent(key)}=${encodeURIComponent(data[key])}`)
		.join('&')
}

function handleUnauthorized() {
	if (handling401) return
	handling401 = true

	const userStore = useUserStore()
	const hadToken = !!userStore.token
	userStore.clearAuth()
	// 有过登录态才提示「已过期」；首次进入未登录的 401 直接去登录页，不打扰
	if (hadToken) {
		uni.showToast({ title: '登录已过期，请重新登录', icon: 'none', duration: 2000 })
	}
	// 公开页（邀请落地页 / 注册 / 问卷填写）上的 401 只清掉过期登录态，不把访客踢去登录页（E08 P0-2）
	if (!isPublicPage(resolveLaunchPagePath())) {
		redirectToLogin()
	}

	setTimeout(() => {
		handling401 = false
	}, 500)
}

function extractErrorMessage(body, statusCode) {
	if (body && typeof body === 'object') {
		if (body.errors && typeof body.errors === 'object') {
			for (const key of Object.keys(body.errors)) {
				const fieldErrors = body.errors[key]
				if (Array.isArray(fieldErrors) && fieldErrors.length > 0 && fieldErrors[0]) {
					return String(fieldErrors[0])
				}
				if (fieldErrors) {
					return String(fieldErrors)
				}
			}
		}
		if (body.message && body.message !== 'The given data was invalid.') {
			return String(body.message)
		}
		if (body.msg) {
			return String(body.msg)
		}
	}

	const fallbackMap = {
		400: '请求参数有误',
		401: '登录已过期，请重新登录',
		403: '没有访问权限',
		404: '请求的资源不存在',
		422: '请检查输入信息',
		500: '服务器错误，请稍后重试'
	}

	return fallbackMap[statusCode] || '请求失败，请稍后重试'
}

/**
 * @param {Object} options
 * @param {string} options.url
 * @param {string} [options.method]
 * @param {Object} [options.data]
 * @param {Object} [options.header]
 * @param {boolean} [options.skipAuth] 登录等接口跳过 token
 * @param {boolean} [options.raw] 返回完整响应体，不做 code 解包
 * @param {boolean} [options.ignoreUnauthorized] 第三方服务（消息中心 crontab 等）的 401 只 reject，不清本地登录态
 */
export default function request(options = {}) {
	const userStore = useUserStore()
	const header = {
		'content-type': 'application/x-www-form-urlencoded',
		// Laravel 校验失败时没有 Accept: application/json 会 302 回跳而不是返回 422 JSON，
		// uni.request 跟随跳转后变成 GET，最终表现为 404 / 405 页面
		accept: 'application/json',
		...(options.header || {})
	}

	if (!options.skipAuth && userStore.token) {
		header.Authorization = `Bearer ${userStore.token}`
	}

	const baseUrl = getApiBaseUrl()
	const url = options.url.startsWith('http') ? options.url : `${baseUrl}${options.url}`
	const method = (options.method || 'GET').toUpperCase()
	const useFormBody = header['content-type'] === 'application/x-www-form-urlencoded'
	const data = useFormBody && method !== 'GET' ? toFormBody(options.data) : options.data

	return new Promise((resolve, reject) => {
		uni.request({
			url,
			method,
			data,
			header,
			timeout: options.timeout || 15000,
			success(res) {
				if (res.statusCode === 401) {
					if (!options.ignoreUnauthorized) handleUnauthorized()
					reject(new Error('Unauthorized'))
					return
				}

				const body = res.data

				if (options.raw) {
					resolve(body)
					return
				}

				if (body && typeof body === 'object' && body.code === 401) {
					if (!options.ignoreUnauthorized) handleUnauthorized()
					reject(new Error(body.message || 'Unauthorized'))
					return
				}

				if (res.statusCode >= 200 && res.statusCode < 300) {
					if (body && typeof body === 'object' && Object.prototype.hasOwnProperty.call(body, 'code')) {
						if (Number(body.code) === 200) {
							resolve(body.data !== undefined ? body.data : body)
							return
						}
						reject(new Error(body.message || body.msg || 'Request failed'))
						return
					}
					resolve(body)
					return
				}

				// 带上业务错误码与原始响应体：ai-service 的 PlanGate（403 AI_NOT_IN_PLAN / 409 AI_QUOTA_EXCEEDED）
				// 需要按 code 区分处理，光有一句话不够
				reject(Object.assign(new Error(extractErrorMessage(body, res.statusCode)), {
					statusCode: res.statusCode,
					code: body && typeof body === 'object' && typeof body.code === 'string' ? body.code : undefined,
					body
				}))
			},
			fail(err) {
				reject(new Error(networkErrorText(err)))
			}
		})
	})
}
