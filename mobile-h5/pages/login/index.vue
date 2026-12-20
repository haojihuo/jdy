<template>
	<view class="login-page">
		<image
			class="login-bg login-bg--mobile"
			src="/static/images/login_bg2.jpg"
			mode="aspectFill"
		/>
		<image
			class="login-bg login-bg--desktop"
			src="/static/images/login_bg1.jpg"
			mode="aspectFill"
		/>
		<view class="login-overlay" />

		<view class="login-panel">
			<view class="login-brand">
				<text class="login-title">{{ panelTitle }}</text>
				<text class="login-subtitle">{{ panelSubtitle }}</text>
			</view>

			<!-- 多企业：选择要进入的企业 -->
			<view v-if="step === 'company'" class="company-list">
				<view
					v-for="item in companyOptions"
					:key="item.company_id"
					class="company-item"
					:class="{ 'company-item--active': String(item.company_id) === String(selectedCompanyId) }"
					@click="selectedCompanyId = String(item.company_id)"
				>
					<text class="company-item-name">{{ item.company_name || ('企业 ' + item.company_id) }}</text>
					<text v-if="switchMode && String(item.company_id) === String(currentCompanyId)" class="company-item-current">当前</text>
					<text v-if="String(item.company_id) === String(selectedCompanyId)" class="company-item-check">✓</text>
				</view>
				<view class="company-back" @click="backToAccount">
					<text class="company-back-text">返回重新输入账号</text>
				</view>
			</view>

			<!-- 忘记密码：短信验证码重置 -->
			<view v-else-if="step === 'reset'" class="login-form">
				<view class="form-row">
					<image class="form-row-icon" src="/static/images/settings-phone.svg" mode="aspectFit" />
					<input v-model="mobile" class="form-row-input" type="number" maxlength="11" placeholder="请输入手机号" placeholder-class="form-placeholder" />
				</view>
				<view class="form-row">
					<image class="form-row-icon" src="/static/images/shield.svg" mode="aspectFit" />
					<input v-model="smsCode" class="form-row-input" type="number" maxlength="6" placeholder="短信验证码" placeholder-class="form-placeholder" />
					<view class="sms-btn" :class="{ 'sms-btn--disabled': smsCountdown > 0 || smsSending }" @click="sendCode('reset_password')">
						<text class="sms-btn-text">{{ smsCountdown > 0 ? smsCountdown + 's 后重发' : '获取验证码' }}</text>
					</view>
				</view>
				<view class="form-row">
					<image class="form-row-icon" src="/static/images/login-lock.svg" mode="aspectFit" />
					<input v-model="newPassword" class="form-row-input" :password="!showPassword" maxlength="18" placeholder="新密码（6-18 位字母、数字或下划线）" placeholder-class="form-placeholder" />
					<view class="form-eye" @click="togglePassword">
						<image class="form-eye-icon" src="/static/images/login-eye.svg" mode="aspectFit" />
					</view>
				</view>
				<view class="link-row">
					<text class="link-text" @click="goStep('account')">返回登录</text>
				</view>
			</view>

			<view v-else class="login-form">
				<view v-if="smsLoginEnabled" class="mode-tabs">
					<view class="mode-tab" :class="{ 'mode-tab--active': mode === 'password' }" @click="mode = 'password'">
						<text class="mode-tab-text">密码登录</text>
					</view>
					<view class="mode-tab" :class="{ 'mode-tab--active': mode === 'sms' }" @click="mode = 'sms'">
						<text class="mode-tab-text">验证码登录</text>
					</view>
				</view>

				<view class="form-row">
					<image
						class="form-row-icon"
						src="/static/images/settings-phone.svg"
						mode="aspectFit"
					/>
					<input
						v-model="mobile"
						class="form-row-input"
						type="number"
						maxlength="11"
						placeholder="请输入手机号"
						placeholder-class="form-placeholder"
					/>
				</view>

				<view v-if="mode === 'sms'" class="form-row">
					<image class="form-row-icon" src="/static/images/shield.svg" mode="aspectFit" />
					<input
						v-model="smsCode"
						class="form-row-input"
						type="number"
						maxlength="6"
						placeholder="短信验证码"
						placeholder-class="form-placeholder"
						confirm-type="go"
						@confirm="handleLogin"
					/>
					<view class="sms-btn" :class="{ 'sms-btn--disabled': smsCountdown > 0 || smsSending }" @click="sendCode('login')">
						<text class="sms-btn-text">{{ smsCountdown > 0 ? smsCountdown + 's 后重发' : '获取验证码' }}</text>
					</view>
				</view>

				<view v-else class="form-row">
					<image
						class="form-row-icon"
						src="/static/images/login-lock.svg"
						mode="aspectFit"
					/>
					<input
						v-model="password"
						class="form-row-input"
						:password="!showPassword"
						placeholder="请输入密码"
						placeholder-class="form-placeholder"
						confirm-type="go"
						@confirm="handleLogin"
						@keyup.enter="handleLogin"
					/>
					<view class="form-eye" @click="togglePassword">
						<image
							class="form-eye-icon"
							src="/static/images/login-eye.svg"
							mode="aspectFit"
						/>
					</view>
				</view>

				<view class="remember-row">
					<view class="remember-left" @click="toggleRemember">
						<view class="remember-check" :class="{ 'remember-check--active': rememberAccount }">
							<text v-if="rememberAccount" class="remember-check-mark">✓</text>
						</view>
						<text class="remember-text">记住账号</text>
					</view>
					<text v-if="mode === 'password' && resetPasswordEnabled" class="link-text" @click="goStep('reset')">忘记密码？</text>
				</view>
			</view>

			<button
				class="login-btn"
				type="primary"
				:disabled="loading || (step === 'company' && !selectedCompanyId)"
				@click="handlePrimary"
			>{{ primaryText }}</button>

			<view v-if="step === 'account' && showWechatOa" class="oa-row" @click="startWechatOa">
				<text class="oa-text">微信一键登录</text>
			</view>
			<view v-if="switchMode && step !== 'company'" class="link-row link-row--center">
				<text class="link-text" @click="cancelSwitch">取消，返回</text>
			</view>
		</view>
	</view>
</template>

<script setup>
import { ref, computed, onUnmounted } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import {
	login,
	loginCompanies,
	loginCompaniesBySms,
	loginBySms,
	logout,
	sendAuthSmsCode,
	resetPassword
} from '@/api/auth.js'
import { useUserStore } from '@/store/user.js'
import {
	INVALID_LINK_MESSAGE,
	syncCidToUrl,
	mustChangePassword,
	redirectToChangePassword,
	resolvePostLoginUrl,
	getLaunchCid,
	canUseWechatOaLogin,
	ensureWechatOaEntry,
	markWechatOaTried,
	HOME_PATH
} from '@/router/guard.js'
import { getConfigFlag } from '@/utils/core/config.js'
import { resetMpBridgeCache } from '@/utils/mp/mp-bridge.js'
import { clearOrgServiceCache } from '@/utils/org/org-service.js'
import { useMenuStore } from '@/store/menu.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useSystemStore } from '@/store/system.js'
import {
	getStorageJSON,
	setStorageJSON,
	removeStorage,
	STORAGE_KEYS
} from '@/utils/core/storage.js'

const userStore = useUserStore()

const mobile = ref('')
const password = ref('')
const smsCode = ref('')
const newPassword = ref('')
const loading = ref(false)
const showPassword = ref(false)
const rememberAccount = ref(false)

/** 'password' 账号密码；'sms' 短信验证码（SL 包接口 /auth/sms/*，app-config.js 的 SMS_LOGIN 打开才显示） */
const mode = ref('password')
const smsLoginEnabled = getConfigFlag('SMS_LOGIN')
/** 忘记密码（短信重置，SL 包接口 /auth/sms/reset-password）。默认不显示，服务器开了 JDY2_SMS_RESET_PASSWORD 后把 app-config.js 的 SMS_RESET_PASSWORD 改 true */
const resetPasswordEnabled = getConfigFlag('SMS_RESET_PASSWORD')

/** 'account' 输入账号；'company' 账号属于多家企业时选择企业；'reset' 忘记密码（短信重置） */
const step = ref('account')
const companyOptions = ref([])
const selectedCompanyId = ref('')
/** 短信登录第 1 步拿到的一次性票据（选企业后用它换 token） */
let smsLoginTicket = ''

/** 切换企业（「我的」/「设置」进来，带 ?switch=1）：旧会话保留到新企业登录成功，成功后作废旧 token */
const switchMode = ref(false)
const currentCompanyId = ref('')

/** 上次成功进入的企业：入口链接没带 cid 时作为默认选项 */
const LAST_COMPANY_KEY = 'last_company_id'

const showWechatOa = ref(false)

const panelTitle = computed(() => {
	if (step.value === 'company') return '选择企业'
	if (step.value === 'reset') return '重置密码'
	return switchMode.value ? '切换企业' : '账号登录'
})
const panelSubtitle = computed(() => {
	if (step.value === 'company') return '该账号属于多家企业，请选择要进入的企业'
	if (step.value === 'reset') return '用手机收到的验证码设置新密码'
	return switchMode.value ? '请再验证一次身份，然后选择要进入的企业' : '欢迎使用企业办公平台'
})
const primaryText = computed(() => {
	if (loading.value) return step.value === 'reset' ? '提交中...' : '登录中...'
	if (step.value === 'company') return '进入企业'
	if (step.value === 'reset') return '重置密码并登录'
	return '登 录'
})

onLoad((options = {}) => {
	const saved = getStorageJSON(STORAGE_KEYS.LOGIN_REMEMBER, null)
	if (saved?.remember && saved?.mobile) {
		rememberAccount.value = true
		mobile.value = String(saved.mobile)
	}
	if (String(options.switch || '') === '1' && userStore.token) {
		switchMode.value = true
		currentCompanyId.value = String(userStore.companyId || '')
		const info = userStore.userInfo || {}
		const m = String(info.mobile || info.phone || info.username || '')
		if (/^1\d{10}$/.test(m)) mobile.value = m
	}
	// 微信里且入口带 cid 才问后台该企业有没有开公众号登录（2 秒超时按没开）；普通浏览器不查、不显示
	if (!switchMode.value) {
		ensureWechatOaEntry().then(() => {
			showWechatOa.value = !switchMode.value && canUseWechatOaLogin()
		})
	}
})

/* ---------- 短信验证码 ---------- */
const smsCountdown = ref(0)
const smsSending = ref(false)
let smsTimer = null

function startCountdown(seconds = 60) {
	smsCountdown.value = seconds
	clearInterval(smsTimer)
	smsTimer = setInterval(() => {
		smsCountdown.value -= 1
		if (smsCountdown.value <= 0) {
			clearInterval(smsTimer)
			smsTimer = null
		}
	}, 1000)
}

onUnmounted(() => clearInterval(smsTimer))

function isMobileValid() {
	return /^1\d{10}$/.test(String(mobile.value || ''))
}

/** 短信相关错误的提示文字：通道没配置统一显示「短信服务未开通」 */
function smsErrorText(err, fallback) {
	if (err && err.code === 'SMS_CHANNEL_UNAVAILABLE') return '短信服务未开通'
	return (err && err.message) || fallback
}

async function sendCode(scene) {
	if (smsCountdown.value > 0 || smsSending.value) return
	if (!isMobileValid()) {
		uni.showToast({ title: '请输入正确的手机号', icon: 'none' })
		return
	}
	smsSending.value = true
	try {
		// SL 包接口：无论号码是否注册都回同一句话（不泄露是否注册），冷却秒数以服务器为准
		const res = await sendAuthSmsCode({ mobile: mobile.value, scene })
		uni.showToast({ title: (res && res.message) || '如该手机号已注册，将收到短信验证码', icon: 'none' })
		startCountdown(Number(res && res.resend_in) > 0 ? Number(res.resend_in) : 60)
	} catch (err) {
		uni.showToast({ title: smsErrorText(err, '验证码发送失败'), icon: 'none' })
		const retry = Number(err && err.body && err.body.retry_after)
		if (err && err.code === 'SMS_TOO_FREQUENT' && retry > 0 && retry <= 300) startCountdown(retry)
	} finally {
		smsSending.value = false
	}
}

/* ---------- 表单 ---------- */
function togglePassword() {
	showPassword.value = !showPassword.value
}

function toggleRemember() {
	rememberAccount.value = !rememberAccount.value
	if (!rememberAccount.value) {
		removeStorage(STORAGE_KEYS.LOGIN_REMEMBER)
	}
}

function persistRememberAccount() {
	if (rememberAccount.value && mobile.value) {
		setStorageJSON(STORAGE_KEYS.LOGIN_REMEMBER, {
			remember: true,
			mobile: mobile.value
		})
		return
	}
	removeStorage(STORAGE_KEYS.LOGIN_REMEMBER)
}

function validate() {
	if (!isMobileValid()) {
		uni.showToast({ title: '请输入正确的手机号', icon: 'none' })
		return false
	}
	if (mode.value === 'sms') {
		if (!/^\d{6}$/.test(String(smsCode.value || ''))) {
			uni.showToast({ title: '请输入 6 位短信验证码', icon: 'none' })
			return false
		}
		return true
	}
	if (!password.value) {
		uni.showToast({ title: '请输入密码', icon: 'none' })
		return false
	}
	return true
}

function goStep(next) {
	step.value = next
	smsCode.value = ''
	if (next === 'reset') newPassword.value = ''
}

function backToAccount() {
	step.value = 'account'
	companyOptions.value = []
	selectedCompanyId.value = ''
	smsLoginTicket = ''
}

function cancelSwitch() {
	uni.reLaunch({ url: '/pages/mine/index' })
}

function startWechatOa() {
	const app = getApp()
	if (!app || typeof app.startWechatOAuth !== 'function') return
	markWechatOaTried(false)
	app.showWechatAuthLoading && app.showWechatAuthLoading()
	app.startWechatOAuth()
}

/**
 * 账号 → 可进入的企业。一家直接进；入口链接带了 cid 且在列表里 → 直接进它；多家 → 选择步骤。
 * @returns {Promise<string>} 空串表示本轮不登录（已切到选择步骤或已提示）
 */
async function resolveCompanyId() {
	if (step.value === 'company') {
		return selectedCompanyId.value
	}

	let res
	if (mode.value === 'sms') {
		res = await loginCompaniesBySms({ mobile: mobile.value, code: smsCode.value })
		smsLoginTicket = String(res?.sms_login_ticket || '')
	} else {
		res = await loginCompanies({ username: mobile.value, password: password.value })
	}
	const companies = Array.isArray(res?.companies) ? res.companies : []
	const suspended = Array.isArray(res?.suspended_companies) ? res.suspended_companies : []

	if (!companies.length) {
		uni.showToast({
			title: suspended.length ? '所属企业已停用，请联系管理员' : '该账号未加入任何企业',
			icon: 'none'
		})
		return ''
	}
	const ids = companies.map((c) => String(c.company_id))
	if (companies.length === 1 && !switchMode.value) {
		return ids[0]
	}
	const launchCid = getLaunchCid()
	if (!switchMode.value && launchCid && ids.includes(launchCid)) {
		return launchCid
	}

	const last = String(uni.getStorageSync(LAST_COMPANY_KEY) || '')
	const current = currentCompanyId.value
	const preferred = [launchCid, switchMode.value ? '' : current, last].find((id) => id && ids.includes(id))
	companyOptions.value = companies
	selectedCompanyId.value = preferred || ids.find((id) => id !== current) || ids[0]
	step.value = 'company'
	return ''
}

async function issueToken(companyId) {
	if (mode.value === 'sms') {
		if (!smsLoginTicket) throw new Error('验证码已失效，请重新获取')
		return loginBySms({ sms_login_ticket: smsLoginTicket, company_id: companyId })
	}
	return login({
		username: mobile.value,
		password: password.value,
		company_id: companyId
	})
}

function handlePrimary() {
	if (step.value === 'reset') {
		handleResetPassword()
		return
	}
	handleLogin()
}

async function handleResetPassword() {
	if (loading.value) return
	if (!isMobileValid()) {
		uni.showToast({ title: '请输入正确的手机号', icon: 'none' })
		return
	}
	if (!/^\d{6}$/.test(String(smsCode.value || ''))) {
		uni.showToast({ title: '请输入 6 位短信验证码', icon: 'none' })
		return
	}
	if (!/^\w{6,18}$/.test(String(newPassword.value || ''))) {
		uni.showToast({ title: '新密码需为6-18位字母、数字或下划线', icon: 'none' })
		return
	}
	loading.value = true
	try {
		await resetPassword({ mobile: mobile.value, code: smsCode.value, password: newPassword.value })
	} catch (err) {
		if (err && err.code === 'SMS_CODE_ATTEMPTS_EXCEEDED') smsCode.value = ''
		uni.showToast({ title: smsErrorText(err, '重置失败'), icon: 'none' })
		loading.value = false
		return
	}
	loading.value = false
	uni.showToast({ title: '密码已重置', icon: 'none' })
	// 用新密码直接登录
	password.value = newPassword.value
	newPassword.value = ''
	smsCode.value = ''
	mode.value = 'password'
	step.value = 'account'
	handleLogin()
}

async function handleLogin() {
	if (step.value !== 'company' && !validate()) return
	if (loading.value) return

	loading.value = true
	const oldToken = switchMode.value ? userStore.token : ''

	try {
		const companyId = await resolveCompanyId()
		if (!companyId) return

		if (switchMode.value && companyId === currentCompanyId.value) {
			uni.showToast({ title: '已经在这家企业了', icon: 'none' })
			uni.reLaunch({ url: HOME_PATH })
			return
		}

		const loginRes = await issueToken(companyId)

		const token = loginRes.token || loginRes.access_token || ''
		if (!token) {
			uni.showToast({ title: INVALID_LINK_MESSAGE, icon: 'none' })
			return
		}

		// 新企业的会话：先清掉旧企业的用户 / 头像 / 小程序桥缓存，再写入新 token
		if (oldToken) {
			userStore.clearAuth()
			resetMpBridgeCache()
			clearOrgServiceCache()
			useMenuStore().clearMenus()
			useSubscriptionStore().clearSubscription()
			useSystemStore().clearSystems()
		}
		userStore.setCompanyId(companyId)
		uni.setStorageSync(LAST_COMPANY_KEY, companyId)
		userStore.setToken(token)
		persistRememberAccount()
		smsLoginTicket = ''
		if (oldToken && oldToken !== token) {
			logout(oldToken).catch(() => undefined)
		}

		const app = getApp()
		const ok = await app.restoreSession()
		if (!ok) return
		syncCidToUrl(userStore.companyId)
		if (mustChangePassword()) {
			redirectToChangePassword(true)
			return
		}
		uni.reLaunch({ url: switchMode.value ? HOME_PATH : resolvePostLoginUrl() })
	} catch (err) {
		const code = err && err.code
		if (code === 'SMS_LOGIN_TICKET_INVALID') {
			// 选企业那一步票据过期（5 分钟）或已用过：回到输入页重新取验证码
			backToAccount()
			smsCode.value = ''
		} else if (code === 'SMS_CODE_ATTEMPTS_EXCEEDED') {
			smsCode.value = ''
		}
		uni.showToast({ title: smsErrorText(err, '登录失败'), icon: 'none' })
	} finally {
		loading.value = false
	}
}
</script>

<style scoped>
.login-page {
	position: relative;
	min-height: 100vh;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 48rpx 40rpx calc(48rpx + env(safe-area-inset-bottom));
	box-sizing: border-box;
	overflow: hidden;
}

.login-bg {
	position: absolute;
	top: 0;
	left: 0;
	width: 100%;
	height: 100%;
	z-index: 0;
}

.login-bg--desktop {
	display: none;
}

.login-bg--mobile {
	display: block;
}

.login-overlay {
	position: absolute;
	top: 0;
	left: 0;
	width: 100%;
	height: 100%;
	z-index: 1;
	background: linear-gradient(
		180deg,
		rgba(255, 255, 255, 0.08) 0%,
		rgba(255, 255, 255, 0.55) 42%,
		rgba(255, 255, 255, 0.72) 100%
	);
}

.login-panel {
	position: relative;
	z-index: 2;
	width: 100%;
	max-width: 640rpx;
	padding: 56rpx 40rpx 48rpx;
	background: rgba(255, 255, 255, 0.94);
	border-radius: 24rpx;
	box-shadow: 0 16rpx 48rpx rgba(25, 137, 250, 0.12);
	box-sizing: border-box;
}

.login-brand {
	margin-bottom: 48rpx;
}

.login-title {
	display: block;
	font-size: 48rpx;
	font-weight: 600;
	color: #323233;
	line-height: 1.3;
	margin-bottom: 12rpx;
}

.login-subtitle {
	display: block;
	font-size: 26rpx;
	color: #969799;
	line-height: 1.4;
}

.login-form {
	margin-bottom: 40rpx;
}

.form-row {
	display: flex;
	align-items: center;
	height: 96rpx;
	padding: 0 28rpx;
	margin-bottom: 24rpx;
	background: #fff;
	border: 1px solid #dcdee0;
	border-radius: 48rpx;
	box-sizing: border-box;
	transition: border-color 0.2s;
}

.form-row:focus-within {
	border-color: #1989fa;
	box-shadow: 0 0 0 2rpx rgba(25, 137, 250, 0.12);
}

/* 多企业选择步骤 */
.company-list {
	margin-bottom: 16rpx;
	max-height: 50vh;
	overflow-y: auto;
}

.company-item {
	display: flex;
	align-items: center;
	justify-content: space-between;
	min-height: 96rpx;
	padding: 20rpx 28rpx;
	margin-bottom: 20rpx;
	background: #fff;
	border: 1px solid #dcdee0;
	border-radius: 24rpx;
	box-sizing: border-box;
}

.company-item--active {
	border-color: #1989fa;
	background: #f0f7ff;
}

.company-item-name {
	flex: 1;
	font-size: 30rpx;
	color: #323233;
	line-height: 1.4;
}

.company-item-check {
	margin-left: 16rpx;
	font-size: 32rpx;
	color: #1989fa;
	font-weight: 600;
}

.company-back {
	padding: 8rpx 0 4rpx;
	text-align: center;
}

.company-back-text {
	font-size: 26rpx;
	color: #969799;
}

.form-row-icon {
	width: 36rpx;
	height: 36rpx;
	flex-shrink: 0;
	margin-right: 20rpx;
	opacity: 0.85;
}

.form-row-input {
	flex: 1;
	min-width: 0;
	height: 96rpx;
	font-size: 30rpx;
	color: #323233;
	line-height: 96rpx;
	background: transparent;
}

.form-eye {
	flex-shrink: 0;
	width: 56rpx;
	height: 56rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-left: 8rpx;
}

.form-eye-icon {
	width: 36rpx;
	height: 36rpx;
	display: block;
	opacity: 0.5;
}

.form-placeholder {
	color: #c8c9cc;
	font-size: 30rpx;
}

.remember-row {
	display: flex;
	align-items: center;
	margin-top: 8rpx;
	padding-left: 8rpx;
}

.remember-check {
	width: 32rpx;
	height: 32rpx;
	border: 1px solid #dcdee0;
	border-radius: 6rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	box-sizing: border-box;
	background: #fff;
}

.remember-check--active {
	background: #1989fa;
	border-color: #1989fa;
}

.remember-check-mark {
	font-size: 22rpx;
	color: #fff;
	line-height: 1;
}

.remember-text {
	margin-left: 12rpx;
	font-size: 26rpx;
	color: #646566;
	line-height: 1.4;
}

.login-btn {
	width: 100%;
	height: 96rpx;
	line-height: 96rpx;
	font-size: 32rpx;
	font-weight: 500;
	border-radius: 48rpx;
	background: linear-gradient(135deg, #1989fa 0%, #0066cc 100%);
	color: #fff;
	border: none;
	box-shadow: 0 12rpx 28rpx rgba(25, 137, 250, 0.32);
}

.login-btn::after {
	border: none;
}

.login-btn[disabled] {
	opacity: 0.65;
	box-shadow: none;
}

@media screen and (min-width: 768px) {
	.login-page {
		padding: 40px 24px;
	}

	.login-bg--desktop {
		display: block;
	}

	.login-bg--mobile {
		display: none;
	}

	.login-overlay {
		background: rgba(255, 255, 255, 0.15);
	}

	.login-panel {
		width: 420px;
		max-width: 92vw;
		padding: 48px 40px 40px;
		border-radius: 16px;
		box-shadow: 0 20px 60px rgba(15, 76, 129, 0.18);
	}

	.login-brand {
		margin-bottom: 36px;
		text-align: center;
	}

	.login-title {
		font-size: 28px;
		margin-bottom: 8px;
	}

	.login-subtitle {
		font-size: 14px;
	}

	.login-form {
		margin-bottom: 28px;
	}

	.form-row {
		height: 48px;
		padding: 0 16px;
		margin-bottom: 16px;
		border-radius: 24px;
	}

	.form-row:focus-within {
		box-shadow: 0 0 0 2px rgba(25, 137, 250, 0.12);
	}

	.form-row-icon {
		width: 18px;
		height: 18px;
		margin-right: 12px;
	}

	.form-row-input {
		height: 48px;
		font-size: 15px;
		line-height: 48px;
	}

	.form-eye {
		width: 32px;
		height: 32px;
	}

	.form-eye-icon {
		width: 18px;
		height: 18px;
	}

	.form-placeholder {
		font-size: 15px;
	}

	.remember-check {
		width: 16px;
		height: 16px;
		border-radius: 3px;
	}

	.remember-check-mark {
		font-size: 12px;
	}

	.remember-text {
		font-size: 13px;
	}

	.login-btn {
		height: 48px;
		line-height: 48px;
		font-size: 16px;
		border-radius: 24px;
	}
}

/* ===== H5 改造新增：登录方式切换、验证码、忘记密码、微信登录 ===== */
.mode-tabs {
	display: flex;
	margin-bottom: 28rpx;
	border-bottom: 1px solid #ebedf0;
}

.mode-tab {
	flex: 1;
	padding: 16rpx 0 18rpx;
	text-align: center;
	border-bottom: 4rpx solid transparent;
}

.mode-tab--active {
	border-bottom-color: #1989fa;
}

.mode-tab-text {
	font-size: 28rpx;
	color: #646566;
}

.mode-tab--active .mode-tab-text {
	color: #1989fa;
	font-weight: 600;
}

.sms-btn {
	flex-shrink: 0;
	margin-left: 12rpx;
	padding: 0 8rpx;
}

.sms-btn-text {
	font-size: 26rpx;
	color: #1989fa;
	white-space: nowrap;
}

.sms-btn--disabled .sms-btn-text {
	color: #c8c9cc;
}

.remember-row {
	justify-content: space-between;
}

.remember-left {
	display: flex;
	align-items: center;
}

.link-row {
	display: flex;
	justify-content: flex-end;
	padding: 8rpx 8rpx 0;
}

.link-row--center {
	justify-content: center;
	padding-top: 28rpx;
}

.link-text {
	font-size: 26rpx;
	color: #1989fa;
}

.company-item-current {
	margin-left: 12rpx;
	padding: 2rpx 12rpx;
	font-size: 22rpx;
	color: #1989fa;
	background: #e8f3ff;
	border-radius: 8rpx;
}

.oa-row {
	margin-top: 28rpx;
	height: 88rpx;
	border-radius: 44rpx;
	border: 1px solid #07c160;
	display: flex;
	align-items: center;
	justify-content: center;
}

.oa-text {
	font-size: 30rpx;
	color: #07c160;
}
</style>
