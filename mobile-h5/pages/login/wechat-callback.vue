<template>
	<view class="callback-page" />
</template>

<script setup>
import { onLoad } from '@dcloudio/uni-app'
import { wechatOaLogin } from '@/api/auth.js'
import { useUserStore } from '@/store/user.js'
import {
	LOGIN_PATH,
	redirectToInvalidLink,
	redirectToLogin,
	syncCidToUrl,
	WECHAT_BIND_PATH,
	isWeChatBrowser,
	mustChangePassword,
	redirectToChangePassword,
	resolvePostLoginUrl,
	markWechatOaTried,
	shouldSkipPasswordLogin
} from '@/router/guard.js'
import {
	hasOAuthCodeInUrl,
	stripOAuthCodeFromUrl,
	getOAuthStateFromUrl,
	consumeOAuthState,
	setSessionBindTicket
} from '@/utils/core/h5-url.js'
import { removeStorage, STORAGE_KEYS } from '@/utils/core/storage.js'

const userStore = useUserStore()

function hideAuthLoading() {
	const app = getApp()
	if (app && typeof app.hideWechatAuthLoading === 'function') {
		app.hideWechatAuthLoading()
	}
}

/** 公众号登录失败：说明原因，然后回到账号登录（本次打开页面不再自动走公众号授权） */
function showAuthError(message) {
	hideAuthLoading()
	markWechatOaTried(true)
	stripOAuthCodeFromUrl()
	uni.showModal({
		title: '微信登录失败',
		content: `${message || '微信登录失败'}\n可以改用账号密码登录。`,
		showCancel: false,
		confirmText: '账号登录',
		complete: () => {
			uni.reLaunch({ url: LOGIN_PATH })
		}
	})
}

function parseOAuthParams(options = {}) {
	let code = options.code ? String(options.code) : ''
	const state = getOAuthStateFromUrl() || (options.state ? String(options.state) : '')

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const search = new URLSearchParams(window.location.search || '')
		if (!code) code = search.get('code') || ''

		const hash = window.location.hash || ''
		const qIndex = hash.indexOf('?')
		if (qIndex >= 0) {
			const hashParams = new URLSearchParams(hash.slice(qIndex + 1))
			if (!code) code = hashParams.get('code') || ''
		}
	}
	// #endif

	return { code, state }
}

async function handleBootWithoutCode() {
	if (userStore.token) {
		const app = getApp()
		const ok = app && typeof app.restoreSession === 'function'
			? await app.restoreSession()
			: false
		hideAuthLoading()
		if (ok) {
			syncCidToUrl(userStore.companyId)
			if (mustChangePassword()) {
				redirectToChangePassword(true)
				return
			}
			uni.reLaunch({ url: resolvePostLoginUrl() })
			return
		}
		redirectToLogin()
		return
	}

	if (isWeChatBrowser() && shouldSkipPasswordLogin()) {
		const app = getApp()
		if (app && typeof app.tryStartWechatOAuth === 'function') {
			app.tryStartWechatOAuth()
		}
		return
	}

	hideAuthLoading()
	uni.reLaunch({ url: LOGIN_PATH })
}

onLoad(async (options) => {
	if (!userStore.companyId) {
		hideAuthLoading()
		redirectToInvalidLink()
		return
	}

	// 是否开了公众号登录不在手机端判断（后台 h5-entry 说了算，授权入口和接口都会再拦）：
	// 这里只认「本页面刚发起授权时存的一次性 state」，没有 / 不一致 / 已用过一律拒绝，退回账号登录（XS / RS P1-H1）
	const { code, state } = parseOAuthParams(options || {})
	if (!code && !hasOAuthCodeInUrl()) {
		handleBootWithoutCode()
		return
	}

	if (!code) {
		showAuthError('未获取到微信授权 code')
		return
	}

	// state 必须是本页面刚发起授权时保存的那个（一次性）：别人发来的回调链接一律拒绝，不拿 code 去登录 / 绑定
	if (!consumeOAuthState(state)) {
		showAuthError('授权已失效或不是从本页面发起，请重新进入')
		return
	}

	try {
		const res = await wechatOaLogin({
			company_id: userStore.companyId,
			code
		})
		// code 只能用一次：用过就从地址栏去掉，免得刷新时拿旧 code 再登一次
		stripOAuthCodeFromUrl()
		markWechatOaTried(true)

		if (res?.bound === false) {
			const bindTicket = res?.bind_ticket || ''
			if (!bindTicket) {
				showAuthError('未获取到绑定凭证，请重新进入')
				return
			}
			// 绑定凭证只放 sessionStorage（关页即清），绑定页用完即删（RS H5-P2-11）
			removeStorage(STORAGE_KEYS.WECHAT_BIND_TICKET)
			setSessionBindTicket(bindTicket)
			hideAuthLoading()
			uni.reLaunch({ url: WECHAT_BIND_PATH })
			return
		}

		const token = res?.token || res?.access_token || ''
		if (!token) {
			showAuthError('登录失败：未获取到 token')
			return
		}

		userStore.setToken(token)

		const app = getApp()
		const ok = await app.restoreSession()
		if (!ok) {
			hideAuthLoading()
			return
		}
		syncCidToUrl(userStore.companyId)
		hideAuthLoading()
		if (mustChangePassword()) {
			redirectToChangePassword(true)
			return
		}
		uni.reLaunch({ url: resolvePostLoginUrl() })
	} catch (e) {
		showAuthError(e.message || '微信登录失败')
	}
})
</script>

<style scoped>
.callback-page {
	min-height: 100vh;
	background: #f5f7fb;
}
</style>
