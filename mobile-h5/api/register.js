import request from '@/utils/core/request.js'
import { getApiBaseUrl } from '@/utils/core/config.js'
import { AUTH_CLIENT } from '@/api/auth.js'

/**
 * 服务商推广：H5 注册 → 建企业（PR2 包；方案 18 §2.2，契约 19 D7）。
 *
 * 推广票据（PR 包落地页写 uni storage `jdy2_ref_ticket`，同名 cookie）：注册、发码、建企业请求都带 ref_ticket，
 * 网关 Jdy2ReferralCapture 剥掉字段后在成功时通知 partner-service（attach-user / bind）。
 * 注册模式以网关为准：GET /auth/sms/options 的 register_mode（closed | invite_only | open）+ sms_register。
 * 常见错误 err.code：REGISTER_CLOSED / REGISTER_INVITE_ONLY / REGISTER_INVITE_INVALID（403）、REGISTER_INVITE_UNAVAILABLE（503）、
 *   SMS_CHANNEL_UNAVAILABLE（503）、SMS_CODE_INVALID（422）、AUTH_MOBILE_REGISTERED（422，已注册 → 去登录）。
 */

export const REF_TICKET_KEY = 'jdy2_ref_ticket'
/** 注册成功后的建企前会话（company_id 为空的 token），只给建企业页用，建完就删 */
export const PRELOGIN_KEY = 'jdy2_prelogin_session'

const TICKET_RE = /^[A-Za-z0-9_-]{43}$/

export function isValidRefTicket(t) {
	return typeof t === 'string' && TICKET_RE.test(t)
}

export function saveRefTicket(t) {
	if (!isValidRefTicket(t)) return
	try {
		uni.setStorageSync(REF_TICKET_KEY, t)
	} catch (e) {
		// 存不了就算了
	}
}

/** 先看 storage，再看 cookie（/r/ 302 时写的） */
export function getRefTicket() {
	try {
		const v = uni.getStorageSync(REF_TICKET_KEY)
		if (isValidRefTicket(v)) return v
	} catch (e) {
		// ignore
	}
	// #ifdef H5
	try {
		const hit = String(document.cookie || '')
			.split(';')
			.map((s) => s.trim())
			.find((s) => s.startsWith(`${REF_TICKET_KEY}=`))
		if (hit) {
			const v = decodeURIComponent(hit.slice(REF_TICKET_KEY.length + 1))
			if (isValidRefTicket(v)) return v
		}
	} catch (e) {
		// ignore
	}
	// #endif
	return ''
}

/** 企业建好（归属已由网关通知）后清掉，免得同一台设备以后的注册还带着它 */
export function clearRefTicket() {
	try {
		uni.removeStorageSync(REF_TICKET_KEY)
	} catch (e) {
		// ignore
	}
	// #ifdef H5
	try {
		document.cookie = `${REF_TICKET_KEY}=; Path=/; Max-Age=0; SameSite=Lax`
	} catch (e) {
		// ignore
	}
	// #endif
}

function withTicket(data) {
	const t = getRefTicket()
	return t ? { ...data, ref_ticket: t } : data
}

/** 注册开放状态；取不到按关 */
export function getRegisterOptions() {
	return request({ url: '/api/v1/auth/sms/options', method: 'GET', skipAuth: true })
		.then((d) => {
			const mode = d && (d.register_mode === 'invite_only' || d.register_mode === 'open') ? d.register_mode : 'closed'
			return { mode, smsRegister: !!(d && d.sms_register), channelReady: !!(d && d.channel_ready) }
		})
		.catch(() => ({ mode: 'closed', smsRegister: false, channelReady: false }))
}

/** POST /auth/sms/code（scene=register） */
export function sendRegisterCode(mobile) {
	return request({
		url: '/api/v1/auth/sms/code',
		method: 'POST',
		data: withTicket({ mobile, scene: 'register' }),
		skipAuth: true
	})
}

/** POST /auth/sms/register → { user_id, username, mobile } */
export function registerBySms({ mobile, code, password }) {
	return request({
		url: '/api/v1/auth/sms/register',
		method: 'POST',
		data: withTicket({ mobile, code, password }),
		skipAuth: true
	})
}

/** 注册后自动登录：建企前会话（company_id 为空的 token） */
export function preloginSession({ mobile, password }) {
	return request({
		url: '/api/v1/auth/prelogin-session',
		method: 'POST',
		data: { username: mobile, password, client: AUTH_CLIENT },
		skipAuth: true
	})
}

/** 建企业：带建企前会话 token；回包 { user_id, company_id, company_name, token, provision_status } */
export function createEnterprise({ name, token }) {
	return request({
		url: '/api/v1/auth/create-enterprise',
		method: 'POST',
		data: withTicket({ name, code: enterpriseCode(name) }),
		header: { Authorization: `Bearer ${token}` },
		skipAuth: true,
		ignoreUnauthorized: true,
		timeout: 90000
	})
}

/** 与 PC generateEnterpriseCode 同规则（后端仍校验唯一） */
export function enterpriseCode(name) {
	const slug = String(name || '')
		.trim()
		.replace(/[^一-龥a-zA-Z0-9]+/g, '_')
		.replace(/^_+|_+$/g, '')
		.slice(0, 32)
	return `${slug || 'corp'}_${Date.now().toString(36)}`.slice(0, 64)
}

/** 落地页信息（拿服务商名字）；partner-service 公开口，不经网关；取不到返回 null */
export function getReferralLanding(t) {
	return new Promise((resolve) => {
		if (!isValidRefTicket(t)) {
			resolve(null)
			return
		}
		uni.request({
			url: `${getApiBaseUrl()}/api/v1/partner-public/referral/landing`,
			method: 'GET',
			data: { t },
			header: { Accept: 'application/json' },
			success: (res) => {
				const body = res && res.data
				resolve(body && body.code === 'OK' ? body.data : null)
			},
			fail: () => resolve(null)
		})
	})
}
