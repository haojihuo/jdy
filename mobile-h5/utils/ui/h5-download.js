/**
 * H5 文件下载 / 保存（替代小程序的 uni.openDocument、uni.saveImageToPhotosAlbum）
 *
 * - 手机浏览器没有「相册」API：图片走 <a download>，同时提示「长按图片保存」；
 * - 微信 / 企业微信 / QQ 内置浏览器不支持 <a download>（点了没反应或打开空白页）：
 *   直接提示用户「右上角 … → 在浏览器打开」后再下载；
 * - url 可以是 uni.downloadFile 在 H5 返回的 blob: 地址，也可以是普通 http(s) 地址。
 */
import { safeUrl } from '@/utils/core/safe-url.js'

export function isInAppWebView() {
	if (typeof navigator === 'undefined') return false
	return /MicroMessenger|wxwork|QQ\//i.test(navigator.userAgent || '')
}

/**
 * @param {string} url  blob: / http(s) 地址
 * @param {string} filename
 * @returns {boolean} 是否触发了下载
 */
export function triggerH5Download(rawUrl, filename) {
	// 只认 blob: / http(s) / 同源相对路径（XS / RS P1-H2）
	const url = safeUrl(rawUrl, { allowBlob: true })
	if (!url || typeof document === 'undefined') return false
	if (isInAppWebView()) return false
	const a = document.createElement('a')
	a.href = url
	a.download = filename || ''
	a.rel = 'noopener noreferrer'
	a.style.display = 'none'
	document.body.appendChild(a)
	a.click()
	setTimeout(() => {
		if (a.parentNode) a.parentNode.removeChild(a)
	}, 0)
	return true
}

/** 下载失败（内置浏览器）时给的统一提示 */
export function showInAppDownloadHint(kind = '文件') {
	uni.showModal({
		title: '请在浏览器中打开',
		content: kind === '图片'
			? '当前环境不支持直接保存，请长按图片保存，或点右上角「…」选择在浏览器打开后再下载。'
			: `当前环境不支持下载${kind}，请点右上角「…」选择在浏览器打开后再下载，或到电脑端下载。`,
		showCancel: false,
		confirmText: '知道了'
	})
}
