import { getApiBaseUrl } from '@/utils/core/config.js'
import { useUserStore } from '@/store/user.js'
import { redirectToLogin } from '@/router/guard.js'
import { parseAvatarUploadResult } from '@/utils/ui/avatar.js'

function parseUploadBody(raw) {
	if (!raw) return null
	if (typeof raw === 'object') return raw
	try {
		return JSON.parse(raw)
	} catch (e) {
		return null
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
		413: '图片过大',
		422: '请检查图片格式',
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

function handleUploadResponse(body, statusCode) {
	const data = unwrapUploadData(body, statusCode)
	const result = parseAvatarUploadResult(data)
	if (!result.url) {
		throw new Error(extractUploadError(body, statusCode))
	}
	return result
}

// #ifdef H5
function uploadAvatarBlob(blob) {
	const userStore = useUserStore()
	const baseUrl = getApiBaseUrl()

	return new Promise((resolve, reject) => {
		const form = new FormData()
		form.append('file', blob, 'avatar.jpg')

		const xhr = new XMLHttpRequest()
		xhr.open('POST', `${baseUrl}/api/v1/user/avatar`)
		if (userStore.token) {
			xhr.setRequestHeader('Authorization', `Bearer ${userStore.token}`)
		}
		xhr.onload = () => {
			try {
				const body = parseUploadBody(xhr.responseText)
				resolve(handleUploadResponse(body, xhr.status))
			} catch (e) {
				reject(e)
			}
		}
		xhr.onerror = () => reject(new Error('上传失败'))
		xhr.send(form)
	})
}
// #endif

function uploadAvatarPath(filePath) {
	const userStore = useUserStore()
	const baseUrl = getApiBaseUrl()

	return new Promise((resolve, reject) => {
		uni.uploadFile({
			url: `${baseUrl}/api/v1/user/avatar`,
			filePath,
			name: 'file',
			header: {
				Authorization: userStore.token ? `Bearer ${userStore.token}` : ''
			},
			success(res) {
				try {
					const body = parseUploadBody(res.data)
					resolve(handleUploadResponse(body, res.statusCode))
				} catch (e) {
					reject(e)
				}
			},
			fail(err) {
				reject(new Error(err.errMsg || '上传失败'))
			}
		})
	})
}

/**
 * 上传用户头像
 * POST /api/v1/user/avatar  multipart  field: file  filename: avatar.jpg
 * @param {Blob|string} file Blob（H5 推荐）或本地临时路径
 */
export function uploadAvatar(file) {
	// #ifdef H5
	if (typeof Blob !== 'undefined' && file instanceof Blob) {
		return uploadAvatarBlob(file)
	}
	// #endif
	return uploadAvatarPath(file)
}
