<template>
	<view class="page">
		<view class="head">
			<text class="title">创建企业</text>
			<text class="sub">创建后你就是这家企业的超级管理员，可以邀请同事加入。</text>
		</view>
		<view class="card">
			<view class="field">
				<input v-model="name" class="input" maxlength="50" placeholder="请输入企业名称" />
			</view>
			<text v-if="error" class="error">{{ error }}</text>
			<button class="btn btn--primary" :loading="submitting" :disabled="submitting" @click="submit">
				{{ submitting ? '正在创建，请稍候…' : '创建并进入' }}
			</button>
			<button class="btn btn--link" :disabled="submitting" @click="goLogin">返回登录</button>
		</view>
	</view>
</template>

<script setup>
/**
 * H5 建企业页（PR2 包，服务商推广；方案 18 §2.2）。
 * 注册页拿到的建企前会话（company_id 为空的 token）存在 storage jdy2_prelogin_session，只在这一页用：
 *   POST /auth/create-enterprise {name, code, ref_ticket?} → { token（新企业的会话）, company_id, … } → 写入登录态 → 首页。
 * 推广票据随请求带上，网关在建企业成功后通知 partner-service 绑定；建企业本身绝不因推广失败而失败。
 * 没有建企前会话（直接打开 / 过期）→ 回登录页（已有账号、名下没有企业的人从登录流程建企业不在本页范围）。
 */
import { ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { useUserStore } from '@/store/user.js'
import { HOME_PATH, syncCidToUrl } from '@/router/guard.js'
import { PRELOGIN_KEY, clearRefTicket, createEnterprise } from '@/api/register.js'

/** 建企前会话最多用多久（users-service 的 prelogin token 本身也有有效期，这里只是不拿太旧的去试） */
const SESSION_MAX_AGE_MS = 2 * 3600 * 1000

const name = ref('')
const error = ref('')
const submitting = ref(false)
let session = null

function goLogin() {
	uni.removeStorageSync(PRELOGIN_KEY)
	uni.reLaunch({ url: '/pages/login/index' })
}

onLoad(() => {
	const s = uni.getStorageSync(PRELOGIN_KEY)
	if (!s || !s.token || (s.at && Date.now() - Number(s.at) > SESSION_MAX_AGE_MS)) {
		uni.showToast({ title: '请先登录', icon: 'none' })
		setTimeout(goLogin, 800)
		return
	}
	session = s
})

async function submit() {
	if (submitting.value || !session) return
	const n = name.value.trim()
	if (!n) {
		error.value = '请输入企业名称'
		return
	}
	if (n.length < 2) {
		error.value = '企业名称至少 2 个字'
		return
	}
	error.value = ''
	submitting.value = true
	try {
		const res = await createEnterprise({ name: n, token: session.token })
		if (!res || !res.token || !res.company_id) throw new Error('创建失败，请稍后重试')
		uni.removeStorageSync(PRELOGIN_KEY)
		clearRefTicket()
		const userStore = useUserStore()
		userStore.setCompanyId(String(res.company_id))
		userStore.setToken(res.token)
		if (res.provision_status && res.provision_status !== 'ready') {
			uni.showToast({ title: '企业已创建，正在初始化，请稍后刷新', icon: 'none', duration: 2500 })
		}
		const app = getApp()
		const ok = app && typeof app.restoreSession === 'function' ? await app.restoreSession() : true
		if (!ok) return
		syncCidToUrl(userStore.companyId)
		uni.reLaunch({ url: HOME_PATH })
	} catch (err) {
		if (err && err.message === 'Unauthorized') {
			uni.showToast({ title: '登录已过期，请重新登录', icon: 'none' })
			setTimeout(goLogin, 1000)
			return
		}
		error.value = (err && err.message) || '创建失败，请稍后重试'
	} finally {
		submitting.value = false
	}
}
</script>

<style scoped>
.page {
	min-height: 100vh;
	padding: 64rpx 40rpx;
	box-sizing: border-box;
	background: linear-gradient(180deg, #eaf2ff 0%, #f5f7fb 40%);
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
.sub {
	margin-top: 12rpx;
	font-size: 26rpx;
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
}
.input {
	height: 56rpx;
	font-size: 30rpx;
}
.error {
	display: block;
	margin-top: 16rpx;
	font-size: 24rpx;
	color: #ee0a24;
}
.btn {
	width: 100%;
	height: 88rpx;
	line-height: 88rpx;
	border-radius: 44rpx;
	font-size: 30rpx;
	margin-top: 32rpx;
}
.btn--primary {
	background: #1677ff;
	color: #fff;
	border: none;
}
.btn--link {
	border: none;
	background: transparent;
	color: #1677ff;
	font-size: 26rpx;
	margin-top: 8rpx;
}
</style>
