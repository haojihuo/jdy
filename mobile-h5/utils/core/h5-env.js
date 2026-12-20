/**
 * H5（手机浏览器 / 微信内置浏览器）运行环境的兼容处理，main.js 启动时调一次。小程序端是空函数。
 *
 *  1. 微信安卓：用户在微信里调大字体后网页字号跟着放大，rpx 布局会挤乱 → 固定为标准字号
 *     （本应用有自己的「大字版」开关，见「我的」）。
 *  2. iOS 微信 / Safari：输入框收起键盘后页面不回弹，底部留一块空白 → 失焦时把页面滚回去。
 *  3. --app-vh：真实可视高度的 1%（iOS 地址栏伸缩时 100vh 偏大），样式里可用 calc(var(--app-vh, 1vh) * 100)。
 *  4. 页面从 bfcache 恢复（iOS 返回手势回到本页）时，登录态可能已在别的标签页变了 → 重新加载一次。
 */

export function isWeChatBrowser() {
	return typeof navigator !== 'undefined' && /MicroMessenger/i.test(navigator.userAgent || '')
}

export function isIOS() {
	return typeof navigator !== 'undefined' && /iPhone|iPad|iPod/i.test(navigator.userAgent || '')
}

let installed = false

export function installH5Compat() {
	// #ifdef H5
	if (installed || typeof window === 'undefined' || typeof document === 'undefined') return
	installed = true

	// 1. 微信安卓字体缩放
	if (isWeChatBrowser() && !isIOS()) {
		const resetFont = () => {
			const bridge = window.WeixinJSBridge
			if (!bridge || typeof bridge.invoke !== 'function') return
			try {
				bridge.invoke('setFontSizeCallback', { fontSize: 0 })
				bridge.on('menu:setfont', () => bridge.invoke('setFontSizeCallback', { fontSize: 0 }))
			} catch (e) {
				// 老版本微信没有这个接口：忽略
			}
		}
		if (window.WeixinJSBridge) resetFont()
		else document.addEventListener('WeixinJSBridgeReady', resetFont, false)
	}

	// 2. iOS 键盘收起后页面回弹
	if (isIOS()) {
		document.addEventListener(
			'focusout',
			(e) => {
				const tag = e && e.target && e.target.tagName
				if (tag !== 'INPUT' && tag !== 'TEXTAREA') return
				setTimeout(() => {
					const active = document.activeElement
					if (active && (active.tagName === 'INPUT' || active.tagName === 'TEXTAREA')) return
					window.scrollTo(0, Math.max(0, window.scrollY || 0))
				}, 60)
			},
			true
		)
	}

	// 3. 真实可视高度
	const setVh = () => {
		const h = (window.visualViewport && window.visualViewport.height) || window.innerHeight
		document.documentElement.style.setProperty('--app-vh', `${h / 100}px`)
	}
	setVh()
	window.addEventListener('resize', setVh)
	window.addEventListener('orientationchange', () => setTimeout(setVh, 300))

	// 4. bfcache 恢复
	window.addEventListener('pageshow', (e) => {
		if (e && e.persisted) window.location.reload()
	})
	// #endif
}
