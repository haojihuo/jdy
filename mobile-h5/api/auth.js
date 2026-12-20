import request from '@/utils/core/request.js'

/**
 * 端标识：写入 Sanctum token name（auth:miniprogram / auth:h5），与 pc 会话互不挤占。
 * H5（手机浏览器）用上游原生就支持的 'h5'，网关 / users-service 不用加新的 client。
 * 5174（jdy2 overlay）已放行 miniprogram：网关 AuthEngineController 三处 in:pc,h5,miniprogram +
 * users-service AuthConstants::passwordAuthClients()。现网 5173 未放行，连 5173 会 422「选中的client无效」。
 */
// #ifdef MP-WEIXIN
export const AUTH_CLIENT = 'miniprogram'
// #endif
// #ifndef MP-WEIXIN
export const AUTH_CLIENT = 'h5'
// #endif

/**
 * 校验手机号 + 密码，返回可登录企业列表（不签发 token）
 * @param {{ username: string, password: string }} data
 * @returns {Promise<{ user_id: number, companies: Array<{company_id:number, company_name:string}>, suspended_companies: Array }>}
 */
export function loginCompanies(data) {
	return request({
		url: '/api/v1/auth/companies',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/**
 * 手机号 + 密码登录
 * @param {{ username: string, password: string, company_id: string }} data
 */
export function login(data) {
	return request({
		url: '/api/v1/auth/login',
		method: 'POST',
		data: {
			...data,
			client: AUTH_CLIENT
		},
		skipAuth: true
	})
}

/**
 * 获取当前登录用户信息（含企业信息）
 */
export function getMe() {
	return request({
		url: '/api/v1/auth/me',
		method: 'GET'
	})
}

/**
 * 退出登录
 * @param {string} [token] 指定要作废的 token（切换企业时作废旧企业的 token）；不传用当前登录的
 */
export function logout(token) {
	return request({
		url: '/api/v1/auth/logout',
		method: 'POST',
		...(token
			? { skipAuth: true, ignoreUnauthorized: true, header: { Authorization: `Bearer ${token}` } }
			: {})
	})
}

/** 获取公众号网页授权 URL */
export function getWechatAuthorizeUrl(data) {
	return request({
		url: '/api/v1/auth/wechat/authorize-url',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/** 公众号 H5 OAuth 静默登录 */
export function wechatOaLogin(data) {
	return request({
		url: '/api/v1/auth/wechat/oa-login',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/** 公众号 H5 绑定手机号并登录 */
export function wechatOaBindLogin(data) {
	return request({
		url: '/api/v1/auth/wechat/oa-bindlogin',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/**
 * 「修改密码」页发短信验证码（上游原生接口 /auth/sms/send，scene = change_password）。
 * 上游这个场景要求登录态（Bearer），所以**带 token**（原先带了 skipAuth 会 401，RS P2-9）；只给已登录的修改密码页用。
 * 登录页的「验证码登录 / 忘记密码」用 sendAuthSmsCode（SL 包新接口）；上游 register / reset_password 场景由网关
 * AUTH_PUBLIC_SMS_FLOWS 管（默认 off，直接 403），H5 不用。
 * @param {{ mobile: string, scene: 'change_password' }} data
 */
export function sendSms(data) {
	return request({
		url: '/api/v1/auth/sms/send',
		method: 'POST',
		data: { ...data, scene: 'change_password' }
	})
}

/**
 * 登录页发验证码（SL 包，网关 Jdy2SmsAuthController → users-service）
 *   POST /api/v1/auth/sms/code { mobile, scene: 'login' | 'reset_password' }
 *   → { message: '如该手机号已注册，将收到短信验证码', expires_in: 300, resend_in: 60, code_length: 6 }
 * 无论号码是否注册都回同一句话。常见错误 code（err.code）：
 *   SMS_CHANNEL_UNAVAILABLE(503，短信服务未开通) / SMS_FEATURE_DISABLED(403) /
 *   SMS_TOO_FREQUENT、SMS_DAILY_LIMIT、SMS_IP_LIMIT(429，body.retry_after 秒)
 * @param {{ mobile: string, scene: 'login' | 'reset_password' }} data
 */
export function sendAuthSmsCode(data) {
	return request({
		url: '/api/v1/auth/sms/code',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/**
 * 修改密码（短信验证码）
 * @param {{ mobile: string, code: string, password: string }} data
 */
export function changePassword(data) {
	return request({
		url: '/api/v1/auth/change-password',
		method: 'POST',
		data
	})
}

/**
 * 修改密码（校验当前密码，首次强制改密）
 * @param {{ current_password: string, password: string }} data
 */
export function changePasswordByCurrent(data) {
	return request({
		url: '/api/v1/auth/change-password',
		method: 'POST',
		data
	})
}

/**
 * 忘记密码：短信验证码重置密码（SL 包，先用 sendAuthSmsCode 发 scene=reset_password）
 *   POST /api/v1/auth/sms/reset-password { mobile, code, password }（password 6-18 位字母数字下划线）
 * 成功后该账号所有端的登录 token 全部失效。验证码错 5 次作废（err.code = SMS_CODE_ATTEMPTS_EXCEEDED）。
 * @param {{ mobile: string, code: string, password: string }} data
 */
export function resetPassword(data) {
	return request({
		url: '/api/v1/auth/sms/reset-password',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/**
 * 短信验证码登录 · 第 1 步：手机号 + 验证码 → 可登录企业列表 + 一次性 sms_login_ticket（5 分钟）。
 * SL 包已实现（契约见 product/mobile-handoff/SL.md），先用 sendAuthSmsCode 发 scene=login：
 *   POST /api/v1/auth/sms/companies { mobile, code }
 *     → { user_id, companies:[{company_id,company_name}], suspended_companies:[], sms_login_ticket, ticket_expires_in }
 * app-config.js 的 SMS_LOGIN 打开才显示入口（默认关，上线步骤见 SL.md）。
 * @param {{ mobile: string, code: string }} data
 */
export function loginCompaniesBySms(data) {
	return request({
		url: '/api/v1/auth/sms/companies',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/**
 * 短信验证码登录 · 第 2 步：ticket + company_id → token（契约同上）
 *   POST /api/v1/auth/sms/login { sms_login_ticket, company_id, client }
 * 票据一次性：成功即作废；选的企业不在列表里时票据保留，可以换一家再试。
 * @param {{ sms_login_ticket: string, company_id: string }} data
 */
export function loginBySms(data) {
	return request({
		url: '/api/v1/auth/sms/login',
		method: 'POST',
		data: {
			...data,
			client: AUTH_CLIENT
		},
		skipAuth: true
	})
}
