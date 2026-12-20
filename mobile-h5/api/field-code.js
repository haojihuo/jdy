import { useUserStore } from '@/store/user.js'
import { redirectToLogin } from '@/router/guard.js'
import { getQrcodeApiBaseUrl } from '@/utils/core/config.js'

/** 字段码详情接口业务错误码 → 默认提示（优先使用响应 message） */
const FIELD_CODE_ERROR_HINTS = {
	MISSING_HOST_TOKEN: '登录已过期，请重新登录',
	CUBE_UNAUTHORIZED: '登录已过期，请重新登录',
	COMPANY_MISMATCH: '账号企业与二维码企业不一致',
	NO_DATA_READ_PERMISSION: '无权查看该业务数据',
	QR_NOT_FOUND: '二维码不存在',
	CUBE_RECORD_NOT_FOUND: '业务数据已删除',
	FORM_SCHEMA_MISSING: '表单结构不存在',
	NOT_FIELD_CODE: '当前二维码类型不适用',
	DISPLAY_CONFIG_EMPTY: '没有可展示的字段',
	DISPLAY_FIELD_MISSING: '配置字段不存在',
	LEGACY_FIXED_DISPLAY_FIELD: '历史固定值无法展示',
	MISSING_DISPLAY_LABEL: '自定义名称为空，无法展示',
	RECORD_NOT_BOUND: '二维码绑定信息不完整',
	ENTRY_TARGET_MISSING: '二维码绑定信息不完整',
	CONFIG_DISABLED: '配置已停用',
	CONFIG_ABNORMAL: '配置异常',
	CONFIG_NOT_FOUND: '配置不存在',
	QR_EXPIRED: '二维码已过期',
	CONFIG_EXPIRED: '二维码已过期',
	QR_INVALID: '二维码已失效',
	SOURCE_DELETED: '二维码已失效',
	CONFIG_UPDATED: '二维码已失效，请重新扫码',
	FORM_SCHEMA_INVALID: '上游数据异常，请稍后重试',
	CUBE_UPSTREAM_ERROR: '上游服务异常，请稍后重试',
	CUBE_UNAVAILABLE: '上游服务暂不可用，请稍后重试',
	CUBE_BAD_REQUEST: '查询参数异常'
}

const RETRYABLE_CODES = new Set([
	'FORM_SCHEMA_INVALID',
	'CUBE_UPSTREAM_ERROR',
	'CUBE_UNAVAILABLE',
	'FORM_SCHEMA_MISSING'
])

let handling401 = false

function createFieldCodeError(partial = {}) {
	const error = new Error(partial.message || '加载失败')
	error.statusCode = partial.statusCode
	error.code = partial.code || ''
	error.traceId = partial.traceId || ''
	error.retryable = partial.retryable === true
	return error
}

function parseErrorBody(body) {
	if (!body || typeof body !== 'object') {
		return { message: '', code: '', traceId: '' }
	}
	return {
		message: String(body.message || body.msg || '').trim(),
		code: String(body.code || '').trim(),
		traceId: String(body.traceId || body.trace_id || '').trim()
	}
}

function handleUnauthorized() {
	if (handling401) return
	handling401 = true

	const userStore = useUserStore()
	userStore.clearAuth()
	redirectToLogin()

	setTimeout(() => {
		handling401 = false
	}, 500)
}

/**
 * 解析字段码接口错误，供页面展示
 * @param {Error & { code?: string, retryable?: boolean }} error
 */
export function resolveFieldCodeErrorMessage(error) {
	const code = String(error?.code || '').trim()
	const apiMessage = String(error?.message || '').trim()
	if (apiMessage && apiMessage !== 'Unauthorized') {
		return apiMessage
	}
	if (code && FIELD_CODE_ERROR_HINTS[code]) {
		return FIELD_CODE_ERROR_HINTS[code]
	}
	if (/timeout|网络/i.test(apiMessage)) {
		return '网络异常，请检查网络后重试'
	}
	return apiMessage || '加载失败，请稍后重试'
}

export function isFieldCodeRetryableError(error) {
	if (error?.retryable) return true
	const code = String(error?.code || '').trim()
	return RETRYABLE_CODES.has(code) || (error?.statusCode || 0) >= 502
}

/**
 * GET {QRCODE_API_BASE_URL}/api/v1/scan/field-codes/{shortCode}
 * @param {string} shortCode
 */
export function fetchFieldCodeDetail(shortCode) {
	const code = String(shortCode || '').trim()
	if (!code) {
		return Promise.reject(createFieldCodeError({ message: '链接无效，缺少 shortCode' }))
	}

	const userStore = useUserStore()
	const baseUrl = getQrcodeApiBaseUrl()
	const url = `${baseUrl}/api/v1/scan/field-codes/${encodeURIComponent(code)}`

	return new Promise((resolve, reject) => {
		uni.request({
			url,
			method: 'GET',
			header: {
				'content-type': 'application/json',
				...(userStore.token ? { Authorization: `Bearer ${userStore.token}` } : {})
			},
			timeout: 15000,
			success(res) {
				const body = res.data
				const parsed = parseErrorBody(body)

				if (res.statusCode === 401 || parsed.code === 'MISSING_HOST_TOKEN' || parsed.code === 'CUBE_UNAUTHORIZED') {
					handleUnauthorized()
					reject(
						createFieldCodeError({
							statusCode: 401,
							code: parsed.code || 'CUBE_UNAUTHORIZED',
							message: parsed.message || FIELD_CODE_ERROR_HINTS.CUBE_UNAUTHORIZED
						})
					)
					return
				}

				if (res.statusCode >= 200 && res.statusCode < 300) {
					resolve(body)
					return
				}

				const businessCode = parsed.code
				reject(
					createFieldCodeError({
						statusCode: res.statusCode,
						code: businessCode,
						traceId: parsed.traceId,
						message: parsed.message || FIELD_CODE_ERROR_HINTS[businessCode] || '加载失败',
						retryable: RETRYABLE_CODES.has(businessCode) || res.statusCode >= 502
					})
				)
			},
			fail(err) {
				reject(
					createFieldCodeError({
						message: err?.errMsg || '网络异常，请检查网络后重试',
						retryable: true
					})
				)
			}
		})
	})
}
