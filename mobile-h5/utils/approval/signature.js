import { getOssFile, uploadOssFile } from '@/api/oss.js'

const APPROVAL_SIGNATURE_BIZ = 'approval-signature'
const accessUrlCache = new Map()

export function dataUrlToBlob(dataUrl) {
	const match = String(dataUrl || '').match(/^data:([^;]+);base64,(.+)$/)
	if (!match) {
		throw new Error('无效的签名数据')
	}
	const mime = match[1]
	const binary = atob(match[2])
	const bytes = new Uint8Array(binary.length)
	for (let i = 0; i < binary.length; i += 1) {
		bytes[i] = binary.charCodeAt(i)
	}
	return new Blob([bytes], { type: mime })
}

/**
 * 手写签名导出 PNG → 上传 OSS，返回 file.id
 * @param {string} dataUrl canvas 导出的 base64 PNG
 * @param {string|number} instanceId 审批实例 id（bizId）
 */
export async function uploadApprovalSignature(dataUrl, instanceId) {
	if (!dataUrl) {
		throw new Error('请先手写签名')
	}

	const options = {
		fileName: 'approval-signature.png',
		bizDomain: APPROVAL_SIGNATURE_BIZ,
		visibility: 'private',
		bizId: instanceId
	}

	// #ifdef H5
	const blob = dataUrlToBlob(dataUrl)
	const result = await uploadOssFile(blob, options)
	return result.id
	// #endif

	// #ifndef H5
	// 小程序/App：可能是临时路径或 base64
	const raw = String(dataUrl)
	if (!raw.startsWith('data:')) {
		const result = await uploadOssFile(raw, options)
		return result.id
	}
	const base64 = raw.replace(/^data:image\/\w+;base64,/, '')
	const userPath = typeof uni !== 'undefined' && uni.env?.USER_DATA_PATH
		? uni.env.USER_DATA_PATH
		: ''
	const tempPath = userPath
		? `${userPath}/approval-signature-${Date.now()}.png`
		: `_doc/approval-signature-${Date.now()}.png`
	await new Promise((resolve, reject) => {
		uni.getFileSystemManager().writeFile({
			filePath: tempPath,
			data: base64,
			encoding: 'base64',
			success: resolve,
			fail: reject
		})
	})
	const result = await uploadOssFile(tempPath, options)
	return result.id
	// #endif
}

/**
 * 获取 OSS 文件临时访问 URL（带内存缓存）
 */
export async function fetchOssFileAccessUrl(fileId) {
	const id = String(fileId ?? '').trim()
	if (!id) return ''

	if (accessUrlCache.has(id)) {
		return accessUrlCache.get(id)
	}

	const detail = await getOssFile(id)
	const url = String(detail?.access_url || detail?.url || '').trim()
	if (url) {
		accessUrlCache.set(id, url)
	}
	return url
}

/** 校验签名是否满足必填要求 */
export function validateSignatureRequired(config, hasSignature) {
	if (config?.enabled && config?.required && !hasSignature) {
		return '请先手写签名'
	}
	return ''
}
