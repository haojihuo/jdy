<template>
	<view class="app" :class="{ 'app--sheet-open': isPageScrollLocked, 'app--return-refreshing': returnRefreshing }">
		<view class="container">
			<view class="list-header">
				<view class="filter-tab">
					<view
						v-for="tab in tabList"
						:key="tab.name"
						class="filter-tab-item"
						:class="{ 'filter-tab-item--active': active === tab.name }"
						@click="onClickTab(tab)"
					>
						<view class="filter-tab-text-wrap">
							<text class="filter-tab-text">{{ tab.title }}</text>
							<view v-if="!returnRefreshing && getTabBadgeText(tab.name)" class="filter-tab-badge">
								<text class="filter-tab-badge-text">{{ getTabBadgeText(tab.name) }}</text>
							</view>
						</view>
					</view>
				</view>

				<view class="filter-bar">
					<view class="dropdown-menu" @click="openFilterSheet">
						<view class="mp-dropdown-trigger">
							<text class="mp-dropdown-trigger__text">{{ currentFilterText }}</text>
							<text class="mp-dropdown-trigger__arrow">▼</text>
						</view>
					</view>
					<view class="search-box">
						<text class="search-icon">⌕</text>
						<input
							v-model="searchText"
							class="search-input"
							type="text"
							placeholder="输入关键词搜索"
							confirm-type="search"
							@confirm="handleSearch"
							@blur="handleSearch"
						/>
					</view>
				</view>
			</view>

			<view class="list-body">
			<scroll-view
				class="scroll-container"
				scroll-y
				:refresher-enabled="!isPageScrollLocked && !isH5"
				:refresher-triggered="refreshing"
				refresher-default-style="none"
				refresher-background="#fafafa"
				:lower-threshold="120"
				@refresherrefresh="onRefresh"
				@refresherabort="onRefresherAbort"
				@scroll="onListScroll"
				@touchstart="onH5TouchStart"
				@touchmove="onH5TouchMove"
				@touchend="onH5TouchEnd"
				@touchcancel="onH5TouchEnd"
				@scrolltolower="onLoadMore"
			>
				<!-- #ifdef H5 -->
				<view
					v-if="h5RefresherHeight > 0"
					class="list-refresher list-refresher--h5"
					:style="{ height: `${h5RefresherHeight}px` }"
				>
					<view
						class="list-refresher__spinner"
						:class="{ 'list-refresher__spinner--spin': refreshing || h5PullReady }"
					/>
				</view>
				<!-- #endif -->
				<!-- #ifndef H5 -->
				<view slot="refresher" class="list-refresher">
					<view class="list-refresher__spinner" :class="{ 'list-refresher__spinner--spin': refreshing }" />
				</view>
				<!-- #endif -->
				<view
					v-for="item in displayList"
					:key="getListRowKey(item)"
					class="list-item"
					@click="generateScheme(item)"
				>
					<view class="list-item-main">
						<app-image :src="activeImg" class="item-img" mode="aspectFit" :preview="false" />
						<view class="list-item-body">
							<view class="item-title-row">
								<text class="item-title">{{ item.project_name }}</text>
								<view class="item-title-badges">
									<view
										v-if="active === '4'"
										class="item-badge"
										:class="item.is_read == 0 ? 'item-badge--gray' : 'item-badge--green'"
									>
										<text class="item-badge-text">{{ item.is_read == 0 ? '未读' : '已读' }}</text>
									</view>
									<view
										v-if="item._badge_status"
										class="status-badge"
										:style="getApprovalInstanceStatusBadgeStyle(item._badge_status)"
									>
										<text class="status-badge-text">{{ getApprovalInstanceStatusLabel(item._badge_status) }}</text>
									</view>
								</view>
							</view>
							<view v-if="item._node_name || item._flow_version || item._sign_mode_label" class="item-meta-row">
								<text v-if="item._node_name" class="item-node-name">{{ item._node_name }}</text>
								<text v-if="item._sign_mode_label" class="item-sign-mode-tag">{{ item._sign_mode_label }}</text>
								<text v-if="item._flow_version" class="item-version-tag">{{ item._flow_version }}</text>
							</view>
							<view class="desc">
								<template v-if="active === '2'">
									<text class="desc-line">当前处理人：{{ item._current_handlers || '-' }}</text>
									<text class="desc-line">来自：{{ item._system_name || '-' }}</text>
									<text v-if="item._status_hint" class="desc-line desc-line--hint">{{ item._status_hint }}</text>
								</template>
								<template v-else>
									<text class="desc-line">发起人：{{ item.applicant || '-' }}</text>
									<text class="desc-line">来自：{{ item._system_name || '-' }}</text>
									<text v-if="active === '3' && item._task_action_label" class="desc-line">结果：{{ item._task_action_label }}</text>
								</template>
								<text class="desc-line">发起时间：{{ item.start_time }}</text>
							</view>
						</view>
					</view>
					<text class="list-arrow">›</text>
				</view>

				<view v-if="showLoadingMask" class="empty-wrap">
					<view class="empty-loading">
						<view class="empty-loading__spinner"></view>
					</view>
					<text class="empty-text">加载中…</text>
				</view>

				<view v-else-if="!refreshing && displayList.length === 0" class="empty-wrap">
					<app-image
						class="empty-img"
						src="/static/images/zwsj.svg"
						mode="aspectFit"
						:preview="false"
					/>
					<text class="empty-text">暂无数据</text>
				</view>

				<view v-if="loading && list.length > 0 && !refreshing && !returnRefreshing" class="loading-tip loading-tip--more">
					<view class="loading-tip__spinner"></view>
					<text>加载中…</text>
				</view>
				<view v-if="finished && displayList.length > 0" class="loading-tip">
					<text>没有更多了</text>
				</view>
			</scroll-view>
			</view>
		</view>

		<MobileChoiceSheet
			v-if="filterSheetVisible"
			@cancel="closeFilterSheet"
			@confirm="confirmFilterSheet"
		>
			<scroll-view scroll-y class="choice-sheet__body" :style="filterSheetBodyStyle">
				<view
					v-for="opt in optionList"
					:key="opt.value"
					class="choice-sheet__row choice-sheet__row--center"
					:class="{ 'choice-sheet__row--active': pendingFilterOption === opt.value }"
					@click="pendingFilterOption = opt.value"
				>
					<text class="choice-sheet__center-text">{{ formatFilterOptionText(opt) }}</text>
				</view>
			</scroll-view>
		</MobileChoiceSheet>

		<!-- 从详情返回：全页遮罩，列表与 Tab 角标都加载完再关闭 -->
		<view
			v-if="returnRefreshing"
			class="list-return-mask"
			@touchmove.stop.prevent
		>
			<view class="list-return-mask__panel">
				<view class="empty-loading__spinner" />
				<text class="list-return-mask__text">刷新中…</text>
			</view>
		</view>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onLoad, onShow, onHide, onUnload } from '@dcloudio/uni-app'
import { useSystemStore } from '@/store/system.js'
import MobileChoiceSheet from '@/components/mobile-choice-sheet/MobileChoiceSheet.vue'
import { isPageScrollLocked } from '@/utils/ui/page-scroll-lock.js'
import { fetchMyTasks, fetchMyInstances } from '@/api/approval.js'
import {
	buildApprovalSystemNameMap,
	loadPlatformUserNameMap,
	loadApprovalColumnNameMap,
	enrichApprovalListItems
} from '@/utils/approval/list-display.js'
import {
	getApprovalInstanceStatusLabel,
	getApprovalInstanceStatusBadgeStyle,
	isTerminalApprovalStatus,
	isAwaitingInitiatorApprovalStatus,
	isInProgressApprovalTabGroup,
	resolveListBadgeStatus,
	resolveApprovalNodeSubtitle,
	getInitiatedStatusHint,
	getTaskActionLabel
} from '@/utils/approval/instance-status.js'
import { getAddSignModeLabel } from '@/utils/approval/sign-mode.js'
import { kindNodeLabel } from '@/utils/approval/node-kind.js' // jdy2-r4
import {
	formatApprovalBadgeCount,
	loadApprovalNavBadges,
	saveApprovalHomeBadgeSeed
} from '@/utils/approval/nav-badges.js'

const systemStore = useSystemStore()

const displayCaches = {
	columnNameMap: {},
	userNameMap: {},
	systemNameMap: {}
}

const tabList = [
	{ title: '我的待办', name: '1' },
	{ title: '我发起的', name: '2' },
	{ title: '我的已办', name: '3' },
	{ title: '抄送我的', name: '4' }
]

const filterOptionsByType = {
	'1': [
		{ text: '全部', value: 0 },
		{ text: '待审批', value: 1 },
		{ text: '退回', value: 2 },
		{ text: '加签', value: 3 }
	],
	'2': [
		{ text: '全部', value: 0 },
		{ text: '待我处理', value: 1 },
		{ text: '审批中', value: 2 },
		{ text: '已结束', value: 3 }
	],
	'3': [
		{ text: '全部', value: 0 },
		{ text: '审批中', value: 1 },
		{ text: '已结束', value: 2 }
	],
	'4': [
		{ text: '全部', value: 0 },
		{ text: '未读', value: 1 },
		{ text: '已读', value: 2 }
	]
}

const paramApprovalType = ref('')
const active = ref('1')
const activeName = ref('待办')
const activeTitle = ref('我的待办')
const activeImg = ref('/static/images/list-wddb2.svg')

const filterOption = ref(0)
const filterSheetVisible = ref(false)
const pendingFilterOption = ref(0)

const filterSheetBodyStyle = computed(() => {
	const windowHeight = uni.getSystemInfoSync().windowHeight || 667
	const bodyHeight = Math.floor(windowHeight * 0.36)
	return { height: `${bodyHeight}px` }
})
const optionList = computed(() => filterOptionsByType[active.value] || filterOptionsByType['1'])
const searchText = ref('')

const list = ref([])
const loading = ref(false)
const finished = ref(false)
const refreshing = ref(false)
const returnRefreshing = ref(false)
const page = ref(1)
const pageSize = ref(50)

const navTodoBadge = ref(0)
const navCcUnreadBadge = ref(0)

const getTabBadgeText = (tabName) => {
	if (tabName === '1') return formatApprovalBadgeCount(navTodoBadge.value)
	if (tabName === '4') return formatApprovalBadgeCount(navCcUnreadBadge.value)
	return ''
}

const applyInitialNavBadges = (options = {}) => {
	const todo = Number(options.todoBadge ?? options.todo_badge)
	if (Number.isFinite(todo) && todo > 0) {
		navTodoBadge.value = Math.floor(todo)
	}
	const cc = Number(options.ccBadge ?? options.cc_badge)
	if (Number.isFinite(cc) && cc > 0) {
		navCcUnreadBadge.value = Math.floor(cc)
	}
}

const loadNavBadges = async () => {
	try {
		const badges = await loadApprovalNavBadges({
			accessibleSystems: systemStore.accessibleSystems || []
		})
		navTodoBadge.value = badges.todoCount
		navCcUnreadBadge.value = badges.ccUnreadCount
		// 列表角标更新后立刻写入，返回首页可立即读到最新数字
		persistHomeBadgeSeed()
	} catch {
		// 保留首页带入或上次的角标，避免接口慢时闪没
	}
}

const formatFilterCount = (count) => {
	const num = Number(count)
	if (!Number.isFinite(num) || num <= 0) return ''
	return num > 99 ? '99+' : String(Math.floor(num))
}

/** 列表行唯一键，分页追加时去重 */
const getListRowKey = (item) => {
	const taskId = String(item?.task_id || '').trim()
	if (taskId) return `task:${taskId}`
	const instId = String(item?.instance_id || '').trim()
	if (instId) return `inst:${instId}`
	return `row:${item?.systemId || ''}:${item?.columnId || ''}:${item?.recordId || ''}:${item?._raw_time || ''}`
}

const mergeListRows = (existing, incoming) => {
	if (!incoming.length) return { merged: existing, addedCount: 0 }
	const seen = new Set(existing.map(getListRowKey))
	const merged = [...existing]
	let addedCount = 0
	for (const row of incoming) {
		const key = getListRowKey(row)
		if (seen.has(key)) continue
		seen.add(key)
		merged.push(row)
		addedCount += 1
	}
	return { merged, addedCount }
}

const filterListByKeyword = (items) => {
	const keyword = searchText.value.trim().toLowerCase()
	if (!keyword) return items
	return items.filter((item) => {
		const haystack = [
			item.applicant,
			item.project_name,
			item._node_name,
			item._system_name,
			item._current_handlers
		]
			.filter(Boolean)
			.join(' ')
			.toLowerCase()
		return haystack.includes(keyword)
	})
}

const filterListByOption = (items, filterValue, listType) => {
	if (filterValue === 0) return items

	let result = [...items]
	if (listType === '1') {
		if (filterValue === 1) result = result.filter((item) => !isResubmitOrRollback(item) && !item.sign_mode)
		else if (filterValue === 2) result = result.filter((item) => isResubmitOrRollback(item))
		else if (filterValue === 3) result = result.filter((item) => !!item.sign_mode)
	} else if (listType === '2') {
		if (filterValue === 1) result = result.filter((item) => isAwaitingInitiator(item._instance_status))
		else if (filterValue === 2) {
			result = result.filter(
				(item) => !isTerminalStatus(item._instance_status) && !isAwaitingInitiator(item._instance_status)
			)
		} else if (filterValue === 3) result = result.filter((item) => isTerminalStatus(item._instance_status))
	} else if (listType === '3') {
		if (filterValue === 1) {
			result = result.filter((item) => isInProgressApprovalTabGroup(item._badge_status || item._instance_status))
		} else if (filterValue === 2) {
			result = result.filter((item) => isTerminalStatus(item._badge_status || item._instance_status))
		}
	} else if (listType === '4') {
		if (filterValue === 1) result = result.filter((item) => item.is_read == 0)
		else if (filterValue === 2) result = result.filter((item) => item.is_read == 1)
	}
	return result
}

/** 基于已加载数据统计；后台 prefetch 静默补全后自动更新 */
const filterCounts = computed(() => {
	if (!list.value.length) return {}

	const listType = active.value
	const base = list.value
	const counts = {}
	for (const opt of optionList.value) {
		counts[opt.value] = filterListByOption(base, opt.value, listType).length
	}
	return counts
})

const displayFilterCount = (filterValue) => {
	return formatFilterCount(filterCounts.value[filterValue])
}

const formatFilterOptionText = (opt) => {
	const countText = displayFilterCount(opt.value)
	return countText ? `${opt.text}（${countText}）` : opt.text
}

const currentFilterText = computed(() => {
	const opt = optionList.value.find((o) => o.value === filterOption.value)
	return opt ? formatFilterOptionText(opt) : '全部'
})

/** 首屏 / 切换 Tab 清空列表时的遮罩，避免「暂无数据」与「加载中」叠在一起（下拉刷新时不显示） */
const showLoadingMask = computed(() => loading.value && list.value.length === 0 && !refreshing.value)

const isTerminalStatus = isTerminalApprovalStatus
const isAwaitingInitiator = isAwaitingInitiatorApprovalStatus

const isResubmitOrRollback = (item) => {
	const taskType = String(item.task_type || '').toLowerCase()
	const source = String(item.source || '').toLowerCase()
	return taskType === 'resubmit' || source === 'rollback' || source === 'return'
}

const mapFlowStatus = (status) => {
	const s = String(status || '').toLowerCase()
	if (!s || s === 'draft' || s === 'pending') return 0
	if (s === 'running' || s === 'returned' || s === 'paused') return 1
	if (s === 'approved') return 2
	if (s === 'rejected') return 3
	if (s === 'revoked') return 4
	return 1
}

const unwrapList = (payload) => {
	if (Array.isArray(payload)) return payload
	if (Array.isArray(payload?.items)) return payload.items
	if (Array.isArray(payload?.list)) return payload.list
	if (Array.isArray(payload?.data)) return payload.data
	return []
}

const resolveSystemIds = () => {
	const systems = systemStore.accessibleSystems || []
	return systems.map((item) => item.id || item.system_id).filter(Boolean).join(',')
}

const mapTaskRow = (row, listType = '1') => {
	const rawStatus = row.instance_status || row.status || row.flow_status || ''
	const badgeStatus = resolveListBadgeStatus(row, listType)
	const nodeName = resolveApprovalNodeSubtitle({
		currentNodeName: row.current_node_name,
		currentNodeId: row.current_node_id,
		nodeName: row.node_name,
		status: rawStatus || badgeStatus
	})
	const taskAction = row.action || row.task_action || ''

	return {
		applicant: '',
		project_name: '',
		start_time: row.started_at || row.updated_at || row.created_at || row.start_time || '',
		_raw_time: row.started_at || row.updated_at || row.created_at || row.start_time || '',
		current_status: mapFlowStatus(badgeStatus),
		systemId: row.system_id || row.systemId || '',
		columnId: row.column_id || row.columnId || '',
		recordId: row.form_instance_id || row.record_id || '',
		instance_id: row.instance_id || row.instanceId || '',
		task_id: row.task_id || row.id || '',
		task_type: row.task_type || '',
		source: row.source || '',
		sign_mode: row.sign_mode || '',
		is_read: row.read_at ? 1 : Number(row.is_read ?? 0),
		_instance_status: rawStatus,
		_badge_status: badgeStatus,
		_initiator_id: row.initiator_id ?? row.initiatorId ?? '',
		_pending_assignee_ids: row.pending_assignee_ids || row.pendingAssigneeIds || [],
		_node_name: kindNodeLabel(row, nodeName), // jdy2-r4
		_flow_version: row.flow_version ? `V${row.flow_version}` : '',
		_sign_mode_label: getAddSignModeLabel(row.sign_mode),
		_task_action_label: listType === '3' ? getTaskActionLabel(taskAction) : '',
		tag: row.tag || ''
	}
}

const mapInstanceRow = (row) => {
	const instanceStatus = row.status || row.instance_status || row.flow_status || ''
	const badgeStatus = resolveListBadgeStatus(row, '2')
	const nodeName = resolveApprovalNodeSubtitle({
		currentNodeName: row.current_node_name,
		currentNodeId: row.current_node_id,
		nodeName: row.node_name,
		status: instanceStatus
	})

	return {
		applicant: '',
		project_name: '',
		start_time: row.started_at || row.created_at || row.updated_at || row.start_time || '',
		_raw_time: row.started_at || row.created_at || row.updated_at || row.start_time || '',
		current_status: mapFlowStatus(badgeStatus),
		systemId: row.system_id || row.systemId || '',
		columnId: row.column_id || row.columnId || '',
		recordId: row.form_instance_id || row.record_id || '',
		instance_id: row.instance_id || row.instanceId || row.id || '',
		task_id: '',
		task_type: '',
		source: '',
		sign_mode: '',
		is_read: 0,
		_instance_status: instanceStatus,
		_badge_status: badgeStatus,
		_initiator_id: row.initiator_id ?? row.initiatorId ?? '',
		_pending_assignee_ids: row.pending_assignee_ids || row.pendingAssigneeIds || [],
		_node_name: kindNodeLabel(row, nodeName), // jdy2-r4
		_flow_version: row.flow_version ? `V${row.flow_version}` : '',
		_status_hint: getInitiatedStatusHint(instanceStatus),
		tag: row.tag || ''
	}
}

const enrichListRows = async (rows, listType = '1') => {
	if (!rows.length) return rows

	displayCaches.systemNameMap = buildApprovalSystemNameMap(systemStore.accessibleSystems)

	const pairs = rows.map((item) => ({
		systemId: item.systemId,
		columnId: item.columnId
	}))

	const [columnNameMap, userNameMap] = await Promise.all([
		loadApprovalColumnNameMap(pairs, displayCaches.columnNameMap),
		loadPlatformUserNameMap(displayCaches.userNameMap)
	])

	displayCaches.columnNameMap = columnNameMap
	displayCaches.userNameMap = userNameMap

	const listKind = listType === '2' ? 'initiated' : 'default'
	return enrichApprovalListItems(rows, {
		columnNameMap,
		userNameMap,
		systemNameMap: displayCaches.systemNameMap
	}, { listKind })
}

const displayList = computed(() => {
	const keywordFiltered = filterListByKeyword(list.value)
	return filterListByOption(keywordFiltered, filterOption.value, active.value)
})

const refActiveType = (type) => {
	switch (type) {
		case '1':
			activeName.value = '待办'
			activeTitle.value = '我的待办'
			activeImg.value = '/static/images/list-wddb2.svg'
			break
		case '2':
			activeName.value = '发起'
			activeTitle.value = '我发起的'
			activeImg.value = '/static/images/list-wfqd.svg'
			break
		case '3':
			activeName.value = '已办'
			activeTitle.value = '我的已办'
			activeImg.value = '/static/images/list-wcld3.svg'
			break
		case '4':
			activeName.value = '抄送'
			activeTitle.value = '抄送我的'
			activeImg.value = '/static/images/list-cswd2.svg'
			break
		default:
			activeTitle.value = '审批列表'
			activeName.value = ''
			activeImg.value = ''
	}
	uni.setNavigationBarTitle({ title: activeTitle.value })
}

const onClickTab = (tab) => {
	if (active.value === tab.name && loading.value) return
	prefetchToken += 1
	active.value = tab.name
	filterOption.value = 0
	refActiveType(tab.name)
	finished.value = false
	refreshing.value = false
	loading.value = true
	page.value = 1
	list.value = []
	fetchData()
}

const openFilterSheet = () => {
	pendingFilterOption.value = filterOption.value
	filterSheetVisible.value = true
}

const closeFilterSheet = () => {
	filterSheetVisible.value = false
}

const confirmFilterSheet = () => {
	filterOption.value = pendingFilterOption.value
	filterSheetVisible.value = false
}

const handleSearch = () => {
	// 本地关键词筛选，由 displayList 计算
}

const isH5 = process.env.UNI_PLATFORM === 'h5'

const isPullRefreshing = ref(false)
const scrollTop = ref(0)
const h5PullDistance = ref(0)
const h5PullReady = ref(false)
let h5TouchStartY = 0
let h5PullTracking = false

const h5RefresherHeight = computed(() => {
	if (!isH5) return 0
	if (refreshing.value) return 40
	return h5PullDistance.value
})

const onListScroll = (e) => {
	scrollTop.value = Number(e.detail?.scrollTop) || 0
}

const resetH5PullState = () => {
	h5PullTracking = false
	h5PullDistance.value = 0
	h5PullReady.value = false
}

const onH5TouchStart = (e) => {
	if (!isH5 || isPageScrollLocked.value || isPullRefreshing.value) return
	h5TouchStartY = e.touches?.[0]?.clientY ?? 0
	h5PullTracking = scrollTop.value <= 2
	if (!h5PullTracking) {
		resetH5PullState()
	}
}

const onH5TouchMove = (e) => {
	if (!isH5 || !h5PullTracking || isPullRefreshing.value || isPageScrollLocked.value) return
	if (scrollTop.value > 2) {
		resetH5PullState()
		return
	}

	const currentY = e.touches?.[0]?.clientY ?? 0
	const delta = currentY - h5TouchStartY
	if (delta <= 0) {
		h5PullDistance.value = 0
		h5PullReady.value = false
		return
	}

	h5PullDistance.value = Math.min(delta * 0.45, 72)
	h5PullReady.value = h5PullDistance.value >= 50
	if (e.cancelable && delta > 8) {
		e.preventDefault()
	}
}

const onH5TouchEnd = () => {
	if (!isH5 || !h5PullTracking) return
	const shouldRefresh = h5PullReady.value && !isPullRefreshing.value
	resetH5PullState()
	if (shouldRefresh) {
		triggerListReload()
	}
}

const triggerListReload = async () => {
	if (isPullRefreshing.value) return

	isPullRefreshing.value = true
	prefetchToken += 1
	finished.value = false
	refreshing.value = true
	loading.value = true
	page.value = 1

	try {
		await fetchData()
		if (activePrefetchPromise) {
			await activePrefetchPromise
		}
	} finally {
		isPullRefreshing.value = false
		loading.value = false
		refreshing.value = false
		resetH5PullState()
	}
}

const onRefresh = async () => {
	if (isH5) return
	if (isPullRefreshing.value) return
	await triggerListReload()
}

/** 下拉未触发刷新就松手时复位 */
const onRefresherAbort = () => {
	if (!isPullRefreshing.value) {
		refreshing.value = false
	}
}


const onLoadMore = async () => {
	if (finished.value || loading.value || refreshing.value) return
	loading.value = true
	await fetchData()
}

/** 切换 Tab 时丢弃过期请求，只应用最后一次 loadSeq 的结果 */
let loadSeq = 0
let prefetchToken = 0
let activePrefetchPromise = null
let returnRefreshPromise = null

const persistHomeBadgeSeed = () => {
	saveApprovalHomeBadgeSeed({
		todoCount: navTodoBadge.value,
		ccUnreadCount: navCcUnreadBadge.value
	})
}

const schedulePrefetchRemaining = (seq) => {
	const token = ++prefetchToken
	activePrefetchPromise = (async () => {
		try {
			while (token === prefetchToken && seq === loadSeq && !finished.value) {
				if (loading.value) {
					await new Promise((resolve) => setTimeout(resolve, 40))
					continue
				}
				loading.value = true
				await fetchData()
			}
		} finally {
			if (token === prefetchToken) {
				activePrefetchPromise = null
			}
		}
	})()
	return activePrefetchPromise
}

const fetchData = async () => {
	const seq = ++loadSeq
	const listType = active.value
	const requestPage = page.value
	const replaceList = refreshing.value || requestPage === 1

	try {
		const systemIds = resolveSystemIds()
		if (!systemIds) {
			if (seq !== loadSeq) return
			list.value = []
			finished.value = true
			return
		}

		const params = {
			system_ids: systemIds,
			page: requestPage,
			page_size: pageSize.value
		}

		let payload
		if (listType === '1') {
			payload = await fetchMyTasks({ ...params, status: 'pending' })
		} else if (listType === '2') {
			payload = await fetchMyInstances({ ...params, status: 'all' })
		} else if (listType === '3') {
			payload = await fetchMyTasks({ ...params, status: 'done', task_type: 'approve' })
		} else {
			payload = await fetchMyTasks({ ...params, status: 'all', task_type: 'cc' })
		}

		if (seq !== loadSeq) return

		const rows = unwrapList(payload)
		const mapped = rows.map((row) => (
			listType === '2' ? mapInstanceRow(row) : mapTaskRow(row, listType)
		))
		const enriched = await enrichListRows(mapped, listType)

		if (seq !== loadSeq) return

		let addedCount = enriched.length
		if (replaceList) {
			list.value = enriched
		} else {
			const mergedResult = mergeListRows(list.value, enriched)
			list.value = mergedResult.merged
			addedCount = mergedResult.addedCount
		}

		const pageShort = mapped.length < pageSize.value
		const duplicatePage = mapped.length > 0 && addedCount === 0
		finished.value = pageShort || duplicatePage
		if (!finished.value) {
			page.value = requestPage + 1
			if (replaceList && requestPage === 1) {
				schedulePrefetchRemaining(seq)
			}
		}
	} catch (e) {
		if (seq !== loadSeq) return
		if (requestPage === 1) {
			list.value = []
		}
		uni.showToast({ title: e?.message || '加载失败', icon: 'none' })
		finished.value = true
	} finally {
		if (seq === loadSeq) {
			loading.value = false
		}
	}
}

const generateScheme = (row) => {
	const query = []
	const instId = row.instance_id || ''
	const sysId = row.systemId || ''
	const taskId = row.task_id || ''
	const isResubmit = String(row.task_type || '').toLowerCase() === 'resubmit'

	if (active.value === '1' && !isResubmit) {
		query.push('approvalType=1', 'mode=todo', `instanceId=${instId}`, `taskId=${taskId}`, `systemId=${sysId}`)
	} else if (active.value === '1' && isResubmit) {
		query.push('approvalType=2', 'mode=initiated', `instanceId=${instId}`, `systemId=${sysId}`)
	} else if (active.value === '2') {
		query.push('approvalType=2', 'mode=initiated', `instanceId=${instId}`, `systemId=${sysId}`)
	} else if (active.value === '3') {
		query.push('approvalType=3', 'mode=done', `instanceId=${instId}`, `taskId=${taskId}`, `systemId=${sysId}`)
	} else {
		query.push('approvalType=4', 'mode=cc', `instanceId=${instId}`, `taskId=${taskId}`, `systemId=${sysId}`)
	}

	if (row.columnId) query.push(`columnId=${encodeURIComponent(row.columnId)}`)
	if (row.recordId) query.push(`recordId=${encodeURIComponent(row.recordId)}`)
	if (row.tag) query.push(`approvalTag=${encodeURIComponent(row.tag)}`)
	if (row.is_read != null) query.push(`isRead=${row.is_read}`)

	uni.navigateTo({
		url: `/pages/approval/detail?${query.join('&')}`,
		fail: () => {
			uni.showToast({ title: '打开详情失败', icon: 'none' })
		}
	})
}

/** 首次 onShow 紧跟 onLoad，避免重复请求 */
let skipShowRefresh = true

/** 从详情返回等场景刷新：全页遮罩，列表与 Tab 角标同步更新后再展示 */
const reloadListOnReturn = async () => {
	if (loading.value || isPullRefreshing.value || returnRefreshing.value) return
	returnRefreshing.value = true
	prefetchToken += 1
	finished.value = false
	page.value = 1
	loading.value = true
	returnRefreshPromise = (async () => {
		try {
			await Promise.all([fetchData(), loadNavBadges()])
			if (activePrefetchPromise) {
				await activePrefetchPromise
			}
		} finally {
			loading.value = false
			returnRefreshing.value = false
			returnRefreshPromise = null
		}
	})()
	await returnRefreshPromise
}

onLoad((options) => {
	paramApprovalType.value = options.approvalType || '1'
	active.value = paramApprovalType.value
	applyInitialNavBadges(options)
	refActiveType(active.value)
	loading.value = true
	page.value = 1
	loadNavBadges()
	fetchData()
})

onShow(() => {
	if (skipShowRefresh) {
		skipShowRefresh = false
		return
	}
	reloadListOnReturn()
})

onHide(() => {
	persistHomeBadgeSeed()
	if (returnRefreshPromise) {
		returnRefreshPromise.finally(() => persistHomeBadgeSeed())
	}
})

onUnload(() => {
	persistHomeBadgeSeed()
})
</script>

<style>
page {
	height: 100%;
	overflow: hidden;
	background: #fafafa;
}

/* #ifdef H5 */
.uni-scroll-view-refresh-inner svg,
.uni-scroll-view-refresher svg {
	fill: #377fff !important;
}

.uni-scroll-view-refresh-inner circle {
	stroke: #377fff !important;
}
/* #endif */
</style>

<style scoped>
.app {
	overflow: hidden;
	height: 100%;
	min-height: 100vh;
	display: flex;
	flex-direction: column;
	background: #fafafa;
	box-sizing: border-box;
}

.app--sheet-open {
	overflow: hidden;
}

.app--sheet-open .scroll-container {
	pointer-events: none;
	touch-action: none;
}

.container {
	flex: 1;
	display: flex;
	flex-direction: column;
	min-height: 0;
	height: 100%;
	background: #fafafa;
	box-sizing: border-box;
}

.list-header {
	flex-shrink: 0;
	z-index: 10;
	background: #fafafa;
}

/* 分段 Tab：外框蓝边 + 竖线分隔，选中蓝底白字 */
.filter-tab {
	display: flex;
	flex-direction: row;
	margin: 24rpx 24rpx 0;
	border: 1px solid #377fff;
	box-sizing: border-box;
	background: #fff;
}

.filter-tab-item {
	flex: 1;
	min-width: 0;
	height: 72rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	box-sizing: border-box;
	border-right: 1px solid #377fff;
	background: #fff;
}

.filter-tab-item:last-child {
	border-right: none;
}

.filter-tab-item--active {
	background: #377fff;
}

.filter-tab-text-wrap {
	position: relative;
	display: inline-flex;
	align-items: center;
	justify-content: center;
	max-width: 100%;
	padding: 0 8rpx;
	box-sizing: border-box;
}

.filter-tab-text {
	font-size: 26rpx;
	color: #377fff;
	line-height: 1.4;
	text-align: center;
	white-space: nowrap;
}

.filter-tab-item--active .filter-tab-text {
	color: #fff;
}

.filter-tab-badge {
	position: absolute;
	top: -16rpx;
	right: -18rpx;
	min-width: 28rpx;
	height: 28rpx;
	padding: 0 6rpx;
	background: #ee0a24;
	border-radius: 28rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	box-sizing: border-box;
	z-index: 1;
}

.filter-tab-badge-text {
	font-size: 18rpx;
	color: #fff;
	line-height: 1;
	white-space: nowrap;
}

/* 筛选 + 搜索 */
.filter-bar {
	display: flex;
	flex-direction: row;
	align-items: center;
	background: #fff;
	padding: 20rpx 24rpx;
	border-bottom: 1px solid #eee;
	box-sizing: border-box;
}

.dropdown-menu {
	flex: 0 0 28%;
	max-width: 240rpx;
}

.search-box {
	flex: 1;
	display: flex;
	flex-direction: row;
	align-items: center;
	height: 64rpx;
	margin-left: 24rpx;
	padding: 0 24rpx;
	background: #f5f5f5;
	border-radius: 32rpx;
	box-sizing: border-box;
}

.search-icon {
	font-size: 28rpx;
	color: #969799;
	margin-right: 12rpx;
	flex-shrink: 0;
	line-height: 1;
}

.search-input {
	flex: 1;
	height: 64rpx;
	font-size: 28rpx;
	color: #323233;
	background: transparent;
}

.list-body {
	flex: 1;
	position: relative;
	display: flex;
	flex-direction: column;
	min-height: 0;
	height: 0;
	overflow: hidden;
}

.app--return-refreshing .container {
	pointer-events: none;
}

.list-return-mask {
	position: fixed;
	inset: 0;
	z-index: 120;
	display: flex;
	align-items: center;
	justify-content: center;
	background: rgba(255, 255, 255, 0.72);
}

.list-return-mask__panel {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16rpx;
}

.list-return-mask__text {
	font-size: 26rpx;
	color: #969799;
}

.empty-loading {
	width: 200rpx;
	height: 200rpx;
	margin-bottom: 24rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.empty-loading__spinner {
	width: 64rpx;
	height: 64rpx;
	border: 5rpx solid #eef3ff;
	border-top-color: #377fff;
	border-radius: 50%;
	animation: list-loading-spin 0.75s linear infinite;
}

@keyframes list-loading-spin {
	to {
		transform: rotate(360deg);
	}
}

/* 列表 */
.scroll-container {
	flex: 1;
	height: 0;
	background: #fff;
}

.list-refresher {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 100%;
	height: 80rpx;
	box-sizing: border-box;
}

.list-refresher--h5 {
	height: auto;
	min-height: 0;
	transition: height 0.2s ease;
}

.list-refresher__spinner {
	width: 40rpx;
	height: 40rpx;
	border: 4rpx solid #eef3ff;
	border-top-color: #377fff;
	border-radius: 50%;
	box-sizing: border-box;
}

.list-refresher__spinner--spin {
	animation: list-loading-spin 0.75s linear infinite;
}

.list-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 28rpx 24rpx;
	background: #fff;
	border-bottom: 1px solid #eee;
	box-sizing: border-box;
}

.list-item-main {
	flex: 1;
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	min-width: 0;
}

.item-img {
	width: 40rpx;
	height: 40rpx;
	flex-shrink: 0;
	margin-right: 20rpx;
	margin-top: 4rpx;
}

.list-item-body {
	flex: 1;
	min-width: 0;
}

.item-title-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 8rpx;
}

.item-title {
	flex: 1;
	min-width: 0;
	font-size: 30rpx;
	font-weight: bold;
	color: #323233;
	line-height: 1.4;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.item-title-badges {
	display: flex;
	flex-direction: row;
	align-items: center;
	flex-shrink: 0;
	margin-left: 12rpx;
	gap: 8rpx;
}

.item-meta-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	flex-wrap: wrap;
	margin-bottom: 8rpx;
	gap: 12rpx;
}

.item-node-name {
	font-size: 24rpx;
	color: #969799;
	line-height: 1.4;
}

.item-version-tag {
	font-size: 22rpx;
	color: #377fff;
	border: 1px solid #377fff;
	padding: 2rpx 10rpx;
	border-radius: 6rpx;
	line-height: 1.4;
}

.item-sign-mode-tag {
	font-size: 22rpx;
	color: #e6a23c;
	border: 1px solid #e6a23c;
	padding: 2rpx 10rpx;
	border-radius: 6rpx;
	line-height: 1.4;
}

.status-badge {
	padding: 4rpx 12rpx;
	border-radius: 8rpx;
	border-width: 1px;
	border-style: solid;
	box-sizing: border-box;
}

.status-badge-text {
	font-size: 22rpx;
	line-height: 1.4;
}

.item-badge {
	flex-shrink: 0;
	padding: 4rpx 10rpx;
	border-radius: 6rpx;
}

.item-badge--gray {
	background: #9e9e9e;
}

.item-badge--green {
	background: #4caf50;
}

.item-badge-text {
	font-size: 24rpx;
	color: #fff;
	line-height: 1.4;
}

.desc {
	display: flex;
	flex-direction: column;
}

.desc-line {
	display: block;
	font-size: 26rpx;
	color: #666;
	line-height: 1.6;
	margin: 0;
}

.desc-line--hint {
	color: #e6a23c;
}

.list-arrow {
	flex-shrink: 0;
	font-size: 32rpx;
	color: #969799;
	margin-left: 16rpx;
	line-height: 1;
	font-weight: 300;
}

.empty-wrap {
	display: flex;
	flex-direction: column;
	align-items: center;
	padding: 80rpx 0;
	background: #fff;
}

.empty-img {
	width: 200rpx;
	height: 200rpx;
	margin-bottom: 24rpx;
}

.empty-text {
	font-size: 28rpx;
	color: #969799;
}

.loading-tip {
	text-align: center;
	padding: 24rpx;
	font-size: 24rpx;
	color: #969799;
	background: #fff;
}

.loading-tip--more {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
	gap: 12rpx;
}

.loading-tip__spinner {
	width: 28rpx;
	height: 28rpx;
	border: 3rpx solid #eef3ff;
	border-top-color: #377fff;
	border-radius: 50%;
	animation: list-loading-spin 0.75s linear infinite;
	flex-shrink: 0;
}
</style>
