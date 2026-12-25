<template>
	<view class="home" :class="{ 'home--large': largeFontMode }">
		<!-- 顶部渐变氛围区 -->
		<view class="hero" :style="{ paddingTop: statusBarHeight + 'px' }">
			<view class="hero-blob hero-blob--a" />
			<view class="hero-blob hero-blob--b" />
			<view class="hero-grid" />

			<view class="hero-bar" :style="{ height: navBarHeight + 'px' }">
				<view class="hero-user" @click="handleSettingsClick">
					<view class="hero-avatar">
						<app-image
							class="hero-avatar-img"
							:src="avatarUrl"
							mode="aspectFill"
							:preview="false"
						/>
					</view>
					<view class="hero-user-text">
						<text class="hero-hello">{{ isLoggedIn ? ('Hello，' + (userName || '欢迎您')) : '未登录' }}</text>
						<view class="hero-company-row">
							<text class="hero-company">{{ isLoggedIn ? (companyName || '津点云企业工作台') : '点击登录 · 体验完整功能' }}</text>
							<view v-if="isLoggedIn && identity" class="hero-role">
								<text class="hero-role-text">{{ identity }}</text>
							</view>
							<view v-if="!isLoggedIn" class="hero-role hero-role--login">
								<text class="hero-role-text">去登录 ›</text>
							</view>
						</view>
					</view>
				</view>
			</view>

			<view class="hero-actions">
				<view class="hero-action" @click="goScan">
					<app-icon name="scan" :size="32" color="#0f172a" />
				</view>
				<view class="hero-action" @click="handleBellClick">
					<app-icon name="bell" :size="32" color="#0f172a" />
					<view v-if="noticeUnread > 0" class="hero-action-badge">
						<text class="hero-action-badge-text">{{ noticeUnread > 99 ? '99+' : noticeUnread }}</text>
					</view>
				</view>
			</view>

			<!-- 搜索栏 -->
			<view class="hero-search" @click="goSearch">
				<app-icon class="hero-search-icon" name="search" :size="30" color="#94a3b8" />
				<text class="hero-search-text">搜系统、栏目、审批</text>
				<view v-if="aiAccess.canInsight" class="hero-search-ai" @click.stop="goPage('/pages/ai/insight')">
					<text class="hero-search-ai-text">AI 问一下</text>
				</view>
			</view>

			<!-- AI 主卡：左大右双（参考图1左 / 图2右） -->
			<view v-if="aiAccess.canBuild || aiAccess.canInsight" class="hero-cards">
				<view v-if="aiAccess.canBuild" class="hero-card hero-card--main" @click="goPage('/pages/ai/build')">
					<view class="hero-card-tag">AI 智造</view>
					<text class="hero-card-title">开始搭建</text>
					<text class="hero-card-desc">说一句话，生成一套系统</text>
					<view class="hero-card-stat">
						<text class="hero-card-stat-num">{{ buildCount }}</text>
						<text class="hero-card-stat-label">套已托管</text>
					</view>
					<view class="hero-card-orb">
						<app-icon class="hero-card-orb-icon" name="sparkles" :size="56" color="rgba(255,255,255,0.95)" />
					</view>
				</view>
				<view v-if="aiAccess.canInsight" class="hero-card-col">
					<view class="hero-card hero-card--insight" @click="goPage('/pages/ai/insight')">
						<view class="hero-card-mini-icon hero-card-mini-icon--cyan"><app-icon name="chart-bar" :size="38" color="#0e7490" /></view>
						<view class="hero-card-mini-text">
							<text class="hero-card-mini-title">AI 问数</text>
							<text class="hero-card-mini-desc">对话查数 · 自动图表</text>
						</view>
						<text class="hero-card-mini-arrow">{{ '>' }}</text>
					</view>
					<view class="hero-card hero-card--report" @click="goPage('/pages/ai/reports')">
						<view class="hero-card-mini-icon hero-card-mini-icon--purple"><app-icon name="file-text" :size="38" color="#5b21b6" /></view>
						<view class="hero-card-mini-text">
							<text class="hero-card-mini-title">报告管理</text>
							<text class="hero-card-mini-desc">{{ reportCount === null ? '在线预览' : `${reportCount} 份 · 在线预览` }}</text>
						</view>
						<text class="hero-card-mini-arrow">{{ '>' }}</text>
					</view>
				</view>
			</view>
		</view>

		<!-- 金刚区 -->
		<view class="section section--grid">
			<view class="grid">
				<view class="grid-item" @click="approvalClick('1')">
					<view class="grid-icon grid-icon--blue">
						<app-icon name="check-square" :size="44" color="#fff" />
						<view v-if="todoCount > 0" class="grid-badge">
							<text class="grid-badge-text">{{ formatApprovalBadgeCount(todoCount) }}</text>
						</view>
					</view>
					<text class="grid-label">我的待办</text>
				</view>
				<view class="grid-item" @click="approvalClick('2')">
					<view class="grid-icon grid-icon--orange">
						<app-icon name="send" :size="44" color="#fff" />
					</view>
					<text class="grid-label">我发起的</text>
				</view>
				<view class="grid-item" @click="approvalClick('3')">
					<view class="grid-icon grid-icon--green">
						<app-icon name="badge-check" :size="44" color="#fff" />
					</view>
					<text class="grid-label">我的已办</text>
				</view>
				<view class="grid-item" @click="approvalClick('4')">
					<view class="grid-icon grid-icon--pink">
						<app-icon name="mail" :size="44" color="#fff" />
						<view v-if="ccUnreadCount > 0" class="grid-badge">
							<text class="grid-badge-text">{{ formatApprovalBadgeCount(ccUnreadCount) }}</text>
						</view>
					</view>
					<text class="grid-label">抄送我的</text>
				</view>
				<view v-if="aiAccess.canSurvey" class="grid-item" @click="goPage('/pages/survey/index')">
					<view class="grid-icon grid-icon--cyan">
						<app-icon name="clipboard-edit" :size="44" color="#fff" />
					</view>
					<text class="grid-label">问卷考试</text>
				</view>
				<view v-if="aiAccess.canUse" class="grid-item" @click="goPage('/pages/ai/points')">
					<view class="grid-icon grid-icon--gold">
						<app-icon name="gem" :size="44" color="#fff" />
					</view>
					<text class="grid-label">AI 点数</text>
				</view>
				<view class="grid-item" @click="goScan">
					<view class="grid-icon grid-icon--indigo">
						<app-icon name="scan" :size="44" color="#fff" />
					</view>
					<text class="grid-label">扫码填报</text>
				</view>
				<view class="grid-item" @click="goTab('/pages/work/index')">
					<view class="grid-icon grid-icon--gray">
						<app-icon name="grid" :size="44" color="#fff" />
					</view>
					<text class="grid-label">全部应用</text>
				</view>
			</view>
		</view>

		<!-- 公告快讯条（参考图3右「头条快讯」） -->
		<view class="ticker" @click="handleBellClick">
			<view class="ticker-tag">
				<text class="ticker-tag-text">公告</text>
			</view>
			<swiper
				class="ticker-swiper"
				vertical
				autoplay
				circular
				:interval="3600"
				:duration="420"
			>
				<swiper-item v-for="(item, idx) in tickerItems" :key="idx">
					<view class="ticker-item">
						<text class="ticker-text">{{ item }}</text>
					</view>
				</swiper-item>
			</swiper>
			<text class="ticker-arrow">{{ '>' }}</text>
		</view>

		<!-- 云平台系统 -->
		<view class="section">
			<view class="section-head">
				<view class="section-title-row">
					<view class="section-title-bar" />
					<text class="section-title">云平台系统</text>
				</view>
				<view class="section-more" @click="goTab('/pages/work/index')">
					<text class="section-more-text">查看全部</text>
					<text class="section-more-arrow">{{ '>' }}</text>
				</view>
			</view>

			<view v-if="systemList.length" class="sys-grid">
				<view
					v-for="(item, index) in systemList"
					:key="item.id || index"
					class="sys-card"
					@click="systemClick(item)"
				>
					<view class="sys-icon-wrap" :class="`sys-icon-wrap--${index % 4}`">
						<app-image
							v-if="item.icon && !failedSystemIcons[item.id]"
							class="sys-icon-img"
							:src="getSystemIconUrl(item.icon)"
							mode="aspectFill"
							:preview="false"
							@error="onSystemIconError(item)"
						/>
						<text v-else class="sys-icon-letter">{{ getFirstLetter(item.name) }}</text>
					</view>
					<view class="sys-text">
						<text class="sys-name">{{ item.name }}</text>
						<text v-if="systemTodos[item.id]" class="sys-desc sys-desc--todo">您有 {{ systemTodos[item.id] }} 件事要做</text>
						<text v-else class="sys-desc">{{ item.code ? `编码 ${item.code}` : '企业业务系统' }}</text>
					</view>
					<text class="sys-arrow">{{ '>' }}</text>
				</view>
			</view>
			<view v-else-if="isLoggedIn && !aiAccess.canBuild" class="sys-empty">
				<text class="sys-empty-title">还没有可用的系统</text>
				<text class="sys-empty-desc">请联系企业管理员给你开通</text>
			</view>
			<view v-else-if="isLoggedIn" class="sys-empty" @click="goPage('/pages/ai/build')">
				<text class="sys-empty-title">还没有可用的系统</text>
				<text class="sys-empty-desc">试试让 AI 帮你一句话搭建一套</text>
			</view>
			<view v-else class="sys-empty" @click="goLogin">
				<text class="sys-empty-title">登录后查看企业系统</text>
				<text class="sys-empty-desc">点击这里登录账号</text>
			</view>
		</view>

		<!-- AI 生成动态（参考图1左「当前航线行李」列表） -->
		<view v-if="aiAccess.canBuild" class="section">
			<view class="section-head">
				<view class="section-title-row">
					<view class="section-title-bar section-title-bar--purple" />
					<text class="section-title">AI 智造动态</text>
				</view>
				<view class="section-more" @click="goPage('/pages/ai/build')">
					<text class="section-more-text">全部</text>
					<text class="section-more-arrow">{{ '>' }}</text>
				</view>
			</view>
			<view v-if="!buildSessions.length" class="sys-empty" @click="goPage('/pages/ai/build')">
				<text class="sys-empty-title">还没有 AI 搭建记录</text>
				<text class="sys-empty-desc">说一句话，让 AI 帮你搭一套系统</text>
			</view>
			<view v-else class="feed">
				<view
					v-for="session in buildSessions.slice(0, 3)"
					:key="session.id"
					class="feed-item"
					@click="goPage(`/pages/ai/build?session=${session.id}`)"
				>
					<view class="feed-dot" :class="`feed-dot--${session.phase}`" />
					<view class="feed-main">
						<view class="feed-top">
							<text class="feed-name">{{ session.name }}</text>
							<view class="feed-phase" :class="`feed-phase--${session.phase}`">
								<text class="feed-phase-text">{{ session.phaseLabel }}</text>
							</view>
						</view>
						<text class="feed-meta">{{ feedMeta(session) }}</text>
					</view>
				</view>
			</view>
		</view>

		<!-- 从审批列表返回且服务端角标变化时，确认后再更新 -->
		<view
			v-if="badgeUpdateVisible"
			class="badge-update-mask"
			@touchmove.stop.prevent
		>
			<view class="badge-update-dialog" @click.stop>
				<text class="badge-update-dialog__title">审批数量有更新</text>
				<view class="badge-update-dialog__body">
					<text
						v-for="(line, idx) in badgeUpdateLines"
						:key="idx"
						class="badge-update-dialog__line"
					>{{ line }}</text>
				</view>
				<button class="badge-update-dialog__btn" @click="confirmBadgeUpdate">确认更新</button>
			</view>
		</view>

		<app-tab-bar current="home" :work-badge="todoCount" :msg-badge="noticeUnread" />
	</view>
</template>

<script setup>
import { scanQrCode, isScanCancelled, resolveScanTarget } from '@/utils/mp/scan.js'
import { ref, computed } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import { useUserStore } from '@/store/user.js'
import { useSystemStore } from '@/store/system.js'
import { useUiModeStore } from '@/store/ui-mode.js'
import { getSystemInfo } from '@/utils/ui/system-info.js'
import { getCloudApiUrl } from '@/utils/core/config.js'
import { findAccessibleSystem } from '@/utils/app/session-gate.js'
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'
import {
	formatApprovalBadgeCount,
	loadApprovalNavBadges,
	peekApprovalHomeBadgeSeed,
	consumeApprovalHomeBadgeSeed,
	buildApprovalBadgeChangeLines
} from '@/utils/approval/nav-badges.js'
import { fetchMessageBadge } from '@/api/message.js'
import { fetchInsightReports } from '@/api/insight.js'
import { fetchStudioSessions } from '@/api/ai.js'
import { toFeedSession } from '@/utils/ai/studio.js'
import { ensureAiAccess, useAiAccessStore } from '@/store/ai-access.js'
import { getCachedAvatarUrl } from '@/utils/ui/avatar.js'
import { todoCountsFor } from '@/utils/app/product-todos.js'
import AppTabBar from '@/components/app-tab-bar/app-tab-bar.vue'

const userStore = useUserStore()
const systemStore = useSystemStore()
const uiStore = useUiModeStore()
const aiAccess = useAiAccessStore()

const largeFontMode = computed(() => uiStore.largeFontMode)
const buildSessions = computed(() => uiStore.buildSessions || [])
const buildCount = computed(() => buildSessions.value.filter((s) => s.phase === 'published').length)
/** 报告份数：只显示真取到的；取不到（null）就不写数字 */
const reportCount = ref(null)
const syncReportCount = () =>
	fetchInsightReports()
		.then((list) => {
			reportCount.value = Array.isArray(list) ? list.length : null
		})
		.catch(() => undefined)

const syncBuildSessions = () =>
	fetchStudioSessions({ per_page: 20 })
		.then((list) => uiStore.replaceBuildSessions((Array.isArray(list) ? list : []).map((s) => toFeedSession(s))))
		.catch(() => undefined)

/** 有 AI 权限的人才去取 AI 的数据，没有的人一个请求都不发 */
const syncAi = async () => {
	if (!userStore.token || !userStore.companyId) return
	const ok = await ensureAiAccess()
	if (!ok) return
	syncReportCount()
	if (aiAccess.canBuild) syncBuildSessions()
}

const feedMeta = (session) => {
	const parts = [session.domain]
	if (session.formsCount) parts.push(`${session.formsCount} 张表单`)
	if (session.flowsCount) parts.push(`${session.flowsCount} 条流转`)
	if (session.updatedAt) parts.push(session.updatedAt)
	return parts.filter(Boolean).join(' · ')
}

const isLoggedIn = computed(() => !!userStore.token)
const userName = computed(() => userStore.userInfo?.name || '')
const companyName = computed(() => userStore.userInfo?.companyName || '')
const identity = computed(() => userStore.userInfo?.identity || '')
const avatarUrl = computed(() => getCachedAvatarUrl(userStore.avatarUrl))

// 以前是三条写死的样例公告（「11 月冬季防火防爆专项检查…」等），所有企业都一样（E10 P2-8）。
// 还没有公告数据源：只放一条入口提示，点击进消息页看企业消息 / 平台消息（需产品确认是否接真实公告）
const tickerItems = ['查看企业消息与平台公告']

/** 自定义导航：状态栏与胶囊高度 */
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
	// 使用默认值
}

/** 首页审批角标：我的待办 / 抄送未读 */
const todoCount = ref(0)
const ccUnreadCount = ref(0)
const noticeUnread = ref(0)
const badgeUpdateVisible = ref(false)
const badgeUpdateLines = ref([])
const pendingBadgeUpdate = ref(null)

const confirmBadgeUpdate = () => {
	if (pendingBadgeUpdate.value) {
		todoCount.value = pendingBadgeUpdate.value.todoCount
		ccUnreadCount.value = pendingBadgeUpdate.value.ccUnreadCount
	}
	pendingBadgeUpdate.value = null
	badgeUpdateLines.value = []
	badgeUpdateVisible.value = false
}

/** 列表页已写入 storage 的角标，首页 onShow 第一时间同步展示（不等接口） */
const applyHomeBadgeSeedImmediate = () => {
	const seed = peekApprovalHomeBadgeSeed()
	if (!seed) return
	todoCount.value = seed.todoCount
	ccUnreadCount.value = seed.ccUnreadCount
}

const syncApprovalBadges = async () => {
	if (!userStore.token || !userStore.companyId) return

	const seed = consumeApprovalHomeBadgeSeed()
	if (seed) {
		todoCount.value = seed.todoCount
		ccUnreadCount.value = seed.ccUnreadCount
	}

	const displayed = {
		todoCount: todoCount.value,
		ccUnreadCount: ccUnreadCount.value
	}

	try {
		const badges = await loadApprovalNavBadges({
			accessibleSystems: systemStore.accessibleSystems || []
		})

		if (seed) {
			if (
				badges.todoCount === displayed.todoCount
				&& badges.ccUnreadCount === displayed.ccUnreadCount
			) {
				return
			}
			pendingBadgeUpdate.value = badges
			badgeUpdateLines.value = buildApprovalBadgeChangeLines(displayed, badges)
			badgeUpdateVisible.value = true
			return
		}

		todoCount.value = badges.todoCount
		ccUnreadCount.value = badges.ccUnreadCount
	} catch {
		if (!seed) {
			todoCount.value = 0
			ccUnreadCount.value = 0
		}
	}
}

const openingSystem = ref(false)

let messageBadgeSeq = 0

/** 首页铃铛：mymessagebadge.attention，与通知条角标同源 */
const syncMessageBadge = async () => {
	if (!userStore.token) {
		noticeUnread.value = 0
		return
	}
	const seq = ++messageBadgeSeq
	try {
		const badge = await fetchMessageBadge(userStore.companyId)
		if (seq !== messageBadgeSeq) return
		noticeUnread.value = badge.attention
	} catch {
		// 保留上一次数字，避免进首页时网络抖动把角标打成 0
	}
}

onShow(async () => {
	uni.setNavigationBarTitle({ title: '津点云' })
	uiStore.closeAiSheet()
	syncMessageBadge()
	syncAi()
	if (!userStore.token || !userStore.companyId) return
	// 必须在任何 await 之前，避免先闪列表离开前的旧数字
	applyHomeBadgeSeedImmediate()
	const app = getApp()
	if (app && typeof app.refreshRuntimeGate === 'function') {
		await app.refreshRuntimeGate({ showGraceModal: false }).catch(() => undefined)
	}
	syncApprovalBadges()
	todoCountsFor(systemList.value).then((n) => { systemTodos.value = n })
})

/** 每个系统有几件要做的（只有开了产品首页的系统才有） */
const systemTodos = ref({})

const systemList = computed(() => systemStore.accessibleSystems || [])

const getSystemIconUrl = (icon) => {
	if (!icon) return ''
	const cloudUrl = getCloudApiUrl()
	return String(icon).startsWith('http') ? icon : cloudUrl + icon
}

const getFirstLetter = (name) => {
	const text = String(name || '').trim()
	return text ? text.charAt(0) : ''
}

/** 图标 URL 加载失败（如后端拼出的 /storage/xxx 不存在返回 403）时退回首字母头像 */
const failedSystemIcons = ref({})
const onSystemIconError = (item) => {
	if (!item || item.id === undefined || item.id === null) return
	failedSystemIcons.value = { ...failedSystemIcons.value, [item.id]: true }
}

const approvalClick = (index) => {
	const query = [`approvalType=${index}`]
	if (String(index) === '1' && todoCount.value > 0) {
		query.push(`todoBadge=${todoCount.value}`)
	}
	if (String(index) === '4' && ccUnreadCount.value > 0) {
		query.push(`ccBadge=${ccUnreadCount.value}`)
	}
	uni.navigateTo({
		url: `/pages/approval/list?${query.join('&')}`
	})
}

const systemClick = async (item) => {
	const systemId = item.id || ''
	if (!systemId) {
		uni.showToast({ title: '无法打开系统', icon: 'none' })
		return
	}
	if (openingSystem.value) return

	openingSystem.value = true
	uni.showLoading({ title: '加载中…', mask: true })

	try {
		const app = getApp()
		if (app && typeof app.refreshRuntimeGate === 'function') {
			const gate = await app.refreshRuntimeGate({ showGraceModal: false })
			if (!gate.ok) return
		}

		const matched = findAccessibleSystem(systemId)
		if (!matched) {
			uni.showToast({ title: '暂无权限访问该系统', icon: 'none' })
			return
		}

		uni.navigateTo({
			url: buildUniappPageUrl('/pages/column/list', {
				systemId: matched.id,
				systemName: matched.name || ''
			})
		})
	} catch (e) {
		uni.showToast({
			title: e?.message || '打开系统失败',
			icon: 'none'
		})
	} finally {
		openingSystem.value = false
		uni.hideLoading()
	}
}

const handleBellClick = () => {
	uni.reLaunch({ url: '/pages/message/index' })
}

const goLogin = () => {
	uni.navigateTo({ url: '/pages/login/index' })
}

const handleSettingsClick = () => {
	// 未登录：点击头像/用户区进入登录；已登录：进入「我的」
	if (!isLoggedIn.value) {
		goLogin()
		return
	}
	uni.reLaunch({ url: '/pages/mine/index' })
}

const goPage = (url) => {
	uni.navigateTo({ url })
}

const goTab = (url) => {
	uni.reLaunch({ url })
}

const goSearch = () => {
	if (!isLoggedIn.value) {
		goLogin()
		return
	}
	uni.navigateTo({ url: '/pages/search/index' })
}

const goScan = async () => {
	let result = ''
	try {
		result = await scanQrCode()
	} catch (err) {
		if (!isScanCancelled(err)) uni.showToast({ title: (err && err.message) || '扫码失败', icon: 'none' })
		return
	}
	const target = resolveScanTarget(result)
	if (target) {
		uni.navigateTo({ url: target })
		return
	}
	if (/^https?:\/\//i.test(result)) {
		uni.showModal({
			title: '识别到链接',
			content: result.length > 120 ? result.slice(0, 120) + '…' : result,
			confirmText: '复制链接',
			success: (res) => {
				if (res.confirm) uni.setClipboardData({ data: result })
			}
		})
		return
	}
	uni.showToast({ title: '已识别：' + result.slice(0, 24), icon: 'none' })
}
</script>

<style scoped>
.home {
	min-height: 100vh;
	background: #f4f6fb;
	box-sizing: border-box;
	padding-bottom: 24rpx;
}

/* ===== Hero ===== */
.hero {
	position: relative;
	overflow: hidden;
	padding: 0 28rpx 28rpx;
	background: linear-gradient(165deg, #dbe8ff 0%, #eef3ff 42%, #f4f6fb 100%);
}

.hero-blob {
	position: absolute;
	border-radius: 50%;
	filter: blur(30rpx);
	opacity: 0.75;
	pointer-events: none;
}

.hero-blob--a {
	width: 360rpx;
	height: 360rpx;
	right: -90rpx;
	top: -60rpx;
	background: radial-gradient(circle, rgba(108, 92, 231, 0.42) 0%, rgba(108, 92, 231, 0) 70%);
}

.hero-blob--b {
	width: 320rpx;
	height: 320rpx;
	left: -120rpx;
	top: 160rpx;
	background: radial-gradient(circle, rgba(0, 210, 255, 0.36) 0%, rgba(0, 210, 255, 0) 70%);
}

.hero-grid {
	position: absolute;
	left: 0;
	right: 0;
	top: 0;
	height: 60%;
	background-image:
		linear-gradient(rgba(43, 110, 255, 0.06) 1px, transparent 1px),
		linear-gradient(90deg, rgba(43, 110, 255, 0.06) 1px, transparent 1px);
	background-size: 48rpx 48rpx;
	pointer-events: none;
}

.hero-bar {
	position: relative;
	z-index: 2;
	display: flex;
	flex-direction: row;
	align-items: center;
}

.hero-user {
	display: flex;
	flex-direction: row;
	align-items: center;
	flex: 1;
	min-width: 0;
	padding-right: 200rpx;
}

.hero-avatar {
	width: 76rpx;
	height: 76rpx;
	border-radius: 50%;
	padding: 4rpx;
	background: linear-gradient(135deg, #2b6eff, #00d2ff);
	margin-right: 16rpx;
	flex-shrink: 0;
	box-sizing: border-box;
}

.hero-avatar-img {
	width: 100%;
	height: 100%;
	border-radius: 50%;
	background: #fff;
}

.hero-user-text {
	flex: 1;
	min-width: 0;
}

.hero-hello {
	display: block;
	font-size: 32rpx;
	font-weight: 700;
	color: #0f172a;
	line-height: 1.25;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.hero-company-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	margin-top: 4rpx;
}

.hero-company {
	font-size: 22rpx;
	color: #475569;
	max-width: 260rpx;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.hero-role {
	margin-left: 10rpx;
	padding: 2rpx 12rpx;
	border-radius: 999rpx;
	background: rgba(43, 110, 255, 0.12);
	border: 1rpx solid rgba(43, 110, 255, 0.28);
}

.hero-role-text {
	font-size: 18rpx;
	color: #2b6eff;
	font-weight: 600;
}

.hero-role--login {
	background: rgba(43, 110, 255, 0.14);
	border-color: rgba(43, 110, 255, 0.3);
}

.hero-actions {
	position: absolute;
	z-index: 3;
	right: 28rpx;
	top: 0;
	display: none;
}

/* 小程序右上角有胶囊，动作按钮放到搜索栏下方；H5 留在顶部右侧 */
/* #ifdef H5 */
.hero-actions {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 14rpx;
	top: 16rpx;
}
/* #endif */

.hero-action {
	width: 64rpx;
	height: 64rpx;
	border-radius: 50%;
	background: rgba(255, 255, 255, 0.82);
	border: 1rpx solid rgba(255, 255, 255, 0.95);
	display: flex;
	align-items: center;
	justify-content: center;
	position: relative;
	box-shadow: 0 6rpx 16rpx rgba(15, 23, 42, 0.06);
}

.hero-action-icon {
	font-size: 28rpx;
	color: #0f172a;
}

.hero-action-badge {
	position: absolute;
	top: -4rpx;
	right: -6rpx;
	min-width: 28rpx;
	height: 28rpx;
	padding: 0 6rpx;
	border-radius: 999rpx;
	background: #ff4d4f;
	border: 2rpx solid #fff;
	display: flex;
	align-items: center;
	justify-content: center;
	box-sizing: border-box;
}

.hero-action-badge-text {
	font-size: 16rpx;
	color: #fff;
	font-weight: 700;
}

.hero-search {
	position: relative;
	z-index: 2;
	margin-top: 20rpx;
	height: 80rpx;
	border-radius: 999rpx;
	background: rgba(255, 255, 255, 0.92);
	border: 1rpx solid rgba(255, 255, 255, 1);
	box-shadow: 0 8rpx 24rpx rgba(43, 110, 255, 0.1);
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 0 8rpx 0 26rpx;
	box-sizing: border-box;
}

.hero-search-icon {
	font-size: 30rpx;
	color: #94a3b8;
	margin-right: 12rpx;
}

.hero-search-text {
	flex: 1;
	font-size: 24rpx;
	color: #94a3b8;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.hero-search-ai {
	height: 60rpx;
	padding: 0 22rpx;
	border-radius: 999rpx;
	background: linear-gradient(135deg, #2b6eff 0%, #6c5ce7 100%);
	display: flex;
	align-items: center;
	justify-content: center;
}

.hero-search-ai-text {
	font-size: 22rpx;
	color: #fff;
	font-weight: 600;
}

.hero-cards {
	position: relative;
	z-index: 2;
	display: flex;
	flex-direction: row;
	gap: 18rpx;
	margin-top: 22rpx;
}

.hero-card {
	border-radius: 28rpx;
	box-sizing: border-box;
	position: relative;
	overflow: hidden;
}

.hero-card--main {
	flex: 1.05;
	min-height: 272rpx;
	padding: 26rpx 24rpx;
	background: linear-gradient(150deg, #2b6eff 0%, #4f7dff 55%, #7aa6ff 100%);
	box-shadow: 0 16rpx 36rpx rgba(43, 110, 255, 0.32);
	display: flex;
	flex-direction: column;
}

.hero-card-tag {
	align-self: flex-start;
	padding: 4rpx 14rpx;
	border-radius: 999rpx;
	background: rgba(255, 255, 255, 0.22);
	font-size: 20rpx;
	color: #fff;
	font-weight: 600;
}

.hero-card-title {
	display: block;
	margin-top: 18rpx;
	font-size: 40rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1.15;
	letter-spacing: 1rpx;
}

.hero-card-desc {
	display: block;
	margin-top: 8rpx;
	font-size: 22rpx;
	color: rgba(255, 255, 255, 0.9);
}

.hero-card-stat {
	margin-top: auto;
	display: flex;
	flex-direction: row;
	align-items: baseline;
}

.hero-card-stat-num {
	font-size: 44rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1;
}

.hero-card-stat-label {
	margin-left: 8rpx;
	font-size: 20rpx;
	color: rgba(255, 255, 255, 0.85);
}

.hero-card-orb {
	position: absolute;
	right: -20rpx;
	bottom: -20rpx;
	width: 150rpx;
	height: 150rpx;
	border-radius: 50%;
	background: radial-gradient(circle at 30% 30%, rgba(255, 255, 255, 0.55), rgba(255, 255, 255, 0.08) 70%);
	display: flex;
	align-items: center;
	justify-content: center;
}

.hero-card-orb-icon {
	margin: -34rpx 0 0 -34rpx;
}

.hero-card-col {
	flex: 1;
	display: flex;
	flex-direction: column;
	gap: 18rpx;
}

.hero-card--insight,
.hero-card--report {
	flex: 1;
	padding: 22rpx 20rpx;
	display: flex;
	flex-direction: row;
	align-items: center;
	background: rgba(255, 255, 255, 0.92);
	border: 1rpx solid #fff;
	box-shadow: 0 8rpx 24rpx rgba(15, 23, 42, 0.06);
}

.hero-card-mini-icon {
	width: 76rpx;
	height: 76rpx;
	border-radius: 22rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 36rpx;
	margin-right: 16rpx;
	flex-shrink: 0;
}

.hero-card-mini-icon--cyan {
	background: linear-gradient(135deg, #ccfbf1, #a5f3fc);
}

.hero-card-mini-icon--purple {
	background: linear-gradient(135deg, #ede9fe, #ddd6fe);
}

.hero-card-mini-text {
	flex: 1;
	min-width: 0;
}

.hero-card-mini-title {
	display: block;
	font-size: 28rpx;
	font-weight: 700;
	color: #0f172a;
}

.hero-card-mini-desc {
	display: block;
	font-size: 20rpx;
	color: #64748b;
	margin-top: 4rpx;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.hero-card-mini-arrow {
	font-size: 24rpx;
	color: #cbd5e1;
	margin-left: 6rpx;
}

/* ===== Sections ===== */
.section {
	margin: 20rpx 28rpx 0;
	background: #fff;
	border-radius: 28rpx;
	padding: 26rpx 24rpx;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.04);
}

.section--grid {
	padding: 26rpx 12rpx 10rpx;
}

.section-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 20rpx;
}

.section-title-row {
	display: flex;
	flex-direction: row;
	align-items: center;
}

.section-title-bar {
	width: 8rpx;
	height: 30rpx;
	border-radius: 4rpx;
	background: linear-gradient(180deg, #2b6eff, #00d2ff);
	margin-right: 12rpx;
}

.section-title-bar--purple {
	background: linear-gradient(180deg, #6c5ce7, #a78bfa);
}

.section-title {
	font-size: 32rpx;
	font-weight: 700;
	color: #0f172a;
}

.section-more {
	display: flex;
	flex-direction: row;
	align-items: center;
}

.section-more-text {
	font-size: 22rpx;
	color: #94a3b8;
}

.section-more-arrow {
	font-size: 22rpx;
	color: #cbd5e1;
	margin-left: 4rpx;
}

/* 金刚区 */
.grid {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
}

.grid-item {
	width: 25%;
	display: flex;
	flex-direction: column;
	align-items: center;
	margin-bottom: 22rpx;
}

.grid-icon {
	width: 96rpx;
	height: 96rpx;
	border-radius: 30rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	position: relative;
	margin-bottom: 12rpx;
}

.grid-icon-char {
	font-size: 40rpx;
	font-weight: 700;
	color: #fff;
	line-height: 1;
}

.grid-icon--blue { background: linear-gradient(135deg, #3b82f6, #60a5fa); box-shadow: 0 10rpx 20rpx rgba(59, 130, 246, 0.28); }
.grid-icon--orange { background: linear-gradient(135deg, #f97316, #fb923c); box-shadow: 0 10rpx 20rpx rgba(249, 115, 22, 0.26); }
.grid-icon--green { background: linear-gradient(135deg, #10b981, #34d399); box-shadow: 0 10rpx 20rpx rgba(16, 185, 129, 0.26); }
.grid-icon--pink { background: linear-gradient(135deg, #ec4899, #f472b6); box-shadow: 0 10rpx 20rpx rgba(236, 72, 153, 0.26); }
.grid-icon--cyan { background: linear-gradient(135deg, #06b6d4, #22d3ee); box-shadow: 0 10rpx 20rpx rgba(6, 182, 212, 0.26); }
.grid-icon--gold { background: linear-gradient(135deg, #f59e0b, #fbbf24); box-shadow: 0 10rpx 20rpx rgba(245, 158, 11, 0.26); }
.grid-icon--indigo { background: linear-gradient(135deg, #6366f1, #818cf8); box-shadow: 0 10rpx 20rpx rgba(99, 102, 241, 0.26); }
.grid-icon--gray { background: linear-gradient(135deg, #64748b, #94a3b8); box-shadow: 0 10rpx 20rpx rgba(100, 116, 139, 0.22); }

.grid-badge {
	position: absolute;
	top: -8rpx;
	right: -10rpx;
	min-width: 32rpx;
	height: 32rpx;
	padding: 0 8rpx;
	border-radius: 999rpx;
	background: #ff4d4f;
	border: 3rpx solid #fff;
	display: flex;
	align-items: center;
	justify-content: center;
	box-sizing: border-box;
}

.grid-badge-text {
	font-size: 18rpx;
	color: #fff;
	font-weight: 700;
	line-height: 1;
}

.grid-label {
	font-size: 24rpx;
	color: #334155;
	font-weight: 500;
}

/* 公告条 */
.ticker {
	margin: 20rpx 28rpx 0;
	height: 76rpx;
	border-radius: 20rpx;
	background: #fff;
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 0 20rpx 0 14rpx;
	box-sizing: border-box;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.04);
}

.ticker-tag {
	padding: 6rpx 14rpx;
	border-radius: 10rpx;
	background: linear-gradient(135deg, #ff6b6b, #ff8e53);
	margin-right: 14rpx;
	flex-shrink: 0;
}

.ticker-tag-text {
	font-size: 20rpx;
	color: #fff;
	font-weight: 700;
}

.ticker-swiper {
	flex: 1;
	height: 76rpx;
	min-width: 0;
}

.ticker-item {
	height: 76rpx;
	display: flex;
	align-items: center;
}

.ticker-text {
	font-size: 24rpx;
	color: #334155;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.ticker-arrow {
	font-size: 22rpx;
	color: #cbd5e1;
	margin-left: 10rpx;
}

/* 系统卡片 */
.sys-grid {
	display: flex;
	flex-direction: column;
	gap: 16rpx;
}

.sys-card {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 20rpx;
	border-radius: 22rpx;
	background: #f8fafc;
	border: 1rpx solid #eef2f7;
}

.sys-icon-wrap {
	width: 88rpx;
	height: 88rpx;
	border-radius: 26rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 18rpx;
	flex-shrink: 0;
	overflow: hidden;
}

.sys-icon-wrap--0 { background: linear-gradient(135deg, #2b6eff, #60a5fa); }
.sys-icon-wrap--1 { background: linear-gradient(135deg, #0ea5e9, #67e8f9); }
.sys-icon-wrap--2 { background: linear-gradient(135deg, #8b5cf6, #c4b5fd); }
.sys-icon-wrap--3 { background: linear-gradient(135deg, #f59e0b, #fcd34d); }

.sys-icon-img {
	width: 100%;
	height: 100%;
}

.sys-icon-letter {
	font-size: 36rpx;
	font-weight: 700;
	color: #fff;
}

.sys-text {
	flex: 1;
	min-width: 0;
}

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
	font-size: 22rpx;
	color: #94a3b8;
	margin-top: 4rpx;
}
.sys-desc--todo {
	color: #dc2626;
	font-weight: 600;
}

.sys-arrow {
	font-size: 26rpx;
	color: #cbd5e1;
	margin-left: 10rpx;
}

.sys-empty {
	padding: 40rpx 0;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.sys-empty-title {
	font-size: 26rpx;
	color: #334155;
	font-weight: 600;
}

.sys-empty-desc {
	font-size: 22rpx;
	color: #2b6eff;
	margin-top: 8rpx;
}

/* 动态 */
.feed {
	display: flex;
	flex-direction: column;
}

.feed-item {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	padding: 18rpx 0;
	border-bottom: 1rpx solid #f1f5f9;
}

.feed-item:last-child {
	border-bottom: none;
	padding-bottom: 4rpx;
}

.feed-dot {
	width: 16rpx;
	height: 16rpx;
	border-radius: 50%;
	margin: 12rpx 16rpx 0 4rpx;
	flex-shrink: 0;
	background: #94a3b8;
}

.feed-dot--published { background: #10b981; box-shadow: 0 0 0 6rpx rgba(16, 185, 129, 0.15); }
.feed-dot--ready { background: #2b6eff; box-shadow: 0 0 0 6rpx rgba(43, 110, 255, 0.15); }
.feed-dot--clarified { background: #f59e0b; box-shadow: 0 0 0 6rpx rgba(245, 158, 11, 0.15); }
.feed-dot--generating { background: #8b5cf6; box-shadow: 0 0 0 6rpx rgba(139, 92, 246, 0.15); }

.feed-main {
	flex: 1;
	min-width: 0;
}

.feed-top {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
}

.feed-name {
	flex: 1;
	min-width: 0;
	font-size: 27rpx;
	font-weight: 600;
	color: #0f172a;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.feed-phase {
	margin-left: 12rpx;
	padding: 4rpx 12rpx;
	border-radius: 8rpx;
	background: #f1f5f9;
	flex-shrink: 0;
}

.feed-phase--published { background: #dcfce7; }
.feed-phase--ready { background: #dbeafe; }
.feed-phase--clarified { background: #fef3c7; }
.feed-phase--generating { background: #ede9fe; }

.feed-phase-text {
	font-size: 20rpx;
	color: #334155;
	font-weight: 600;
}

.feed-meta {
	display: block;
	margin-top: 6rpx;
	font-size: 21rpx;
	color: #94a3b8;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

/* 大字版放大 */
.home--large .hero-hello { font-size: 38rpx; }
.home--large .hero-company { font-size: 26rpx; }
.home--large .hero-search-text { font-size: 28rpx; }
.home--large .hero-card-title { font-size: 46rpx; }
.home--large .hero-card-desc { font-size: 26rpx; }
.home--large .hero-card-mini-title { font-size: 32rpx; }
.home--large .hero-card-mini-desc { font-size: 24rpx; }
.home--large .grid-label { font-size: 28rpx; font-weight: 600; }
.home--large .grid-icon { width: 108rpx; height: 108rpx; }
.home--large .section-title { font-size: 36rpx; }
.home--large .ticker-text { font-size: 28rpx; }
.home--large .sys-name { font-size: 32rpx; }
.home--large .sys-desc { font-size: 25rpx; }
.home--large .feed-name { font-size: 30rpx; }
.home--large .feed-meta { font-size: 24rpx; white-space: normal; }

/* 角标更新弹窗 */
.badge-update-mask {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 1200;
	background: rgba(15, 23, 42, 0.45);
	display: flex;
	align-items: center;
	justify-content: center;
}

.badge-update-dialog {
	width: 560rpx;
	background: #fff;
	border-radius: 28rpx;
	padding: 36rpx 32rpx 28rpx;
	box-sizing: border-box;
}

.badge-update-dialog__title {
	display: block;
	font-size: 32rpx;
	font-weight: 700;
	color: #0f172a;
	text-align: center;
}

.badge-update-dialog__body {
	margin: 24rpx 0 28rpx;
	display: flex;
	flex-direction: column;
	gap: 10rpx;
}

.badge-update-dialog__line {
	font-size: 26rpx;
	color: #475569;
	text-align: center;
}

.badge-update-dialog__btn {
	height: 84rpx;
	line-height: 84rpx;
	border-radius: 42rpx;
	background: linear-gradient(135deg, #2b6eff, #5b8def);
	color: #fff;
	font-size: 28rpx;
	font-weight: 600;
	border: none;
}

.badge-update-dialog__btn::after {
	border: none;
}
</style>
