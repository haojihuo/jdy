<template>
	<view class="page">
		<app-nav-bar title="我的权限" :subtitle="`${systems.length} 个可访问系统`" background="#f4f6fb" fallback-url="/pages/mine/index" />

		<!-- 身份卡 -->
		<view class="role-card">
			<view class="role-icon">
				<app-icon name="badge-check" :size="44" color="#fff" />
			</view>
			<view class="role-body">
				<text class="role-name">{{ identity || '普通成员' }}</text>
				<text class="role-desc">{{ roleDesc }}</text>
			</view>
		</view>

		<!-- 可访问系统 -->
		<view class="card">
			<view class="card-head">
				<text class="card-title">可访问的云平台系统</text>
				<view class="card-action" @click="reloadSystems">
					<app-icon name="refresh" :size="24" color="#2b6eff" :spin="loadingSystems" />
					<text class="card-action-text">{{ loadingSystems ? '同步中' : '同步' }}</text>
				</view>
			</view>

			<view v-if="systems.length" class="sys-list">
				<view
					v-for="(item, index) in systems"
					:key="item.id || index"
					class="sys-item"
					@click="openSystem(item)"
				>
					<view class="sys-icon" :class="`sys-icon--${index % 4}`">
						<app-image
							v-if="item.icon && !failedIcons[item.id]"
							class="sys-icon-img"
							:src="getSystemIconUrl(item.icon)"
							mode="aspectFill"
							:preview="false"
							@error="onIconError(item)"
						/>
						<text v-else class="sys-icon-letter">{{ firstLetter(item.name) }}</text>
					</view>
					<view class="sys-body">
						<text class="sys-name">{{ item.name }}</text>
						<text class="sys-desc">{{ item.code ? `编码 ${item.code}` : '企业业务系统' }}</text>
					</view>
					<app-icon name="chevron-right" :size="26" color="#cbd5e1" />
				</view>
			</view>
			<view v-else class="empty">
				<app-icon name="lock" :size="48" color="#cbd5e1" />
				<text class="empty-text">暂无可访问的系统，请联系企业管理员分配权限</text>
			</view>
		</view>

		<!-- 功能模块 -->
		<view class="card">
			<view class="card-head">
				<text class="card-title">功能模块</text>
				<text class="card-sub">由企业管理员开通</text>
			</view>
			<view v-for="m in modules" :key="m.key" class="mod" @click="openModule(m)">
				<view class="mod-icon" :style="{ background: m.bg }">
					<app-icon :name="m.icon" :size="30" :color="m.color" />
				</view>
				<view class="mod-body">
					<text class="mod-name">{{ m.name }}</text>
					<text class="mod-desc">{{ m.desc }}</text>
				</view>
				<view class="mod-state" :class="{ 'mod-state--off': !m.enabled }">
					<text class="mod-state-text">{{ m.enabled ? '可以用' : '没开通' }}</text>
				</view>
			</view>
		</view>

		<view class="tip">
			<app-icon name="info" :size="26" color="#64748b" />
			<text class="tip-text">系统与栏目的访问权限由企业管理员在电脑上分配。刚调整过的话，点上面的「同步」就会更新。</text>
		</view>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import { useUserStore } from '@/store/user.js'
import { useSystemStore } from '@/store/system.js'
import { ensureAiAccess, useAiAccessStore } from '@/store/ai-access.js'
import { getCloudApiUrl } from '@/utils/core/config.js'
import { refreshAccessibleSystems, findAccessibleSystem } from '@/utils/app/session-gate.js'
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'

const userStore = useUserStore()
const systemStore = useSystemStore()
const aiAccess = useAiAccessStore()

const loadingSystems = ref(false)
const failedIcons = ref({})

const identity = computed(() => userStore.userInfo?.identity || '')
const isAdmin = computed(() => /管理员|admin/i.test(identity.value))
const roleDesc = computed(() =>
	isAdmin.value ? '可以管理企业里的系统和成员' : '可以使用管理员分配给你的系统'
)

const systems = computed(() => systemStore.accessibleSystems || [])

const modules = computed(() => [
	{ key: 'approval', name: '审批中心', desc: '待办 / 抄送 / 我发起', icon: 'check-square', color: '#1d4ed8', bg: '#e8efff', enabled: true, url: '/pages/approval/list?approvalType=1' },
	{ key: 'build', name: 'AI 搭建系统', desc: '对话式生成表单、流程、看板', icon: 'building', color: '#5b21b6', bg: '#f1ecff', enabled: aiAccess.canBuild, url: '/pages/ai/build' },
	{ key: 'insight', name: 'AI 问数', desc: '自然语言查询业务数据', icon: 'chart-bar', color: '#0e7490', bg: '#e0f7fa', enabled: aiAccess.canInsight, url: '/pages/ai/insight' },
	{ key: 'reports', name: '报告管理', desc: '生成与在线预览分析报告', icon: 'file-text', color: '#b45309', bg: '#fff4e5', enabled: aiAccess.canInsight, url: '/pages/ai/reports' },
	{ key: 'survey', name: '问卷与考试', desc: '创建问卷、扫码填写、在线考试', icon: 'clipboard-edit', color: '#047857', bg: '#e6f7ef', enabled: true, url: '/pages/survey/index' }
])

const getSystemIconUrl = (icon) => {
	if (!icon) return ''
	return String(icon).startsWith('http') ? icon : getCloudApiUrl() + icon
}

const firstLetter = (name) => String(name || '').trim().charAt(0)

const onIconError = (item) => {
	if (!item || item.id === undefined) return
	failedIcons.value = { ...failedIcons.value, [item.id]: true }
}

const reloadSystems = async () => {
	if (loadingSystems.value) return
	loadingSystems.value = true
	try {
		await refreshAccessibleSystems()
		uni.showToast({ title: '权限已同步', icon: 'none' })
	} catch (e) {
		uni.showToast({ title: '同步失败，请稍后重试', icon: 'none' })
	} finally {
		loadingSystems.value = false
	}
}

const openSystem = (item) => {
	const matched = findAccessibleSystem(item.id)
	if (!matched) {
		uni.showToast({ title: '暂无权限访问该系统', icon: 'none' })
		return
	}
	uni.navigateTo({
		url: buildUniappPageUrl('/pages/column/list', { systemId: matched.id, systemName: matched.name || '' })
	})
}

const openModule = (m) => {
	if (m.enabled) {
		uni.navigateTo({ url: m.url })
		return
	}
	uni.showModal({ title: `「${m.name}」没开通`, content: '需要用的话，请联系企业管理员给你开通。', showCancel: false, confirmText: '知道了' })
}

onShow(() => {
	ensureAiAccess({ force: true })
})
</script>

<style scoped>
.page {
	min-height: 100vh;
	background: #f4f6fb;
	padding: 0 24rpx calc(40rpx + env(safe-area-inset-bottom));
	box-sizing: border-box;
}

.role-card {
	display: flex;
	flex-direction: row;
	align-items: center;
	margin-top: 16rpx;
	padding: 32rpx 28rpx;
	border-radius: 28rpx;
	background: linear-gradient(135deg, #2b6eff 0%, #6c5ce7 100%);
	box-shadow: 0 12rpx 32rpx rgba(43, 110, 255, 0.28);
}

.role-icon {
	width: 88rpx;
	height: 88rpx;
	border-radius: 50%;
	background: rgba(255, 255, 255, 0.18);
	border: 2rpx solid rgba(255, 255, 255, 0.4);
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
}

.role-body {
	flex: 1;
	min-width: 0;
	margin-left: 22rpx;
}

.role-name {
	display: block;
	font-size: 34rpx;
	font-weight: 700;
	color: #fff;
	line-height: 1.3;
}

.role-desc {
	display: block;
	margin-top: 8rpx;
	font-size: 24rpx;
	color: rgba(255, 255, 255, 0.85);
	line-height: 1.5;
}

.card {
	margin-top: 24rpx;
	background: #fff;
	border-radius: 24rpx;
	padding: 8rpx 28rpx 12rpx;
	box-shadow: 0 6rpx 24rpx rgba(15, 23, 42, 0.04);
}

.card-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	padding: 24rpx 0 12rpx;
}

.card-title {
	font-size: 30rpx;
	font-weight: 700;
	color: #0f172a;
}

.card-sub {
	font-size: 22rpx;
	color: #94a3b8;
}

.card-action {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 6rpx 10rpx;
}

.card-action-text {
	margin-left: 6rpx;
	font-size: 24rpx;
	color: #2b6eff;
}

.sys-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 22rpx 0;
	border-top: 1rpx solid #f1f5f9;
}

.sys-icon {
	width: 80rpx;
	height: 80rpx;
	border-radius: 20rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	overflow: hidden;
	flex-shrink: 0;
}

.sys-icon--0 { background: linear-gradient(135deg, #2b6eff, #5b8def); }
.sys-icon--1 { background: linear-gradient(135deg, #10b981, #34d399); }
.sys-icon--2 { background: linear-gradient(135deg, #f59e0b, #fbbf24); }
.sys-icon--3 { background: linear-gradient(135deg, #8b5cf6, #a78bfa); }

.sys-icon-img {
	width: 100%;
	height: 100%;
}

.sys-icon-letter {
	font-size: 34rpx;
	font-weight: 700;
	color: #fff;
}

.sys-body {
	flex: 1;
	min-width: 0;
	margin: 0 16rpx 0 20rpx;
}

.sys-name {
	display: block;
	font-size: 29rpx;
	font-weight: 600;
	color: #0f172a;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.sys-desc {
	display: block;
	margin-top: 6rpx;
	font-size: 23rpx;
	color: #94a3b8;
}

.empty {
	display: flex;
	flex-direction: column;
	align-items: center;
	padding: 48rpx 0 40rpx;
}

.empty-text {
	margin-top: 16rpx;
	font-size: 25rpx;
	color: #94a3b8;
	text-align: center;
}

.mod {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 22rpx 0;
	border-top: 1rpx solid #f1f5f9;
}

.mod-icon {
	width: 64rpx;
	height: 64rpx;
	border-radius: 18rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
}

.mod-body {
	flex: 1;
	min-width: 0;
	margin: 0 16rpx 0 20rpx;
}

.mod-name {
	display: block;
	font-size: 28rpx;
	font-weight: 600;
	color: #0f172a;
}

.mod-desc {
	display: block;
	margin-top: 4rpx;
	font-size: 23rpx;
	color: #94a3b8;
}

.mod-state {
	padding: 6rpx 16rpx;
	border-radius: 999rpx;
	background: #dcfce7;
	flex-shrink: 0;
}

.mod-state--off {
	background: #f1f5f9;
}

.mod-state-text {
	font-size: 22rpx;
	font-weight: 600;
	color: #15803d;
}

.mod-state--off .mod-state-text {
	color: #94a3b8;
}

.tip {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	margin-top: 28rpx;
	padding: 0 8rpx;
}

.tip-text {
	flex: 1;
	margin-left: 10rpx;
	font-size: 24rpx;
	color: #64748b;
	line-height: 1.6;
}
</style>
