<template>
	<view
		class="page"
		:class="{
			'page--mask-loading': pageMaskLoading,
			'page--scroll-locked': isPageScrollLocked
		}"
		:style="pageStyle"
	>
		<view class="header" :style="{ paddingTop: statusBarHeight + 'px' }">
			<view class="header-bar" :style="{ height: navBarHeight + 'px' }">
				<view class="header-title">
					<text class="header-title-text">公告</text>
				</view>
				<view class="header-tabs">
					<view
						v-for="tab in messageTabs"
						:key="tab.key"
						class="header-tab"
						:class="{ 'header-tab--active': activeTab === tab.key }"
						@click="switchOriginTab(tab.key)"
					>
						<text class="header-tab-text">
							{{ tab.label }}<text class="header-tab-count">（{{ getOriginTabTotal(tab.key) }}）</text>
						</text>
						<view v-if="activeTab === tab.key" class="header-tab-line"></view>
					</view>
				</view>
				<view class="header-placeholder"></view>
			</view>
		</view>

		<view class="toolbar">
			<view class="filter-tabs">
				<view
					v-for="tab in filterTabs"
					:key="tab.key"
					class="filter-tab"
					:class="{ 'filter-tab--active': activeFilter === tab.key }"
					@click="switchAttentionFilter(tab.key)"
				>
					<text class="filter-tab-text">{{ tab.label }}</text>
					<view
						v-if="getFilterTabBadgeCount(tab) > 0"
						class="filter-tab-badge"
					>
						<text class="filter-tab-badge-text">{{ formatBadgeCount(getFilterTabBadgeCount(tab)) }}</text>
					</view>
				</view>
			</view>

			<view class="search-row">
				<view class="search-box">
					<app-icon class="search-icon" name="search" :size="28" color="#c8c9cc" />
					<input
						v-model="searchText"
						class="search-input"
						type="text"
						:placeholder="searchPlaceholder"
						confirm-type="search"
						@input="handleSearchInput"
						@confirm="handleSearchConfirm"
						@focus="scheduleLayoutAfterInset"
						@blur="scheduleLayoutAfterInset"
					/>
				</view>
				<picker
					mode="selector"
					:range="timeRangeOptions"
					range-key="label"
					:value="timeRangeIndex"
					@change="handleTimeRangeChange"
				>
					<view class="time-range-picker">
						<text class="time-range-picker-text">{{ timeRangeOptions[timeRangeIndex].label }}</text>
						<app-icon class="time-range-picker-arrow" name="chevron-right" :size="24" color="#969799" />
					</view>
				</picker>
			</view>
		</view>

		<scroll-view
			:scroll-y="!isPageScrollLocked"
			class="scroll-wrap"
			:style="listStyle"
			:refresher-enabled="!isPageScrollLocked"
			:refresher-triggered="refreshing"
			@refresherrefresh="onRefresh"
			@scrolltolower="onLoadMore"
		>
			<view class="scroll-inner">
			<view
				v-for="item in list"
				:key="item.id"
				class="message-item"
				:class="{
					'message-item--unread': !isMessageMuted(item),
					'message-item--read': isMessageMuted(item)
				}"
				@click="handleItemClick(item)"
			>
				<view class="message-indicator"></view>
				<view class="message-body">
					<view class="message-main">
						<view class="message-top">
							<view
								class="message-title"
								:class="{
									'is-unread': !isMessageMuted(item),
									'is-read': isMessageMuted(item),
									'is-unread-dot': !item.read
								}"
							>{{ item.title }}</view>
							<text class="message-time">{{ item.time }}</text>
						</view>
						<text class="message-content">{{ item.content }}</text>
						<view class="message-footer">
							<view
								v-if="item.priority && item.priority !== 'normal' && priorityMap[item.priority]"
								class="message-tag"
								:class="'message-tag--' + priorityMap[item.priority].type"
							>
								<text class="message-tag-text">{{ priorityMap[item.priority].text }}</text>
							</view>
							<text class="message-category">{{ item.source }}</text>
							<view
								v-for="tag in getMessageStatusTags(item)"
								:key="`${item.id}-status-${tag.key}`"
								class="message-tag message-status-tag"
								:class="'message-status-tag--' + tag.key"
							>
								<text class="message-tag-text">{{ tag.text }}</text>
							</view>
						</view>
					</view>
					<view v-if="getMessageCoverUrl(item)" class="message-thumb-wrap">
						<app-image
							class="message-thumb"
							:src="getMessageCoverUrl(item)"
							mode="aspectFill"
							:preview="false"
						/>
					</view>
				</view>
			</view>

			<view v-if="loading && !list.length" class="message-empty">加载中...</view>
			<view v-else-if="listError && !list.length" class="message-empty">加载失败，请下拉刷新</view>
			<view v-else-if="!list.length" class="message-empty">暂无消息</view>
			<view v-else-if="listTotal > 0" class="message-footer-total">
				<text class="message-footer-total-text">共 {{ listTotal }} 条</text>
			</view>
			<view v-if="loadingMore" class="message-loadmore">加载更多...</view>
			</view>
		</scroll-view>

		<app-tab-bar current="message" :msg-badge="badgeUnread" />

		<MessageDetailPopup
			v-model:visible="detailVisible"
			:message="currentMessage"
			@confirm="handleDetailConfirm"
		/>

		<view
			v-if="pageMaskLoading"
			class="message-filter-mask"
			@touchmove.stop.prevent
		>
			<view class="message-filter-mask__panel">
				<view class="message-filter-mask__spinner" />
				<text class="message-filter-mask__text">加载中…</text>
			</view>
		</view>
	</view>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted, nextTick, getCurrentInstance } from 'vue'
import { onShow, onReady, onHide } from '@dcloudio/uni-app'
import { getStatusBarHeight, getNavBarHeight } from '@/utils/ui/nav.js'
import { getSystemInfo } from '@/utils/ui/system-info.js'
import { isPageScrollLocked } from '@/utils/ui/page-scroll-lock.js'
import { useUserStore } from '@/store/user.js'
import { useUiModeStore } from '@/store/ui-mode.js'
import { getMpConfigCached, requestSubscribe, SUBSCRIBE_KEYS } from '@/utils/mp/mp-bridge.js'
import AppTabBar from '@/components/app-tab-bar/app-tab-bar.vue'
import MessageDetailPopup from './message-detail-popup.vue'
import {
	messageTabs,
	filterTabs,
	timeRangeOptions,
	priorityMap,
	isMessageComplete,
	isMessagePendingConfirm,
	getMessageStatusTags,
	getMessageStatusLabels,
	resolveMessageCoverUrl
} from '@/utils/message/message-data.js'
import {
	fetchMessageList,
	fetchMessageListTotal,
	fetchMessageBadge,
	markMessagesRead,
	markMessagesConfirm,
	toMessageOrigin,
	toMessageAttention
} from '@/api/message.js'

const PAGE_SIZE = 20
const SEARCH_DEBOUNCE_MS = 300

const userStore = useUserStore()
const uiStore = useUiModeStore()
const pageInstance = getCurrentInstance()
const statusBarHeight = getStatusBarHeight()
const navBarHeight = getNavBarHeight()

/** 底部自定义导航栏占位高度（与 app-tab-bar 的 placeholder 保持一致） */
function readTabBarHeightPx() {
	let safeBottom = 0
	try {
		const sys = getSystemInfo()
		safeBottom = Number(sys.safeAreaInsets?.bottom || 0)
	} catch {
		safeBottom = 0
	}
	const base = uiStore.largeFontMode ? 144 : 128
	return uni.upx2px(base) + safeBottom
}

/**
 * 本页是自定义导航，可视高度直接取 visualViewport / windowHeight。
 * 不用页面节点的 bottom：上一帧把页面收矮后，bottom 会停在旧高度，键盘收起或工具栏变化时无法长回去。
 */
function readViewportFrame() {
	// #ifdef H5
	if (typeof window !== 'undefined') {
		const visual = window.visualViewport
		if (visual && visual.height > 0) {
			return {
				height: Math.round(visual.height),
				offset: Math.max(0, Math.round(visual.offsetTop || 0))
			}
		}
		return {
			height: Math.round(window.innerHeight || 0),
			offset: 0
		}
	}
	// #endif
	return {
		height: Math.round(Number(getSystemInfo().windowHeight) || 0),
		offset: 0
	}
}

const initialFrame = readViewportFrame()
const pageHeightPx = ref(initialFrame.height)
const pageOffsetPx = ref(initialFrame.offset)
/** null 表示尚未测到；0 表示可视区域已被头部占满 */
const listHeightPx = ref(null)
let layoutTimer = null
let layoutLateTimer = null
let viewportListening = false
let pageAlive = true

const pageStyle = computed(() => {
	if (!pageHeightPx.value) return {}
	const style = {
		height: `${pageHeightPx.value}px`,
		maxHeight: `${pageHeightPx.value}px`,
		minHeight: '0px'
	}
	if (pageOffsetPx.value > 0) {
		style.marginTop = `${pageOffsetPx.value}px`
	}
	return style
})

const listStyle = computed(() => {
	if (listHeightPx.value == null) return {}
	return {
		height: `${listHeightPx.value}px`,
		flex: 'none'
	}
})

function applyListHeight(headerHeight, toolbarHeight) {
	if (!pageAlive) return false
	if (!(headerHeight > 0) || !(toolbarHeight > 0)) return false
	const next = Math.max(0, Math.floor(Number(pageHeightPx.value) - headerHeight - toolbarHeight - readTabBarHeightPx()))
	if (listHeightPx.value !== next) listHeightPx.value = next
	return true
}

function measureListFromDom() {
	// #ifdef H5
	if (!pageAlive) return
	const root = pageInstance && pageInstance.proxy && pageInstance.proxy.$el
	if (!root || !root.querySelector) return
	const header = root.querySelector('.header')
	const toolbar = root.querySelector('.toolbar')
	if (!header || !toolbar) return
	applyListHeight(header.offsetHeight, toolbar.offsetHeight)
	// #endif
}

function measureListHeight() {
	if (!pageAlive) return
	const query = pageInstance
		? uni.createSelectorQuery().in(pageInstance)
		: uni.createSelectorQuery()
	query.select('.header').boundingClientRect()
	query.select('.toolbar').boundingClientRect()
	query.exec((res) => {
		if (!pageAlive) return
		const header = res && res[0]
		const toolbar = res && res[1]
		if (applyListHeight(header && header.height, toolbar && toolbar.height)) return
		measureListFromDom()
	})
}

function applyViewportLayout() {
	if (!pageAlive) return
	const frame = readViewportFrame()
	if (frame.height !== pageHeightPx.value) pageHeightPx.value = frame.height
	if (frame.offset !== pageOffsetPx.value) pageOffsetPx.value = frame.offset
	nextTick(() => {
		if (!pageAlive) return
		measureListHeight()
	})
}

function scheduleLayout() {
	if (!pageAlive) return
	if (layoutTimer) clearTimeout(layoutTimer)
	layoutTimer = setTimeout(() => {
		layoutTimer = null
		applyViewportLayout()
	}, 0)
}

function scheduleLayoutAfterInset() {
	scheduleLayout()
	if (layoutLateTimer) clearTimeout(layoutLateTimer)
	layoutLateTimer = setTimeout(() => {
		layoutLateTimer = null
		applyViewportLayout()
	}, 320)
}

function bindViewportListener() {
	// #ifdef H5
	if (!pageAlive || viewportListening || typeof window === 'undefined') return
	viewportListening = true
	window.addEventListener('resize', scheduleLayout)
	window.addEventListener('orientationchange', scheduleLayout)
	if (window.visualViewport) {
		window.visualViewport.addEventListener('resize', scheduleLayout)
		window.visualViewport.addEventListener('scroll', scheduleLayout)
	}
	// #endif
}

function unbindViewportListener() {
	if (layoutTimer) {
		clearTimeout(layoutTimer)
		layoutTimer = null
	}
	if (layoutLateTimer) {
		clearTimeout(layoutLateTimer)
		layoutLateTimer = null
	}
	// #ifdef H5
	if (!viewportListening || typeof window === 'undefined') return
	viewportListening = false
	window.removeEventListener('resize', scheduleLayout)
	window.removeEventListener('orientationchange', scheduleLayout)
	if (window.visualViewport) {
		window.visualViewport.removeEventListener('resize', scheduleLayout)
		window.visualViewport.removeEventListener('scroll', scheduleLayout)
	}
	// #endif
}

/** 默认先看企业消息；没有企业信息的账号退回平台消息 */
const activeTab = ref(userStore.companyId ? 'enterprise' : 'platform')
const activeFilter = ref('all')
const timeRangeIndex = ref(0)
const searchText = ref('')
const detailVisible = ref(false)
const currentMessage = ref(null)

const list = ref([])
const listTotal = ref(0)
const badgeUnread = ref(0)
const badgePending = ref(0)
/** 顶 Tab 总数：mymessagelist attention=all + page_size=1 的 total（对齐 PC 侧栏括号数字） */
const tabTotalPlatform = ref(0)
const tabTotalEnterprise = ref(0)
const page = ref(1)
const hasMore = ref(false)
const loading = ref(false)
const loadingMore = ref(false)
const refreshing = ref(false)
const listError = ref(false)
/** Chip / 顶 Tab 切换时的全屏遮罩 */
const pageMaskLoading = ref(false)

let listRequestSeq = 0
let searchDebounceTimer = null
/** 顶 Tab 切换时重置时间下拉，避免重复触发 watch 请求 */
let skipTimeRangeWatch = false

const searchPlaceholder = computed(() => {
	return activeTab.value === 'platform' ? '搜索平台消息...' : '搜索企业消息...'
})

const getFilterTabBadgeCount = (tab) => {
	if (tab.key === 'unread') return badgeUnread.value
	if (tab.key === 'pending') return badgePending.value
	return 0
}

const formatBadgeCount = (count) => {
	return count > 99 ? '99+' : count
}

const getOriginTabTotal = (tabKey) => {
	const count = tabKey === 'platform' ? tabTotalPlatform.value : tabTotalEnterprise.value
	return formatBadgeCount(count)
}

const getOriginTabCountParams = (uiTab) => ({
	page: 1,
	pageSize: 1,
	origin: toMessageOrigin(uiTab),
	attention: 'all',
	keyword: searchText.value.trim(),
	days: getQueryDays(),
	cid: userStore.companyId,
	uiTab
})

const loadOriginTabTotals = async () => {
	try {
		const platformPromise = fetchMessageListTotal(getOriginTabCountParams('platform'))
		const enterprisePromise = userStore.companyId
			? fetchMessageListTotal(getOriginTabCountParams('enterprise'))
			: Promise.resolve(0)
		const [platformTotal, enterpriseTotal] = await Promise.all([
			platformPromise,
			enterprisePromise
		])
		tabTotalPlatform.value = platformTotal
		tabTotalEnterprise.value = enterpriseTotal
	} catch {
		// 保留上一次数字，避免顶 Tab 闪 0
	}
}

/** 竖线/标题变灰：已读且（已确认或无需确认）；待确认保持蓝色 */
const isMessageMuted = (item) => isMessageComplete(item)

const getMessageCoverUrl = (item) => resolveMessageCoverUrl(item?.coverImage)

const getQueryDays = () => {
	const option = timeRangeOptions[timeRangeIndex.value]
	return option?.days
}

const getListParams = (pageNo = page.value) => ({
	page: pageNo,
	pageSize: PAGE_SIZE,
	origin: toMessageOrigin(activeTab.value),
	attention: toMessageAttention(activeFilter.value),
	keyword: searchText.value.trim(),
	days: getQueryDays(),
	cid: userStore.companyId,
	uiTab: activeTab.value
})

const getCountParams = (attention) => ({
	page: 1,
	pageSize: 1,
	origin: toMessageOrigin(activeTab.value),
	attention,
	keyword: searchText.value.trim(),
	days: getQueryDays(),
	cid: userStore.companyId,
	uiTab: activeTab.value
})

const syncItemStatusText = (item) => {
	if (!item) return
	if (item.needConfirm) {
		item.confirmStatus = item.confirmed ? 'confirmed' : 'pending'
	} else {
		item.confirmStatus = 'none'
	}
	item.statusText = getMessageStatusLabels(item).join(' ')
}

const loadBadgeTotals = async () => {
	if (activeTab.value === 'enterprise' && !userStore.companyId) {
		badgeUnread.value = 0
		badgePending.value = 0
		return
	}
	try {
		const [unread, pending] = await Promise.all([
			fetchMessageListTotal(getCountParams('unread_only')),
			fetchMessageListTotal(getCountParams('pending_confirm'))
		])
		badgeUnread.value = unread
		badgePending.value = pending
	} catch {
		// 保留上一次数字；列表加载失败会单独提示
	}
}

const loadList = async (reset = false) => {
	if (activeTab.value === 'enterprise' && !userStore.companyId) {
		list.value = []
		listTotal.value = 0
		hasMore.value = false
		listError.value = false
		return
	}

	const seq = ++listRequestSeq
	const pageNo = reset ? 1 : page.value

	try {
		const result = await fetchMessageList(getListParams(pageNo))
		if (seq !== listRequestSeq) return

		listError.value = false
		listTotal.value = result.total
		if (reset) {
			list.value = result.list
			page.value = 1
		} else {
			list.value = [...list.value, ...result.list]
		}
		hasMore.value = list.value.length < result.total
	} catch (error) {
		if (seq !== listRequestSeq) return
		if (reset) {
			list.value = []
			listTotal.value = 0
			hasMore.value = false
			listError.value = true
			page.value = 1
		}
		uni.showToast({
			title: error?.message || '加载失败',
			icon: 'none'
		})
	}
}

const reloadTab = async ({ showPageMask = false } = {}) => {
	if (showPageMask) pageMaskLoading.value = true
	loading.value = true
	page.value = 1
	try {
		await Promise.all([loadList(true), loadBadgeTotals(), loadOriginTabTotals()])
	} finally {
		loading.value = false
		if (showPageMask) pageMaskLoading.value = false
	}
}

const reloadListOnly = async ({ showPageMask = false } = {}) => {
	if (showPageMask) pageMaskLoading.value = true
	loading.value = true
	page.value = 1
	try {
		await loadList(true)
	} finally {
		loading.value = false
		if (showPageMask) pageMaskLoading.value = false
	}
}

const reloadSearchScope = async ({ showPageMask = false } = {}) => {
	if (showPageMask) pageMaskLoading.value = true
	loading.value = true
	page.value = 1
	try {
		await Promise.all([loadList(true), loadBadgeTotals(), loadOriginTabTotals()])
	} finally {
		loading.value = false
		if (showPageMask) pageMaskLoading.value = false
	}
}

const onRefresh = async () => {
	if (refreshing.value) return
	refreshing.value = true
	page.value = 1
	try {
		await Promise.all([loadList(true), loadBadgeTotals(), loadOriginTabTotals()])
	} finally {
		refreshing.value = false
	}
}

const onLoadMore = async () => {
	if (loading.value || loadingMore.value || !hasMore.value) return
	loadingMore.value = true
	page.value += 1
	try {
		await loadList(false)
	} finally {
		loadingMore.value = false
	}
}

const switchOriginTab = (key) => {
	if (activeTab.value === key) return
	if (key === 'enterprise' && !userStore.companyId) {
		uni.showToast({ title: '缺少企业信息', icon: 'none' })
	}
	if (searchDebounceTimer) {
		clearTimeout(searchDebounceTimer)
		searchDebounceTimer = null
	}
	searchText.value = ''
	activeFilter.value = 'all'
	skipTimeRangeWatch = true
	timeRangeIndex.value = 0
	skipTimeRangeWatch = false
	activeTab.value = key
	list.value = []
	reloadTab({ showPageMask: true })
}

const switchAttentionFilter = (key) => {
	if (activeFilter.value === key) return
	activeFilter.value = key
	reloadListOnly({ showPageMask: true })
}

watch(timeRangeIndex, () => {
	if (skipTimeRangeWatch) return
	reloadSearchScope({ showPageMask: true })
})

const scheduleSearchReload = () => {
	if (searchDebounceTimer) clearTimeout(searchDebounceTimer)
	searchDebounceTimer = setTimeout(() => {
		reloadSearchScope({ showPageMask: true })
	}, SEARCH_DEBOUNCE_MS)
}

const handleSearchInput = () => {
	scheduleSearchReload()
}

const handleSearchConfirm = () => {
	if (searchDebounceTimer) clearTimeout(searchDebounceTimer)
	reloadSearchScope({ showPageMask: true })
}

onMounted(() => {
	reloadTab()
})

onReady(() => {
	bindViewportListener()
	scheduleLayout()
})

onShow(() => {
	if (!pageAlive) return
	bindViewportListener()
	scheduleLayout()
	getMpConfigCached().catch(() => undefined)
	if (list.value.length) {
		Promise.all([loadBadgeTotals(), loadOriginTabTotals()]).catch(() => undefined)
	}
})

onHide(() => {
	unbindViewportListener()
})

onUnmounted(() => {
	pageAlive = false
	unbindViewportListener()
	if (searchDebounceTimer) clearTimeout(searchDebounceTimer)
})

const handleTimeRangeChange = (e) => {
	timeRangeIndex.value = Number(e.detail.value) || 0
}

const patchListItem = (item) => {
	const index = list.value.findIndex((row) => row.id === item.id)
	if (index >= 0) {
		list.value[index] = { ...list.value[index], ...item }
	}
}

/** 对齐 PC pruneMessagesNotMatchingAttention：按当前 Chip 裁剪列表 */
const pruneListItemIfNeeded = (item) => {
	if (!item?.id) return
	const filter = activeFilter.value
	if (filter === 'pending' && !isMessagePendingConfirm(item)) {
		list.value = list.value.filter((row) => row.id !== item.id)
		listTotal.value = Math.max(0, listTotal.value - 1)
		return
	}
	if (filter === 'unread' && item.read) {
		list.value = list.value.filter((row) => row.id !== item.id)
		listTotal.value = Math.max(0, listTotal.value - 1)
	}
}

/** 成功后校准首页铃铛 attention（不刷新顶 Tab 括号 total） */
const refreshGlobalMessageBadge = () => fetchMessageBadge(userStore.companyId).catch(() => undefined)

const handleItemClick = (item) => {
	if (!item?.id) return

	// 点开消息时顺带请求「新消息提醒」订阅（24h 内最多问一次；网关没配模板则无动作）
	requestSubscribe([SUBSCRIBE_KEYS.MESSAGE]).catch(() => undefined)

	currentMessage.value = item
	detailVisible.value = true

	if (item.read) return

	item.read = true
	syncItemStatusText(item)
	patchListItem(item)
	currentMessage.value = list.value.find((row) => row.id === item.id) || item

	if (activeFilter.value === 'unread') {
		list.value = list.value.filter((row) => row.id !== item.id)
		listTotal.value = Math.max(0, listTotal.value - 1)
	}
	if (badgeUnread.value > 0) badgeUnread.value -= 1

	// MQTT 本地条（msg_ 前缀）没有服务端 id，不调接口
	if (String(item.id).startsWith('msg_')) return

	markMessagesRead([item.id]).catch(() => {
		item.read = false
		syncItemStatusText(item)
		patchListItem(item)
		currentMessage.value = list.value.find((row) => row.id === item.id) || item
		loadBadgeTotals().catch(() => undefined)
	})
}

const handleDetailConfirm = async (item) => {
	if (!item?.id) return

	const row =
		list.value.find((entry) => entry.id === item.id) ||
		(currentMessage.value?.id === item.id ? currentMessage.value : item)

	if (row.read && row.confirmed) return
	if (!isMessagePendingConfirm(row)) return

	detailVisible.value = false
	currentMessage.value = null

	// 仅 MQTT 本地条（msg_ 前缀），不调接口
	if (String(row.id).startsWith('msg_')) {
		row.read = true
		row.confirmed = true
		syncItemStatusText(row)
		patchListItem(row)
		pruneListItemIfNeeded(row)
		return
	}

	pageMaskLoading.value = true
	try {
		await markMessagesConfirm([row.id])
		await Promise.all([loadList(true), loadBadgeTotals(), refreshGlobalMessageBadge()])
	} catch {
		try {
			await Promise.all([loadList(true), loadBadgeTotals()])
		} catch {
			// 忽略二次刷新失败
		}
		uni.showToast({ title: '确认失败，请稍后重试', icon: 'none' })
	} finally {
		pageMaskLoading.value = false
	}
}

</script>

<style scoped>
.page {
	height: 100%;
	min-height: 0;
	overflow: hidden;
	overscroll-behavior: none;
	background: #fff;
	display: flex;
	flex-direction: column;
	box-sizing: border-box;
}

.header {
	flex-shrink: 0;
	background: #f8f8f8;
	border-bottom: 1px solid #ebedf0;
}

.header-bar {
	position: relative;
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 0 16px;
	box-sizing: border-box;
}

.header-title {
	display: flex;
	align-items: center;
	height: 44px;
	flex-shrink: 0;
	min-width: 44px;
}

.header-title-text {
	font-size: 36rpx;
	font-weight: 800;
	color: #0f172a;
}

.header-tabs {
	position: absolute;
	left: 50%;
	transform: translateX(-50%);
	display: flex;
	align-items: center;
	gap: 24rpx;
	max-width: calc(100% - 120px);
}

.header-tab {
	position: relative;
	padding: 8rpx 0 16rpx;
}

.header-tab-text {
	font-size: 28rpx;
	color: #969799;
	line-height: 1.4;
	white-space: nowrap;
}

.header-tab-count {
	font-size: 26rpx;
	font-weight: 400;
}

.header-tab--active .header-tab-text {
	color: #323233;
	font-weight: 600;
}

.header-tab--active .header-tab-count {
	font-weight: 500;
}

.header-tab-line {
	position: absolute;
	left: 50%;
	bottom: 0;
	width: 48rpx;
	height: 6rpx;
	margin-left: -24rpx;
	border-radius: 6rpx;
	background: #1989fa;
}

.header-placeholder {
	flex-shrink: 0;
	width: 44px;
	height: 44px;
}

.toolbar {
	flex-shrink: 0;
	padding: 24rpx;
	background: #fff;
}

.filter-tabs {
	display: flex;
	gap: 16rpx;
	margin-bottom: 24rpx;
}

.filter-tab {
	position: relative;
	padding: 12rpx 28rpx;
	border-radius: 32rpx;
	background: #f7f8fa;
}

.filter-tab--active {
	background: #eef4ff;
}

.filter-tab-text {
	font-size: 26rpx;
	color: #646566;
	line-height: 1.4;
}

.filter-tab--active .filter-tab-text {
	color: #1989fa;
	font-weight: 500;
}

.filter-tab-badge {
	position: absolute;
	top: -8rpx;
	right: -8rpx;
	min-width: 28rpx;
	height: 28rpx;
	padding: 0 6rpx;
	background: #ee0a24;
	border-radius: 28rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	box-sizing: border-box;
}

.filter-tab-badge-text {
	font-size: 18rpx;
	color: #fff;
	line-height: 1;
}

.search-row {
	display: flex;
	align-items: center;
	gap: 16rpx;
}

.search-box {
	flex: 1;
	display: flex;
	align-items: center;
	height: 72rpx;
	padding: 0 24rpx;
	background: #f7f8fa;
	border-radius: 36rpx;
	box-sizing: border-box;
}

.search-icon {
	font-size: 28rpx;
	color: #c8c9cc;
	margin-right: 12rpx;
	line-height: 1;
}

.search-input {
	flex: 1;
	font-size: 26rpx;
	color: #323233;
}

.time-range-picker {
	display: flex;
	align-items: center;
	height: 72rpx;
	padding: 0 24rpx;
	background: #f7f8fa;
	border-radius: 16rpx;
	flex-shrink: 0;
}

.time-range-picker-text {
	font-size: 26rpx;
	color: #323233;
	margin-right: 8rpx;
}

.time-range-picker-arrow {
	transform: rotate(90deg);
}

.scroll-wrap {
	flex: 1 1 auto;
	min-height: 0;
	width: 100%;
	overflow: hidden;
	touch-action: pan-y;
}

/* 只约束本页 scroll-view。内容层默认 height:100% 时，手机 WebView 的滚动高度等于容器，列表无法滚动，边界手势还会传给外层页面。 */
/* #ifdef H5 */
.scroll-wrap :deep(.uni-scroll-view) {
	height: 100%;
	max-height: 100%;
	-webkit-overflow-scrolling: touch;
	overscroll-behavior: contain;
}

.scroll-wrap :deep(.uni-scroll-view-content) {
	height: auto !important;
	min-height: 100%;
}
/* #endif */

.scroll-inner {
	box-sizing: border-box;
	min-height: 100%;
	padding-bottom: env(safe-area-inset-bottom);
}

.message-item {
	display: flex;
	padding: 28rpx 24rpx;
	border-bottom: 1px solid #f2f3f5;
}

.message-indicator {
	width: 6rpx;
	border-radius: 6rpx;
	margin-right: 20rpx;
	flex-shrink: 0;
	align-self: stretch;
}

.message-item--unread .message-indicator {
	background: #1677ff;
}

.message-item--read .message-indicator {
	background: #8c8c8c;
}

.message-body {
	flex: 1;
	min-width: 0;
	display: flex;
	align-items: flex-start;
	gap: 16rpx;
}

.message-main {
	flex: 1;
	min-width: 0;
}

.message-thumb-wrap {
	flex-shrink: 0;
	width: 128rpx;
	height: 128rpx;
	border-radius: 12rpx;
	overflow: hidden;
	background: #f7f8fa;
}

.message-thumb {
	width: 100%;
	height: 100%;
	display: block;
}

.message-top {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	margin-bottom: 12rpx;
}

.message-title {
	flex: 1;
	min-width: 0;
	display: flex;
	align-items: center;
	font-size: 30rpx;
	line-height: 1.5;
	padding-right: 16rpx;
}

.message-title.is-unread {
	color: #1677ff;
	font-weight: 600;
}

.message-title.is-unread-dot::before {
	content: '';
	flex-shrink: 0;
	width: 6px;
	height: 6px;
	border-radius: 50%;
	background: #1677ff;
	margin-right: 8px;
	margin-top: 14rpx;
}

.message-title.is-read {
	color: #323233;
	font-weight: 400;
}

.message-time {
	flex-shrink: 0;
	font-size: 24rpx;
	color: #c8c9cc;
	line-height: 1.5;
}

.message-content {
	display: -webkit-box;
	font-size: 26rpx;
	color: #969799;
	line-height: 1.6;
	margin-bottom: 16rpx;
	overflow: hidden;
	-webkit-box-orient: vertical;
	-webkit-line-clamp: 2;
}

.message-footer {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 16rpx;
}

.message-tag {
	padding: 4rpx 12rpx;
	border-radius: 8rpx;
}

.message-tag--urgent {
	background: #ffebee;
}

.message-tag--urgent .message-tag-text {
	color: #ee0a24;
}

.message-tag--important {
	background: #fff7e8;
}

.message-tag--important .message-tag-text {
	color: #ed6a0c;
}

.message-tag--normal {
	background: #f7f8fa;
}

.message-tag--normal .message-tag-text {
	color: #969799;
}

.message-tag-text {
	font-size: 22rpx;
	line-height: 1.4;
}

.message-category {
	font-size: 24rpx;
	color: #969799;
	line-height: 1.4;
}

.message-status-tag--unread {
	background: #eef4ff;
}

.message-status-tag--unread .message-tag-text {
	color: #1989fa;
}

.message-status-tag--read {
	background: #f7f8fa;
}

.message-status-tag--read .message-tag-text {
	color: #969799;
}

.message-status-tag--pending {
	background: #fff7e8;
}

.message-status-tag--pending .message-tag-text {
	color: #ed6a0c;
}

.message-status-tag--confirmed {
	background: #e8f8ef;
}

.message-status-tag--confirmed .message-tag-text {
	color: #07c160;
}

.message-empty {
	padding: 120rpx 0;
	text-align: center;
	font-size: 28rpx;
	color: #969799;
}

.message-footer-total {
	padding: 24rpx 0 40rpx;
	text-align: center;
}

.message-footer-total-text {
	font-size: 24rpx;
	color: #c8c9cc;
}

.message-loadmore {
	padding: 24rpx 0 40rpx;
	text-align: center;
	font-size: 24rpx;
	color: #969799;
}

.page--mask-loading .scroll-wrap {
	pointer-events: none;
}

.page--scroll-locked .scroll-wrap {
	pointer-events: none;
}

.message-filter-mask {
	position: fixed;
	inset: 0;
	z-index: 1500;
	display: flex;
	align-items: center;
	justify-content: center;
	background: rgba(255, 255, 255, 0.72);
}

.message-filter-mask__panel {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16rpx;
}

.message-filter-mask__text {
	font-size: 26rpx;
	color: #969799;
}

.message-filter-mask__spinner {
	width: 64rpx;
	height: 64rpx;
	border: 5rpx solid #eef3ff;
	border-top-color: #377fff;
	border-radius: 50%;
	animation: message-filter-spin 0.75s linear infinite;
}

@keyframes message-filter-spin {
	to {
		transform: rotate(360deg);
	}
}
</style>
