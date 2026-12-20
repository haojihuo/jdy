/**
 * 微信小程序能力桥（网关 overlay：/api/v1/mp/*，见 jdy2/overlay MpBridgeServiceProvider）。
 *
 *  - fetchMpConfig()        是否已配置 AppSecret、订阅消息模板 id（按用途 key）、当前用户是否已绑 openid
 *  - bindMpSession(code)    wx.login 的 code → 网关 jscode2session，把 openid 绑到当前登录用户（openid 不回前端）
 *  - fetchWxacode(opts)     小程序码 PNG（getwxacodeunlimit）→ 本地临时文件路径，可直接 <image> / 保存相册
 *  - reportSubscribe(ids)   上报 requestSubscribeMessage 里用户点了「允许」的模板 id
 *
 * 网关未配置 AppSecret 时这些接口回 503 { code: 'MP_NOT_CONFIGURED' }；调用方应静默降级。
 *
 * H5（手机浏览器）：这些都是小程序专用能力，不发请求——
 *   fetchMpConfig 回 { configured:false }（等同网关没配置，调用方已有的降级逻辑照常生效）；
 *   bindMpSession / reportSubscribe 回 null；
 *   fetchWxacode reject（err.code = MP_ONLY）：H5 里请改用网页二维码（问卷的 /surveys/{id}/qrcode）。
 */
import request from '@/utils/core/request.js'
import { useUserStore } from '@/store/user.js'
import { getApiBaseUrl } from '@/utils/core/config.js'

const BASE = '/api/v1/mp'

const json = (url, method = 'GET', data) =>
	request({ url: `${BASE}${url}`, method, data, header: { 'content-type': 'application/json' } })

export const MP_NOT_CONFIGURED = 'MP_NOT_CONFIGURED'
/** 只有微信小程序里才有的能力（H5 调用时的错误码） */
export const MP_ONLY = 'MP_ONLY'

/** 当前是不是微信小程序端（H5 / 其它端为 false） */
export function isMpPlatform() {
	// #ifdef MP-WEIXIN
	return true
	// #endif
	// eslint-disable-next-line no-unreachable
	return false
}

/** 把网关 503 / 502 的 JSON 错误翻成带 code 的 Error（request.js 只给 message） */
export function isMpNotConfigured(error) {
	const msg = String((error && error.message) || '')
	return /AppSecret|MP_NOT_CONFIGURED|未配置/.test(msg)
}

export const fetchMpConfig = () =>
	isMpPlatform() ? json('/config') : Promise.resolve({ configured: false, bound: false, templates: {} })

export const bindMpSession = (code) => (isMpPlatform() ? json('/session', 'POST', { code }) : Promise.resolve(null))

export const reportSubscribe = (templateIds = []) =>
	isMpPlatform() ? json('/subscribe', 'POST', { template_ids: templateIds }) : Promise.resolve(null)

/**
 * @param {Object} opts
 * @param {string} opts.page   不带 / 的页面路径，如 pages/survey/fill
 * @param {string} opts.scene  ≤ 32 字节可见 ASCII，如 s=ABC123
 * @param {number} [opts.width]
 * @returns {Promise<string>} tempFilePath
 */
export function fetchWxacode({ page, scene, width = 430 } = {}) {
	if (!isMpPlatform()) {
		const err = new Error('小程序码只能在微信小程序里生成，请使用网页二维码')
		err.code = MP_ONLY
		return Promise.reject(err)
	}
	const userStore = useUserStore()
	const qs = `page=${encodeURIComponent(page || '')}&scene=${encodeURIComponent(scene || '')}&width=${width}`
	return new Promise((resolve, reject) => {
		uni.downloadFile({
			url: `${getApiBaseUrl()}${BASE}/wxacode?${qs}`,
			header: userStore.token ? { Authorization: `Bearer ${userStore.token}` } : {},
			success(res) {
				if (res.statusCode === 200) {
					resolve(res.tempFilePath)
					return
				}
				const err = new Error(
					res.statusCode === 503
						? '小程序码功能尚未开通（管理员未配置小程序密钥）'
						: `小程序码获取失败（${res.statusCode}）`
				)
				err.statusCode = res.statusCode
				err.code = res.statusCode === 503 ? MP_NOT_CONFIGURED : 'MP_WXACODE_FAILED'
				reject(err)
			},
			fail(err) {
				reject(new Error((err && err.errMsg) || '小程序码获取失败'))
			}
		})
	})
}
