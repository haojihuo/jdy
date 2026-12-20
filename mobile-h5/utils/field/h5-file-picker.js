/**
 * H5 选文件 / 拍照（手机浏览器）
 *
 * 为什么不用 uni.chooseImage / chooseFile：
 *  - H5 的 chooseImage 会在回调前按 count 截断，没法做「超量整批拦截」；
 *  - chooseMessageFile 只有小程序有；
 *  - 拍照要靠 <input capture>，相册/文件要靠不带 capture 的 <input>。
 *
 * 注意：
 *  - input 必须挂进 DOM 再 click，iOS Safari / 部分安卓 WebView 对游离节点的 change 事件不可靠；
 *  - 必须在用户点击的调用栈里触发（不要先弹 uni.showActionSheet 再 click，老 iOS 会丢掉用户手势）；
 *  - 拍照：accept 带 image/* 时，iOS 原生菜单自带「拍照 / 照片图库 / 选取文件」，安卓 Chrome、微信内置
 *    浏览器也会给出相机入口，所以默认不加 capture（加了就只能拍、不能选相册）。
 */

import { parseAllowedExtensions } from '@/utils/field/upload-field.js'

/** 平台单文件硬上限（网关 / oss-service 的 JDY2_UPLOAD_MAX_MB）；企业套餐的上限由服务端在开始上传时判 */
export const OSS_SERVER_MAX_MB = 1024

/** allowedTypes（".jpg,png"）→ input accept；图片字段为空时用 image/* */
export function buildInputAccept(allowedTypes, isImage = false) {
	const exts = parseAllowedExtensions(allowedTypes)
	if (!exts.length) return isImage ? 'image/*' : ''
	if (isImage) {
		// 安卓部分浏览器只认 MIME 才给出「相机」入口；扩展名照带，选错的由前端校验拦下
		return ['image/*', ...exts].join(',')
	}
	return exts.join(',')
}

/**
 * 打开系统文件选择。
 * @param {{ accept?: string, multiple?: boolean, capture?: ''|'environment'|'user' }} opts
 * @returns {Promise<Array<{file: File, name: string, size: number, type: string}>>}
 */
export function openH5FilePicker(opts = {}) {
	return new Promise((resolve) => {
		if (typeof document === 'undefined') {
			resolve([])
			return
		}
		const input = document.createElement('input')
		input.type = 'file'
		input.multiple = !!opts.multiple && !opts.capture
		if (opts.accept) input.accept = opts.accept
		if (opts.capture) input.setAttribute('capture', opts.capture)
		input.style.cssText = 'position:fixed;left:-9999px;top:0;width:1px;height:1px;opacity:0;'
		let done = false
		const cleanup = () => {
			if (input.parentNode) input.parentNode.removeChild(input)
		}
		input.addEventListener('change', () => {
			done = true
			const files = Array.from(input.files || [])
			cleanup()
			resolve(files.map((file) => ({
				file,
				name: normalizePickedName(file),
				size: file.size,
				type: file.type || ''
			})))
		})
		// 用户取消时多数浏览器不触发任何事件；窗口重新获得焦点后延时清理节点
		const onFocus = () => {
			window.removeEventListener('focus', onFocus)
			setTimeout(() => {
				if (!done) {
					cleanup()
					resolve([])
				}
			}, 1500)
		}
		window.addEventListener('focus', onFocus)
		document.body.appendChild(input)
		input.click()
	})
}

/** iOS 拍照固定叫 image.jpg；没有扩展名的补上，方便后端和扩展名校验 */
function normalizePickedName(file) {
	let name = String(file?.name || '').trim()
	const type = String(file?.type || '')
	if (!name || name === 'image.jpg' || name === 'image.jpeg') {
		const ext = type === 'image/png' ? 'png' : 'jpg'
		name = `IMG_${formatStamp(new Date())}.${ext}`
	} else if (!/\.[a-z0-9]{2,5}$/i.test(name) && type.startsWith('image/')) {
		name = `${name}.${type.split('/')[1] === 'png' ? 'png' : 'jpg'}`
	}
	return name
}

function formatStamp(d) {
	const p = (n) => String(n).padStart(2, '0')
	return `${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}_${p(d.getHours())}${p(d.getMinutes())}${p(d.getSeconds())}`
}
