<template>
	<view class="wt-page">
		<view class="wt-card">
			<view v-if="phase === 'loading'" class="wt-icon wt-icon--wait"><view class="wt-spin" /></view>
			<view v-else-if="phase === 'ok'" class="wt-icon wt-icon--ok"><text class="wt-mark">✓</text></view>
			<view v-else class="wt-icon wt-icon--fail"><text class="wt-mark">!</text></view>

			<text class="wt-title" :class="'wt-title--' + phase">{{ title }}</text>
			<text v-if="detail" class="wt-detail">{{ detail }}</text>
			<view v-if="next" class="wt-next">
				<text class="wt-next-label">下一步</text>
				<text class="wt-next-text">{{ next }}</text>
			</view>
		</view>
		<text class="wt-foot">这只是一次测试，没有登录任何账号。</text>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { getWechatAuthorizeUrl } from '@/api/auth.js'
import { getWeixinTestEntry, confirmWeixinTest } from '@/api/weixin.js'
import { isWeChatBrowser, WECHAT_TEST_PATH } from '@/router/guard.js'
import {
	getH5DeployPath,
	hasOAuthCodeInUrl,
	getOAuthStateFromUrl,
	createOAuthState,
	consumeOAuthState,
	stripOAuthCodeFromUrl
} from '@/utils/core/h5-url.js'
import { safeAssignLocation } from '@/utils/core/safe-url.js'

/**
 * 公众号「扫码试一下」的手机端结果页（契约 31 第 4 节第 5 步 / 第 6 节）。
 * 电脑上的测试二维码 → 微信里打开本页 → 静默授权拿 code → test-confirm 告诉电脑「扫通了」。
 * 只做这一件事：不保存 token、不登录任何账号、不动当前已登录的会话。
 * 入口：{站点}/m/#/pages/login/wechat-test?ticket=<票据>；授权回来：{站点}/m/?code=..&state=..#/pages/login/wechat-test?ticket=<票据>
 */

const phase = ref('loading') // loading | ok | fail
const title = ref('正在测试…')
const detail = ref('')
const next = ref('')

const TRY_KEY = 'jdy_wxtest_started'
const TRY_WINDOW_MS = 2 * 60 * 1000

const NEXT_RESCAN = '回到电脑，点「换一张二维码」，再用微信扫一次新的二维码。'

function showOk() {
	phase.value = 'ok'
	title.value = '测试成功'
	detail.value = '这家企业的公众号自动登录可以正常使用。'
	next.value = '手机上不用再做任何事。回到电脑，页面会自动显示「已完成」。'
}

function showFail(reason, action) {
	phase.value = 'fail'
	title.value = '测试没有通过'
	detail.value = reason || '没有测试成功。'
	next.value = action || NEXT_RESCAN
}

function showNotWeChat() {
	phase.value = 'fail'
	title.value = '请用微信扫码'
	detail.value = '这个二维码只能在微信里打开，现在用的不是微信。'
	next.value = '打开微信，点右上角「+」，选「扫一扫」，扫电脑屏幕上的二维码。'
}

/** 接口错误 → 人话。后台给的 message / action 优先；没有就按情况给通用说法 */
function describeError(err, fallback) {
	const body = (err && err.body) || {}
	const message = (typeof body.message === 'string' && body.message) || ''
	const action = (typeof body.action === 'string' && body.action) || ''
	if (err && (err.statusCode === 429)) {
		return { reason: '操作太频繁了。', action: '等一分钟，再回电脑点「换一张二维码」。' }
	}
	if (err && err.statusCode === 404) {
		return { reason: '这个二维码已经失效了（用过一次或超过 10 分钟）。', action: NEXT_RESCAN }
	}
	if (message) return { reason: message, action }
	if (err && !err.statusCode) {
		return { reason: '手机连不上服务器，网络可能不太好。', action: '换个网络，或稍等一会儿，再回电脑重新扫码。' }
	}
	return { reason: fallback, action: '' }
}

function pageTicket(options = {}) {
	let t = options.ticket ? String(options.ticket) : ''
	if (!t && typeof window !== 'undefined' && window.location) {
		const hash = window.location.hash || ''
		const q = hash.indexOf('?')
		if (q >= 0) t = new URLSearchParams(hash.slice(q + 1)).get('ticket') || ''
	}
	try {
		t = decodeURIComponent(t)
	} catch (e) {
		// 保持原样
	}
	// 票据只含字母数字和 _ -：别的一律当无效，不往接口里送
	return /^[A-Za-z0-9_-]{16,200}$/.test(t) ? t : ''
}

function codeFromUrl() {
	if (typeof window === 'undefined' || !window.location) return ''
	const search = new URLSearchParams(window.location.search || '')
	return search.get('code') || ''
}

function buildRedirectUri(ticket) {
	const origin = window.location.origin
	const deploy = getH5DeployPath()
	return `${origin}${deploy ? deploy : ''}/#${WECHAT_TEST_PATH}?ticket=${encodeURIComponent(ticket)}`
}

function readTried() {
	try {
		const raw = JSON.parse(window.sessionStorage.getItem(TRY_KEY) || 'null')
		return raw && typeof raw.t === 'string' ? raw : null
	} catch (e) {
		return null
	}
}

async function runConfirm(ticket, code) {
	// 一次性 state：不是本页面刚发起授权时存的那个（别人转发的回调链接 / 刷新 / 重复打开）一律不用
	const state = getOAuthStateFromUrl()
	stripOAuthCodeFromUrl()
	if (!consumeOAuthState(state)) {
		showFail('这个页面是用过的，或者不是刚才扫码打开的，不能重复使用。', NEXT_RESCAN)
		return
	}
	try {
		await confirmWeixinTest({ ticket, code })
		try {
			window.sessionStorage.removeItem(TRY_KEY)
		} catch (e) {
			// ignore
		}
		showOk()
	} catch (err) {
		const d = describeError(err, '微信返回的结果后台没有接受。')
		showFail(d.reason, d.action)
	}
}

async function runStart(ticket) {
	// 刚跳去授权又回来却没带 code：不再自动跳（防来回跳），直接说明
	const tried = readTried()
	if (tried && tried.t === ticket && Date.now() - Number(tried.at || 0) < TRY_WINDOW_MS) {
		try {
			window.sessionStorage.removeItem(TRY_KEY)
		} catch (e) {
			// ignore
		}
		showFail('微信没有返回授权结果。', '回到电脑，点「换一张二维码」，再扫一次；如果还是不行，检查网页授权域名有没有保存。')
		return
	}
	let companyId = ''
	try {
		const entry = await getWeixinTestEntry(ticket)
		companyId = String((entry && entry.company_id) || '')
	} catch (err) {
		const d = describeError(err, '这个二维码已经失效了。')
		showFail(d.reason, d.action)
		return
	}
	if (!companyId) {
		showFail('这个二维码已经失效了（用过一次或超过 10 分钟）。', NEXT_RESCAN)
		return
	}
	try {
		const state = createOAuthState()
		if (!state) {
			showFail('手机浏览器不允许保存临时数据（可能开了无痕模式）。', '关掉无痕模式后，回电脑重新扫码。')
			return
		}
		const res = await getWechatAuthorizeUrl({
			company_id: companyId,
			redirect_uri: buildRedirectUri(ticket),
			state,
			scope: 'snsapi_base',
			test_ticket: ticket
		})
		const url = (res && res.authorize_url) || ''
		try {
			window.sessionStorage.setItem(TRY_KEY, JSON.stringify({ t: ticket, at: Date.now() }))
		} catch (e) {
			// ignore
		}
		// 只认微信的 https 授权页
		if (url && safeAssignLocation(url, { hosts: ['open.weixin.qq.com'] })) return
		showFail('后台没有给出微信的授权地址。', '回电脑检查「开发者ID(AppID)」是否填对，再重新扫码。')
	} catch (err) {
		const d = describeError(err, '没能拿到微信的授权地址。')
		showFail(d.reason, d.action || '回电脑按页面提示检查设置，再重新扫码。')
	}
}

onLoad((options) => {
	// #ifdef H5
	const ticket = pageTicket(options || {})
	if (!isWeChatBrowser()) {
		showNotWeChat()
		return
	}
	if (!ticket) {
		showFail('二维码不完整，没有读到测试信息。', NEXT_RESCAN)
		return
	}
	// 兜底：任何一步卡住超过 25 秒，都给出说明，不让页面一直转圈
	setTimeout(() => {
		if (phase.value === 'loading') showFail('等了太久没有结果。', '换个网络，回电脑重新扫码。')
	}, 25000)
	if (hasOAuthCodeInUrl() && codeFromUrl()) {
		runConfirm(ticket, codeFromUrl())
	} else {
		runStart(ticket)
	}
	// #endif
	// #ifndef H5
	showFail('这个页面只在微信里的网页版使用。', '')
	// #endif
})
</script>

<style scoped>
.wt-page {
	min-height: 100vh;
	box-sizing: border-box;
	padding: calc(env(safe-area-inset-top) + 120rpx) 48rpx 60rpx;
	background: #f5f7fb;
	display: flex;
	flex-direction: column;
	align-items: center;
}
.wt-card {
	width: 100%;
	box-sizing: border-box;
	background: #fff;
	border-radius: 24rpx;
	padding: 72rpx 48rpx 56rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
	text-align: center;
}
.wt-icon {
	width: 168rpx;
	height: 168rpx;
	border-radius: 50%;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-bottom: 40rpx;
}
.wt-icon--ok { background: #07c160; }
.wt-icon--fail { background: #ee0a24; }
.wt-icon--wait { background: #eef3fb; }
.wt-mark { color: #fff; font-size: 104rpx; font-weight: 700; line-height: 1; }
.wt-spin {
	width: 72rpx;
	height: 72rpx;
	border: 8rpx solid #cfe0fb;
	border-top-color: #1989fa;
	border-radius: 50%;
	animation: wt-rotate 0.9s linear infinite;
}
@keyframes wt-rotate { to { transform: rotate(360deg); } }
.wt-title { font-size: 60rpx; font-weight: 700; color: #323233; line-height: 1.3; }
.wt-title--ok { color: #07c160; }
.wt-title--fail { color: #ee0a24; }
.wt-detail { margin-top: 24rpx; font-size: 36rpx; line-height: 1.6; color: #323233; }
.wt-next {
	margin-top: 48rpx;
	width: 100%;
	box-sizing: border-box;
	padding: 32rpx;
	border-radius: 16rpx;
	background: #f2f7ff;
	text-align: left;
}
.wt-next-label { display: block; font-size: 28rpx; color: #1989fa; font-weight: 600; margin-bottom: 12rpx; }
.wt-next-text { display: block; font-size: 34rpx; line-height: 1.6; color: #323233; }
.wt-foot { margin-top: 40rpx; font-size: 26rpx; color: #969799; }
</style>
