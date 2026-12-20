<template>
	<view class="app">
		<view class="content">
			<view class="avatar-icon">
				<app-image
					class="avatar-img"
					:src="userInfo.avatar"
					mode="aspectFill"
				/>
			</view>

			<view class="cell-group">
				<view class="field-row">
					<text class="field-label">真实姓名</text>
					<input
						v-model="userInfo.name"
						class="field-input"
						placeholder="真实姓名"
					/>
				</view>
				<view class="field-row">
					<text class="field-label">手机号</text>
					<input
						v-model="userInfo.tel"
						class="field-input"
						type="number"
						placeholder="手机号"
					/>
				</view>
				<view class="field-row">
					<text class="field-label">工号</text>
					<input
						v-model="userInfo.number"
						class="field-input"
						placeholder="工号"
					/>
				</view>
				<view class="field-row field-row--readonly">
					<text class="field-label">公司</text>
					<text class="field-readonly">{{ userInfo.company }}</text>
				</view>
				<view class="field-row field-row--readonly">
					<text class="field-label">部门</text>
					<text class="field-readonly">{{ userInfo.department }}</text>
				</view>
			</view>
		</view>

		<view class="submit-btn">
			<button class="btn-primary" type="primary" @click="onSubmit">提交</button>
		</view>
		<view class="logout-btn">
			<button class="btn-logout" @click="onLogout">退出登录</button>
		</view>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useUserStore } from '@/store/user.js'
import { useMenuStore } from '@/store/menu.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useSystemStore } from '@/store/system.js'
import { logout } from '@/api/auth.js'
import { redirectAfterLogout } from '@/router/guard.js'
import { getCloudApiUrl } from '@/utils/core/config.js'

const DEFAULT_AVATAR = '/static/images/default-avatar.svg'

const userStore = useUserStore()
const menuStore = useMenuStore()
const subscriptionStore = useSubscriptionStore()
const systemStore = useSystemStore()

const userInfo = computed(() => {
	const info = userStore.userInfo || {}
	const rawAvatar = info.avatar || info.avatar_url || info.head_img || ''
	const avatarText = String(rawAvatar).trim()
	let avatar = DEFAULT_AVATAR
	if (avatarText) {
		avatar = avatarText.startsWith('http')
			? avatarText
			: getCloudApiUrl() + (avatarText.startsWith('/') ? avatarText : `/${avatarText}`)
	}
	return {
		avatar,
		name: info.name || info.realname || '',
		tel: info.tel || info.mobile || info.phone || '',
		number: info.number || info.job_number || '',
		company: info.company_name || userStore.companyInfo?.name || userStore.companyInfo?.company_name || '',
		department: info.department || info.dept_name || ''
	}
})

const onSubmit = () => {
	if (!userInfo.value.name?.trim()) {
		uni.showToast({ title: '请填写真实姓名', icon: 'none' })
		return
	}
	if (!userInfo.value.tel?.trim()) {
		uni.showToast({ title: '请填写手机号', icon: 'none' })
		return
	}
	if (!userInfo.value.number?.trim()) {
		uni.showToast({ title: '请填写工号', icon: 'none' })
		return
	}
	uni.showToast({ title: '提交成功（mock）', icon: 'none' })
	// TODO: POST /flowdata.DoBindUser
}

const onLogout = async () => {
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
</script>

<style scoped>
.app {
	overflow: auto;
	min-height: 100vh;
	background: #fff;
}

.content {
	margin: 47rpx;
	background: #fff;
}

.avatar-icon {
	text-align: center;
	padding-top: 120rpx;
	padding-bottom: 20rpx;
}

.avatar-img {
	width: 320rpx;
	height: 320rpx;
	border-radius: 50%;
	background: #f5f5f5;
}

.cell-group {
	border-radius: 16rpx;
	overflow: hidden;
	border: 1px solid #ebedf0;
}

.field-row {
	display: flex;
	align-items: center;
	padding: 28rpx 32rpx;
	border-bottom: 1px solid #ebedf0;
	min-height: 96rpx;
	box-sizing: border-box;
}

.field-row:last-child {
	border-bottom: none;
}

.field-row--readonly {
	background: #fafafa;
}

.field-label {
	width: 5.5em;
	flex-shrink: 0;
	font-size: 28rpx;
	color: #646566;
}

.field-input {
	flex: 1;
	font-size: 28rpx;
	color: #323233;
	text-align: right;
}

.field-readonly {
	flex: 1;
	font-size: 28rpx;
	color: #969799;
	text-align: right;
}

.submit-btn {
	margin: 70rpx 47rpx 0;
}

.logout-btn {
	margin: 32rpx 47rpx 48rpx;
}

.btn-primary {
	width: 100%;
	height: 88rpx;
	line-height: 88rpx;
	background: #1989fa;
	color: #fff;
	font-size: 32rpx;
	border-radius: 44rpx;
	border: none;
}

.btn-logout {
	width: 100%;
	height: 88rpx;
	line-height: 88rpx;
	background: #fff;
	color: #ee0a24;
	font-size: 32rpx;
	border-radius: 44rpx;
	border: 1px solid #ee0a24;
}
</style>
