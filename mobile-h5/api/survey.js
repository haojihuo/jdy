import request from '@/utils/core/request.js'
import { getApiBaseUrl } from '@/utils/core/config.js'
import { getStorage, setStorage } from '@/utils/core/storage.js'
import { useUserStore } from '@/store/user.js'

/**
 * 问卷管理（survey-service）。
 *
 * 契约与 PC 端 `vueweb/src/service/api/survey.ts`、填写端 `survey-service/h5/src/api.ts` 一致：
 *  - 管理接口经网关 `/api/v1/survey/**` 透传（登录态），响应 `{ data }` / 列表 `{ data, meta }`
 *  - 需登录填写 `/api/v1/survey/fill/{code}`；公开填写 `/api/v1/survey-public/{code}`（网关不鉴权）
 *  - 设备号 `X-Device-Id` / `device_id` 用于「每设备一次」限制
 */

const BASE = '/api/v1/survey'
const PUBLIC_BASE = '/api/v1/survey-public'
const JSON_HEADER = { 'content-type': 'application/json' }
const DEVICE_KEY = 'survey_device_id'

const unwrap = (body) => (body && typeof body === 'object' && 'data' in body ? body.data : body)

const buildQuery = (params) =>
	params
		? Object.keys(params)
			.filter((k) => params[k] !== undefined && params[k] !== null && params[k] !== '')
			.map((k) => `${encodeURIComponent(k)}=${encodeURIComponent(params[k])}`)
			.join('&')
		: ''

/** 稳定的设备号（首次生成后落本地） */
export function getDeviceId() {
	let id = getStorage(DEVICE_KEY, '')
	if (!id) {
		id = `mp-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`
		setStorage(DEVICE_KEY, id)
	}
	return id
}

function get(path, params, timeout = 20000) {
	const query = buildQuery(params)
	return request({ url: `${BASE}${path}${query ? `?${query}` : ''}`, method: 'GET', header: JSON_HEADER, timeout })
}

function post(path, data = {}, timeout = 30000) {
	return request({ url: `${BASE}${path}`, method: 'POST', data, header: JSON_HEADER, timeout }).then(unwrap)
}

// ---------- 我 ----------

/** { user_id, user_name, level, can_manage_all, public_base, max_file_mb } */
export const fetchSurveyMe = () => get('/me').then(unwrap)

// ---------- 问卷 ----------

/**
 * @param {{ status?: string, keyword?: string, scope?: 'mine'|'', page?: number, page_size?: number }} params
 * @returns {Promise<{ data: object[], meta: { total, page, page_size, last_page } }>}
 */
export const fetchSurveys = (params = {}) =>
	get('/surveys', params).then((body) => ({
		data: Array.isArray(body && body.data) ? body.data : [],
		meta: (body && body.meta) || { total: 0, page: 1, page_size: 20, last_page: 1 }
	}))

export const fetchSurvey = (id) => get(`/surveys/${id}`).then(unwrap)
/** 新建空白草稿（题目编辑在电脑端） */
export const createSurvey = (title = '未命名问卷') => post('/surveys', { title })
export const deleteSurvey = (id) => request({ url: `${BASE}/surveys/${id}`, method: 'DELETE', header: JSON_HEADER })
export const copySurvey = (id) => post(`/surveys/${id}/copy`)
/** @param {'publish'|'pause'|'resume'|'end'} action */
export const transitionSurvey = (id, action) => post(`/surveys/${id}/${action}`)

/** 二维码 PNG → 临时文件路径（带登录态下载） */
export function fetchSurveyQrcode(id, size = 480) {
	const userStore = useUserStore()
	return new Promise((resolve, reject) => {
		uni.downloadFile({
			url: `${getApiBaseUrl()}${BASE}/surveys/${id}/qrcode?size=${size}`,
			header: userStore.token ? { Authorization: `Bearer ${userStore.token}` } : {},
			success(res) {
				if (res.statusCode !== 200) {
					reject(Object.assign(new Error(`二维码获取失败（${res.statusCode}）`), { statusCode: res.statusCode }))
					return
				}
				resolve(res.tempFilePath)
			},
			fail(err) {
				reject(new Error((err && err.errMsg) || '二维码获取失败'))
			}
		})
	})
}

// ---------- 模板 ----------

export const fetchSurveyTemplates = () => get('/templates').then((b) => (Array.isArray(unwrap(b)) ? unwrap(b) : []))
export const useSurveyTemplate = (id, title) => post(`/templates/${id}/use`, title ? { title } : {})

// ---------- 统计 / 答卷 ----------

export const fetchSurveyStats = (id, fresh = false) => get(`/surveys/${id}/stats`, fresh ? { fresh: 1 } : undefined, 60000).then(unwrap)

/** @returns {Promise<{ data: object[], meta: object, questions: object[] }>} */
export const fetchSurveyResponses = (id, params = {}) =>
	get(`/surveys/${id}/responses`, params).then((body) => ({
		data: Array.isArray(body && body.data) ? body.data : [],
		meta: (body && body.meta) || {},
		questions: Array.isArray(body && body.questions) ? body.questions : []
	}))

export const fetchSurveyResponse = (id, rid) => get(`/surveys/${id}/responses/${rid}`).then(unwrap)

// ---------- 填写 ----------

const fillBase = (code, authed) => (authed ? `${BASE}/fill/${encodeURIComponent(code)}` : `${PUBLIC_BASE}/${encodeURIComponent(code)}`)

/**
 * 拉取填写端问卷：{ survey, state: { open, reason, message, requires_login, logged_in, need_login }, me, limits }
 * @param {boolean} authed  走登录态接口（企业成员）；false 走公开接口
 */
export const fetchFill = (code, authed) =>
	request({
		url: `${fillBase(code, authed)}?device_id=${encodeURIComponent(getDeviceId())}`,
		method: 'GET',
		header: { ...JSON_HEADER, 'X-Device-Id': getDeviceId() },
		skipAuth: !authed,
		ignoreUnauthorized: true,
		timeout: 20000
	}).then(unwrap)

/**
 * 提交答卷 → { id, submitted_at, ending, exam, timed_out }
 * @param {{ answers: object, others: object, duration_sec: number, started_at: string|null, timeout?: boolean }} payload
 */
export const submitFill = (code, authed, payload) =>
	request({
		url: `${fillBase(code, authed)}/responses`,
		method: 'POST',
		data: { ...payload, device_id: getDeviceId() },
		header: { ...JSON_HEADER, 'X-Device-Id': getDeviceId() },
		skipAuth: !authed,
		ignoreUnauthorized: true,
		timeout: 30000
	}).then(unwrap)

/** 上传附件 / 签名图 → { file_id, name, size, mime } */
export function uploadFillFile(code, authed, questionId, filePath, name) {
	const userStore = useUserStore()
	const header = { 'X-Device-Id': getDeviceId() }
	if (authed && userStore.token) header.Authorization = `Bearer ${userStore.token}`
	// H5：filePath 也可以直接传 File / Blob（来自 <input type=file> 或签名 canvas）
	const isBlob = typeof Blob !== 'undefined' && filePath instanceof Blob
	let fileOpt = null
	if (isBlob) {
		fileOpt = typeof File !== 'undefined' && !(filePath instanceof File)
			? new File([filePath], name || 'file', { type: filePath.type || 'application/octet-stream' })
			: filePath
	}
	return new Promise((resolve, reject) => {
		uni.uploadFile({
			url: `${getApiBaseUrl()}${fillBase(code, authed)}/files`,
			// uni-h5 的 uploadFile 要求 filePath 非空，传了 file 时只用 file，filePath 当占位
			...(fileOpt ? { file: fileOpt, filePath: (name || 'file') } : { filePath }),
			name: 'file',
			formData: { question_id: questionId, device_id: getDeviceId() },
			header,
			timeout: 120000,
			success(res) {
				let body = null
				try {
					body = typeof res.data === 'string' ? JSON.parse(res.data) : res.data
				} catch (e) {
					body = null
				}
				if (res.statusCode >= 200 && res.statusCode < 300) {
					const data = unwrap(body) || {}
					if (name && !data.name) data.name = name
					resolve(data)
					return
				}
				reject(Object.assign(new Error((body && (body.message || body.msg)) || `上传失败（${res.statusCode}）`), { statusCode: res.statusCode, body }))
			},
			fail(err) {
				reject(new Error((err && err.errMsg) || '上传失败'))
			}
		})
	})
}
