import request from '@/utils/core/request.js'

/**
 * 公众号相关的公开接口（不登录；契约见 product/31-手机端入口与公众号向导契约.md 第 6 节）
 */

/**
 * 这家企业的手机端入口要不要在微信里自动登录。企业不存在 / 没开也返回 { oa_login: false }。
 * 2 秒超时：调用方把任何失败都当 false。
 */
export function getWeixinH5Entry(cid) {
	return request({
		url: `/api/v1/weixin/h5-entry?cid=${encodeURIComponent(String(cid || ''))}`,
		method: 'GET',
		skipAuth: true,
		ignoreUnauthorized: true,
		timeout: 2000
	})
}

/** 测试二维码：用票据换企业号（票据失效时报错，错误体 { code, message, action }） */
export function getWeixinTestEntry(ticket) {
	return request({
		url: `/api/v1/weixin/bind/test-entry?ticket=${encodeURIComponent(String(ticket || ''))}`,
		method: 'GET',
		skipAuth: true,
		ignoreUnauthorized: true
	})
}

/** 测试二维码：授权拿到 code 后确认（只告诉电脑端「扫通了」，不登录任何账号） */
export function confirmWeixinTest(data) {
	return request({
		url: '/api/v1/weixin/bind/test-confirm',
		method: 'POST',
		data,
		skipAuth: true,
		ignoreUnauthorized: true
	})
}
