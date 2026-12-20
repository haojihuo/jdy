import { reactive, createApp } from 'vue'
import AppLoadingOverlay from '@/components/app-loading/AppLoadingOverlay.vue'

export const appLoadingState = reactive({
	visible: false,
	title: '加载中...',
	subtitle: '精彩即将呈现，请稍候'
})

let loadingApp = null
let loadingCount = 0

export function ensureAppLoadingMounted() {
	// #ifdef H5
	if (typeof document === 'undefined') return false
	if (loadingApp) return true

	let root = document.getElementById('global-app-loading-root')
	if (!root) {
		root = document.createElement('div')
		root.id = 'global-app-loading-root'
		document.body.appendChild(root)
	}
	loadingApp = createApp(AppLoadingOverlay)
	loadingApp.mount(root)
	return true
	// #endif
	return false
}

export function showAppLoading(options = {}) {
	ensureAppLoadingMounted()
	loadingCount += 1
	appLoadingState.title = options.title || '加载中...'
	appLoadingState.subtitle = options.subtitle ?? '精彩即将呈现，请稍候'
	appLoadingState.visible = true
}

export function hideAppLoading(force = false) {
	if (force) {
		loadingCount = 0
	} else {
		loadingCount = Math.max(0, loadingCount - 1)
	}
	if (loadingCount === 0) {
		appLoadingState.visible = false
	}
}
