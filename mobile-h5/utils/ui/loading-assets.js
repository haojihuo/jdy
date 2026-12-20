import { staticUrl } from '@/utils/core/h5-url.js'

export const LOADING_IMAGE_URLS = [
	'/static/images/loading/orbit.png',
	'/static/images/loading/rocket.png',
	'/static/images/loading/cloud.png'
]

let preloadPromise = null
let assetsReady = false

function preloadOne(url) {
	return new Promise((resolve) => {
		// #ifdef H5
		if (typeof Image !== 'undefined') {
			const img = new Image()
			img.decoding = 'async'
			img.onload = () => resolve(url)
			img.onerror = () => resolve(url)
			// /m/ 子路径部署：原生 Image 不经 uni 路径处理，补上部署前缀，否则 404
			img.src = staticUrl(url)
			return
		}
		// #endif

		// #ifndef H5
		uni.getImageInfo({
			src: url,
			success: () => resolve(url),
			fail: () => resolve(url)
		})
		// #endif

		// #ifdef H5
		resolve(url)
		// #endif
	})
}

export function areLoadingAssetsReady() {
	return assetsReady
}

export function preloadLoadingAssets(timeoutMs = 8000) {
	if (assetsReady) {
		return Promise.resolve(LOADING_IMAGE_URLS)
	}
	if (preloadPromise) {
		return preloadPromise
	}

	const loadAll = Promise.all(LOADING_IMAGE_URLS.map(preloadOne)).then((urls) => {
		assetsReady = true
		return urls
	})

	preloadPromise = Promise.race([
		loadAll,
		new Promise((resolve) => {
			setTimeout(() => resolve(LOADING_IMAGE_URLS), timeoutMs)
		})
	]).then((urls) => {
		assetsReady = true
		return urls
	})

	return preloadPromise
}
