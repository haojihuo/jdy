import { useUserStore } from '@/store/user.js'
import { hasOAuthCodeInUrl } from '@/utils/core/h5-url.js'
import { getWeixinH5Entry } from '@/api/weixin.js'
import {
	buildUniappPageUrl,
	normalizeQueryValue,
	syncNormalizedHashToUrl,
	mergeLaunchOptionsFromHash,
	isFieldCodeLaunchParams,
	pickFieldCodeRouteParams,
	pickEntryFormRouteParams
} from '@/utils/core/entry-url.js'

/** 登录页路径 */
export const LOGIN_PATH = '/pages/login/index'

/** 首页路径 */
export const HOME_PATH = '/pages/home/index'

/** 微信 OAuth 回调页 */
export const WECHAT_CALLBACK_PATH = '/pages/login/wechat-callback'

/** 微信绑定页 */
export const WECHAT_BIND_PATH = '/pages/login/wechat-bind'

/** 公众号「扫码试一下」测试结果页（只显示成功 / 失败，不登录任何账号） */
export const WECHAT_TEST_PATH = '/pages/login/wechat-test'

/** 404 页路径 */
export const NOT_FOUND_PATH = '/pages/error/404'

/** 问卷填写页（扫码访客可匿名填写，不要求登录） */
export const SURVEY_FILL_PATH = '/pages/survey/fill'

/** 登录后回跳地址 storage key */
const LOGIN_REDIRECT_KEY = 'login_redirect_url'

/** 修改密码页路径 */
export const CHANGE_PASSWORD_PATH = '/pages/user/change-password'

/** URL 缺少 cid 时的提示文案（H5 现在不强制 cid，只在公众号登录等必须知道企业的地方用到） */
export const INVALID_LINK_MESSAGE = '登录失败：获取不到信息，请检查链接是否正确，确认无误后刷新重新登录。'

/** H5：本次打开页面已经试过公众号静默登录（失败后不再自动重试，回到账号登录）。存 sessionStorage，关掉页面就清 */
const OA_TRIED_KEY = 'jdy_oa_login_tried'

/** H5：地址栏带的 cid（入口链接指定的企业），登录页拿它当默认选中的企业 */
let launchCid = ''
export function getLaunchCid() {
	return launchCid
}

/**
 * H5 下将 cid 同步到地址栏 search，避免刷新后丢失
 */
export function syncCidToUrl(cid = '') {
	if (!cid) return

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const url = new URL(window.location.href)
		url.searchParams.set('cid', String(cid))
		window.history.replaceState(window.history.state, '', url.toString())
	}
	// #endif
}

const PUBLIC_PAGE_PATHS = new Set([
	LOGIN_PATH,
	WECHAT_CALLBACK_PATH,
	WECHAT_BIND_PATH,
	WECHAT_TEST_PATH,
	NOT_FOUND_PATH,
	SURVEY_FILL_PATH,
	'/pages/invite/index' // 服务商推广落地页（PR 包），免登录
])
// 注册 / 建企业（PR2 包）：未登录可进；建企业页自己检查注册后留下的建企前会话
PUBLIC_PAGE_PATHS.add('/pages/register/index')
PUBLIC_PAGE_PATHS.add('/pages/create-company/index')

let guardInitialized = false

function normalizeRoutePath(url = '') {
	if (!url) return ''
	const path = String(url).split('?')[0]
	return path.startsWith('/') ? path : `/${path}`
}

export function isPublicPage(path) {
	return PUBLIC_PAGE_PATHS.has(normalizeRoutePath(path))
}

/**
 * 冷启动时落在这些页面上不要自动走公众号登录：邀请落地页 / 注册 / 建企业 / 问卷填写 / 测试结果页本来就是免登录的，
 * 访客在微信里直接打开它们，不该被带去授权、也不该被带去登录页。登录页、授权回调页、绑定页不在此列（它们本来就是登录流程的一部分）。
 */
export function isAnonymousFriendlyPage(path) {
	const p = normalizeRoutePath(path)
	if (!p || !isPublicPage(p)) return false
	return p !== LOGIN_PATH && p !== WECHAT_CALLBACK_PATH && p !== WECHAT_BIND_PATH && p !== NOT_FOUND_PATH
}

/**
 * 小程序游客态：未登录时允许停留的页面（首页以未登录状态展示，不强制跳账号登录）。
 * H5（手机浏览器）没有游客态：未登录一律去登录页（账号密码 / 短信；微信内且配置了公众号时可静默授权）。
 */
export function isGuestAllowedPage(path) {
	const p = normalizeRoutePath(path)
	// #ifdef MP-WEIXIN
	return p === HOME_PATH
	// #endif
	// #ifndef MP-WEIXIN
	// eslint-disable-next-line no-unreachable
	return false
	// #endif
}

/**
 * 是否在微信内置浏览器（服务号 H5）
 */
export function isWeChatBrowser() {
	// #ifdef H5
	if (typeof navigator !== 'undefined') {
		return /MicroMessenger/i.test(navigator.userAgent || '')
	}
	// #endif
	return false
}

// ---------------- 要不要在微信里自动登录：问后台 GET /weixin/h5-entry（取代原来的静态开关 WECHAT_OA_LOGIN）----------------
// unknown：还没问 / 正在问；yes：该企业开了；no：没开、查不到、超时、出错（一律当没开，退回账号登录）。
// 只在「微信内置浏览器 + 入口带 cid」时才问；普通浏览器永远是 no，不发请求。
let oaEntryState = 'unknown'
let oaEntryCid = ''
let oaEntryPromise = null

/** h5-entry 的超时（毫秒）。请求自己也带 2 秒超时，这里再兜一层，保证一定有结果 */
export const OA_ENTRY_TIMEOUT_MS = 2000

/**
 * 查一次（同一家企业只查一次，并发调用共用同一个请求），返回 Promise<boolean>，永不 reject。
 */
export function ensureWechatOaEntry() {
	const cid = String(launchCid || useUserStore().companyId || '')
	if (!isWeChatBrowser() || !cid) {
		oaEntryState = 'no'
		return Promise.resolve(false)
	}
	if (oaEntryCid === cid && oaEntryState !== 'unknown') return Promise.resolve(oaEntryState === 'yes')
	if (oaEntryCid === cid && oaEntryPromise) return oaEntryPromise
	oaEntryCid = cid
	oaEntryState = 'unknown'
	const p = new Promise((resolve) => {
		let done = false
		let timer = null
		const finish = (ok) => {
			if (done) return
			done = true
			if (timer) clearTimeout(timer)
			if (oaEntryCid === cid) oaEntryState = ok ? 'yes' : 'no'
			resolve(!!ok)
		}
		timer = setTimeout(() => finish(false), OA_ENTRY_TIMEOUT_MS)
		try {
			Promise.resolve(getWeixinH5Entry(cid))
				.then((res) => finish(!!res && res.oa_login === true), () => finish(false))
		} catch (e) {
			finish(false)
		}
	})
	oaEntryPromise = p
	return p
}

/** 后台已确认这家企业开了公众号自动登录（还没问完 / 没开 / 出错都是 false） */
export function isWechatOaLoginEnabled() {
	return oaEntryState === 'yes'
}

/** 当前环境能不能走公众号登录：微信内置浏览器 + 后台确认开了 + 知道是哪家企业（入口链接带 cid） */
export function canUseWechatOaLogin() {
	const userStore = useUserStore()
	return isWeChatBrowser() && isWechatOaLoginEnabled() && !!(launchCid || userStore.companyId)
}

/** 测试用：重置查询结果 */
export function resetWechatOaEntryForTest() {
	oaEntryState = 'unknown'
	oaEntryCid = ''
	oaEntryPromise = null
}

/** 记 / 清「本次打开页面已试过公众号授权」。按企业号分开记：在同一个页面会话里从企业 A 的菜单进了企业 B 的菜单，B 照常自动登录 */
function currentOaCid() {
	return String(launchCid || useUserStore().companyId || '')
}

export function markWechatOaTried(tried = true) {
	// #ifdef H5
	try {
		if (tried) window.sessionStorage.setItem(OA_TRIED_KEY, currentOaCid() || '1')
		else window.sessionStorage.removeItem(OA_TRIED_KEY)
	} catch (e) {
		// 隐私模式等拿不到 sessionStorage：忽略
	}
	// #endif
}

function wechatOaTried() {
	// #ifdef H5
	try {
		const v = window.sessionStorage.getItem(OA_TRIED_KEY)
		if (!v) return false
		return v === '1' || v === currentOaCid()
	} catch (e) {
		return false
	}
	// #endif
	// eslint-disable-next-line no-unreachable
	return false
}

/**
 * 微信内置浏览器 + 入口带 cid + 无 token + 本次还没试过 + 后台没说「没开」（还在问也算）：先不显示密码登录页，走静默 OAuth。
 * 后台说没开 / 查询失败或超时 / 授权失败过一次 → false，照常显示账号登录页。
 * 「还在问」的这段时间最长 2 秒，之后一定有结果：App.tryStartWechatOAuth 会等结果，开了就授权，没开就去登录页。
 */
export function shouldSkipPasswordLogin() {
	const userStore = useUserStore()
	if (!isWeChatBrowser() || !launchCid || userStore.token || wechatOaTried()) return false
	return oaEntryState !== 'no'
}

/**
 * 是否需强制修改密码（初始密码）
 */
export function mustChangePassword(userInfo) {
	const info = userInfo || useUserStore().userInfo || {}
	return info.must_change_password === true || info.mustChangePassword === true
}

export function redirectToChangePassword(forced = false) {
	const currentPath = getCurrentPagePath()
	const url = forced ? `${CHANGE_PASSWORD_PATH}?forced=1` : CHANGE_PASSWORD_PATH
	if (currentPath === CHANGE_PASSWORD_PATH) return
	uni.reLaunch({ url })
}

/**
 * 从启动参数或 H5 URL 解析 cid
 */
export function parseCidFromLaunch(options = {}) {
	const query = options.query || {}

	if (query.cid) {
		return String(query.cid)
	}

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const searchParams = new URLSearchParams(window.location.search || '')
		const cid = searchParams.get('cid')
		if (cid) return String(cid)
	}
	// #endif

	return ''
}

/**
 * 启动时从 URL 解析 cid 并写入 companyId
 * - URL 有 cid：
 *     · 已登录且就是当前企业 → 不变；
 *     · 已登录但不是当前企业（别的企业的入口码 / 分享链接）→ 退出当前会话，去登录页并默认选中链接里的企业；
 *     · 未登录 → 记下来，登录页默认选它（H5 不再要求入口必须带 cid）。
 * - URL 无 cid 且已登录：保留 storage 中的 companyId（刷新会话）
 * - URL 无 cid 且未登录：清空 companyId（登录时从账号的企业列表里选）
 */
export function resolveCompanyOnLaunch(options = {}) {
	const userStore = useUserStore()
	const urlCid = parseCidFromLaunch(options)
	launchCid = urlCid

	if (urlCid) {
		if (userStore.token && userStore.companyId && String(userStore.companyId) !== urlCid) {
			userStore.clearAuth()
		}
		userStore.setCompanyId(urlCid)
		return urlCid
	}

	if (userStore.token && userStore.companyId) {
		return userStore.companyId
	}

	// OAuth 回调带 code 时保留 storage 中的 companyId（双保险，redirect_uri 也会带 cid）
	if (hasOAuthCodeInUrl() && userStore.companyId) {
		return userStore.companyId
	}

	userStore.setCompanyId('')
	return ''
}

export function redirectToLogin(pendingUrl = '') {
	const redirectTarget = pendingUrl || getPendingEntryPath()

	if (shouldSkipPasswordLogin()) {
		if (redirectTarget) {
			saveLoginRedirect(redirectTarget)
		}
		const app = getApp()
		if (app && typeof app.tryStartWechatOAuth === 'function') {
			app.tryStartWechatOAuth()
		}
		return
	}

	const currentPath = getCurrentPagePath()
	if (currentPath === LOGIN_PATH) return

	if (redirectTarget) {
		saveLoginRedirect(redirectTarget)
	}

	uni.reLaunch({ url: LOGIN_PATH })
}

/** 回到首页（小程序未登录游客态：不强制跳登录） */
export function redirectToHome() {
	const currentPath = getCurrentPagePath()
	if (currentPath === HOME_PATH) return
	uni.reLaunch({ url: HOME_PATH })
}

export function redirectToNotFound() {
	const currentPath = getCurrentPagePath()
	if (currentPath === LOGIN_PATH) return
	if (currentPath === NOT_FOUND_PATH) return

	uni.reLaunch({ url: NOT_FOUND_PATH })
}

/** 旧名字保留：现在入口不带 cid 也能登录，统一去登录页（登录后回到原来要去的页面） */
export function redirectToInvalidLink() {
	const currentPath = getCurrentPagePath()
	if (currentPath === LOGIN_PATH) return
	if (currentPath === WECHAT_CALLBACK_PATH) return
	if (currentPath === WECHAT_BIND_PATH) return
	const pending = getPendingEntryPath()
	if (pending) saveLoginRedirect(pending)
	uni.reLaunch({ url: LOGIN_PATH })
}

export function getCurrentPagePath() {
	const pages = getCurrentPages()
	if (!pages.length) return ''
	const page = pages[pages.length - 1]
	const route = page.route || page.$page?.fullPath || ''
	return normalizeRoutePath(route)
}

/**
 * 启动时的目标页路径。
 * App.onLaunch 时页面栈还是空的（getCurrentPages() 返回 []），getCurrentPagePath() 会得到 ''，
 * 以前因此把冷启动打开的公开页（邀请落地页 / 注册 / 问卷填写）当成「非公开页」踢去登录页（E08 P0-2）。
 * 依次取：页面栈 → onLaunch 的 options.path → H5 地址栏 hash（#/pages/xxx?…）。
 */
export function resolveLaunchPagePath(launchOptions = {}) {
	const fromStack = getCurrentPagePath()
	if (fromStack) return fromStack

	const optPath = launchOptions && launchOptions.path ? String(launchOptions.path) : ''
	if (optPath) return normalizeRoutePath(optPath)

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const hash = String(window.location.hash || '').replace(/^#/, '')
		const hashPath = hash.split('?')[0]
		if (hashPath && hashPath !== '/') return normalizeRoutePath(hashPath)
	}
	// #endif

	return ''
}

/** 表单入口页用白名单参数；其余页面（审批、消息、AI…）登录后要原样带回自己的参数，否则会落到不对的列表 */
const ENTRY_PARAM_PATHS = /^\/pages\/(?:single|runtime)\//

function buildPathFromPageOptions(route, options = {}) {
	const path = normalizeRoutePath(route)
	if (!ENTRY_PARAM_PATHS.test(path)) {
		const own = {}
		for (const [key, value] of Object.entries(options || {})) {
			const text = ['string', 'number'].includes(typeof value) ? normalizeQueryValue(value) : ''
			if (/^[\w-]{1,40}$/.test(key) && !/[&#]/.test(text)) own[key] = text
		}
		return buildUniappPageUrl(path, own)
	}
	const params = isFieldCodeLaunchParams(options)
		? pickFieldCodeRouteParams(options)
		: pickEntryFormRouteParams(options)
	return buildUniappPageUrl(path, params)
}

/** 当前页或 H5 入口完整路径（含 query，供分享链接登录后回跳） */
export function getPendingEntryPath() {
	const pages = getCurrentPages()
	if (pages.length) {
		const page = pages[pages.length - 1]
		const route = page.route || ''
		const options = mergeLaunchOptionsFromHash(page.options || page.$page?.options || {})
		return buildPathFromPageOptions(route, options)
	}

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location?.hash) {
		const hash = window.location.hash.replace(/^#/, '')
		if (hash.startsWith('/pages/')) {
			return hash
		}
	}
	// #endif

	return ''
}

export function saveLoginRedirect(url = '') {
	const normalized = String(url || '').trim()
	if (!normalized) return
	const path = normalizeRoutePath(normalized.split('?')[0])
	if (isPublicPage(path)) return
	uni.setStorageSync(LOGIN_REDIRECT_KEY, normalized.startsWith('/') ? normalized : `/${normalized}`)
}

export function clearLoginRedirect() {
	uni.removeStorageSync(LOGIN_REDIRECT_KEY)
}

/** 主动退出：清除回跳地址并进入登录页（不走微信静默 OAuth） */
export function redirectAfterLogout() {
	clearLoginRedirect()

	const currentPath = getCurrentPagePath()
	if (currentPath === LOGIN_PATH) return

	uni.reLaunch({ url: LOGIN_PATH })
}

export function resolvePostLoginUrl(fallback = '/pages/home/index') {
	const saved = uni.getStorageSync(LOGIN_REDIRECT_KEY)
	uni.removeStorageSync(LOGIN_REDIRECT_KEY)
	if (!saved) return fallback
	const path = normalizeRoutePath(String(saved).split('?')[0])
	if (isPublicPage(path)) return fallback
	return String(saved).startsWith('/') ? saved : `/${saved}`
}

/**
 * 页面访问校验：404 / 登录相关页放行；其余页面需 token
 */
export function checkPageAccess(url = '') {
	const path = normalizeRoutePath(url)

	if (isPublicPage(path)) {
		return { allowed: true, path }
	}

	const userStore = useUserStore()

	// 小程序游客态：未登录（无 token 或无企业）时允许停留首页，展示未登录状态
	if (isGuestAllowedPage(path) && (!userStore.token || !userStore.companyId)) {
		return { allowed: true, path, reason: 'guest' }
	}

	if (!userStore.token) {
		return { allowed: false, path, reason: 'no_token' }
	}

	if (!userStore.companyId) {
		return { allowed: false, path, reason: 'no_company' }
	}

	if (mustChangePassword(userStore.userInfo) && path !== CHANGE_PASSWORD_PATH) {
		return { allowed: false, path, reason: 'must_change_password' }
	}

	return { allowed: true, path }
}

function guardNavigate(args = {}) {
	const targetUrl = args.url || ''
	const result = checkPageAccess(targetUrl)

	if (result.allowed) return true

	if (result.reason === 'no_company') {
		redirectToLogin(targetUrl)
	} else if (result.reason === 'must_change_password') {
		redirectToChangePassword(true)
	} else if (result.reason === 'no_token') {
		// 要走公众号自动登录时 redirectToLogin 会记下目标页并交给 App 去授权（不再悄悄拦下没人管）
		redirectToLogin(targetUrl)
	}

	return false
}

function registerNavigateInterceptor() {
	const navigateApis = ['navigateTo', 'redirectTo', 'reLaunch', 'switchTab']

	navigateApis.forEach((apiName) => {
		uni.addInterceptor(apiName, {
			invoke(args) {
				return guardNavigate(args)
			},
			success() {
				syncNormalizedHashToUrl()
			}
		})
	})
}

/**
 * App.onLaunch 调用
 */
export function initRouteGuard(launchOptions = {}) {
	if (guardInitialized) return
	guardInitialized = true

	registerNavigateInterceptor()
	syncNormalizedHashToUrl()

	const companyId = resolveCompanyOnLaunch(launchOptions)
	if (companyId) {
		syncCidToUrl(companyId)
	}
	// 冷启动时页面栈为空，必须用 onLaunch 参数 / 地址栏解析目标页，否则公开页白名单不生效
	const currentPath = resolveLaunchPagePath(launchOptions)

	if (!isPublicPage(currentPath)) {
		const result = checkPageAccess(currentPath)
		if (!result.allowed) {
			if (result.reason === 'must_change_password') {
				redirectToChangePassword(true)
			} else if (result.reason === 'no_token' && shouldSkipPasswordLogin()) {
				const pending = getPendingEntryPath()
				if (pending) {
					saveLoginRedirect(pending)
				}
			} else if (result.reason === 'no_token' && !shouldSkipPasswordLogin()) {
				redirectToLogin(getPendingEntryPath())
			}
		}
	}
}
