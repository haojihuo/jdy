<template>
	<view class="page">
		<view class="page-body">
			<view v-if="isForcedMode" class="tip-banner">
				<text class="tip-banner-text">您的账号使用初始密码登录，请先修改密码后再使用系统。</text>
			</view>

			<view class="form-card">
				<view class="card-header">
					<text class="card-desc">为保障账号安全，请完成验证后设置新密码</text>
				</view>

				<!-- 身份验证 -->
				<view v-if="isForcedMode" class="form-section">
					<text class="section-title">验证当前密码</text>
					<view class="field">
						<text class="field-label">当前密码</text>
						<view class="field-control">
							<input
								v-model="currentPassword"
								class="field-input"
								:password="!showCurrentPassword"
								placeholder="请输入当前密码（初始密码）"
								placeholder-class="field-placeholder"
							/>
							<view class="field-suffix" @click="showCurrentPassword = !showCurrentPassword">
								<image class="field-eye" src="/static/images/login-eye.svg" mode="aspectFit" />
							</view>
						</view>
					</view>
				</view>

				<view v-if="!isForcedMode" class="form-section">
					<text class="section-title">身份验证</text>
					<view class="phone-bar">
						<view class="phone-bar-main">
							<image
								class="phone-bar-icon"
								src="/static/images/settings-phone.svg"
								mode="aspectFit"
							/>
							<view class="phone-bar-text">
								<text class="phone-bar-label">绑定手机号</text>
								<text class="phone-bar-value">{{ maskedPhone }}</text>
							</view>
						</view>
						<text
							class="code-link"
							:class="{ 'code-link--disabled': sendingCode || countdown > 0 || !mobile }"
							@click="handleSendCode"
						>{{ codeButtonText }}</text>
					</view>

					<view class="field">
						<text class="field-label">短信验证码</text>
						<view class="field-control">
							<input
								v-model="code"
								class="field-input"
								type="number"
								maxlength="6"
								placeholder="请输入 6 位验证码"
								placeholder-class="field-placeholder"
							/>
						</view>
						<text v-if="codeSent" class="field-hint field-hint--primary">验证码已发送至 {{ maskedPhone }}</text>
					</view>
				</view>

				<!-- 新密码 -->
				<view class="form-section form-section--last">
					<text class="section-title">设置新密码</text>

					<view class="field">
						<text class="field-label">新密码</text>
						<view class="field-control">
							<input
								v-model="password"
								class="field-input"
								:password="!showPassword"
								placeholder="请输入新密码"
								placeholder-class="field-placeholder"
							/>
							<view class="field-suffix" @click="showPassword = !showPassword">
								<image class="field-eye" src="/static/images/login-eye.svg" mode="aspectFit" />
							</view>
						</view>
					</view>

					<view class="field">
						<text class="field-label">确认密码</text>
						<view class="field-control">
							<input
								v-model="confirmPassword"
								class="field-input"
								:password="!showConfirmPassword"
								placeholder="请再次输入新密码"
								placeholder-class="field-placeholder"
								confirm-type="go"
								@confirm="handleSubmit"
								@keyup.enter="handleSubmit"
							/>
							<view class="field-suffix" @click="showConfirmPassword = !showConfirmPassword">
								<image class="field-eye" src="/static/images/login-eye.svg" mode="aspectFit" />
							</view>
						</view>
						<text class="field-hint">6-18 位，支持字母、数字和下划线</text>
					</view>
				</view>
			</view>

			<button
				class="submit-btn"
				type="primary"
				:disabled="submitting"
				@click="handleSubmit"
			>{{ submitting ? '提交中...' : '确认修改' }}</button>

			<view class="security-tip">
				<text class="security-tip-text">· 修改成功后需使用新密码重新登录</text>
				<text class="security-tip-text">· 请勿使用过于简单或与旧密码相同的密码</text>
			</view>
		</view>
	</view>
</template>

<script setup>
import { computed, onUnmounted, ref } from 'vue'
import { onBackPress, onLoad, onShow, onUnload } from '@dcloudio/uni-app'
import {
	changePassword,
	changePasswordByCurrent,
	getMe,
	logout,
	sendSms
} from '@/api/auth.js'
import { useUserStore } from '@/store/user.js'
import { useMenuStore } from '@/store/menu.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useSystemStore } from '@/store/system.js'
import { mustChangePassword, redirectAfterLogout } from '@/router/guard.js'

const PASSWORD_REG = /^\w{6,18}$/
const COUNTDOWN_SECONDS = 60

const userStore = useUserStore()
const menuStore = useMenuStore()
const subscriptionStore = useSubscriptionStore()
const systemStore = useSystemStore()

const isForcedMode = ref(false)
const mobile = ref('')
const currentPassword = ref('')
const code = ref('')
const password = ref('')
const confirmPassword = ref('')
const showCurrentPassword = ref(false)
const showPassword = ref(false)
const showConfirmPassword = ref(false)
const sendingCode = ref(false)
const submitting = ref(false)
const codeSent = ref(false)
const countdown = ref(0)

let countdownTimer = null

const maskedPhone = computed(() => {
	const text = String(mobile.value || '').trim()
	if (!text) return '—'
	if (text.length < 7) return text
	return `${text.slice(0, 3)}****${text.slice(-4)}`
})

const codeButtonText = computed(() => {
	if (sendingCode.value) return '发送中...'
	if (countdown.value > 0) return `${countdown.value}s 后重发`
	return '获取验证码'
})

onLoad((options) => {
	isForcedMode.value = options?.forced === '1' || mustChangePassword()
	initMobile()
})

onShow(() => {
	setPageBackground('#f5f6f8')
})

onUnload(() => {
	setPageBackground('')
})

onBackPress(() => isForcedMode.value)

onUnmounted(() => {
	stopCountdown()
})

function initMobile() {
	const info = userStore.userInfo || {}
	mobile.value = String(info.tel || info.mobile || info.phone || '').trim()
}

function setPageBackground(color) {
	// #ifdef H5
	if (typeof document === 'undefined') return
	document.body.style.backgroundColor = color
	const appEl = document.getElementById('app')
	if (appEl) appEl.style.backgroundColor = color
	document.querySelectorAll('uni-page-wrapper, uni-page-body').forEach((el) => {
		el.style.backgroundColor = color
	})
	const pageHead = document.querySelector('uni-page-head, .uni-page-head')
	if (pageHead) {
		pageHead.style.borderBottom = color ? 'none' : ''
		pageHead.style.boxShadow = color ? 'none' : ''
	}
	// #endif
}

function stopCountdown() {
	if (countdownTimer) {
		clearInterval(countdownTimer)
		countdownTimer = null
	}
	countdown.value = 0
}

function startCountdown(seconds = COUNTDOWN_SECONDS) {
	stopCountdown()
	countdown.value = seconds
	countdownTimer = setInterval(() => {
		if (countdown.value <= 1) {
			stopCountdown()
			return
		}
		countdown.value -= 1
	}, 1000)
}

function validatePassword(text) {
	return PASSWORD_REG.test(String(text || ''))
}

function validateForm() {
	if (isForcedMode.value) {
		if (!currentPassword.value) {
			uni.showToast({ title: '请输入当前密码', icon: 'none' })
			return false
		}
	} else {
		if (!mobile.value || mobile.value.length !== 11) {
			uni.showToast({ title: '未获取到绑定手机号', icon: 'none' })
			return false
		}
		if (!code.value || code.value.length !== 6) {
			uni.showToast({ title: '请输入6位验证码', icon: 'none' })
			return false
		}
	}

	if (!validatePassword(password.value)) {
		uni.showToast({ title: '新密码需为6-18位字母、数字或下划线', icon: 'none' })
		return false
	}

	if (password.value !== confirmPassword.value) {
		uni.showToast({ title: '两次输入的密码不一致', icon: 'none' })
		return false
	}

	return true
}

async function handleSendCode() {
	if (sendingCode.value || countdown.value > 0 || !mobile.value) return
	if (mobile.value.length !== 11) {
		uni.showToast({ title: '手机号格式不正确', icon: 'none' })
		return
	}

	sendingCode.value = true
	try {
		await sendSms({
			mobile: mobile.value,
			scene: 'change_password'
		})
		codeSent.value = true
		startCountdown()
		uni.showToast({ title: '验证码已发送', icon: 'none' })
	} catch (err) {
		uni.showToast({ title: err.message || '验证码发送失败', icon: 'none' })
	} finally {
		sendingCode.value = false
	}
}

async function clearSessionAndRedirect() {
	stopCountdown()
	try {
		await logout()
	} catch (e) {
		// 即使接口失败也继续清除本地状态
	}
	userStore.clearAuth()
	menuStore.clearMenus()
	subscriptionStore.clearSubscription()
	systemStore.clearSystems()
	redirectAfterLogout()
}

async function handleSubmit() {
	if (!validateForm()) return
	if (submitting.value) return

	submitting.value = true
	try {
		if (isForcedMode.value) {
			await changePasswordByCurrent({
				current_password: currentPassword.value,
				password: password.value
			})
			const meRes = await getMe()
			const userInfo = meRes.user || meRes.userInfo || meRes
			userStore.setAuthSession({
				token: userStore.token,
				userInfo,
				companyInfo: meRes.company || meRes.companyInfo || userStore.companyInfo
			})
			uni.showToast({ title: '密码修改成功', icon: 'success' })
			setTimeout(() => {
				uni.reLaunch({ url: '/pages/home/index' })
			}, 500)
			return
		}

		await changePassword({
			mobile: mobile.value,
			code: code.value,
			password: password.value
		})
		uni.showToast({ title: '密码修改成功，请重新登录', icon: 'success' })
		setTimeout(() => {
			clearSessionAndRedirect()
		}, 800)
	} catch (err) {
		uni.showToast({ title: err.message || '修改失败', icon: 'none' })
	} finally {
		submitting.value = false
	}
}
</script>

<style scoped>
.page {
	background: #f5f6f8;
	box-sizing: border-box;
}

.page-body {
	width: 100%;
	padding: 24rpx;
	padding-bottom: calc(48rpx + env(safe-area-inset-bottom));
	box-sizing: border-box;
}

.tip-banner {
	padding: 24rpx 28rpx;
	margin-bottom: 24rpx;
	background: #fff7e8;
	border-radius: 16rpx;
}

.tip-banner-text {
	font-size: 26rpx;
	color: #ed6a0c;
	line-height: 1.6;
}

.form-card {
	padding: 32rpx 28rpx;
	background: #fff;
	border-radius: 16rpx;
	box-shadow: 0 2rpx 12rpx rgba(0, 0, 0, 0.04);
	box-sizing: border-box;
}

.card-header {
	margin-bottom: 36rpx;
}

.card-desc {
	display: block;
	font-size: 26rpx;
	color: #969799;
	line-height: 1.5;
}

.form-section {
	margin-bottom: 40rpx;
}

.form-section--last {
	margin-bottom: 0;
}

.section-title {
	display: block;
	font-size: 28rpx;
	font-weight: 600;
	color: #323233;
	line-height: 1.4;
	margin-bottom: 24rpx;
	padding-left: 16rpx;
	border-left: 6rpx solid #1989fa;
}

.phone-bar {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 24rpx 28rpx;
	margin-bottom: 28rpx;
	background: #f7f8fa;
	border-radius: 12rpx;
}

.phone-bar-main {
	display: flex;
	align-items: center;
	flex: 1;
	min-width: 0;
}

.phone-bar-icon {
	width: 40rpx;
	height: 40rpx;
	flex-shrink: 0;
	margin-right: 20rpx;
	opacity: 0.75;
}

.phone-bar-text {
	flex: 1;
	min-width: 0;
}

.phone-bar-label {
	display: block;
	font-size: 22rpx;
	color: #969799;
	line-height: 1.4;
	margin-bottom: 6rpx;
}

.phone-bar-value {
	display: block;
	font-size: 32rpx;
	font-weight: 500;
	color: #323233;
	line-height: 1.4;
	letter-spacing: 1rpx;
}

.code-link {
	flex-shrink: 0;
	margin-left: 20rpx;
	font-size: 26rpx;
	color: #1989fa;
	line-height: 1.4;
}

.code-link--disabled {
	color: #c8c9cc;
}

.field {
	margin-bottom: 28rpx;
}

.field:last-child {
	margin-bottom: 0;
}

.field-label {
	display: block;
	font-size: 26rpx;
	color: #646566;
	line-height: 1.4;
	margin-bottom: 16rpx;
}

.field-control {
	display: flex;
	align-items: center;
	height: 96rpx;
	padding: 0 24rpx;
	background: #f7f8fa;
	border-radius: 12rpx;
	border: 1px solid transparent;
	box-sizing: border-box;
	transition: border-color 0.2s, background 0.2s;
}

.field-control:focus-within {
	background: #fff;
	border-color: #1989fa;
	box-shadow: 0 0 0 2rpx rgba(25, 137, 250, 0.1);
}

.field-input {
	flex: 1;
	min-width: 0;
	height: 96rpx;
	font-size: 30rpx;
	color: #323233;
	line-height: 96rpx;
	background: transparent;
}

.field-suffix {
	flex-shrink: 0;
	width: 56rpx;
	height: 56rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-left: 8rpx;
}

.field-eye {
	width: 36rpx;
	height: 36rpx;
	opacity: 0.45;
}

.field-placeholder {
	color: #c8c9cc;
	font-size: 30rpx;
}

.field-hint {
	display: block;
	margin-top: 12rpx;
	font-size: 24rpx;
	color: #969799;
	line-height: 1.5;
}

.field-hint--primary {
	color: #1989fa;
}

.submit-btn {
	width: 100%;
	height: 96rpx;
	line-height: 96rpx;
	margin-top: 40rpx;
	font-size: 32rpx;
	font-weight: 500;
	border-radius: 48rpx;
	background: linear-gradient(135deg, #1989fa 0%, #0066cc 100%);
	color: #fff;
	border: none;
	box-shadow: 0 8rpx 24rpx rgba(25, 137, 250, 0.28);
}

.submit-btn::after {
	border: none;
}

.submit-btn[disabled] {
	opacity: 0.65;
	box-shadow: none;
}

.security-tip {
	margin-top: 32rpx;
	padding: 0 8rpx;
}

.security-tip-text {
	display: block;
	font-size: 24rpx;
	color: #969799;
	line-height: 1.8;
}

@media screen and (min-width: 768px) {
	.page-body {
		max-width: 480px;
		margin: 0 auto;
		padding: 32px 16px 48px;
	}

	.tip-banner {
		margin-bottom: 16px;
		padding: 14px 18px;
		border-radius: 10px;
	}

	.tip-banner-text {
		font-size: 14px;
	}

	.form-card {
		padding: 28px 24px;
		border-radius: 16px;
	}

	.card-header {
		margin-bottom: 24px;
	}

	.card-desc {
		font-size: 14px;
	}

	.form-section {
		margin-bottom: 28px;
	}

	.section-title {
		font-size: 15px;
		margin-bottom: 16px;
		padding-left: 10px;
		border-left-width: 3px;
	}

	.phone-bar {
		padding: 14px 18px;
		margin-bottom: 18px;
		border-radius: 8px;
	}

	.phone-bar-icon {
		width: 20px;
		height: 20px;
		margin-right: 12px;
	}

	.phone-bar-label {
		font-size: 12px;
		margin-bottom: 4px;
	}

	.phone-bar-value {
		font-size: 16px;
	}

	.code-link {
		font-size: 14px;
		margin-left: 12px;
	}

	.field {
		margin-bottom: 18px;
	}

	.field-label {
		font-size: 14px;
		margin-bottom: 8px;
	}

	.field-control {
		height: 48px;
		padding: 0 14px;
		border-radius: 8px;
	}

	.field-input {
		height: 48px;
		font-size: 15px;
		line-height: 48px;
	}

	.field-suffix {
		width: 32px;
		height: 32px;
	}

	.field-eye {
		width: 18px;
		height: 18px;
	}

	.field-placeholder {
		font-size: 15px;
	}

	.field-hint {
		font-size: 13px;
		margin-top: 8px;
	}

	.submit-btn {
		height: 48px;
		line-height: 48px;
		margin-top: 24px;
		font-size: 16px;
		border-radius: 24px;
	}

	.security-tip {
		margin-top: 20px;
	}

	.security-tip-text {
		font-size: 13px;
	}
}
</style>

<style>
page {
	background-color: #f5f6f8;
}
</style>
