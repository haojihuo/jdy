<template>
	<view class="page">
		<view v-if="loading" class="loading"><text>加载中…</text></view>

		<template v-else>
			<view class="card brand">
				<image v-if="partner && partner.logo_url" class="logo" :src="partner.logo_url" mode="aspectFit" />
				<view v-else-if="partner" class="logo logo--text"><text>{{ initial }}</text></view>
				<text v-if="partner" class="partner-name">{{ partner.display_name }}</text>
				<text v-if="partner && partner.slogan" class="slogan">{{ partner.slogan }}</text>
				<text class="invite-line">{{ partner ? '邀请你加入' : '' }}{{ platformName }}</text>
			</view>

			<view class="card intro">
				<text class="intro-title">{{ platformName }}</text>
				<text class="intro-text">{{ platformIntro }}</text>
			</view>

			<view v-if="state === 'ok' && notice" class="notice">
				<text>{{ notice }}</text>
			</view>

			<view v-if="state !== 'ok'" class="state">
				<text class="state-title">{{ stateTitle }}</text>
				<text class="state-text">{{ stateText }}</text>
			</view>

			<view class="actions">
				<button v-if="canRegister" class="btn btn--primary" @click="goRegister">注册</button>
				<button v-else-if="state === 'ok' || state === 'disabled'" class="btn btn--primary btn--disabled" disabled>即将开放</button>
				<button class="btn" @click="goLogin">已有账号</button>
			</view>
			<text v-if="state === 'ok' && !canRegister && registerOpen && !smsReady" class="hint">短信验证码暂未开通，暂时不能自助注册。请联系{{ partner && partner.display_name ? partner.display_name : '邀请你的服务商' }}为你开通账号；已有账号可以直接登录。</text>
			<text v-else-if="state === 'ok' && !canRegister" class="hint">平台注册即将开放，开放后用这个链接注册即可。</text>
		</template>
	</view>
</template>

<script setup>
/**
 * 服务商推广落地页（PR 包；方案 18 §2.2 / §3.1，契约 19）。
 *   /r/<邀请码> → 302 到 /m/#/pages/invite/index?t=<票据>（无效码 / 开关关闭时带 ?invalid=<原因>）。
 *   页面：服务商品牌 + 平台介绍 + 归属告知；票据存 localStorage jdy2_ref_ticket（cookie 由 /r/ 已写，这里补写一次同名 cookie）。
 *   注册 → /m/#/pages/register/index?t=；电脑打开且注册已开放 → /login/register?t=；注册未开放显示「即将开放」。
 *   注册是否开放：以后端 landing.register_open 为准，运行时配置 window.__APP_CONFIG__.REFERRAL_REGISTER_OPEN 可强制覆盖（true/false）。
 */
import { computed, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { getApiBaseUrl, getConfig } from '@/utils/core/config.js'
import { getRegisterOptions } from '@/api/register.js'

const TICKET_KEY = 'jdy2_ref_ticket'
const TICKET_RE = /^[A-Za-z0-9_-]{43}$/

const loading = ref(true)
const ticket = ref('')
const state = ref('invalid')
const platform = ref({ name: '', intro: '' })
const partner = ref(null)
const notice = ref('')
const registerOpen = ref(false)
// G4：短信通道没开时注册页发不出验证码，落地页先说清楚「请联系服务商」
const smsReady = ref(true)

const platformName = computed(() => platform.value.name || '津点云')
const platformIntro = computed(
	() => platform.value.intro || '一站式低代码企业数字化平台：表单、流程、报表、移动办公，开箱即用。'
)
const initial = computed(() => (partner.value?.display_name || '服').slice(0, 1))
const canRegister = computed(() => state.value === 'ok' && registerOpen.value && smsReady.value)

const STATE_TEXT = {
	invalid: ['链接无效', '这个邀请链接无效或已停用，请向服务商重新索取。你也可以直接登录或注册。'],
	expired: ['链接已过期', '邀请链接有效期为 30 天，请重新扫码或向服务商重新索取。'],
	used: ['链接已使用', '这个邀请已经用于注册。如果是你本人，直接登录即可。'],
	inactive: ['服务商暂不可用', '该服务商当前不在服务期内，你仍可以直接注册使用平台。'],
	disabled: ['即将开放', '服务商推广注册即将开放，敬请期待。'],
	busy: ['访问太频繁', '请稍后再试。'],
	bot: ['链接无效', '请用手机浏览器或微信打开这个链接。']
}
const stateTitle = computed(() => (STATE_TEXT[state.value] || STATE_TEXT.invalid)[0])
const stateText = computed(() => (STATE_TEXT[state.value] || STATE_TEXT.invalid)[1])

function isMobileUa() {
	// #ifdef H5
	if (typeof navigator !== 'undefined') {
		return /Mobile|Android|iPhone|iPad|iPod|MicroMessenger|HarmonyOS/i.test(navigator.userAgent || '')
	}
	// #endif
	return true
}

function saveTicket(t) {
	try {
		uni.setStorageSync(TICKET_KEY, t)
	} catch (e) {
		// 存不了就算了，cookie 还在
	}
	// #ifdef H5
	try {
		const maxAge = 30 * 86400
		const secure = typeof location !== 'undefined' && location.protocol === 'https:' ? '; Secure' : ''
		document.cookie = `${TICKET_KEY}=${encodeURIComponent(t)}; Path=/; Max-Age=${maxAge}; SameSite=Lax${secure}`
	} catch (e) {
		// ignore
	}
	// #endif
}

function overrideRegisterOpen() {
	const v = getConfig('REFERRAL_REGISTER_OPEN')
	if (v === true || v === 'true' || v === '1' || v === 1) return true
	if (v === false || v === 'false' || v === '0' || v === 0) return false
	return null
}

function fetchLanding(t) {
	return new Promise((resolve) => {
		uni.request({
			url: `${getApiBaseUrl()}/api/v1/partner-public/referral/landing`,
			method: 'GET',
			data: t ? { t } : {},
			header: { Accept: 'application/json' },
			success: (res) => {
				const body = res && res.data
				resolve(body && body.code === 'OK' ? body.data : null)
			},
			fail: () => resolve(null)
		})
	})
}

async function load(options) {
	const t = String((options && options.t) || '')
	const invalid = String((options && options.invalid) || '')
	ticket.value = TICKET_RE.test(t) ? t : ''
	const [data, opts] = await Promise.all([fetchLanding(ticket.value), getRegisterOptions()])
	smsReady.value = !opts || opts.channelReady !== false
	if (data) {
		platform.value = data.platform || platform.value
		partner.value = data.partner || null
		notice.value = data.notice || ''
		registerOpen.value = !!data.register_open
		state.value = data.state || 'invalid'
	} else {
		state.value = 'invalid'
	}
	// /r/ 直接给出的失败原因优先（例如开关关闭 → 即将开放）
	if (invalid && STATE_TEXT[invalid]) {
		state.value = invalid
	}
	const forced = overrideRegisterOpen()
	if (forced !== null) registerOpen.value = forced && state.value === 'ok'
	if (state.value === 'ok' && ticket.value) {
		saveTicket(ticket.value)
		// 电脑上打开：注册开放时直接去 PC 注册页
		// #ifdef H5
		if (registerOpen.value && smsReady.value && !isMobileUa()) {
			window.location.replace(`/login/register?t=${encodeURIComponent(ticket.value)}`)
			return
		}
		// #endif
	}
	loading.value = false
}

function goRegister() {
	if (!canRegister.value) return
	// #ifdef H5
	window.location.href = `/m/#/pages/register/index?t=${encodeURIComponent(ticket.value)}`
	// #endif
}

function goLogin() {
	uni.reLaunch({ url: '/pages/login/index' })
}

onLoad((options) => {
	load(options || {})
})
</script>

<style scoped>
.page {
	min-height: 100vh;
	padding: 48rpx 32rpx 64rpx;
	box-sizing: border-box;
	background: linear-gradient(180deg, #eaf2ff 0%, #f5f7fb 40%);
	display: flex;
	flex-direction: column;
	gap: 24rpx;
}
.loading {
	padding-top: 240rpx;
	text-align: center;
	color: #969799;
	font-size: 28rpx;
}
.card {
	background: #fff;
	border-radius: 20rpx;
	padding: 32rpx;
	display: flex;
	flex-direction: column;
	box-shadow: 0 4rpx 16rpx rgba(0, 0, 0, 0.04);
}
.brand {
	align-items: center;
	padding-top: 48rpx;
}
.logo {
	width: 144rpx;
	height: 144rpx;
	border-radius: 24rpx;
}
.logo--text {
	background: #1677ff;
	display: flex;
	align-items: center;
	justify-content: center;
	color: #fff;
	font-size: 64rpx;
	font-weight: 600;
}
.partner-name {
	margin-top: 20rpx;
	font-size: 36rpx;
	font-weight: 600;
	color: #1f2329;
	text-align: center;
}
.slogan {
	margin-top: 8rpx;
	font-size: 26rpx;
	color: #646566;
	text-align: center;
}
.invite-line {
	margin-top: 16rpx;
	font-size: 28rpx;
	color: #1677ff;
}
.intro-title {
	font-size: 30rpx;
	font-weight: 600;
	color: #1f2329;
}
.intro-text {
	margin-top: 12rpx;
	font-size: 26rpx;
	color: #646566;
	line-height: 1.7;
}
.notice {
	padding: 20rpx 24rpx;
	background: #fff7e6;
	border-radius: 12rpx;
	font-size: 24rpx;
	color: #ad6800;
	line-height: 1.6;
}
.state {
	display: flex;
	flex-direction: column;
	align-items: center;
	padding: 24rpx;
}
.state-title {
	font-size: 32rpx;
	font-weight: 600;
	color: #1f2329;
}
.state-text {
	margin-top: 8rpx;
	font-size: 26rpx;
	color: #646566;
	text-align: center;
	line-height: 1.6;
}
.actions {
	margin-top: 16rpx;
	display: flex;
	flex-direction: column;
	gap: 20rpx;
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
}
.btn--primary {
	background: #1677ff;
	color: #fff;
	border: none;
}
.btn--disabled {
	background: #a6c8ff;
	color: #fff;
}
.hint {
	font-size: 24rpx;
	color: #969799;
	text-align: center;
}
</style>
