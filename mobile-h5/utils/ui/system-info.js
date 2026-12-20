/**
 * 系统信息读取：优先使用微信新 API（getWindowInfo / getDeviceInfo / getAppBaseInfo），
 * 避免 getSystemInfoSync 的弃用警告；其它平台或旧基础库回退到 getSystemInfoSync。
 * 返回字段与 getSystemInfoSync 对齐（statusBarHeight / windowWidth / windowHeight / safeArea / safeAreaInsets / pixelRatio / platform）。
 */
let cached = null

function readLegacy() {
	try {
		return uni.getSystemInfoSync() || {}
	} catch (e) {
		return {}
	}
}

function readModern() {
	// #ifdef MP-WEIXIN
	if (typeof uni.getWindowInfo === 'function') {
		try {
			const win = uni.getWindowInfo() || {}
			const dev = typeof uni.getDeviceInfo === 'function' ? uni.getDeviceInfo() || {} : {}
			const safeArea = win.safeArea || null
			const safeAreaInsets = {
				top: safeArea ? safeArea.top : 0,
				bottom: safeArea && win.screenHeight ? Math.max(0, win.screenHeight - safeArea.bottom) : 0,
				left: safeArea ? safeArea.left : 0,
				right: safeArea && win.screenWidth ? Math.max(0, win.screenWidth - safeArea.right) : 0
			}
			return {
				statusBarHeight: win.statusBarHeight || 0,
				windowWidth: win.windowWidth || 0,
				windowHeight: win.windowHeight || 0,
				screenWidth: win.screenWidth || 0,
				screenHeight: win.screenHeight || 0,
				pixelRatio: win.pixelRatio || 1,
				safeArea,
				safeAreaInsets,
				platform: dev.platform || '',
				brand: dev.brand || '',
				model: dev.model || ''
			}
		} catch (e) {
			// fallthrough
		}
	}
	// #endif
	return null
}

/** 读取系统信息（带缓存；窗口尺寸不会随页面切换变化，缓存安全） */
export function getSystemInfo(force = false) {
	if (cached && !force) return cached
	cached = readModern() || readLegacy()
	return cached
}

export function getWindowHeight() {
	return Number(getSystemInfo().windowHeight) || 0
}

export function getWindowWidth() {
	return Number(getSystemInfo().windowWidth) || 0
}

export function getSafeAreaBottom() {
	const info = getSystemInfo()
	return Number(info.safeAreaInsets?.bottom) || 0
}
