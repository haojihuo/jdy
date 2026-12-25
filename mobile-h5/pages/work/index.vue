<template>
	<view class="work" :class="{ 'work--large': largeFontMode }">
		<view class="work-head" :style="{ paddingTop: statusBarHeight + 'px' }">
			<view class="work-bar" :style="{ height: navBarHeight + 'px' }">
				<text class="work-title">工作台</text>
			</view>
			<view class="work-search" @click="go('/pages/search/index')">
				<app-icon class="work-search-icon" name="search" :size="30" color="#94a3b8" />
				<text class="work-search-input work-search-placeholder">搜系统、栏目、审批</text>
			</view>
		</view>

		<!-- 审批概览（参考图3左彩色胶囊卡） -->
		<view class="block">
			<view class="block-head">
				<text class="block-title">审批中心</text>
				<text class="block-sub">{{ todayLabel }}</text>
			</view>
			<view class="approve-row">
				<view class="approve-card approve-card--red" @click="approvalClick('1')">
					<text class="approve-num">{{ todoCount }}</text>
					<text class="approve-label">待我审批</text>
					<text class="approve-hint">需尽快处理</text>
				</view>
				<view class="approve-card approve-card--amber" @click="approvalClick('4')">
					<text class="approve-num">{{ ccUnreadCount }}</text>
					<text class="approve-label">抄送未读</text>
					<text class="approve-hint">知会事项</text>
				</view>
				<view class="approve-card approve-card--blue" @click="approvalClick('2')">
					<view class="approve-num approve-num--icon"><app-icon name="send" :size="44" color="#2b6eff" /></view>
					<text class="approve-label">我发起的</text>
					<text class="approve-hint">进度跟踪</text>
				</view>
			</view>
		</view>

		<!-- 没有 AI 权限的人只看到问卷考试 -->
		<view class="block">
			<view class="block-head">
				<text class="block-title">{{ aiAccess.canUse ? 'AI 智造' : '常用工具' }}</text>
				<view v-if="aiAccess.canUse && uiStore.aiPointsText" class="block-points" @click="go('/pages/ai/points')">
					<app-icon name="zap" :size="20" color="#c2410c" />
					<text class="block-points-text">{{ uiStore.aiPointsText }}</text>
				</view>
			</view>
			<view class="tool-grid">
				<view v-if="aiAccess.canBuild" class="tool-item" @click="go('/pages/ai/build')">
					<view class="tool-icon tool-icon--blue"><app-icon name="building" :size="36" color="#1d4ed8" /></view>
					<text class="tool-name">AI 搭建系统</text>
					<text class="tool-desc">提问 → 对话 → 发布</text>
				</view>
				<view v-if="aiAccess.canInsight" class="tool-item" @click="go('/pages/ai/insight')">
					<view class="tool-icon tool-icon--cyan"><app-icon name="chart-bar" :size="36" color="#0e7490" /></view>
					<text class="tool-name">AI 问数</text>
					<text class="tool-desc">自然语言查数</text>
				</view>
				<view v-if="aiAccess.canInsight" class="tool-item" @click="go('/pages/ai/reports')">
					<view class="tool-icon tool-icon--purple"><app-icon name="file-text" :size="36" color="#5b21b6" /></view>
					<text class="tool-name">报告管理</text>
					<text class="tool-desc">在线预览导出</text>
				</view>
				<view class="tool-item" @click="go('/pages/survey/index')">
					<view class="tool-icon tool-icon--green"><app-icon name="clipboard-edit" :size="36" color="#047857" /></view>
					<text class="tool-name">问卷考试</text>
					<text class="tool-desc">扫码即填</text>
				</view>
			</view>
		</view>

		<!-- 云平台系统 -->
		<view class="block">
			<view class="block-head">
				<text class="block-title">云平台系统</text>
				<text class="block-sub">{{ systems.length }} 个可用</text>
			</view>

			<view v-if="systems.length" class="sys-list">
				<view
					v-for="(item, index) in systems"
					:key="item.id || index"
					class="sys-item"
					@click="systemClick(item)"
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
						<text v-if="systemTodos[item.id]" class="sys-desc sys-desc--todo">您有 {{ systemTodos[item.id] }} 件事要做</text>
						<text v-else class="sys-desc">{{ item.code ? `编码 ${item.code}` : '企业业务系统' }} · 点击进入栏目</text>
					</view>
					<view class="sys-enter">
						<text class="sys-enter-text">进入</text>
					</view>
				</view>
			</view>
			<view v-else class="sys-empty">
				<text class="sys-empty-text">{{ aiAccess.canBuild ? '还没有可用的系统，可以用上面的「AI 搭建系统」搭一套' : '还没有可用的系统，请联系企业管理员给你开通' }}</text>
			</view>
		</view>

		<app-tab-bar current="work" :work-badge="todoCount" />
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import { useUserStore } from '@/store/user.js'
import { useSystemStore } from '@/store/system.js'
import { useUiModeStore } from '@/store/ui-mode.js'
import { ensureAiAccess, useAiAccessStore } from '@/store/ai-access.js'
import { getSystemInfo } from '@/utils/ui/system-info.js'
import { getCloudApiUrl } from '@/utils/core/config.js'
import { findAccessibleSystem } from '@/utils/app/session-gate.js'
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'
import { loadApprovalNavBadges, peekApprovalHomeBadgeSeed } from '@/utils/approval/nav-badges.js'
import { todoCountsFor } from '@/utils/app/product-todos.js'
import AppTabBar from '@/components/app-tab-bar/app-tab-bar.vue'

const userStore = useUserStore()
const systemStore = useSystemStore()
const uiStore = useUiModeStore()
const aiAccess = useAiAccessStore()

const largeFontMode = computed(() => uiStore.largeFontMode)

const todoCount = ref(0)
const ccUnreadCount = ref(0)
const failedIcons = ref({})

const statusBarHeight = ref(20)
const navBarHeight = ref(44)
try {
	const sys = getSystemInfo()
	statusBarHeight.value = sys.statusBarHeight || 20
	// #ifdef MP-WEIXIN
	const rect = uni.getMenuButtonBoundingClientRect ? uni.getMenuButtonBoundingClientRect() : null
	if (rect && rect.height) {
		navBarHeight.value = rect.height + (rect.top - statusBarHeight.value) * 2
	}
	// #endif
} catch (e) {
	// 默认值
}

const todayLabel = computed(() => {
	const d = new Date()
	const w = ['日', '一', '二', '三', '四', '五', '六'][d.getDay()]
	return `${d.getMonth() + 1}月${d.getDate()}日 周${w}`
})

const systems = computed(() => systemStore.accessibleSystems || [])

const getSystemIconUrl = (icon) => {
	if (!icon) return ''
	return String(icon).startsWith('http') ? icon : getCloudApiUrl() + icon
}

const firstLetter = (name) => String(name || '').trim().charAt(0)

const onIconError = (item) => {
	if (!item || item.id === undefined) return
	failedIcons.value = { ...failedIcons.value, [item.id]: true }
}

/** 每个系统有几件要做的（只有开了产品首页的系统才有） */
const systemTodos = ref({})

const loadBadges = async () => {
	if (!userStore.token || !userStore.companyId) return
	const seed = peekApprovalHomeBadgeSeed()
	if (seed) {
		todoCount.value = seed.todoCount
		ccUnreadCount.value = seed.ccUnreadCount
	}
	try {
		const badges = await loadApprovalNavBadges({ accessibleSystems: systems.value })
		todoCount.value = badges.todoCount
		ccUnreadCount.value = badges.ccUnreadCount
	} catch {
		// 保留
	}
}

onShow(() => {
	uiStore.closeAiSheet()
	loadBadges()
	if (userStore.token && userStore.companyId) todoCountsFor(systems.value).then((n) => { systemTodos.value = n })
	ensureAiAccess()
})

const approvalClick = (index) => {
	uni.navigateTo({ url: `/pages/approval/list?approvalType=${index}` })
}

const systemClick = async (item) => {
	const matched = findAccessibleSystem(item.id)
	if (!matched) {
		uni.showToast({ title: '暂无权限访问该系统', icon: 'none' })
		return
	}
	uni.navigateTo({
		url: buildUniappPageUrl('/pages/column/list', { systemId: matched.id, systemName: matched.name || '' })
	})
}

const go = (url) => uni.navigateTo({ url })
</script>

<style scoped>
.work {
	min-height: 100vh;
	background: #f4f6fb;
	padding-bottom: 24rpx;
}

.work-head {
	background: linear-gradient(180deg, #e4edff 0%, #f4f6fb 100%);
	padding: 0 28rpx 24rpx;
}

.work-bar {
	display: flex;
	align-items: center;
}

.work-title {
	font-size: 36rpx;
	font-weight: 800;
	color: #0f172a;
}

.work-search {
	margin-top: 8rpx;
	height: 76rpx;
	border-radius: 999rpx;
	background: #fff;
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 0 24rpx;
	box-shadow: 0 6rpx 20rpx rgba(43, 110, 255, 0.08);
	box-sizing: border-box;
}

.work-search-icon {
	font-size: 30rpx;
	color: #94a3b8;
	margin-right: 12rpx;
}

.work-search-placeholder {
	color: #94a3b8;
}

.work-search-input {
	flex: 1;
	font-size: 26rpx;
	height: 76rpx;
	line-height: 76rpx;
}

.block {
	margin: 20rpx 28rpx 0;
	background: #fff;
	border-radius: 28rpx;
	padding: 26rpx 24rpx;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.04);
}

.block-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 20rpx;
}

.block-title {
	font-size: 32rpx;
	font-weight: 700;
	color: #0f172a;
}

.block-sub {
	font-size: 22rpx;
	color: #94a3b8;
}

.block-points {
	padding: 6rpx 16rpx;
	border-radius: 999rpx;
	background: #fff7ed;
	border: 1rpx solid #fed7aa;
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 6rpx;
}

.block-points-text {
	font-size: 20rpx;
	color: #c2410c;
	font-weight: 600;
}

.approve-row {
	display: flex;
	flex-direction: row;
	gap: 16rpx;
}

.approve-card {
	flex: 1;
	border-radius: 22rpx;
	padding: 22rpx 18rpx;
	display: flex;
	flex-direction: column;
}

.approve-card--red { background: linear-gradient(145deg, #fff1f2, #ffe4e6); }
.approve-card--amber { background: linear-gradient(145deg, #fffbeb, #fef3c7); }
.approve-card--blue { background: linear-gradient(145deg, #eff6ff, #dbeafe); }

.approve-num {
	font-size: 48rpx;
	font-weight: 800;
	color: #0f172a;
	line-height: 1;
}

.approve-num--icon {
	height: 48rpx;
	display: flex;
	align-items: center;
}

.approve-card--red .approve-num { color: #e11d48; }
.approve-card--amber .approve-num { color: #d97706; }

.approve-label {
	margin-top: 12rpx;
	font-size: 26rpx;
	font-weight: 600;
	color: #0f172a;
}

.approve-hint {
	margin-top: 4rpx;
	font-size: 20rpx;
	color: #64748b;
}

.tool-grid {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 16rpx;
}

.tool-item {
	width: calc(50% - 8rpx);
	border-radius: 22rpx;
	background: #f8fafc;
	border: 1rpx solid #eef2f7;
	padding: 22rpx 20rpx;
	box-sizing: border-box;
	display: flex;
	flex-direction: column;
}

.tool-icon {
	width: 72rpx;
	height: 72rpx;
	border-radius: 22rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 34rpx;
	margin-bottom: 14rpx;
}

.tool-icon--blue { background: #dbeafe; }
.tool-icon--cyan { background: #cffafe; }
.tool-icon--purple { background: #ede9fe; }
.tool-icon--green { background: #dcfce7; }

.tool-name {
	font-size: 27rpx;
	font-weight: 700;
	color: #0f172a;
}

.tool-desc {
	margin-top: 4rpx;
	font-size: 21rpx;
	color: #94a3b8;
}

.sys-list {
	display: flex;
	flex-direction: column;
	gap: 14rpx;
}

.sys-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 18rpx;
	border-radius: 22rpx;
	background: #f8fafc;
	border: 1rpx solid #eef2f7;
}

.sys-icon {
	width: 84rpx;
	height: 84rpx;
	border-radius: 24rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 18rpx;
	flex-shrink: 0;
	overflow: hidden;
}

.sys-icon--0 { background: linear-gradient(135deg, #2b6eff, #60a5fa); }
.sys-icon--1 { background: linear-gradient(135deg, #0ea5e9, #67e8f9); }
.sys-icon--2 { background: linear-gradient(135deg, #8b5cf6, #c4b5fd); }
.sys-icon--3 { background: linear-gradient(135deg, #f59e0b, #fcd34d); }

.sys-icon-img { width: 100%; height: 100%; }

.sys-icon-letter {
	font-size: 34rpx;
	font-weight: 700;
	color: #fff;
}

.sys-body { flex: 1; min-width: 0; }

.sys-name {
	display: block;
	font-size: 28rpx;
	font-weight: 700;
	color: #0f172a;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.sys-desc {
	display: block;
	font-size: 21rpx;
	color: #94a3b8;
	margin-top: 4rpx;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}
.sys-desc--todo {
	color: #dc2626;
	font-weight: 600;
}

.sys-enter {
	padding: 10rpx 22rpx;
	border-radius: 999rpx;
	background: #2b6eff;
	margin-left: 12rpx;
}

.sys-enter-text {
	font-size: 22rpx;
	color: #fff;
	font-weight: 600;
}

.sys-empty {
	padding: 40rpx 0;
	text-align: center;
}

.sys-empty-text {
	font-size: 24rpx;
	color: #94a3b8;
}

.work--large .work-title { font-size: 42rpx; }
.work--large .block-title { font-size: 36rpx; }
.work--large .approve-label { font-size: 30rpx; }
.work--large .approve-hint { font-size: 24rpx; }
.work--large .tool-name { font-size: 31rpx; }
.work--large .tool-desc { font-size: 25rpx; }
.work--large .sys-name { font-size: 32rpx; }
.work--large .sys-desc { font-size: 25rpx; }
.work--large .sys-enter-text { font-size: 26rpx; }
</style>
