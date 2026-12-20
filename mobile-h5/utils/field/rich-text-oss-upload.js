import { uploadOssFile } from '@/api/oss.js'
import { validateUploadFileBeforeAdd } from './upload-field.js'

const RICH_TEXT_UPLOAD_MAX_MB = 20
const RICH_TEXT_IMAGE_TYPES = '.jpg,.jpeg,.png,.gif,.webp'
const RICH_TEXT_VIDEO_TYPES = '.mp4,.mov,.webm,.avi,.mkv'

export function createRichTextOssUploadHandlers(resolveBizId) {
	function ensureAllowed(file, allowedTypes, unit) {
		const fileName = file?.name || 'file'
		const check = validateUploadFileBeforeAdd({
			fileName,
			fileSize: file?.size || 0,
			currentCount: 0,
			maxCount: 1,
			maxSizeMB: RICH_TEXT_UPLOAD_MAX_MB,
			allowedTypes,
			unit
		})
		if (!check.allowed) {
			uni.showToast({ title: check.message, icon: 'none' })
			return false
		}
		return true
	}

	async function uploadAndResolveUrl(file, tag) {
		const uploaded = await uploadOssFile(file, {
			fileName: file.name,
			bizId: resolveBizId(tag)
		})
		return uploaded.url
	}

	const imageUploadHandler = async (file, insertFn) => {
		if (!ensureAllowed(file, RICH_TEXT_IMAGE_TYPES, '张')) return
		try {
			uni.showLoading({ title: '上传中', mask: true })
			const url = await uploadAndResolveUrl(file, 'richtext-image')
			insertFn(url, file.name, url)
		} catch (e) {
			uni.showToast({ title: e?.message || `「${file.name}」上传失败`, icon: 'none' })
		} finally {
			uni.hideLoading()
		}
	}

	const videoUploadHandler = async (file, insertFn) => {
		if (!ensureAllowed(file, RICH_TEXT_VIDEO_TYPES, '个')) return
		try {
			uni.showLoading({ title: '上传中', mask: true })
			const url = await uploadAndResolveUrl(file, 'richtext-video')
			insertFn(url)
		} catch (e) {
			uni.showToast({ title: e?.message || `「${file.name}」上传失败`, icon: 'none' })
		} finally {
			uni.hideLoading()
		}
	}

	return { imageUploadHandler, videoUploadHandler }
}
