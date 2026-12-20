import { reactive, createApp } from 'vue'
import ImagePreviewGlobal from '@/components/image-preview/ImagePreviewGlobal.vue'

export const imagePreviewState = reactive({
	visible: false,
	current: '',
	urls: [],
	currentIndex: 0
})

let h5PreviewApp = null

const isDataImageUrl = (url) => String(url || '').startsWith('data:image')

export function ensureH5PreviewMounted() {
	// #ifdef H5
	if (typeof document === 'undefined') return false
	if (h5PreviewApp) return true

	let root = document.getElementById('global-image-preview-root')
	if (!root) {
		root = document.createElement('div')
		root.id = 'global-image-preview-root'
		document.body.appendChild(root)
	}
	h5PreviewApp = createApp(ImagePreviewGlobal)
	h5PreviewApp.mount(root)
	return true
	// #endif
	return false
}

export function openImagePreview(current, urls) {
	if (!current) return
	const list = (urls && urls.length ? urls : [current]).filter(Boolean)
	if (!list.length) return
	const index = Math.max(0, list.indexOf(current))

	// #ifdef H5
	// H5 上 uni.previewImage 不支持 base64，签字图走自定义预览
	if (isDataImageUrl(current) || list.some(isDataImageUrl)) {
		showCustomPreview(list, current, index)
		return
	}
	showCustomPreview(list, current, index)
	return
	// #endif

	uni.previewImage({
		current,
		urls: list
	})
}

function showCustomPreview(list, current, index) {
	// #ifdef H5
	if (!ensureH5PreviewMounted()) return
	imagePreviewState.urls = list
	imagePreviewState.current = current
	imagePreviewState.currentIndex = index
	imagePreviewState.visible = true
	// #endif
}

const IMAGE_EXT_REG = /\.(jpg|jpeg|png|gif|webp|bmp|svg)(\?.*)?$/i

export function isImageFile(file) {
	if (!file) return false
	if (file.isImage === true) return true

	const url = String(file.url || file.src || '').trim()
	const name = String(file.name || '').trim()
	const mime = String(file.type || file.mimeType || '').toLowerCase()

	if (mime.startsWith('image/')) return true
	if (url && IMAGE_EXT_REG.test(url)) return true
	if (name && IMAGE_EXT_REG.test(name)) return true
	return false
}

export function getFileUrl(file) {
	return file?.url || file?.src || ''
}

export function closeImagePreview() {
	imagePreviewState.visible = false
}

export function getFileImageUrls(files = []) {
	return files.filter(isImageFile).map(getFileUrl).filter(Boolean)
}

export function previewSignature(url, urls) {
	if (!url) return
	openImagePreview(url, urls && urls.length ? urls : [url])
}
