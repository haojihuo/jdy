<template>
	<view class="bind-page">
		<view class="bind-header">
			<text class="bind-title">第一次进来，请确认一下是你本人</text>
			<text class="bind-desc">输入你平时登录系统用的手机号和密码，只需要输入这一次。以后从公众号点进来，会直接进入，不用再输入。</text>
		</view>

		<view class="bind-form">
			<view class="form-item">
				<text class="form-label">手机号（登录系统用的那个）</text>
				<input
					v-model="mobile"
					class="form-input"
					type="number"
					maxlength="11"
					placeholder="输入 11 位手机号"
				/>
			</view>
			<view class="form-item">
				<text class="form-label">登录密码</text>
				<input
					v-model="password"
					class="form-input"
					:password="true"
					placeholder="输入登录密码"
				/>
			</view>
		</view>

		<view class="bind-action">
			<button
				class="bind-btn"
				type="primary"
				:disabled="loading"
				@click="handleBindLogin"
			>{{ loading ? '正在确认…' : '确认并进入' }}</button>
			<text class="bind-tip">忘记密码或登录不了？请联系你们公司的管理员。</text>
		</view>
	</view>
</template>

<script setup>
import { ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { wechatOaBindLogin } from '@/api/auth.js'
import { useUserStore } from '@/store/user.js'
import { INVALID_LINK_MESSAGE, redirectToInvalidLink, syncCidToUrl, mustChangePassword, redirectToChangePassword, resolvePostLoginUrl } from '@/router/guard.js'
import { removeStorage, STORAGE_KEYS } from '@/utils/core/storage.js'
import { getSessionBindTicket, clearSessionBindTicket } from '@/utils/core/h5-url.js'

const userStore = useUserStore()

const mobile = ref('')
const password = ref('')
const loading = ref(false)
const bindTicket = ref('')

function validate() {
	if (!mobile.value || mobile.value.length !== 11) {
		uni.showToast({ title: '请输入 11 位手机号', icon: 'none' })
		return false
	}
	if (!password.value) {
		uni.showToast({ title: '请输入登录密码', icon: 'none' })
		return false
	}
	return true
}

onLoad(() => {
	const app = getApp()
	if (app && typeof app.hideWechatAuthLoading === 'function') {
		app.hideWechatAuthLoading()
	}

	if (!userStore.companyId) {
		redirectToInvalidLink()
		return
	}

	// 绑定凭证只在 sessionStorage（RS H5-P2-11）；顺手清掉旧版本留在 localStorage 里的
	removeStorage(STORAGE_KEYS.WECHAT_BIND_TICKET)
	const ticket = getSessionBindTicket()
	if (!ticket) {
		uni.showToast({ title: '页面已过期，请从公众号菜单重新进入', icon: 'none', duration: 3000 })
		const app = getApp()
		if (app && typeof app.tryStartWechatOAuth === 'function') {
			app.tryStartWechatOAuth()
		}
		return
	}
	bindTicket.value = ticket
})

async function handleBindLogin() {
	if (!validate()) return
	if (loading.value) return
	if (!userStore.companyId) {
		uni.showToast({ title: INVALID_LINK_MESSAGE, icon: 'none' })
		return
	}
	if (!bindTicket.value) {
		uni.showToast({ title: '页面已过期，请从公众号菜单重新进入', icon: 'none', duration: 3000 })
		return
	}

	loading.value = true

	try {
		const res = await wechatOaBindLogin({
			company_id: userStore.companyId,
			bind_ticket: bindTicket.value,
			mobile: mobile.value,
			password: password.value
		})

		clearSessionBindTicket()

		const token = res?.token || res?.access_token || ''
		if (!token) {
			uni.showToast({ title: '没能进入，请稍后再试', icon: 'none' })
			return
		}

		userStore.setToken(token)

		const app = getApp()
		const ok = await app.restoreSession()
		if (!ok) return
		syncCidToUrl(userStore.companyId)
		if (mustChangePassword()) {
			redirectToChangePassword(true)
			return
		}
		uni.reLaunch({ url: resolvePostLoginUrl() })
	} catch (err) {
		const msg = err.message || '没能进入，请检查手机号和密码后再试'
		uni.showToast({ title: msg, icon: 'none' })
	} finally {
		loading.value = false
	}
}
</script>

<style scoped>
.bind-page {
	min-height: 100vh;
	background: #fff;
	padding: 0 64rpx;
	box-sizing: border-box;
}

.bind-header {
	padding-top: calc(env(safe-area-inset-top) + 120rpx);
	padding-bottom: 60rpx;
}

.bind-title {
	display: block;
	font-size: 48rpx;
	font-weight: 600;
	color: #323233;
	margin-bottom: 16rpx;
}

.bind-desc {
	display: block;
	font-size: 28rpx;
	line-height: 1.6;
	color: #969799;
}

.bind-form {
	padding-bottom: 60rpx;
}

.form-item {
	border-bottom: 1px solid #ebedf0;
	padding: 28rpx 0;
}

.form-label {
	display: block;
	font-size: 28rpx;
	color: #646566;
	margin-bottom: 16rpx;
}

.form-input {
	width: 100%;
	height: 80rpx;
	font-size: 32rpx;
	color: #323233;
}

.bind-action {
	padding-top: 20rpx;
}

.bind-tip {
	display: block;
	margin-top: 28rpx;
	font-size: 26rpx;
	line-height: 1.6;
	color: #969799;
	text-align: center;
}

.bind-btn {
	width: 100%;
	height: 96rpx;
	line-height: 96rpx;
	font-size: 32rpx;
	border-radius: 12rpx;
	background: #1989fa;
	color: #fff;
	border: none;
}
</style>
