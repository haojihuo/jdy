import { getOssFile } from '@/api/oss.js'

export const DEFAULT_AVATAR = '/static/images/default-avatar.svg'
export const AVATAR_OUTPUT_SIZE = 256
export const AVATAR_MAX_BYTES = 500 * 1024

function clamp(value, min, max) {
	return Math.min(max, Math.max(min, value))
}

/** 选择头像原图（jpg/png） */
export function chooseAvatarImage() {
	return new Promise((resolve, reject) => {
		uni.chooseImage({
			count: 1,
			sizeType: ['original'],
			sourceType: ['album', 'camera'],
			extension: ['jpg', 'jpeg', 'png'],
			success(res) {
				const path = res.tempFilePaths?.[0]
				if (!path) {
					reject(new Error('未选择图片'))
					return
				}
				resolve(path)
			},
			fail(err) {
				const msg = String(err?.errMsg || '')
				if (msg.includes('cancel')) {
					reject(new Error('cancel'))
					return
				}
				reject(new Error(msg || '选择图片失败'))
			}
		})
	})
}

/** 读取图片宽高 */
export function getAvatarImageInfo(src) {
	return new Promise((resolve, reject) => {
		uni.getImageInfo({
			src,
			success(info) {
				resolve({
					width: info.width,
					height: info.height
				})
			},
			fail(err) {
				reject(new Error(err?.errMsg || '读取图片失败'))
			}
		})
	})
}

/** 初始化裁剪：图片相对 viewport 的缩放与偏移 */
export function getInitialCropTransform(imgW, imgH, frameSize, cropLeft, cropTop) {
	const scale = Math.max(frameSize / imgW, frameSize / imgH)
	const displayW = imgW * scale
	const displayH = imgH * scale
	return {
		scale,
		offsetX: cropLeft + (frameSize - displayW) / 2,
		offsetY: cropTop + (frameSize - displayH) / 2
	}
}

/** 限制拖拽范围，保证裁剪区域始终被图片覆盖 */
export function clampCropTransform(imgW, imgH, scale, offsetX, offsetY, frameSize, cropLeft, cropTop) {
	const displayW = imgW * scale
	const displayH = imgH * scale
	return {
		scale,
		offsetX: clamp(offsetX, cropLeft + frameSize - displayW, cropLeft),
		offsetY: clamp(offsetY, cropTop + frameSize - displayH, cropTop)
	}
}

function loadHtmlImage(src) {
	return new Promise((resolve, reject) => {
		const img = new Image()
		img.onload = () => resolve(img)
		img.onerror = () => reject(new Error('图片加载失败'))
		img.src = src
	})
}

function canvasToJpegBlob(canvas, quality) {
	return new Promise((resolve, reject) => {
		canvas.toBlob((blob) => {
			if (!blob) {
				reject(new Error('图片处理失败'))
				return
			}
			resolve(blob)
		}, 'image/jpeg', quality)
	})
}

async function compressCanvasToJpegBlob(canvas, maxBytes) {
	let quality = 0.92
	let blob = await canvasToJpegBlob(canvas, quality)
	while (blob.size > maxBytes && quality > 0.5) {
		quality = Math.max(0.5, quality - 0.08)
		blob = await canvasToJpegBlob(canvas, quality)
	}
	if (blob.size > maxBytes) {
		throw new Error('图片过大，请换一张')
	}
	return blob
}

/**
 * 按裁剪参数输出 256×256 JPEG Blob（≤500KB）
 */
export async function buildAvatarBlobFromCrop(src, {
	imgW,
	imgH,
	scale,
	offsetX,
	offsetY,
	frameSize,
	cropLeft = 0,
	cropTop = 0,
	rotate = 0,
	viewportW = 0,
	viewportH = 0
}) {
	// #ifdef H5
	const image = await loadHtmlImage(src)
	const displayW = imgW * scale
	const displayH = imgH * scale
	const imgCx = offsetX + displayW / 2
	const imgCy = offsetY + displayH / 2
	const vpW = viewportW || cropLeft * 2 + frameSize
	const vpH = viewportH || cropTop * 2 + frameSize

	const viewportCanvas = document.createElement('canvas')
	viewportCanvas.width = vpW
	viewportCanvas.height = vpH
	const vCtx = viewportCanvas.getContext('2d')
	if (!vCtx) {
		throw new Error('当前环境不支持裁剪')
	}

	vCtx.translate(imgCx, imgCy)
	vCtx.rotate((rotate * Math.PI) / 180)
	vCtx.drawImage(image, -displayW / 2, -displayH / 2, displayW, displayH)

	const canvas = document.createElement('canvas')
	canvas.width = AVATAR_OUTPUT_SIZE
	canvas.height = AVATAR_OUTPUT_SIZE
	const ctx = canvas.getContext('2d')
	if (!ctx) {
		throw new Error('当前环境不支持裁剪')
	}

	ctx.drawImage(
		viewportCanvas,
		cropLeft,
		cropTop,
		frameSize,
		frameSize,
		0,
		0,
		AVATAR_OUTPUT_SIZE,
		AVATAR_OUTPUT_SIZE
	)
	return compressCanvasToJpegBlob(canvas, AVATAR_MAX_BYTES)
	// #endif

	// #ifndef H5
	throw new Error('当前环境不支持裁剪')
	// #endif
}

/**
 * 通过 avatar_file_id 拉取 OSS 头像 URL；无 ID 或失败则返回默认头像
 */
export async function resolveUserAvatarUrl(info = {}) {
	const fileId = info.avatar_file_id
	if (fileId === undefined || fileId === null || fileId === '') {
		return DEFAULT_AVATAR
	}

	try {
		const file = await getOssFile(fileId)
		const url = String(file?.access_url || '').trim()
		return url || DEFAULT_AVATAR
	} catch (e) {
		return DEFAULT_AVATAR
	}
}

/** restoreSession 中预拉取头像 */
export async function prefetchUserAvatar(info = {}) {
	return resolveUserAvatarUrl(info)
}

/** 读取已缓存头像，无缓存则返回默认头像 */
export function getCachedAvatarUrl(avatarUrl = '') {
	const text = String(avatarUrl || '').trim()
	return text || DEFAULT_AVATAR
}

/** 为远程头像 URL 追加缓存破坏参数，避免上传后仍显示旧图 */
export function appendAvatarUrlCacheBuster(url, ts = Date.now()) {
	const text = String(url || '').trim()
	if (!text || text.startsWith('/static/') || text.startsWith('blob:')) {
		return text
	}
	const sep = text.includes('?') ? '&' : '?'
	return `${text}${sep}_t=${ts}`
}

/** 解析上传头像接口返回的 url / file_id */
export function parseAvatarUploadResult(data) {
	if (typeof data === 'string') {
		const url = data.trim()
		return { url, fileId: null }
	}
	if (!data || typeof data !== 'object') {
		return { url: '', fileId: null }
	}
	const nested = data.data && typeof data.data === 'object' ? data.data : data
	const url = String(
		nested.url
		|| nested.access_url
		|| data.url
		|| data.access_url
		|| ''
	).trim()
	const fileId = nested.id
		?? nested.file_id
		?? nested.avatar_file_id
		?? data.id
		?? data.file_id
		?? data.avatar_file_id
		?? null
	return { url, fileId }
}
