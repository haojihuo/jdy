<script>
import {
	initRouteGuard,
	redirectToLogin,
	getCurrentPagePath,
	resolveLaunchPagePath,
	isPublicPage,
	isWeChatBrowser,
	WECHAT_CALLBACK_PATH,
	LOGIN_PATH,
	mustChangePassword,
	redirectToChangePassword,
	redirectToHome,
	shouldSkipPasswordLogin,
	markWechatOaTried,
	ensureWechatOaEntry,
	isAnonymousFriendlyPage,
	getPendingEntryPath
} from '@/router/guard.js'
import { useUserStore } from '@/store/user.js'
// 移动端暂不使用 GET /api/v1/users/menu（PC 端专用），需要时再放开下面两行及 restoreSession 内对应代码
// import { useMenuStore } from '@/store/menu.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useSystemStore } from '@/store/system.js'
import { getMe, getWechatAuthorizeUrl } from '@/api/auth.js'
// import { getUserMenu } from '@/api/user.js'
import { buildWechatOAuthRedirectUri, hasOAuthCodeInUrl, createOAuthState } from '@/utils/core/h5-url.js'
import { safeAssignLocation } from '@/utils/core/safe-url.js'
import { prefetchUserAvatar, DEFAULT_AVATAR } from '@/utils/ui/avatar.js'
// #ifdef MP-WEIXIN
import { syncMpSession } from '@/utils/mp/mp-bridge.js'
// #endif
import { resetMpBridgeCache } from '@/utils/mp/mp-bridge.js'
import {
	getSubscriptionBlockReason,
	isSubscriptionGrace,
	getSubscriptionBlockModal,
	getSubscriptionGraceModal,
	refreshSubscription,
	refreshAccessibleSystems
} from '@/utils/app/session-gate.js'

export default {
	onLaunch(options) {
		initRouteGuard(options || {})
		// 冷启动就落在邀请 / 注册 / 问卷填写 / 测试结果页：访客直接用，不自动登录、不显示「正在登录」
		const launchAnonymous = isAnonymousFriendlyPage(resolveLaunchPagePath(options || {}))
		if (!launchAnonymous) {
			this.tryShowWechatAuthLoading()
			this.tryStartWechatOAuth()
		}
		const userStore = useUserStore()
		if (userStore.token && userStore.companyId) {
			this.hideWechatAuthLoading()
			this.restoreSession().then((ok) => {
				if (!ok) {
					// 旧 token 失效但打开的是公开页（邀请落地页 / 注册 / 问卷填写）：留在原页，不踢去登录（E08 P0-2）
					if (isPublicPage(resolveLaunchPagePath(options || {}))) return
					// #ifdef MP-WEIXIN
					// 小程序：会话失效/受限时回到首页未登录态，不强制跳账号登录页
					redirectToHome()
					// #endif
					// #ifndef MP-WEIXIN
					redirectToLogin()
					// #endif
					return
				}
				if (mustChangePassword()) {
					redirectToChangePassword(true)
				}
			})
		}
	},
	onShow() {
		const userStore = useUserStore()
		if (userStore.token && userStore.companyId) {
			this.refreshRuntimeGate({ showGraceModal: false }).catch(() => undefined)
		}
	},
	onHide() {
	},
	methods: {
		tryShowWechatAuthLoading() {
			if (shouldSkipPasswordLogin() || (isWeChatBrowser() && hasOAuthCodeInUrl() && !useUserStore().token)) {
				this.showWechatAuthLoading()
			}
		},

		showWechatAuthLoading() {
			uni.showLoading({ title: '正在登录…', mask: true })
		},

		hideWechatAuthLoading() {
			uni.hideLoading()
		},

		/**
		 * H5 微信内置浏览器的公众号静默登录：入口带 cid 时先问后台（GET /weixin/h5-entry，2 秒超时按没开），开了才授权。
		 * 地址里已经带授权 code（刚从微信授权页回来）→ 交给回调页；否则等后台结果：开了 → 跳微信授权；
		 * 没开 / 查询失败 / 超时 / 本次已试过 → 收起「正在登录」，回到账号登录页（要登录的话）。任何一条路都不会停在白屏上。
		 */
		tryStartWechatOAuth() {
			const userStore = useUserStore()
			if (!isWeChatBrowser() || !userStore.companyId || userStore.token) return

			// 冷启动时页面栈还是空的：用地址栏兜底，否则会把已经在回调页的人再 reLaunch 一次，授权 code / state 被第二个回调页实例再用一遍而报「授权已失效」
			const currentPath = getCurrentPagePath() || resolveLaunchPagePath()
			if (hasOAuthCodeInUrl()) {
				if (currentPath !== WECHAT_CALLBACK_PATH) {
					uni.reLaunch({ url: WECHAT_CALLBACK_PATH })
				}
				return
			}

			if (!shouldSkipPasswordLogin()) return
			if (this._oaStarting) return
			this._oaStarting = true
			ensureWechatOaEntry()
				.then((enabled) => {
					const store = useUserStore()
					// 等待期间已经登录 / 已经试过 / 后台说没开：退回账号登录
					if (!enabled || store.token || !shouldSkipPasswordLogin()) {
						this.hideWechatAuthLoading()
						if (!store.token) {
							// 已经在登录页 / 邀请、注册、问卷等免登录页上的不动；其余地方（工作台、审批、授权回调页等）转登录页，
							// 登录后回到原来要去的页面
							const path = getCurrentPagePath() || resolveLaunchPagePath()
							if (path !== LOGIN_PATH && !isAnonymousFriendlyPage(path)) redirectToLogin(getPendingEntryPath())
						}
						return
					}
					return this.startWechatOAuth()
				})
				.catch(() => {
					this.hideWechatAuthLoading()
				})
				.finally(() => {
					this._oaStarting = false
				})
		},

		async startWechatOAuth() {
			// #ifdef H5
			const userStore = useUserStore()
			if (!userStore.companyId || typeof window === 'undefined') return

			try {
				const redirectUri = buildWechatOAuthRedirectUri(userStore.companyId)
				// 一次性随机 state 存 sessionStorage，回调页比对，不一致直接拒绝（XS / RS P1-H1：防登录 CSRF 把别人的微信绑到本账号）
				const res = await getWechatAuthorizeUrl({
					company_id: userStore.companyId,
					redirect_uri: redirectUri,
					state: createOAuthState(),
					scope: 'snsapi_base'
				})
				const url = res?.authorize_url || ''
				markWechatOaTried(true)
				// 授权地址只认微信的 https 授权页（XS / RS P1-H2）
				if (url && safeAssignLocation(url, { hosts: ['open.weixin.qq.com'] })) {
					return
				}
				this.hideWechatAuthLoading()
				redirectToLogin()
			} catch (e) {
				// 该企业没配公众号等：记下来不再自动重试，回到账号登录
				console.error('[wechat-oauth]', e)
				markWechatOaTried(true)
				this.hideWechatAuthLoading()
				redirectToLogin()
			}
			// #endif
		},

		showSubscriptionModal({ title, content }) {
			return new Promise((resolve) => {
				uni.showModal({
					title: title || '提示',
					content: content || '',
					showCancel: false,
					success: () => resolve(),
					fail: () => resolve()
				})
			})
		},

		async refreshRuntimeGate(options = {}) {
			const { showGraceModal = false } = options
			const userStore = useUserStore()
			if (!userStore.token || !userStore.companyId) {
				return { ok: true }
			}

			const subscriptionStore = useSubscriptionStore()
			try {
				const subscription = await refreshSubscription()
				const blockReason = getSubscriptionBlockReason(subscription)
				if (blockReason) {
					subscriptionStore.clearSubscription()
					const modal = getSubscriptionBlockModal(subscription, blockReason)
					await this.showSubscriptionModal(modal)
					return { ok: false, reason: blockReason }
				}

				if (showGraceModal && isSubscriptionGrace(subscription)) {
					await this.showSubscriptionModal(getSubscriptionGraceModal(subscription))
				}
			} catch (e) {
				subscriptionStore.clearSubscription()
				await this.showSubscriptionModal({
					title: '提示',
					content: '无法验证企业套餐状态，请稍后重试。'
				})
				return { ok: false, reason: 'invalid' }
			}

			try {
				await refreshAccessibleSystems()
			} catch (e) {
				// 保留缓存列表，避免刷新失败导致首页空白
			}

			return { ok: true }
		},

		async restoreSession() {
			const userStore = useUserStore()
			if (!userStore.token) return false

			try {
				const meRes = await getMe()
				const userInfo = meRes.user || meRes.userInfo || meRes

				userStore.setAuthSession({
					token: userStore.token,
					userInfo,
					companyInfo: meRes.company || meRes.companyInfo || null
				})

				// #ifdef MP-WEIXIN
				// 微信小程序：把 openid 绑到当前用户（订阅消息推送用）。全静默，不阻塞会话恢复
				syncMpSession().catch(() => undefined)
				// #endif

				const avatarTask = prefetchUserAvatar(userInfo)
					.then((url) => {
						userStore.setAvatarUrl(url)
					})
					.catch(() => {
						userStore.setAvatarUrl(DEFAULT_AVATAR)
					})

				const subscriptionStore = useSubscriptionStore()
				let subscription = null
				try {
					subscription = await refreshSubscription()
				} catch (e) {
					subscriptionStore.clearSubscription()
					await this.showSubscriptionModal({
						title: '提示',
						content: '无法验证企业套餐状态，请稍后重试。'
					})
					return false
				}

				const blockReason = getSubscriptionBlockReason(subscription)
				if (blockReason) {
					subscriptionStore.clearSubscription()
					await this.showSubscriptionModal(getSubscriptionBlockModal(subscription, blockReason))
					return false
				}

				if (isSubscriptionGrace(subscription)) {
					await this.showSubscriptionModal(getSubscriptionGraceModal(subscription))
				}

				// 移动端暂不使用 GET /api/v1/users/menu（PC 端专用），需要时再放开
				// const menuStore = useMenuStore()
				// try {
				// 	const menuData = await getUserMenu()
				// 	const menus = Array.isArray(menuData) ? menuData : (menuData?.menus || [])
				// 	menuStore.setMenus(menus)
				// } catch (e) {
				// 	menuStore.setMenus([])
				// }

				const systemStore = useSystemStore()
				try {
					await refreshAccessibleSystems()
				} catch (e) {
					systemStore.setSystems([])
				}

				await avatarTask

				return true
			} catch (e) {
				uni.showToast({
					title: '登录已过期，请重新登录',
					icon: 'none'
				})
				userStore.clearAuth()
				resetMpBridgeCache()
				// 具体跳转交给调用方（onLaunch：小程序回首页游客态 / H5 跳登录；登录页自行处理）
				return false
			}
		}
	}
}
</script>

<style>
	/* 全局字体与正文基准 */
	page {
		font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Hiragino Sans GB',
			'Microsoft YaHei', 'Helvetica Neue', Helvetica, Arial, sans-serif;
		font-size: 28rpx;
		line-height: 1.5;
		color: #323233;
		-webkit-font-smoothing: antialiased;
	}

	/* #ifdef H5 */
	/* 手机浏览器：不随系统 / 微信字体设置缩放（应用自带「大字版」），去掉点击高亮，禁止整页橡皮筋带动下拉刷新 */
	html,
	body {
		-webkit-text-size-adjust: 100%;
		text-size-adjust: 100%;
		-webkit-tap-highlight-color: transparent;
		overscroll-behavior-y: none;
		background: #f4f6fb;
	}
	/* #endif */

	/* H5：toast / modal 需高于业务 Bottom Sheet（常见 1200~3000） */
	uni-toast,
	uni-modal,
	.uni-toast,
	.uni-sample-toast {
		z-index: 10050 !important;
	}
</style>
