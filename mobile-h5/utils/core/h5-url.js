/** H5 部署路径（如 /m），根目录部署时为空字符串 */
export function getH5DeployPath() {
	// #ifdef H5
	if (typeof window === 'undefined' || !window.location) return ''

	let pathname = window.location.pathname || '/'
	pathname = pathname.replace(/index\.html$/i, '')

	if (pathname.endsWith('/') && pathname.length > 1) {
		pathname = pathname.slice(0, -1)
	}

	if (pathname === '/' || pathname === '') return ''
	return pathname
	// #endif
	return ''
}

/** URL 是否含微信 OAuth 回调 code */
export function hasOAuthCodeInUrl() {
	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const search = new URLSearchParams(window.location.search || '')
		if (search.get('code')) return true

		const hash = window.location.hash || ''
		const qIndex = hash.indexOf('?')
		if (qIndex >= 0) {
			const hashParams = new URLSearchParams(hash.slice(qIndex + 1))
			if (hashParams.get('code')) return true
		}
	}
	// #endif
	return false
}

/**
 * 生成微信 OAuth redirect_uri（含部署子目录与 cid）
 * 例：https://cloud.jdyclouds.com/m/?cid=2#/pages/login/wechat-callback
 */
export function buildWechatOAuthRedirectUri(companyId = '') {
	// #ifdef H5
	if (typeof window === 'undefined' || !window.location) return ''

	const origin = window.location.origin
	const deployPath = getH5DeployPath()
	const base = deployPath ? `${origin}${deployPath}/` : `${origin}/`
	const cidQuery = companyId ? `?cid=${encodeURIComponent(String(companyId))}` : ''
	return `${base}${cidQuery}#/pages/login/wechat-callback`
	// #endif
	return ''
}

// ---------------- 公众号网页授权的 state（XS / RS P1-H1）----------------
// 发起授权时生成一次性随机 state 存 sessionStorage（10 分钟有效），回调页取地址里的 state 比对，用过即删；
// 不一致 / 没有 / 过期一律拒绝，不拿 code 去登录。防的是登录 CSRF：别人把带着他自己 code 的回调链接发给你，你一输密码就把他的微信绑到你的账号上。
const OA_STATE_KEY = 'jdy_h5_wechat_oa_state'
const OA_STATE_TTL_MS = 10 * 60 * 1000

function randomHex(bytes = 16) {
	// #ifdef H5
	if (typeof window !== 'undefined' && window.crypto && typeof window.crypto.getRandomValues === 'function') {
		const arr = new Uint8Array(bytes)
		window.crypto.getRandomValues(arr)
		return Array.from(arr, (b) => b.toString(16).padStart(2, '0')).join('')
	}
	// #endif
	return ''
}

/** 生成并保存 state，返回给授权地址用；拿不到安全随机数或 sessionStorage 时返回 ''（回调会被拒绝，退回账号登录） */
export function createOAuthState() {
	// #ifdef H5
	const state = randomHex(16)
	if (!state) return ''
	try {
		window.sessionStorage.setItem(OA_STATE_KEY, JSON.stringify({ s: state, t: Date.now() }))
		return `oa_${state}`
	} catch (e) {
		return ''
	}
	// #endif
	// eslint-disable-next-line no-unreachable
	return ''
}

/** 地址里的 state（search 或 # 后的 query） */
export function getOAuthStateFromUrl() {
	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const search = new URLSearchParams(window.location.search || '')
		if (search.get('state')) return search.get('state') || ''
		const hash = window.location.hash || ''
		const qIndex = hash.indexOf('?')
		if (qIndex >= 0) return new URLSearchParams(hash.slice(qIndex + 1)).get('state') || ''
	}
	// #endif
	return ''
}

/** 比对并作废保存的 state：一致且未过期才返回 true；无论结果如何都删掉（一次性） */
export function consumeOAuthState(received) {
	// #ifdef H5
	let saved = null
	try {
		saved = JSON.parse(window.sessionStorage.getItem(OA_STATE_KEY) || 'null')
		window.sessionStorage.removeItem(OA_STATE_KEY)
	} catch (e) {
		saved = null
	}
	const got = String(received || '').replace(/^oa_/, '')
	if (!saved || typeof saved.s !== 'string' || !saved.s || !got) return false
	if (!(Date.now() - Number(saved.t || 0) <= OA_STATE_TTL_MS)) return false
	if (saved.s.length !== got.length) return false
	let diff = 0
	for (let i = 0; i < got.length; i++) diff |= saved.s.charCodeAt(i) ^ got.charCodeAt(i)
	return diff === 0
	// #endif
	// eslint-disable-next-line no-unreachable
	return false
}

// 公众号「未绑定」时下发的绑定凭证：只放 sessionStorage（关页即清），绑定成功即删（RS H5-P2-11）。小程序不走这条链路。
const BIND_TICKET_KEY = 'jdy_h5_wechat_bind_ticket'
export function setSessionBindTicket(ticket) {
	// #ifdef H5
	try {
		window.sessionStorage.setItem(BIND_TICKET_KEY, String(ticket || ''))
	} catch (e) {
		// 拿不到 sessionStorage：绑定页会提示凭证失效
	}
	// #endif
}
export function getSessionBindTicket() {
	// #ifdef H5
	try {
		return window.sessionStorage.getItem(BIND_TICKET_KEY) || ''
	} catch (e) {
		return ''
	}
	// #endif
	// eslint-disable-next-line no-unreachable
	return ''
}
export function clearSessionBindTicket() {
	// #ifdef H5
	try {
		window.sessionStorage.removeItem(BIND_TICKET_KEY)
	} catch (e) {
		// ignore
	}
	// #endif
}

/**
 * 公众号授权回来后，把地址栏 search 里的 code / state 去掉（保留 cid 与 # 路由）。
 * 不去掉的话用户一刷新就会拿用过的 code 再登录一次 → 失败。
 */
export function stripOAuthCodeFromUrl() {
	// #ifdef H5
	if (typeof window === 'undefined' || !window.location || !window.history) return
	try {
		const url = new URL(window.location.href)
		if (!url.searchParams.has('code') && !url.searchParams.has('state')) return
		url.searchParams.delete('code')
		url.searchParams.delete('state')
		window.history.replaceState(window.history.state, '', url.toString())
	} catch (e) {
		// 老浏览器没有 URL 构造器：忽略
	}
	// #endif
}

/**
 * 静态资源地址：H5 部署在 /m/ 子路径下，JS 里直接用 '/static/...' 交给 new Image()、canvas、<a href> 之类原生 DOM 时会 404
 * （uni 的 <image> 组件会自动补前缀，不受影响）。这类地方用 staticUrl('/static/xxx.png')。小程序原样返回。
 */
export function staticUrl(path = '') {
	const p = String(path || '')
	// #ifdef H5
	if (p.startsWith('/static/') && typeof window !== 'undefined') {
		const base = (window.__uniConfig && window.__uniConfig.router && window.__uniConfig.router.base) || '/m/'
		return base.replace(/\/+$/, '') + p
	}
	// #endif
	return p
}
