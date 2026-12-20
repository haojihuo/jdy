import { getSystemInfo } from './system-info.js'

/** uni-app 原生导航栏内容区高度（px） */
export const NAV_BAR_HEIGHT = 44

export function getStatusBarHeight() {
	return getSystemInfo().statusBarHeight || 0
}

/** 与系统导航栏一致的内容区高度；小程序按胶囊按钮计算 */
export function getNavBarHeight() {
	const statusBarHeight = getStatusBarHeight()
	// #ifdef MP-WEIXIN
	try {
		const menuButton = uni.getMenuButtonBoundingClientRect()
		if (menuButton && menuButton.height) {
			return (menuButton.top - statusBarHeight) * 2 + menuButton.height
		}
	} catch (e) {}
	// #endif
	return NAV_BAR_HEIGHT
}

export function getNavLayout() {
	const statusBarHeight = getStatusBarHeight()
	const navBarHeight = getNavBarHeight()
	return {
		statusBarHeight,
		navBarHeight,
		totalHeight: statusBarHeight + navBarHeight
	}
}

/**
 * 页面内容区在当前可视口中的高度。
 * 用页面节点实测值，不用 100vh：100vh 不含 uni 导航栏扣减，在手机浏览器里会高于可视区域。
 * offset 仅在导航栏盖住 page body 时把内容下移到导航栏下方。
 */
export function resolveVisiblePageFrame({
	visualTop = 0,
	visualHeight = 0,
	bodyTop = null,
	bodyBottom = null,
	headBottom = null,
	navFallback = NAV_BAR_HEIGHT
} = {}) {
	const heightReady = Number(visualHeight) > 0
	const bodyReady = bodyTop != null && bodyBottom != null && Number(bodyBottom) > Number(bodyTop)
	if (!heightReady || !bodyReady) {
		const nav = Number(headBottom) > 0 ? Number(headBottom) : navFallback
		return {
			height: Math.max(0, Math.round(Number(visualHeight) - nav)),
			offset: 0
		}
	}
	const visualBottom = Number(visualTop) + Number(visualHeight)
	const head = headBottom == null ? Number(bodyTop) : Number(headBottom)
	const contentTop = Number(bodyTop) < head - 1 ? head : Number(bodyTop)
	const top = Math.max(contentTop, Number(visualTop) || 0)
	const bottom = Math.min(Number(bodyBottom), visualBottom)
	return {
		height: Math.max(0, Math.round(bottom - top)),
		offset: Math.max(0, Math.round(contentTop - Number(bodyTop)))
	}
}
