import request, { networkErrorText } from '@/utils/core/request.js'
import { useUserStore } from '@/store/user.js'
import { redirectToLogin } from '@/router/guard.js'
import { getApiBaseUrl } from '@/utils/core/config.js'
import { parseAvatarUploadResult } from '@/utils/ui/avatar.js'
// #ifdef H5
import { CHUNK_THRESHOLD, uploadBlobInChunks } from '@/utils/core/chunk-upload.js'
// #endif

const RUNTIME_UPLOAD_BIZ_DOMAIN = 'cube-form'

/**
 * 获取 OSS 文件详情（含 access_url）
 * GET /api/v1/oss/files/{id}
 */
export function getOssFile(fileId) {
	return request({
		url: `/api/v1/oss/files/${fileId}`,
		method: 'GET',
		header: buildOssHeaders()
	})
}

function resolveCompanyId() {
	const userStore = useUserStore()
	const fromStore = userStore.companyId
	if (fromStore !== undefined && fromStore !== null && String(fromStore) !== '') {
		const parsed = Number(fromStore)
		if (Number.isInteger(parsed) && parsed > 0) return parsed
		return fromStore
	}
	const info = userStore.userInfo || {}
	const fromInfo = info.company_id ?? info.companyId
	if (fromInfo !== undefined && fromInfo !== null && String(fromInfo) !== '') {
		return fromInfo
	}
	return 1
}

function resolveOperatorId() {
	const info = useUserStore().userInfo || {}
	return info.user_id || info.userId || info.id || ''
}

function buildOssHeaders() {
	const userStore = useUserStore()
	const headers = {
		Accept: 'application/json'
	}
	if (userStore.token) {
		headers.Authorization = `Bearer ${userStore.token}`
	}
	const companyId = resolveCompanyId()
	if (companyId !== undefined && companyId !== null && String(companyId) !== '') {
		headers['X-Company-Id'] = String(companyId)
	}
	const operatorId = resolveOperatorId()
	if (operatorId) {
		headers['X-Operator-Id'] = String(operatorId)
	}
	return headers
}

function normalizeUploadOptions(optionsOrFileName = {}) {
	if (typeof optionsOrFileName === 'string') {
		return { fileName: optionsOrFileName }
	}
	return optionsOrFileName || {}
}

function parseUploadBody(raw) {
	if (!raw) return null
	if (typeof raw === 'object') return raw
	try {
		return JSON.parse(raw)
	} catch (e) {
		return raw
	}
}

function extractUploadError(body, statusCode) {
	if (body && typeof body === 'object') {
		if (body.message) return String(body.message)
		if (body.msg) return String(body.msg)
	}
	const fallback = {
		401: '登录已过期，请重新登录',
		403: '没有访问权限',
		413: '文件过大',
		422: '请检查文件格式',
		500: '服务器错误，请稍后重试'
	}
	return fallback[statusCode] || '上传失败，请稍后重试'
}

function unwrapUploadData(body, statusCode) {
	if (statusCode === 401) {
		const userStore = useUserStore()
		userStore.clearAuth()
		redirectToLogin()
		throw new Error('登录已过期，请重新登录')
	}

	if (statusCode >= 200 && statusCode < 300) {
		if (body && typeof body === 'object' && Object.prototype.hasOwnProperty.call(body, 'code')) {
			const code = Number(body.code)
			if (code === 200 || code === 0) {
				let data = body.data !== undefined ? body.data : body
				if (data && typeof data === 'object' && data.data && typeof data.data === 'object') {
					data = data.data
				}
				return data
			}
			throw new Error(extractUploadError(body, statusCode))
		}
		return body
	}

	throw new Error(extractUploadError(body, statusCode))
}

async function finalizeUploadResult(data) {
	const parsed = parseAvatarUploadResult(data)
	let id = parsed.fileId
	let url = parsed.url

	if (id != null && id !== '' && !url) {
		const detail = await getOssFile(id)
		url = String(detail?.access_url || detail?.url || '').trim()
	}

	if ((id == null || id === '') && !url) {
		throw new Error('上传失败')
	}

	return { id, url }
}

async function handleOssUploadResponse(body, statusCode) {
	const data = unwrapUploadData(body, statusCode)
	return finalizeUploadResult(data)
}

function isBlobLike(value) {
	if (!value || typeof value !== 'object') return false
	if (typeof Blob !== 'undefined' && value instanceof Blob) return true
	if (typeof File !== 'undefined' && value instanceof File) return true
	return typeof value.size === 'number' && typeof value.slice === 'function'
}

function appendOssFormData(form, blob, fileName, options = {}) {
	form.append('enterprise_id', String(resolveCompanyId()))
	form.append('biz_domain', options.bizDomain || RUNTIME_UPLOAD_BIZ_DOMAIN)
	form.append('file', blob, fileName || 'file')
	const visibility = options.visibility || 'private'
	if (visibility) {
		form.append('visibility', visibility)
	}
	if (options.bizId) {
		form.append('biz_id', String(options.bizId))
	}
	const operatorId = resolveOperatorId()
	if (operatorId) {
		form.append('operator_id', String(operatorId))
	}
}

// #ifdef H5
async function readBlobFromPath(path) {
	const res = await fetch(path)
	if (!res.ok) {
		throw new Error('读取文件失败')
	}
	return res.blob()
}

function uploadOssBlob(blob, fileName, options) {
	const baseUrl = getApiBaseUrl()
	// 正式站前面的 CDN / 防火墙会拦十几 MB 以上的请求：大文件切片传
	if (blob.size > CHUNK_THRESHOLD) {
		return uploadBlobInChunks(blob, {
			root: `${baseUrl}/api/v1/oss/uploads`,
			headers: buildOssHeaders,
			fields: {
				filename: fileName || 'file',
				biz_domain: options.bizDomain || RUNTIME_UPLOAD_BIZ_DOMAIN,
				visibility: options.visibility || 'private',
				...(options.bizId ? { biz_id: String(options.bizId) } : {})
			},
			onProgress: options.onProgress
		}).then((res) => handleOssUploadResponse(parseUploadBody(res.body), res.status))
	}
	const headers = buildOssHeaders()

	return new Promise((resolve, reject) => {
		const form = new FormData()
		appendOssFormData(form, blob, fileName, options)

		const xhr = new XMLHttpRequest()
		xhr.open('POST', `${baseUrl}/api/v1/oss/files`)
		Object.keys(headers).forEach((key) => {
			xhr.setRequestHeader(key, headers[key])
		})
		xhr.onload = () => {
			handleOssUploadResponse(parseUploadBody(xhr.responseText), xhr.status)
				.then(resolve)
				.catch(reject)
		}
		xhr.onerror = () => reject(new Error('上传失败'))
		xhr.send(form)
	})
}

async function uploadOssOnH5(file, fileName, options) {
	if (isBlobLike(file)) {
		return uploadOssBlob(file, fileName, options)
	}
	if (typeof file === 'string' && file) {
		const blob = await readBlobFromPath(file)
		return uploadOssBlob(blob, fileName, options)
	}
	throw new Error('无效的上传文件')
}
// #endif

function buildNativeFormData(options = {}) {
	const fields = {
		enterprise_id: String(resolveCompanyId()),
		biz_domain: options.bizDomain || RUNTIME_UPLOAD_BIZ_DOMAIN,
		visibility: options.visibility || 'private'
	}
	if (options.bizId) {
		fields.biz_id = String(options.bizId)
	}
	const operatorId = resolveOperatorId()
	if (operatorId) {
		fields.operator_id = String(operatorId)
	}
	return fields
}

function uploadOssPath(filePath, options) {
	const baseUrl = getApiBaseUrl()

	return new Promise((resolve, reject) => {
		uni.uploadFile({
			url: `${baseUrl}/api/v1/oss/files`,
			filePath,
			name: 'file',
			header: buildOssHeaders(),
			formData: buildNativeFormData(options),
			success(res) {
				handleOssUploadResponse(parseUploadBody(res.data), res.statusCode)
					.then(resolve)
					.catch(reject)
			},
			fail(err) {
				reject(new Error(networkErrorText(err)))
			}
		})
	})
}

/**
 * 上传 OSS 文件（对齐 PC service/api/oss.ts）
 * POST /api/v1/oss/files
 * multipart: enterprise_id, biz_domain, file, visibility, biz_id?, operator_id?
 * @param {Blob|File|string} file Blob/File（H5）或本地临时路径
 * @param {string|Object} [optionsOrFileName] 文件名或 { fileName, bizDomain, bizId, visibility, onProgress }（onProgress 只有 H5 的大文件会回调 0-100）
 * @returns {Promise<{ id: number|string, url: string }>}
 */
export async function uploadOssFile(file, optionsOrFileName = {}) {
	const options = normalizeUploadOptions(optionsOrFileName)
	const fileName = options.fileName || 'file'

	// #ifdef H5
	return uploadOssOnH5(file, fileName, options)
	// #endif

	// #ifndef H5
	if (typeof file !== 'string' || !file) {
		throw new Error('无效的上传文件')
	}
	return uploadOssPath(file, options)
	// #endif
}
