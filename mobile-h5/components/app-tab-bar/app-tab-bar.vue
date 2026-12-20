<template>
	<view class="tabbar-root" :class="{ 'tabbar-root--large': largeFontMode }">
		<!-- 占位高度，避免页面底部内容被固定导航遮挡 -->
		<view class="tabbar-placeholder" />

		<!-- 中央 AI 智造动作面板（参考图2中央凸起按钮弹出） -->
		<view
			v-if="sheetRendered && aiAccess.canUse"
			class="ai-sheet-mask"
			:class="{ 'ai-sheet-mask--closing': sheetClosing }"
			@touchmove.stop.prevent
			@click="closeAiSheet"
		>
			<view class="ai-sheet-panel" :class="{ 'ai-sheet-panel--closing': sheetClosing }" @click.stop>
				<view class="ai-sheet-tail" />
				<view class="ai-sheet-head">
					<view class="ai-sheet-head-left">
						<view class="ai-sheet-sparkle"><app-icon name="sparkles" :size="34" color="#fff" /></view>
						<view>
							<text class="ai-sheet-title">津点云 AI 智造中心</text>
							<text class="ai-sheet-sub">一句话搭建业务系统 · 自然语言问数出报告</text>
						</view>
					</view>
					<view v-if="uiStore.aiPointsText" class="ai-sheet-points" @click="goPage('/pages/ai/points')">
						<app-icon class="ai-sheet-points-dot" name="zap" :size="22" color="#fde68a" />
						<text class="ai-sheet-points-num">{{ uiStore.aiPointsText }}</text>
						<text class="ai-sheet-points-arrow">{{ '>' }}</text>
					</view>
				</view>

				<view class="ai-sheet-grid">
					<view v-if="aiAccess.canBuild" class="ai-sheet-card ai-sheet-card--primary" @click="goPage('/pages/ai/build')">
						<view class="ai-sheet-card-badge">核心推荐</view>
						<view class="ai-sheet-card-icon"><app-icon name="building" :size="48" color="#fff" /></view>
						<text class="ai-sheet-card-name">AI 搭建系统</text>
						<text class="ai-sheet-card-desc">从提问 → 专家追问 → 表单/流程/看板蓝图 → 一键发布</text>
					</view>

					<view class="ai-sheet-col">
						<view class="ai-sheet-card ai-sheet-card--cyan" @click="goPage('/pages/ai/insight')">
							<view class="ai-sheet-card-row">
								<view class="ai-sheet-card-icon-sm"><app-icon name="chart-bar" :size="34" color="#0e7490" /></view>
								<view class="ai-sheet-card-meta">
									<text class="ai-sheet-card-name-sm">AI 智能问数</text>
									<text class="ai-sheet-card-desc-sm">对话查数 · 思维链溯源</text>
								</view>
							</view>
						</view>

						<view class="ai-sheet-card ai-sheet-card--purple" @click="goPage('/pages/ai/reports')">
							<view class="ai-sheet-card-row">
								<view class="ai-sheet-card-icon-sm"><app-icon name="file-text" :size="34" color="#5b21b6" /></view>
								<view class="ai-sheet-card-meta">
									<text class="ai-sheet-card-name-sm">AI 报告管理</text>
									<text class="ai-sheet-card-desc-sm">一键成稿 · 在线预览</text>
								</view>
							</view>
						</view>
					</view>
				</view>

				<view class="ai-sheet-quick-row">
					<view class="ai-sheet-quick-item" @click="goPage('/pages/survey/index')">
						<app-icon class="ai-sheet-quick-icon" name="clipboard-edit" :size="26" color="#10b981" />
						<text class="ai-sheet-quick-text">问卷/考试</text>
					</view>
					<view class="ai-sheet-quick-item" @click="goPage('/pages/ai/points')">
						<app-icon class="ai-sheet-quick-icon" name="gem" :size="26" color="#f59e0b" />
						<text class="ai-sheet-quick-text">AI 点数明细</text>
					</view>
					<view class="ai-sheet-quick-item" @click="onToggleLargeFont">
						<app-icon class="ai-sheet-quick-icon" name="text-size" :size="26" color="#2b6eff" />
						<text class="ai-sheet-quick-text">{{ largeFontMode ? '切回标准字号' : '切换大字版' }}</text>
					</view>
				</view>

				<view class="ai-sheet-close-bar" @click="closeAiSheet">
					<view class="ai-sheet-close-icon"><app-icon name="x" :size="26" color="#64748b" /></view>
				</view>
			</view>
		</view>

		<!-- 底部固定导航栏 -->
		<view class="tabbar-bar">
			<!-- 首页 -->
			<view
				class="tabbar-item"
				:class="{ 'tabbar-item--active': current === 'home' }"
				@click="switchTab('home', '/pages/home/index')"
			>
				<view class="tabbar-icon-box">
					<view class="tabbar-glyph" :class="{ 'tabbar-glyph--active': current === 'home' }">
						<app-icon name="home" :size="largeFontMode ? 42 : 36" :color="current === 'home' ? '#fff' : '#94a3b8'" :stroke-width="2.2" />
					</view>
				</view>
				<text class="tabbar-label">首页</text>
			</view>

			<!-- 工作 -->
			<view
				class="tabbar-item"
				:class="{ 'tabbar-item--active': current === 'work' }"
				@click="switchTab('work', '/pages/work/index')"
			>
				<view class="tabbar-icon-box">
					<view class="tabbar-glyph" :class="{ 'tabbar-glyph--active': current === 'work' }">
						<app-icon name="grid" :size="largeFontMode ? 42 : 36" :color="current === 'work' ? '#fff' : '#94a3b8'" :stroke-width="2.2" />
					</view>
					<view v-if="workBadge > 0" class="tabbar-badge">
						<text class="tabbar-badge-text">{{ workBadge > 99 ? '99+' : workBadge }}</text>
					</view>
				</view>
				<text class="tabbar-label">工作</text>
			</view>

			<!-- 中央凸起 AI 按钮（仅在标准 5 栏模式显示；大字版隐藏，改为 4 栏） -->
			<view
				v-if="!largeFontMode && aiAccess.canUse"
				class="tabbar-center"
				@click="toggleAiSheet"
			>
				<view class="tabbar-center-halo">
					<view class="tabbar-center-orb" :class="{ 'tabbar-center-orb--open': aiSheetVisible }">
						<view class="tabbar-center-ring" />
						<view class="tabbar-center-cube" :class="{ 'tabbar-center-cube--open': aiSheetVisible }">
							<app-icon name="sparkles" :size="54" color="#fff" :stroke-width="2.2" />
						</view>
					</view>
				</view>
			</view>

			<!-- 消息（公告中心） -->
			<view
				class="tabbar-item"
				:class="{ 'tabbar-item--active': current === 'message' }"
				@click="switchTab('message', '/pages/message/index')"
			>
				<view class="tabbar-icon-box">
					<view class="tabbar-glyph" :class="{ 'tabbar-glyph--active': current === 'message' }">
						<app-icon name="megaphone" :size="largeFontMode ? 42 : 36" :color="current === 'message' ? '#fff' : '#94a3b8'" :stroke-width="2.2" />
					</view>
					<view v-if="msgBadge > 0" class="tabbar-badge">
						<text class="tabbar-badge-text">{{ msgBadge > 99 ? '99+' : msgBadge }}</text>
					</view>
				</view>
				<text class="tabbar-label">消息</text>
			</view>

			<!-- 我的 -->
			<view
				class="tabbar-item"
				:class="{ 'tabbar-item--active': current === 'mine' }"
				@click="switchTab('mine', '/pages/mine/index')"
			>
				<view class="tabbar-icon-box">
					<view class="tabbar-glyph" :class="{ 'tabbar-glyph--active': current === 'mine' }">
						<app-icon name="user" :size="largeFontMode ? 42 : 36" :color="current === 'mine' ? '#fff' : '#94a3b8'" :stroke-width="2.2" />
					</view>
				</view>
				<text class="tabbar-label">我的</text>
			</view>
		</view>
	</view>
</template>

<script setup>
import { computed, ref, watch, onUnmounted } from 'vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { useAiAccessStore } from '@/store/ai-access.js'

const props = defineProps({
	current: {
		type: String,
		default: 'home'
	},
	workBadge: {
		type: Number,
		default: 0
	},
	msgBadge: {
		type: Number,
		default: 0
	}
})

const uiStore = useUiModeStore()
const aiAccess = useAiAccessStore()

const largeFontMode = computed(() => uiStore.largeFontMode)
const aiSheetVisible = computed(() => uiStore.aiSheetVisible)

/** 面板挂载状态：打开立即挂载播放入场动画；关闭先播退场动画再卸载 */
const SHEET_LEAVE_MS = 260
const sheetRendered = ref(false)
const sheetClosing = ref(false)
let sheetLeaveTimer = null

watch(
	aiSheetVisible,
	(visible) => {
		if (sheetLeaveTimer) {
			clearTimeout(sheetLeaveTimer)
			sheetLeaveTimer = null
		}
		if (visible) {
			sheetClosing.value = false
			sheetRendered.value = true
			return
		}
		if (!sheetRendered.value) return
		sheetClosing.value = true
		sheetLeaveTimer = setTimeout(() => {
			sheetLeaveTimer = null
			sheetRendered.value = false
			sheetClosing.value = false
		}, SHEET_LEAVE_MS)
	},
	{ immediate: true }
)

onUnmounted(() => {
	if (sheetLeaveTimer) clearTimeout(sheetLeaveTimer)
})

const toggleAiSheet = () => {
	if (uiStore.aiSheetVisible) {
		uiStore.closeAiSheet()
	} else {
		uiStore.openAiSheet()
	}
}

const closeAiSheet = () => {
	uiStore.closeAiSheet()
}

const switchTab = (key, url) => {
	uiStore.closeAiSheet()
	if (key === props.current) return
	uni.reLaunch({ url })
}

const goPage = (url) => {
	uiStore.closeAiSheet()
	uni.navigateTo({ url })
}

const onToggleLargeFont = () => {
	const next = uiStore.toggleLargeFontMode()
	uiStore.closeAiSheet()
	uni.showToast({
		title: next ? '已开启大字版' : '已切回标准版',
		icon: 'none'
	})
}
</script>

<style scoped>
/* #ifdef MP-WEIXIN */
:host {
	display: block;
}
/* #endif */

.tabbar-placeholder {
	width: 100%;
	height: calc(128rpx + env(safe-area-inset-bottom));
}

.tabbar-root--large .tabbar-placeholder {
	height: calc(144rpx + env(safe-area-inset-bottom));
}

.tabbar-bar {
	position: fixed;
	left: 0;
	right: 0;
	bottom: 0;
	z-index: 900;
	height: calc(112rpx + env(safe-area-inset-bottom));
	padding-bottom: env(safe-area-inset-bottom);
	background: rgba(255, 255, 255, 0.96);
	border-top: 1rpx solid rgba(226, 232, 240, 0.9);
	box-shadow: 0 -8rpx 32rpx rgba(15, 23, 42, 0.06);
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-around;
	box-sizing: border-box;
}

.tabbar-root--large .tabbar-bar {
	height: calc(128rpx + env(safe-area-inset-bottom));
}

.tabbar-item {
	flex: 1;
	height: 112rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	position: relative;
}

/* 图标 : 文字 = 1.5 : 1（标准 36 : 24，大字 42 : 28） */
.tabbar-icon-box {
	position: relative;
	width: 56rpx;
	height: 56rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-bottom: 4rpx;
}

.tabbar-glyph {
	width: 56rpx;
	height: 56rpx;
	border-radius: 18rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	transition: all 0.2s ease;
}

.tabbar-glyph--active {
	background: linear-gradient(135deg, #2b6eff 0%, #5b8def 100%);
	box-shadow: 0 6rpx 16rpx rgba(43, 110, 255, 0.28);
}

.tabbar-root--large .tabbar-icon-box,
.tabbar-root--large .tabbar-glyph {
	width: 64rpx;
	height: 64rpx;
}

.tabbar-label {
	font-size: 24rpx;
	color: #64748b;
	line-height: 1.2;
	font-weight: 500;
}

.tabbar-item--active .tabbar-label {
	color: #2b6eff;
	font-weight: 600;
}

.tabbar-root--large .tabbar-label {
	font-size: 28rpx;
	font-weight: 600;
}

.tabbar-badge {
	position: absolute;
	top: -6rpx;
	right: -14rpx;
	min-width: 30rpx;
	height: 30rpx;
	padding: 0 8rpx;
	border-radius: 999rpx;
	background: #ff4d4f;
	border: 2rpx solid #ffffff;
	display: flex;
	align-items: center;
	justify-content: center;
	box-sizing: border-box;
}

.tabbar-badge-text {
	font-size: 18rpx;
	color: #ffffff;
	font-weight: 600;
	line-height: 1;
}

/* 中央凸起 AI 球（参考图2底部中置立体球） */
.tabbar-center {
	width: 140rpx;
	height: 112rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: flex-start;
	box-sizing: border-box;
	position: relative;
}

.tabbar-center-halo {
	position: absolute;
	top: -40rpx;
	width: 120rpx;
	height: 120rpx;
	border-radius: 50%;
	background: #ffffff;
	padding: 8rpx;
	box-sizing: border-box;
	box-shadow: 0 -6rpx 24rpx rgba(43, 110, 255, 0.16);
	display: flex;
	align-items: center;
	justify-content: center;
}

.tabbar-center-orb {
	position: relative;
	width: 104rpx;
	height: 104rpx;
	border-radius: 50%;
	background: linear-gradient(135deg, #2b6eff 0%, #6c5ce7 55%, #00d2ff 100%);
	box-shadow: 0 10rpx 24rpx rgba(43, 110, 255, 0.38);
	display: flex;
	align-items: center;
	justify-content: center;
	transition: transform 0.28s cubic-bezier(0.34, 1.56, 0.64, 1), box-shadow 0.28s ease;
	overflow: hidden;
}

.tabbar-center-orb--open {
	transform: scale(0.92);
	box-shadow: 0 4rpx 14rpx rgba(43, 110, 255, 0.3);
}

/* 呼吸光环 */
.tabbar-center-ring {
	position: absolute;
	left: 50%;
	top: 50%;
	width: 104rpx;
	height: 104rpx;
	margin: -52rpx 0 0 -52rpx;
	border-radius: 50%;
	border: 3rpx solid rgba(255, 255, 255, 0.55);
	animation: tabbar-ring 2.4s ease-out infinite;
	pointer-events: none;
}

@keyframes tabbar-ring {
	0% { transform: scale(0.6); opacity: 0.9; }
	70% { transform: scale(1.05); opacity: 0; }
	100% { transform: scale(1.05); opacity: 0; }
}

.tabbar-center-cube {
	display: flex;
	align-items: center;
	justify-content: center;
	transition: transform 0.32s cubic-bezier(0.34, 1.56, 0.64, 1);
}

.tabbar-center-cube--open {
	transform: rotate(90deg) scale(0.9);
}

/* 弹出式 AI 智造面板：遮罩淡入 + 面板自底部弹起 */
.ai-sheet-mask {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 890;
	background: rgba(15, 23, 42, 0.48);
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
	animation: ai-mask-in 0.26s ease-out both;
}

.ai-sheet-mask--closing {
	animation: ai-mask-out 0.24s ease-in both;
}

.ai-sheet-panel {
	position: relative;
	margin: 0 24rpx calc(176rpx + env(safe-area-inset-bottom));
	background: linear-gradient(180deg, #eef5ff 0%, #ffffff 38%);
	border-radius: 36rpx;
	padding: 40rpx 32rpx 28rpx;
	box-shadow: 0 20rpx 60rpx rgba(15, 23, 42, 0.22);
	border: 2rpx solid rgba(255, 255, 255, 0.9);
	box-sizing: border-box;
	transform-origin: 50% 100%;
	animation: ai-sheet-in 0.38s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.ai-sheet-panel--closing {
	animation: ai-sheet-out 0.24s cubic-bezier(0.4, 0, 1, 1) both;
}

/* 面板底部指向中央球的小三角 */
.ai-sheet-tail {
	position: absolute;
	left: 50%;
	bottom: -14rpx;
	width: 28rpx;
	height: 28rpx;
	margin-left: -14rpx;
	background: #ffffff;
	border-right: 2rpx solid rgba(226, 232, 240, 0.9);
	border-bottom: 2rpx solid rgba(226, 232, 240, 0.9);
	transform: rotate(45deg);
	border-radius: 0 0 6rpx 0;
}

/* 面板内容分层上浮 */
.ai-sheet-head {
	animation: ai-item-in 0.42s cubic-bezier(0.22, 1, 0.36, 1) 0.06s both;
}

.ai-sheet-grid {
	animation: ai-item-in 0.42s cubic-bezier(0.22, 1, 0.36, 1) 0.12s both;
}

.ai-sheet-quick-row {
	animation: ai-item-in 0.42s cubic-bezier(0.22, 1, 0.36, 1) 0.18s both;
}

.ai-sheet-close-bar {
	animation: ai-item-in 0.42s cubic-bezier(0.22, 1, 0.36, 1) 0.22s both;
}

.ai-sheet-panel--closing .ai-sheet-head,
.ai-sheet-panel--closing .ai-sheet-grid,
.ai-sheet-panel--closing .ai-sheet-quick-row,
.ai-sheet-panel--closing .ai-sheet-close-bar {
	animation: none;
}

@keyframes ai-mask-in {
	from { opacity: 0; }
	to { opacity: 1; }
}

@keyframes ai-mask-out {
	from { opacity: 1; }
	to { opacity: 0; }
}

@keyframes ai-sheet-in {
	0% { opacity: 0; transform: translateY(120rpx) scale(0.9); }
	60% { opacity: 1; }
	100% { opacity: 1; transform: translateY(0) scale(1); }
}

@keyframes ai-sheet-out {
	from { opacity: 1; transform: translateY(0) scale(1); }
	to { opacity: 0; transform: translateY(90rpx) scale(0.94); }
}

@keyframes ai-item-in {
	from { opacity: 0; transform: translateY(28rpx); }
	to { opacity: 1; transform: translateY(0); }
}

.ai-sheet-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 32rpx;
}

.ai-sheet-head-left {
	display: flex;
	flex-direction: row;
	align-items: center;
	flex: 1;
	min-width: 0;
}

.ai-sheet-sparkle {
	width: 72rpx;
	height: 72rpx;
	border-radius: 22rpx;
	background: linear-gradient(135deg, #2b6eff 0%, #6c5ce7 100%);
	color: #ffffff;
	font-size: 32rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 16rpx;
	flex-shrink: 0;
}

.ai-sheet-title {
	display: block;
	font-size: 30rpx;
	font-weight: 700;
	color: #0f172a;
	line-height: 1.3;
}

.ai-sheet-sub {
	display: block;
	font-size: 22rpx;
	color: #64748b;
	margin-top: 4rpx;
}

.ai-sheet-points {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 10rpx 18rpx;
	border-radius: 999rpx;
	background: linear-gradient(135deg, #1e293b 0%, #334155 100%);
	flex-shrink: 0;
}

.ai-sheet-points-dot {
	font-size: 22rpx;
	margin-right: 6rpx;
}

.ai-sheet-points-num {
	font-size: 22rpx;
	font-weight: 700;
	color: #fde68a;
}

.ai-sheet-points-arrow {
	font-size: 20rpx;
	color: #94a3b8;
	margin-left: 6rpx;
}

.ai-sheet-grid {
	display: flex;
	flex-direction: row;
	gap: 22rpx;
}

.ai-sheet-card {
	border-radius: 26rpx;
	padding: 28rpx;
	box-sizing: border-box;
	position: relative;
	overflow: hidden;
}

.ai-sheet-card--primary {
	flex: 1.08;
	background: linear-gradient(145deg, #2b6eff 0%, #3b82f6 60%, #60a5fa 100%);
	color: #ffffff;
	display: flex;
	flex-direction: column;
	justify-content: space-between;
	min-height: 320rpx;
	box-shadow: 0 12rpx 28rpx rgba(43, 110, 255, 0.28);
}

.ai-sheet-card-badge {
	align-self: flex-start;
	padding: 4rpx 14rpx;
	border-radius: 999rpx;
	background: rgba(255, 255, 255, 0.22);
	font-size: 20rpx;
	color: #ffffff;
	font-weight: 600;
}

.ai-sheet-card-icon {
	margin: 20rpx 0 12rpx;
}

.ai-sheet-card-name {
	font-size: 32rpx;
	font-weight: 700;
	color: #ffffff;
}

.ai-sheet-card-desc {
	font-size: 22rpx;
	color: rgba(255, 255, 255, 0.88);
	line-height: 1.5;
	margin-top: 10rpx;
}

.ai-sheet-col {
	flex: 1;
	display: flex;
	flex-direction: column;
	gap: 22rpx;
}

.ai-sheet-card--cyan {
	flex: 1;
	display: flex;
	align-items: center;
	background: linear-gradient(135deg, #ecfeff 0%, #cffafe 100%);
	border: 1rpx solid #a5f3fc;
}

.ai-sheet-card--purple {
	flex: 1;
	display: flex;
	align-items: center;
	background: linear-gradient(135deg, #f5f3ff 0%, #ede9fe 100%);
	border: 1rpx solid #ddd6fe;
}

.ai-sheet-card-row {
	display: flex;
	flex-direction: row;
	align-items: center;
}

.ai-sheet-card-icon-sm {
	width: 72rpx;
	height: 72rpx;
	border-radius: 20rpx;
	background: rgba(255, 255, 255, 0.85);
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 32rpx;
	margin-right: 14rpx;
	flex-shrink: 0;
}

.ai-sheet-card-meta {
	flex: 1;
	min-width: 0;
}

.ai-sheet-card-name-sm {
	display: block;
	font-size: 27rpx;
	font-weight: 700;
	color: #0f172a;
}

.ai-sheet-card-desc-sm {
	display: block;
	font-size: 21rpx;
	color: #475569;
	margin-top: 6rpx;
}

.ai-sheet-quick-row {
	display: flex;
	flex-direction: row;
	gap: 16rpx;
	margin-top: 28rpx;
}

.ai-sheet-quick-item {
	flex: 1;
	background: #f8fafc;
	border: 1rpx solid #e2e8f0;
	border-radius: 20rpx;
	padding: 22rpx 12rpx;
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
}

.ai-sheet-quick-icon {
	font-size: 24rpx;
	margin-right: 6rpx;
}

.ai-sheet-quick-text {
	font-size: 22rpx;
	color: #334155;
	font-weight: 500;
}

.ai-sheet-close-bar {
	margin-top: 26rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.ai-sheet-close-icon {
	width: 60rpx;
	height: 60rpx;
	border-radius: 50%;
	background: #f1f5f9;
	color: #64748b;
	font-size: 24rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}
</style>
