/**
 * 接口地址。
 *  - H5（手机浏览器，部署在平台同域 /m/）：全部同源相对路径，可被 /m/static/config/app-config.js（window.__APP_CONFIG__）覆盖；
 *  - 微信小程序：构建时由 MP_API_ORIGIN 定（见下面 #ifdef MP-WEIXIN）。
 */
const DEFAULT_CONFIG = {
	API_BASE_URL: '',
	CLOUD_API_URL: '',
	QRCODE_API_BASE_URL: '/qr',
	CRONTAB_API_BASE_URL: '/crontab/web',
	/** PC 管理端站点，用于消息 actionUrl 相对路径补全；H5 为空时取当前页面的 origin */
	CLOUD_WEB_BASE_URL: ''
}

// #ifdef MP-WEIXIN
/**
 * 小程序没有 index.html / window.__APP_CONFIG__ 可注入，接口地址在构建时定下来：
 *   - 命令行构建（cli/）：环境变量 MP_API_ORIGIN 经 cli/vite.config.js 变成 __MP_API_ORIGIN__，正式环境用这个；
 *   - 没设、或者用 HBuilderX 构建（没有这个变量）：用下面的默认地址，指向 5174 测试环境。
 * 消息中心（crontab）挂在同域 /crontab/，二维码服务（qrstudio）挂在同域 /qr/。
 */
const MP_API_ORIGIN =
	(typeof __MP_API_ORIGIN__ !== 'undefined' && __MP_API_ORIGIN__) || 'https://jdy-cloud.jdyclouds.com'
Object.assign(DEFAULT_CONFIG, {
	API_BASE_URL: MP_API_ORIGIN,
	CLOUD_API_URL: MP_API_ORIGIN,
	CLOUD_WEB_BASE_URL: MP_API_ORIGIN,
	CRONTAB_API_BASE_URL: `${MP_API_ORIGIN}/crontab/web`,
	QRCODE_API_BASE_URL: `${MP_API_ORIGIN}/qr`
})
// #endif

function getRuntimeConfig() {
	if (typeof window !== 'undefined' && window.__APP_CONFIG__) {
		return window.__APP_CONFIG__
	}
	return {}
}

export function getConfig(key) {
	const runtime = getRuntimeConfig()
	const runtimeValue = runtime[key]
	if (runtimeValue !== undefined && runtimeValue !== null && runtimeValue !== '') {
		return runtimeValue
	}
	return DEFAULT_CONFIG[key] || ''
}

export function getApiBaseUrl() {
	return getConfig('API_BASE_URL')
}

export function getCloudApiUrl() {
	return getConfig('CLOUD_API_URL')
}

export function getQrcodeApiBaseUrl() {
	return getConfig('QRCODE_API_BASE_URL')
}

export function getCrontabApiBaseUrl() {
	return getConfig('CRONTAB_API_BASE_URL')
}

export function getCloudWebBaseUrl() {
	const configured = getConfig('CLOUD_WEB_BASE_URL')
	if (configured) return configured
	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) return window.location.origin
	// #endif
	return ''
}

/** 运行时开关（H5 的 app-config.js）：true / 'true' / 1 视为开 */
export function getConfigFlag(key) {
	const v = getRuntimeConfig()[key]
	return v === true || v === 1 || v === 'true' || v === '1'
}
