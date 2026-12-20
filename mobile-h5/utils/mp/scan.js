/**
 * 扫码（二维码）的跨端封装。
 *
 *   scanQrCode()  → Promise<string>   识别出的文本；用户取消时 reject 一个 err.cancelled === true 的 Error
 *
 * - 微信小程序：uni.scanCode。
 * - H5（手机浏览器 / 微信内置浏览器）：
 *     1. 全屏取景框：getUserMedia 打开后置摄像头，逐帧识别（有原生 BarcodeDetector 用它，没有用 jsQR）；
 *     2. 取景框底部「从相册选图 / 拍照识别」：<input type=file accept=image/*>，选好的图片用 jsQR 识别；
 *     3. 浏览器不给摄像头（http 明文地址、用户拒绝授权、老系统）时直接走第 2 种。
 *   jsQR 只在 H5 用到，按需加载（单独的分块），不进小程序包。
 */

import { isSameSiteUrl } from '@/utils/core/safe-url.js'

function cancelledError() {
	const err = new Error('已取消')
	err.cancelled = true
	return err
}

export function isScanCancelled(err) {
	return !!(err && err.cancelled)
}

/**
 * 扫到的内容 → 站内页面地址（uni 路由，'/pages/...?...'）。认不出返回 ''。
 *   - 问卷短链 https://域名/s/CODE（或小程序码 scene 里的 s=CODE）→ 问卷填写页；
 *   - 本 H5 的链接 https://域名/m/?cid=…#/pages/...（PC「二维码配置」生成的入口码、分享出来的链接）→ 对应页面。
 *     只认本站（协议 + 主机 + 端口与当前页面 / 平台地址一致）的链接（XS / RS H5-P2-9）：别的域名的 `…#/pages/...` 不转站内路由。
 */
export function resolveScanTarget(text) {
	const raw = String(text || '').trim()
	if (!raw) return ''
	const survey = raw.match(/\/s\/([A-Za-z0-9]{4,12})(?:[/?#]|$)/) || raw.match(/^s=([A-Za-z0-9]{4,12})$/)
	if (survey) return `/pages/survey/fill?code=${survey[1]}`
	const hashAt = raw.indexOf('#/pages/')
	if (hashAt >= 0 && isSameSiteUrl(raw)) {
		const target = raw.slice(hashAt + 1)
		// 只要站内页面路径：/pages/xxx[?query]，不带 ..、反斜杠和协议
		if (/^\/pages\/[A-Za-z0-9_\-/]+(?:\?[^#\s]*)?$/.test(target) && !target.includes('..')) return target
	}
	return ''
}

// #ifdef MP-WEIXIN
export function scanQrCode() {
	return new Promise((resolve, reject) => {
		uni.scanCode({
			onlyFromCamera: false,
			success: (res) => resolve(String((res && res.result) || '')),
			fail: (e) => {
				const msg = String((e && e.errMsg) || '')
				reject(/cancel/i.test(msg) ? cancelledError() : new Error(msg || '扫码失败'))
			}
		})
	})
}
// #endif

// #ifdef H5
let jsQRPromise = null
function loadJsQR() {
	if (!jsQRPromise) {
		jsQRPromise = import('jsqr').then((m) => m.default || m)
	}
	return jsQRPromise
}

function decodeImageData(jsQR, imageData) {
	const hit = jsQR(imageData.data, imageData.width, imageData.height, { inversionAttempts: 'attemptBoth' })
	return hit && hit.data ? String(hit.data) : ''
}

/** 把图片缩到长边 ≤ maxSide 后识别（手机原图 4000px 级别，直接识别又慢又容易失败） */
async function decodeImageFile(file) {
	const jsQR = await loadJsQR()
	const url = URL.createObjectURL(file)
	try {
		const img = await new Promise((resolve, reject) => {
			const el = new Image()
			el.onload = () => resolve(el)
			el.onerror = () => reject(new Error('图片读取失败'))
			el.src = url
		})
		for (const maxSide of [1024, 1600, 640]) {
			const scale = Math.min(1, maxSide / Math.max(img.naturalWidth || img.width, img.naturalHeight || img.height))
			const w = Math.max(1, Math.round((img.naturalWidth || img.width) * scale))
			const h = Math.max(1, Math.round((img.naturalHeight || img.height) * scale))
			const canvas = document.createElement('canvas')
			canvas.width = w
			canvas.height = h
			const ctx = canvas.getContext('2d', { willReadFrequently: true })
			ctx.drawImage(img, 0, 0, w, h)
			const text = decodeImageData(jsQR, ctx.getImageData(0, 0, w, h))
			if (text) return text
		}
		return ''
	} finally {
		URL.revokeObjectURL(url)
	}
}

function canUseCamera() {
	return typeof window !== 'undefined'
		&& window.isSecureContext !== false
		&& !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia)
}

function pickImageFile() {
	return new Promise((resolve) => {
		const input = document.createElement('input')
		input.type = 'file'
		input.accept = 'image/*'
		input.style.cssText = 'position:fixed;left:-9999px;top:-9999px;opacity:0;'
		let settled = false
		const done = (file) => {
			if (settled) return
			settled = true
			window.removeEventListener('focus', onFocus)
			input.remove()
			resolve(file || null)
		}
		// 用户在系统选图界面点了取消：多数浏览器不发 change，回到页面时 focus 一下再看有没有文件
		const onFocus = () => setTimeout(() => done(input.files && input.files[0]), 800)
		input.addEventListener('change', () => done(input.files && input.files[0]))
		document.body.appendChild(input)
		window.addEventListener('focus', onFocus)
		input.click()
	})
}

const OVERLAY_STYLE = `
.jdy-scan{position:fixed;inset:0;z-index:10040;background:#000;display:flex;flex-direction:column;color:#fff;font-size:15px;}
.jdy-scan video{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;}
.jdy-scan__mask{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;}
.jdy-scan__box{width:64vw;height:64vw;max-width:280px;max-height:280px;border:2px solid rgba(255,255,255,.9);border-radius:12px;box-shadow:0 0 0 100vmax rgba(0,0,0,.45);}
.jdy-scan__top{position:relative;z-index:1;display:flex;align-items:center;justify-content:space-between;padding:calc(12px + env(safe-area-inset-top)) 16px 12px;}
.jdy-scan__btn{appearance:none;border:0;background:rgba(0,0,0,.35);color:#fff;font-size:15px;padding:8px 14px;border-radius:18px;}
.jdy-scan__tip{position:relative;z-index:1;margin-top:auto;text-align:center;padding:0 24px 12px;color:rgba(255,255,255,.85);font-size:13px;}
.jdy-scan__bottom{position:relative;z-index:1;display:flex;justify-content:center;padding:8px 16px calc(24px + env(safe-area-inset-bottom));}
.jdy-scan__pick{appearance:none;border:0;background:#1989fa;color:#fff;font-size:15px;padding:11px 22px;border-radius:22px;}
`

function ensureStyle() {
	if (document.getElementById('jdy-scan-style')) return
	const style = document.createElement('style')
	style.id = 'jdy-scan-style'
	style.textContent = OVERLAY_STYLE
	document.head.appendChild(style)
}

/**
 * 全屏取景框。摄像头可用时逐帧识别；不可用（http 明文地址、拒绝授权、老系统）时只留「从相册选图 / 拍照识别」按钮。
 * 选图必须在按钮的点击回调里同步触发（iOS 只认用户手势里的 input.click()），所以选图也放在这个浮层里。
 */
function openScanner() {
	return new Promise((resolve, reject) => {
		ensureStyle()
		const root = document.createElement('div')
		root.className = 'jdy-scan'
		root.innerHTML = `
			<video playsinline webkit-playsinline muted autoplay></video>
			<div class="jdy-scan__mask"><div class="jdy-scan__box"></div></div>
			<div class="jdy-scan__top"><button type="button" class="jdy-scan__btn" data-act="close">取消</button><span>扫一扫</span><span style="width:56px"></span></div>
			<div class="jdy-scan__tip">正在打开摄像头…</div>
			<div class="jdy-scan__bottom"><button type="button" class="jdy-scan__pick" data-act="pick">从相册选图 / 拍照识别</button></div>`
		document.body.appendChild(root)
		const video = root.querySelector('video')
		const tip = root.querySelector('.jdy-scan__tip')
		let stream = null
		let stopped = false
		let raf = 0
		const canvas = document.createElement('canvas')
		const ctx = canvas.getContext('2d', { willReadFrequently: true })
		let detector = null
		try {
			if (typeof window.BarcodeDetector === 'function') detector = new window.BarcodeDetector({ formats: ['qr_code'] })
		} catch (e) {
			detector = null
		}

		const stopCamera = () => {
			cancelAnimationFrame(raf)
			if (stream) stream.getTracks().forEach((t) => t.stop())
			stream = null
		}
		const cleanup = () => {
			stopped = true
			stopCamera()
			root.remove()
		}
		const finish = (text) => {
			if (stopped) return
			cleanup()
			resolve(text)
		}
		root.addEventListener('click', (e) => {
			const act = e.target && e.target.getAttribute && e.target.getAttribute('data-act')
			if (act === 'close') {
				cleanup()
				reject(cancelledError())
			} else if (act === 'pick') {
				// 同步触发选图（用户手势内）
				pickImageFile().then(async (file) => {
					if (!file || stopped) return
					tip.textContent = '识别中…'
					try {
						const text = await decodeImageFile(file)
						if (text) {
							finish(text)
						} else {
							tip.textContent = '没有识别到二维码，请换一张更清晰的图片'
						}
					} catch (err) {
						tip.textContent = (err && err.message) || '图片识别失败'
					}
				})
			}
		})

		let busy = false
		let lastAt = 0
		const tick = async (jsQR) => {
			if (stopped || !stream) return
			raf = requestAnimationFrame(() => tick(jsQR))
			const now = Date.now()
			if (busy || now - lastAt < 180 || video.readyState < 2 || !video.videoWidth) return
			lastAt = now
			busy = true
			try {
				let text = ''
				if (detector) {
					const codes = await detector.detect(video)
					text = codes && codes[0] && codes[0].rawValue ? String(codes[0].rawValue) : ''
				} else {
					const scale = Math.min(1, 720 / Math.max(video.videoWidth, video.videoHeight))
					canvas.width = Math.round(video.videoWidth * scale)
					canvas.height = Math.round(video.videoHeight * scale)
					ctx.drawImage(video, 0, 0, canvas.width, canvas.height)
					text = decodeImageData(jsQR, ctx.getImageData(0, 0, canvas.width, canvas.height))
				}
				if (text) finish(text)
			} catch (e) {
				// 单帧失败忽略，继续下一帧
			} finally {
				busy = false
			}
		}

		if (!canUseCamera()) {
			tip.textContent = '当前浏览器无法打开摄像头，请从相册选择或拍摄二维码图片'
			return
		}
		Promise.all([
			navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false }),
			detector ? Promise.resolve(null) : loadJsQR()
		])
			.then(([s, jsQR]) => {
				if (stopped) {
					s.getTracks().forEach((t) => t.stop())
					return
				}
				stream = s
				video.srcObject = s
				const p = video.play()
				if (p && p.catch) p.catch(() => undefined)
				tip.textContent = '将二维码放入框内，即可自动识别'
				tick(jsQR)
			})
			.catch(() => {
				stopCamera()
				if (!stopped) tip.textContent = '摄像头没有打开（未授权或不支持），请从相册选择或拍摄二维码图片'
			})
	})
}

export function scanQrCode() {
	// 预热识别库，选图识别时不用再等
	loadJsQR().catch(() => undefined)
	return openScanner()
}
// #endif
