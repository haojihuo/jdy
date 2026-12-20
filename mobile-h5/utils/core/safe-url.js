/**
 * 用户可控地址 / 富文本的统一把关（XS：RS 复核 P1-H2、P1-H3、H5-P2-9）。规则和 PC 端 overlay/vueweb/src/utils/jdy2-safe-url.ts 一致。
 *
 * 为什么单独一个文件：H5 和 PC 同源，登录 token 在 localStorage（auth_token），任何一处把 `javascript:` 之类地址交给
 * window.open / location / <a href>，或者把没过滤的 HTML 交给富文本编辑器，都等于交出账号。各处自己写正则容易漏，所以只留这一份白名单：
 *   - 地址：只认 http / https 和同源相对路径（下载用的 blob: 要调用方显式放行），其余协议、`//host` 协议相对地址一律拒绝；
 *   - 打开新窗口一律带 noopener,noreferrer（新窗口拿不到 window.opener，防反向标签页劫持）；
 *   - 富文本：H5 用 rich-html.js 的白名单（DOMPurify 解析，和 PC、服务端同一套规则）；小程序没有 DOM，走保守的正则清理。
 *
 * 所有 window.open / location 跳转 / <a href> 动态值 / 扫码结果跳转都要过这里。
 */
// #ifdef H5
import { sanitizeRichHtmlByWhitelist } from '@/utils/core/rich-html.js'
// #endif
import { getCloudWebBaseUrl } from '@/utils/core/config.js'

/** 去掉浏览器解析地址时会忽略的字符（制表、换行、控制字符），防 `java\nscript:` 这类绕过 */
function normalizeUrlInput(raw) {
	// eslint-disable-next-line no-control-regex
	return String(raw ?? '').replace(/[\u0000-\u001F\u007F]/g, '').trim()
}

function schemeOf(url) {
	const m = /^([a-z][a-z0-9+.-]*):/i.exec(url)
	return m ? m[1].toLowerCase() : null
}

/**
 * 能不能交给 window.open / location / a.href。
 * 放行：http、https、同源相对路径（/a、./a、a、?a、#a）；options.allowBlob 时再放行 blob:（本页生成的下载地址）。
 * 拒绝：javascript / data / vbscript / file 等其它协议，以及 `//host`、`/\host` 这种协议相对地址。
 */
export function isSafeUrl(raw, options = {}) {
	const url = normalizeUrlInput(raw)
	if (!url) return false
	if (/^[\\/]{2}/.test(url)) return false
	const scheme = schemeOf(url)
	if (scheme === null) return true
	if (scheme === 'http' || scheme === 'https') return true
	return !!options.allowBlob && scheme === 'blob'
}

/** 过白名单后的地址；不安全返回 '' */
export function safeUrl(raw, options = {}) {
	const url = normalizeUrlInput(raw)
	return isSafeUrl(url, options) ? url : ''
}

function toastBlocked() {
	try {
		uni.showToast({ title: '链接地址不安全，已拦截', icon: 'none' })
	} catch (e) {
		// 非 uni 环境：忽略
	}
}

/**
 * 代替裸的 window.open(url)。地址不在白名单里就不打开（提示「已拦截」），返回 false。一律 noopener,noreferrer。
 */
export function safeOpen(raw, options = {}) {
	const url = safeUrl(raw, options)
	if (!url) {
		toastBlocked()
		return false
	}
	// #ifdef H5
	if (typeof window !== 'undefined' && typeof window.open === 'function') {
		window.open(url, options.target || '_blank', 'noopener,noreferrer')
		return true
	}
	// #endif
	return false
}

/**
 * 代替 window.location.href = url。options.hosts 给了时，绝对地址的主机必须在列表里（如微信授权页 open.weixin.qq.com），
 * 且只认 https。
 */
export function safeAssignLocation(raw, options = {}) {
	const url = safeUrl(raw)
	if (!url) {
		toastBlocked()
		return false
	}
	// #ifdef H5
	if (typeof window === 'undefined' || !window.location) return false
	if (Array.isArray(options.hosts) && options.hosts.length) {
		let parsed
		try {
			parsed = new URL(url, window.location.href)
		} catch (e) {
			toastBlocked()
			return false
		}
		const host = parsed.hostname.toLowerCase()
		if (parsed.protocol !== 'https:' || !options.hosts.map((h) => String(h).toLowerCase()).includes(host)) {
			toastBlocked()
			return false
		}
	}
	window.location.href = url
	return true
	// #endif
	// eslint-disable-next-line no-unreachable
	return false
}

/** 本站的源：H5 是当前页面的 origin（以及配置了的 CLOUD_WEB_BASE_URL），小程序是构建时定的平台地址 */
export function trustedOrigins() {
	const list = []
	// #ifdef H5
	if (typeof window !== 'undefined' && window.location && window.location.origin) list.push(window.location.origin)
	// #endif
	const base = String(getCloudWebBaseUrl() || '').trim()
	const m = /^(https?:\/\/[^/?#]+)/i.exec(base)
	if (m) list.push(m[1].toLowerCase())
	return Array.from(new Set(list.map((o) => o.toLowerCase())))
}

/** 绝对地址是不是本站（协议 + 主机 + 端口完全一致） */
export function isSameSiteUrl(raw) {
	const url = normalizeUrlInput(raw)
	const m = /^(https?:\/\/[^/?#\\]+)(?:[/?#]|$)/i.exec(url)
	if (!m) return false
	const origin = m[1].toLowerCase()
	if (/@/.test(origin)) return false
	return trustedOrigins().includes(origin)
}

// ---------------------------------------------------------------- 富文本

/** 富文本里出现了这些才需要清理（绝大多数内容走快速路径原样返回：编辑器 v-model 双向，原样返回不会来回触发更新） */
function looksSuspicious(html) {
	const compact = html.replace(/\s+/g, '')
	return /(?:javascript|vbscript|file|livescript):|data:(?!image\/|video\/|audio\/)/i.test(compact)
		|| /&#|&colon;|&tab;|&newline;/i.test(html)
		|| /[\s/"']on[a-z]+\s*=/i.test(html)
		|| /<\s*\/?\s*(?:script|iframe|frame|frameset|object|embed|form|input|button|textarea|select|base|meta|link|style|svg|math|template)\b/i.test(html)
		|| /\bsrcdoc\s*=/i.test(html)
}

const RICH_URI_REGEXP = /^(?:(?:https?|mailto|tel|blob):|data:(?:image|video|audio)\/|[^a-z]|[a-z+.-]+(?:[^a-z+.\-:]|$))/i

/**
 * 富文本 HTML 过滤：setHtml / v-html / <rich-text :nodes> 之前都过它。
 *  - H5：每次都走白名单（S05-03：原来先用正则判断「有没有可疑内容」，编码和属性值里藏引号的写法能绕过；
 *    而且一旦判为可疑，会把待办的复选框和嵌入的视频一起删掉）；没有要去掉的东西时原样返回，不会让编辑器来回触发更新；
 *  - 小程序：<rich-text> 本身不执行脚本，保留保守的正则清理。
 * 已经过滤过的内容再过一遍结果不变。
 */
export function sanitizeRichHtml(html) {
	const input = String(html ?? '')
	// #ifdef H5
	return sanitizeRichHtmlByWhitelist(input)
	// #endif
	// eslint-disable-next-line no-unreachable
	return unwrapDeadLinks(input && looksSuspicious(input) ? stripDangerousHtml(input) : input)
}

/** 地址不能用或没有地址的链接只留文字，和 H5、电脑端、服务端的规则一致；链接都正常时原样返回 */
export function unwrapDeadLinks(html) {
	const open = []
	return html.replace(/<a(?=[\s/>])(?:"[^"]*"|'[^']*'|[^>"'])*>|<\/a\s*>/gi, (tag) => {
		if (tag[1] === '/') return open.pop() === false ? '' : tag
		const m = /[\s"'/]href\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/i.exec(tag)
		const url = normalizeUrlInput(m ? (m[1] ?? m[2] ?? m[3]) : '').replace(/\s+/g, '')
		const usable = url !== '' && /^(?:(?:https?|mailto|tel):|[^a-z]|[a-z0-9+.-]+(?:[^a-z0-9+.\-:]|$))/i.test(url)
		open.push(usable)
		return usable ? tag : ''
	})
}

/** 没有 DOM（小程序）或 DOMPurify 不可用时的保守清理：去危险标签、事件属性、危险协议的地址属性 */
export function stripDangerousHtml(html) {
	let out = String(html ?? '')
	// 先把数字 / 命名实体里能拼出协议的写法统一打掉（&#106;avascript: / &colon;）
	out = out.replace(/&#x?[0-9a-f]+;?|&(?:colon|tab|newline);/gi, '')
	out = out.replace(/<\s*(script|style|iframe|frame|frameset|object|embed|form|template|svg|math|textarea|select|button)\b[\s\S]*?<\s*\/\s*\1\s*>/gi, '')
	out = out.replace(/<\s*\/?\s*(?:script|style|iframe|frame|frameset|object|embed|form|input|button|textarea|select|base|meta|link|template|svg|math)\b[^>]*>/gi, '')
	out = out.replace(/[\s/"']on[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, ' ')
	out = out.replace(/\s(srcdoc|formaction|action|xlink:href)\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, ' ')
	out = out.replace(/\s(href|src|poster|data|background)\s*=\s*("([^"]*)"|'([^']*)'|([^\s>]+))/gi, (whole, attr, _q, a, b, c) => {
		const value = normalizeUrlInput(a ?? b ?? c ?? '').replace(/\s+/g, '')
		return RICH_URI_REGEXP.test(value) && !/^(?:javascript|vbscript|file|livescript):/i.test(value) ? whole : ' '
	})
	return out
}
