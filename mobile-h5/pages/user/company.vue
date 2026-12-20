<template>
	<view class="page">
		<app-nav-bar title="企业信息" background="#f4f6fb" fallback-url="/pages/mine/index" />

		<!-- 企业主卡 -->
		<view class="hero">
			<view class="hero-logo">
				<text class="hero-logo-text">{{ companyInitial }}</text>
			</view>
			<view class="hero-body">
				<text class="hero-name">{{ companyName }}</text>
				<view class="hero-meta">
					<text class="hero-meta-text">企业 ID：{{ companyId || '—' }}</text>
					<view class="hero-copy" @click="copyText(companyId, '企业 ID')">
						<app-icon name="copy" :size="24" color="#64748b" />
					</view>
				</view>
			</view>
			<view class="status-pill" :class="`status-pill--${statusMeta.tone}`">
				<text class="status-pill-text">{{ statusMeta.label }}</text>
			</view>
		</view>

		<!-- 套餐与订阅 -->
		<view class="card">
			<view class="card-head">
				<text class="card-title">套餐与订阅</text>
				<view class="card-action" @click="reloadSubscription">
					<app-icon name="refresh" :size="24" color="#2b6eff" :spin="loadingSub" />
					<text class="card-action-text">{{ loadingSub ? '刷新中' : '刷新' }}</text>
				</view>
			</view>
			<view class="kv">
				<text class="kv-label">当前套餐</text>
				<text class="kv-value">{{ subscription.plan_name || '—' }}</text>
			</view>
			<view class="kv">
				<text class="kv-label">套餐状态</text>
				<text class="kv-value" :class="`kv-value--${statusMeta.tone}`">{{ statusMeta.label }}</text>
			</view>
			<view class="kv">
				<text class="kv-label">到期时间</text>
				<text class="kv-value">{{ subscription.expires_at || '—' }}</text>
			</view>
			<view v-if="subscription.grace_ends_at" class="kv">
				<text class="kv-label">宽限期截止</text>
				<text class="kv-value kv-value--warn">{{ subscription.grace_ends_at }}</text>
			</view>
			<view v-if="aiAccess.canUse && aiMonthlyLimit" class="kv kv--link" @click="go('/pages/ai/points')">
				<text class="kv-label">AI 点数</text>
				<view class="kv-right">
					<text class="kv-value">{{ aiMonthlyLimit }}</text>
					<app-icon name="chevron-right" :size="26" color="#cbd5e1" />
				</view>
			</view>
		</view>

		<!-- 我在企业 -->
		<view class="card">
			<view class="card-head">
				<text class="card-title">我在本企业</text>
			</view>
			<view class="kv">
				<text class="kv-label">身份</text>
				<text class="kv-value">{{ identity || '普通成员' }}</text>
			</view>
			<view class="kv">
				<text class="kv-label">所属部门</text>
				<text class="kv-value">{{ deptName || '—' }}</text>
			</view>
			<view class="kv">
				<text class="kv-label">工号</text>
				<text class="kv-value">{{ employeeNo || '—' }}</text>
			</view>
			<view class="kv kv--link" @click="go('/pages/user/permissions')">
				<text class="kv-label">可访问系统</text>
				<view class="kv-right">
					<text class="kv-value">{{ systemCount }} 个</text>
					<app-icon name="chevron-right" :size="26" color="#cbd5e1" />
				</view>
			</view>
		</view>

		<!-- 说明 -->
		<view class="tip">
			<app-icon name="info" :size="26" color="#64748b" />
			<text class="tip-text">套餐续费、成员与权限调整请联系企业管理员在 PC 端「企业管理」中操作。</text>
		</view>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { useUserStore } from '@/store/user.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useSystemStore } from '@/store/system.js'
import { useUiModeStore } from '@/store/ui-mode.js'
import { ensureAiAccess, useAiAccessStore } from '@/store/ai-access.js'
import { refreshSubscription, getSubscriptionBlockReason, isSubscriptionGrace } from '@/utils/app/session-gate.js'

const userStore = useUserStore()
const subscriptionStore = useSubscriptionStore()
const systemStore = useSystemStore()
const uiStore = useUiModeStore()
const aiAccess = useAiAccessStore()

const loadingSub = ref(false)

const info = computed(() => userStore.userInfo || {})
const companyInfo = computed(() => userStore.companyInfo || {})
const companyId = computed(() => userStore.companyId || '')
const companyName = computed(
	() => info.value.companyName || info.value.company_name || companyInfo.value.name || companyInfo.value.company_name || '未加入企业'
)
const companyInitial = computed(() => String(companyName.value || '企').trim().charAt(0))
const identity = computed(() => info.value.identity || '')
const deptName = computed(
	() => info.value.primary_dept_name || info.value.primary_department_name || info.value.dept_name || info.value.department || ''
)
const employeeNo = computed(() => info.value.number || '')
const systemCount = computed(() => (systemStore.accessibleSystems || []).length)

const subscription = computed(() => subscriptionStore.subscription || {})
const statusMeta = computed(() => {
	const sub = subscriptionStore.subscription
	if (!sub) return { label: '未获取', tone: 'gray' }
	const reason = getSubscriptionBlockReason(sub)
	if (reason === 'frozen') return { label: '已冻结', tone: 'danger' }
	if (reason === 'expired') return { label: '已到期', tone: 'danger' }
	if (isSubscriptionGrace(sub)) return { label: '宽限期', tone: 'warn' }
	return { label: '服务中', tone: 'ok' }
})

const aiMonthlyLimit = computed(() => {
	const p = uiStore.aiPoints
	if (!p) return ''
	if (p.unlimited) return '不限额'
	return `${Math.round(Number(p.monthlyLimit || 0)).toLocaleString('zh-CN')} 点/月`
})

const reloadSubscription = async () => {
	if (loadingSub.value) return
	loadingSub.value = true
	try {
		await refreshSubscription()
		uni.showToast({ title: '已更新', icon: 'none' })
	} catch (e) {
		uni.showToast({ title: '获取套餐信息失败', icon: 'none' })
	} finally {
		loadingSub.value = false
	}
}

const copyText = (text, label) => {
	if (!text) return
	uni.setClipboardData({
		data: String(text),
		success: () => uni.showToast({ title: `${label}已复制`, icon: 'none' })
	})
}

const go = (url) => uni.navigateTo({ url })

onLoad(() => {
	ensureAiAccess()
	if (!subscriptionStore.subscription && userStore.token) {
		refreshSubscription().catch(() => undefined)
	}
})
</script>

<style scoped>
.page {
	min-height: 100vh;
	background: #f4f6fb;
	padding: 0 24rpx calc(40rpx + env(safe-area-inset-bottom));
	box-sizing: border-box;
}

.hero {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 32rpx 28rpx;
	border-radius: 28rpx;
	background: linear-gradient(135deg, #e7ecff 0%, #f3f0ff 100%);
	border: 2rpx solid rgba(255, 255, 255, 0.9);
	margin-top: 16rpx;
}

.hero-logo {
	width: 96rpx;
	height: 96rpx;
	border-radius: 24rpx;
	background: linear-gradient(135deg, #2b6eff 0%, #6c5ce7 100%);
	display: flex;
	align-items: center;
	justify-content: center;
	box-shadow: 0 10rpx 24rpx rgba(43, 110, 255, 0.28);
	flex-shrink: 0;
}

.hero-logo-text {
	font-size: 44rpx;
	font-weight: 700;
	color: #fff;
}

.hero-body {
	flex: 1;
	min-width: 0;
	margin: 0 16rpx 0 20rpx;
}

.hero-name {
	display: block;
	font-size: 34rpx;
	font-weight: 700;
	color: #0f172a;
	line-height: 1.3;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.hero-meta {
	display: flex;
	flex-direction: row;
	align-items: center;
	margin-top: 10rpx;
}

.hero-meta-text {
	font-size: 24rpx;
	color: #64748b;
}

.hero-copy {
	margin-left: 10rpx;
	padding: 6rpx;
}

.status-pill {
	padding: 8rpx 18rpx;
	border-radius: 999rpx;
	flex-shrink: 0;
}

.status-pill--ok { background: #dcfce7; }
.status-pill--warn { background: #fef3c7; }
.status-pill--danger { background: #fee2e2; }
.status-pill--gray { background: #e2e8f0; }

.status-pill-text {
	font-size: 22rpx;
	font-weight: 600;
}

.status-pill--ok .status-pill-text { color: #15803d; }
.status-pill--warn .status-pill-text { color: #b45309; }
.status-pill--danger .status-pill-text { color: #b91c1c; }
.status-pill--gray .status-pill-text { color: #475569; }

.card {
	margin-top: 24rpx;
	background: #fff;
	border-radius: 24rpx;
	padding: 8rpx 28rpx;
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

.kv {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	padding: 24rpx 0;
	border-top: 1rpx solid #f1f5f9;
}

.kv-label {
	font-size: 28rpx;
	color: #64748b;
	flex-shrink: 0;
}

.kv-value {
	font-size: 28rpx;
	color: #0f172a;
	font-weight: 500;
	text-align: right;
	margin-left: 24rpx;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.kv-value--ok { color: #15803d; }
.kv-value--warn { color: #b45309; }
.kv-value--danger { color: #b91c1c; }
.kv-value--gray { color: #475569; }

.kv-right {
	display: flex;
	flex-direction: row;
	align-items: center;
	min-width: 0;
}

.kv-right .kv-value {
	margin-right: 6rpx;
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
