<template>
	<view class="page">
		<view v-if="loading" class="loading"><text>加载中…</text></view>
		<template v-else>
			<view class="head">
				<text class="title">注册{{ platformName }}</text>
				<text v-if="partnerName" class="invite">由 {{ partnerName }} 邀请</text>
				<text v-if="partnerName" class="invite-hint">通过本页注册并创建的企业，将由 {{ partnerName }} 为您提供服务</text>
			</view>

			<view v-if="blocked" class="state">
				<text class="state-title">{{ blocked.title }}</text>
				<text class="state-text">{{ blocked.text }}</text>
				<button class="btn" @click="goLogin">已有账号，去登录</button>
			</view>

			<view v-else class="card">
				<view class="field">
					<input v-model="mobile" class="input" type="number" maxlength="11" placeholder="请输入手机号" />
				</view>
				<view class="field field--code">
					<input v-model="code" class="input" type="number" maxlength="6" placeholder="短信验证码" />
					<button class="code-btn" :disabled="sending || countdown > 0" @click="sendCode">{{ codeLabel }}</button>
				</view>
				<view class="field">
					<input v-model="password" class="input" password maxlength="18" placeholder="设置密码（6-18 位字母、数字或下划线）" />
				</view>
				<view class="agree" @click="agree = !agree">
					<view class="check" :class="{ 'check--on': agree }"><text v-if="agree">✓</text></view>
					<text class="agree-text">我已阅读并同意《{{ platformName }}平台用户协议》</text>
				</view>
				<button class="btn btn--primary" :loading="submitting" :disabled="submitting" @click="submit">注册并继续</button>
				<button class="btn btn--link" @click="goLogin">已有账号，去登录</button>
			</view>
		</template>
	</view>
</template>

<script setup>
/**
 * H5 注册页（PR2 包，服务商推广；方案 18 §2.2）。
 *   落地页「注册」→ /m/#/pages/register/index?t=<票据> → 手机号 + 短信验证码 + 密码 →
 *   注册成功自动拿建企前会话（prelogin-session）→ 建企业页 → 首页。
 * 注册是否开放以网关为准（GET /auth/sms/options 的 register_mode + sms_register）：
 *   closed 显示「即将开放」；invite_only 且没有票据显示「仅限邀请注册」。票据由网关校验，这里只做提示。
 *   短信通道没开（channel_ready=false）显示「即将开放 · 请联系服务商」（G4）。
 */
import { computed, onUnmounted, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import {
	PRELOGIN_KEY,
	getReferralLanding,
	getRefTicket,
	getRegisterOptions,
	isValidRefTicket,
	preloginSession,
	registerBySms,
	saveRefTicket,
	sendRegisterCode
} from '@/api/register.js'

const MOBILE_RE = /^1\d{10}$/
const PASSWORD_RE = /^\w{6,18}$/

const loading = ref(true)
const mode = ref('closed')
const smsRegister = ref(false)
const channelReady = ref(true)
const ticket = ref('')
const partnerName = ref('')
const platformName = ref('津点云')

const mobile = ref('')
const code = ref('')
const password = ref('')
const agree = ref(false)
const sending = ref(false)
const submitting = ref(false)
const countdown = ref(0)
let timer = null

const codeLabel = computed(() => (countdown.value > 0 ? `${countdown.value} 秒后重发` : sending.value ? '发送中…' : '获取验证码'))

const blocked = computed(() => {
	if (mode.value === 'closed' || !smsRegister.value) {
		return { title: '即将开放', text: '平台自助注册即将开放，敬请期待。已有账号可以直接登录。' }
	}
	if (mode.value === 'invite_only' && !ticket.value) {
		return { title: '仅限邀请注册', text: '目前仅支持通过服务商的邀请链接注册，请扫描服务商提供的二维码。' }
	}
	// G4：短信通道没开（发不出验证码）就别让人填到一半卡在「获取验证码」
	if (!channelReady.value) {
		const who = partnerName.value ? partnerName.value : '邀请您的服务商或平台'
		return { title: '即将开放', text: `短信验证码暂未开通，暂时不能自助注册。请联系${who}为您开通账号；已有账号可以直接登录。` }
	}
	return null
})

function toast(title) {
	uni.showToast({ title, icon: 'none', duration: 2500 })
}

function startCountdown(sec) {
	countdown.value = sec
	if (timer) clearInterval(timer)
	timer = setInterval(() => {
		countdown.value -= 1
		if (countdown.value <= 0) {
			clearInterval(timer)
			timer = null
		}
	}, 1000)
}

onUnmounted(() => {
	if (timer) clearInterval(timer)
})

function errorText(err, fallback) {
	const c = err && err.code
	if (c === 'SMS_CHANNEL_UNAVAILABLE') return '短信服务未开通'
	if (c === 'REGISTER_INVITE_INVALID') return '邀请链接无效或已过期，请重新扫码'
	return (err && err.message) || fallback
}

async function sendCode() {
	if (sending.value || countdown.value > 0) return
	if (!MOBILE_RE.test(mobile.value.trim())) {
		toast('请输入正确的手机号')
		return
	}
	sending.value = true
	try {
		const res = await sendRegisterCode(mobile.value.trim())
		toast((res && res.message) || '验证码已发送')
		startCountdown(res && res.resend_in > 0 ? res.resend_in : 60)
	} catch (err) {
		toast(errorText(err, '验证码发送失败'))
		const retry = Number((err && err.body && err.body.retry_after) || 0)
		if (err && err.code === 'SMS_TOO_FREQUENT' && retry > 0 && retry <= 300) startCountdown(retry)
	} finally {
		sending.value = false
	}
}

async function submit() {
	if (submitting.value) return
	const m = mobile.value.trim()
	if (!MOBILE_RE.test(m)) return toast('请输入正确的手机号')
	if (!/^\d{6}$/.test(code.value.trim())) return toast('请输入 6 位验证码')
	if (!PASSWORD_RE.test(password.value)) return toast('密码为 6-18 位字母、数字或下划线')
	if (!agree.value) return toast('请阅读并同意用户协议')

	submitting.value = true
	try {
		await registerBySms({ mobile: m, code: code.value.trim(), password: password.value })
	} catch (err) {
		submitting.value = false
		if (err && err.code === 'AUTH_MOBILE_REGISTERED') {
			uni.showModal({
				title: '该手机号已注册',
				content: '请直接用该手机号登录。',
				confirmText: '去登录',
				success: (r) => r.confirm && goLogin()
			})
			return
		}
		toast(errorText(err, '注册失败'))
		return
	}

	// 注册成功：自动登录（建企前会话），去建企业
	try {
		const s = await preloginSession({ mobile: m, password: password.value })
		if (!s || !s.token) throw new Error('登录失败')
		uni.setStorageSync(PRELOGIN_KEY, { token: s.token, user_id: s.user_id, mobile: m, at: Date.now() })
		uni.reLaunch({ url: '/pages/create-company/index' })
	} catch (err) {
		toast('注册成功，请登录后创建企业')
		setTimeout(goLogin, 1200)
	} finally {
		submitting.value = false
	}
}

function goLogin() {
	uni.reLaunch({ url: '/pages/login/index' })
}

onLoad(async (options) => {
	const t = String((options && options.t) || '')
	if (isValidRefTicket(t)) saveRefTicket(t)
	ticket.value = getRefTicket()
	const [opts, landing] = await Promise.all([getRegisterOptions(), getReferralLanding(ticket.value)])
	mode.value = opts.mode
	smsRegister.value = opts.smsRegister
	channelReady.value = opts.channelReady !== false
	if (landing) {
		if (landing.platform && landing.platform.name) platformName.value = landing.platform.name
		if (landing.state === 'ok' && landing.partner && landing.partner.display_name) {
			partnerName.value = String(landing.partner.display_name).slice(0, 40)
		}
	}
	loading.value = false
})
</script>

<style scoped>
.page {
	min-height: 100vh;
	padding: 64rpx 40rpx;
	box-sizing: border-box;
	background: linear-gradient(180deg, #eaf2ff 0%, #f5f7fb 40%);
}
.loading {
	padding-top: 240rpx;
	text-align: center;
	color: #969799;
	font-size: 28rpx;
}
.head {
	display: flex;
	flex-direction: column;
	margin-bottom: 40rpx;
}
.title {
	font-size: 44rpx;
	font-weight: 600;
	color: #1f2329;
}
.invite {
	margin-top: 16rpx;
	font-size: 30rpx;
	color: #1677ff;
}
.invite-hint {
	margin-top: 8rpx;
	font-size: 24rpx;
	color: #646566;
	line-height: 1.6;
}
.card {
	background: #fff;
	border-radius: 20rpx;
	padding: 40rpx 32rpx;
	box-shadow: 0 4rpx 16rpx rgba(0, 0, 0, 0.04);
}
.field {
	border-bottom: 2rpx solid #ebedf0;
	padding: 20rpx 0;
	display: flex;
	align-items: center;
}
.input {
	flex: 1;
	height: 56rpx;
	font-size: 30rpx;
}
.code-btn {
	margin: 0;
	padding: 0 20rpx;
	height: 60rpx;
	line-height: 60rpx;
	font-size: 26rpx;
	color: #1677ff;
	background: #f0f6ff;
	border-radius: 30rpx;
}
.code-btn[disabled] {
	color: #969799;
}
.agree {
	display: flex;
	align-items: center;
	margin: 32rpx 0;
}
.check {
	width: 32rpx;
	height: 32rpx;
	border: 2rpx solid #c8c9cc;
	border-radius: 6rpx;
	margin-right: 12rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 22rpx;
	color: #fff;
}
.check--on {
	background: #1677ff;
	border-color: #1677ff;
}
.agree-text {
	font-size: 24rpx;
	color: #646566;
}
.btn {
	width: 100%;
	height: 88rpx;
	line-height: 88rpx;
	border-radius: 44rpx;
	font-size: 30rpx;
	background: #fff;
	color: #1677ff;
	border: 2rpx solid #1677ff;
	margin-top: 24rpx;
}
.btn--primary {
	background: #1677ff;
	color: #fff;
	border: none;
}
.btn--link {
	border: none;
	background: transparent;
	font-size: 26rpx;
}
.state {
	display: flex;
	flex-direction: column;
	align-items: center;
	padding: 48rpx 24rpx;
	background: #fff;
	border-radius: 20rpx;
}
.state-title {
	font-size: 34rpx;
	font-weight: 600;
	color: #1f2329;
}
.state-text {
	margin: 16rpx 0 24rpx;
	font-size: 26rpx;
	color: #646566;
	text-align: center;
	line-height: 1.6;
}
</style>
