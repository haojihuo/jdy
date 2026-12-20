<template>
	<view class="sr-page" :style="pageStyle">
		<view class="sr-head">
			<view class="sr-box">
				<text class="sr-box__icon">⌕</text>
				<input
					v-model="keyword"
					class="sr-box__input"
					type="text"
					focus
					confirm-type="search"
					:maxlength="40"
					placeholder="输入系统、栏目、审批或人名"
				/>
				<text v-if="keyword" class="sr-box__clear" @click="keyword = ''">清除</text>
			</view>
		</view>

		<scroll-view scroll-y class="sr-scroll">
			<view v-if="!typed" class="sr-empty">
				<text class="sr-empty__text">可以搜你能用的系统和栏目，也可以搜你的待办和你发起的审批</text>
			</view>
			<template v-else>
				<view v-for="group in groups" :key="group.key" class="sr-group">
					<text class="sr-group__title">{{ group.title }}</text>
					<view
						v-for="item in group.items"
						:key="item.key"
						class="sr-item"
						hover-class="sr-item--hover"
						@click="item.open()"
					>
						<view class="sr-item__body">
							<text class="sr-item__name">{{ item.name }}</text>
							<text v-if="item.desc" class="sr-item__desc">{{ item.desc }}</text>
						</view>
						<text class="sr-item__arrow">{{ '>' }}</text>
					</view>
				</view>
				<view v-if="loading" class="sr-empty"><text class="sr-empty__text">还在找…</text></view>
				<view v-else-if="!groups.length" class="sr-empty">
					<text class="sr-empty__text">没有找到「{{ typed }}」，换个词试试</text>
				</view>
				<text v-if="partial" class="sr-tip">有一部分内容没有加载出来，结果可能不全</text>
				<text class="sr-tip">要找某一条数据，请先进入对应的栏目，再在列表里搜</text>
			</template>
		</scroll-view>
	</view>
</template>

<script setup>
/**
 * 首页、工作台的搜索：系统、栏目、我的待办、我发起的。有 AI 权限的再加报告。
 * 打开时把能搜的清单取一遍，之后边打字边在本地找，不用每个字都问服务器。
 */
import { computed, ref } from 'vue'
import { onLoad, onUnload } from '@dcloudio/uni-app'
import { useSystemStore } from '@/store/system.js'
import { ensureAiAccess } from '@/store/ai-access.js'
import { refreshAccessibleSystems } from '@/utils/app/session-gate.js'
import { fetchVisibleSystemColumnTree } from '@/api/system-column.js'
import { mapSystemColumnTreeToUi } from '@/utils/app/system-column.js'
import { flattenColumns, pickMatches } from '@/utils/app/search-match.js'
import { openColumn } from '@/utils/app/open-column.js'
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'
import { fetchMyInstances, fetchMyTasks } from '@/api/approval.js'
import { fetchInsightReports } from '@/api/insight.js'
import {
	buildApprovalSystemNameMap,
	enrichApprovalListItems,
	loadApprovalColumnNameMap,
	rememberApprovalColumnNames,
	loadPlatformUserNameMap
} from '@/utils/approval/list-display.js'

/** 同时最多取几个系统的栏目，别一下子压垮服务器 */
const PARALLEL = 4

const systemStore = useSystemStore()
const keyword = ref('')
const columns = ref([])
const todos = ref([])
const initiated = ref([])
const reports = ref([])
const pending = ref(0)
const partial = ref(false)
let alive = true

const pageStyle = computed(() => ({ height: `${uni.getSystemInfoSync().windowHeight || 667}px` }))
const typed = computed(() => keyword.value.trim())
const loading = computed(() => pending.value > 0)
const systems = computed(() => systemStore.accessibleSystems || [])

const go = (path, params) => uni.navigateTo({ url: buildUniappPageUrl(path, params) })

function approvalItem(row, kind) {
	const todo = kind === 'todo' && String(row.task_type || '').toLowerCase() !== 'resubmit'
	return {
		key: `${kind}-${row.task_id || row.instance_id}`,
		name: row.project_name || `审批 #${row.instance_id}`,
		desc: [row.applicant && `${row.applicant} 提交`, row._system_name, row.start_time].filter(Boolean).join(' · '),
		open: () =>
			go('/pages/approval/detail', {
				approvalType: todo ? 1 : 2,
				mode: todo ? 'todo' : 'initiated',
				instanceId: row.instance_id,
				taskId: todo ? row.task_id : '',
				systemId: row.systemId
			})
	}
}

const groups = computed(() => {
	const kw = typed.value
	if (!kw) return []
	const approvalFields = (r) => [r.project_name, r.applicant, r._system_name, r.instance_id]
	return [
		{
			key: 'system',
			title: '系统',
			items: pickMatches(systems.value, kw, (s) => [s.name, s.code]).map((s) => ({
				key: `s-${s.id}`,
				name: s.name,
				desc: '',
				open: () => go('/pages/column/list', { systemId: s.id, systemName: s.name || '' })
			}))
		},
		{
			key: 'column',
			title: '栏目',
			items: pickMatches(columns.value, kw, (c) => [c.name, c.path]).map((c) => ({
				key: `c-${c.systemId}-${c.id}`,
				name: c.name,
				desc: c.path,
				open: () => openColumn(c, c.systemId)
			}))
		},
		{ key: 'todo', title: '等我处理的审批', items: pickMatches(todos.value, kw, approvalFields).map((r) => approvalItem(r, 'todo')) },
		{ key: 'mine', title: '我发起的审批', items: pickMatches(initiated.value, kw, approvalFields).map((r) => approvalItem(r, 'mine')) },
		{
			key: 'report',
			title: '报告',
			items: pickMatches(reports.value, kw, (r) => [r.title || r.prompt]).map((r) => ({
				key: `r-${r.id}`,
				name: r.title || r.prompt || '分析报告',
				desc: '',
				open: () => go('/pages/ai/report-detail', { id: r.id })
			}))
		}
	].filter((g) => g.items.length)
})

async function run(job) {
	pending.value += 1
	try {
		await job()
	} catch {
		partial.value = true
	} finally {
		pending.value -= 1
	}
}

async function loadColumns() {
	if (!systems.value.length) await refreshAccessibleSystems()
	const queue = [...systems.value]
	const worker = async () => {
		while (queue.length && alive) {
			const system = queue.shift()
			try {
				const tree = mapSystemColumnTreeToUi(await fetchVisibleSystemColumnTree(system.id))
				columns.value = columns.value.concat(flattenColumns(tree, system))
			} catch {
				partial.value = true
			}
		}
	}
	await Promise.all(Array.from({ length: PARALLEL }, worker))
}

function listOf(payload) {
	if (Array.isArray(payload)) return payload
	return payload?.items || payload?.list || payload?.data || []
}

async function approvalRows(payload) {
	rememberApprovalColumnNames(listOf(payload))
	const rows = listOf(payload).map((r) => ({
		systemId: r.system_id || '',
		columnId: r.column_id || '',
		instance_id: r.instance_id || r.id || '',
		task_id: r.task_id || r.id || '',
		task_type: r.task_type || '',
		_initiator_id: r.initiator_id ?? '',
		_raw_time: r.started_at || r.created_at || r.updated_at || ''
	}))
	if (!rows.length) return rows
	const [columnNameMap, userNameMap] = await Promise.all([
		loadApprovalColumnNameMap(rows),
		loadPlatformUserNameMap().catch(() => ({}))
	])
	return enrichApprovalListItems(rows, {
		columnNameMap,
		userNameMap,
		systemNameMap: buildApprovalSystemNameMap(systems.value)
	})
}

async function loadApprovals() {
	if (!systems.value.length) await refreshAccessibleSystems()
	const systemIds = systems.value.map((s) => s.id).filter(Boolean).join(',')
	if (!systemIds) return
	await Promise.all([
		run(async () => {
			todos.value = await approvalRows(await fetchMyTasks({ system_ids: systemIds, status: 'pending', page: 1, page_size: 100 }))
		}),
		run(async () => {
			initiated.value = await approvalRows(await fetchMyInstances({ system_ids: systemIds, status: 'all', page: 1, page_size: 100 }))
		})
	])
}

onLoad((options) => {
	if (options?.keyword) keyword.value = String(options.keyword)
	run(loadColumns)
	run(loadApprovals)
	run(async () => {
		if (await ensureAiAccess()) reports.value = listOf(await fetchInsightReports())
	})
})

onUnload(() => {
	alive = false
})
</script>

<style scoped>
.sr-page {
	display: flex;
	flex-direction: column;
	background: #f5f7fb;
}
.sr-head {
	flex-shrink: 0;
	padding: 20rpx 24rpx;
	background: #fff;
}
.sr-box {
	display: flex;
	align-items: center;
	height: 80rpx;
	padding: 0 24rpx;
	border-radius: 40rpx;
	background: #f3f5f9;
}
.sr-box__icon {
	margin-right: 12rpx;
	font-size: 32rpx;
	color: #94a3b8;
}
.sr-box__input {
	flex: 1;
	min-width: 0;
	height: 80rpx;
	font-size: 28rpx;
	color: #111827;
}
.sr-box__clear {
	padding: 16rpx 0 16rpx 20rpx;
	font-size: 26rpx;
	color: #377fff;
}
.sr-scroll {
	flex: 1;
	min-height: 0;
	height: 0;
}
.sr-group {
	margin: 24rpx 24rpx 0;
}
.sr-group__title {
	display: block;
	padding: 0 8rpx 12rpx;
	font-size: 26rpx;
	color: #64748b;
}
.sr-item {
	display: flex;
	align-items: center;
	margin-bottom: 12rpx;
	padding: 24rpx 28rpx;
	border-radius: 16rpx;
	background: #fff;
}
.sr-item--hover {
	background: #f8fafc;
}
.sr-item__body {
	flex: 1;
	min-width: 0;
}
.sr-item__name {
	display: block;
	font-size: 30rpx;
	color: #111827;
	font-weight: 500;
}
.sr-item__desc {
	display: block;
	margin-top: 6rpx;
	font-size: 24rpx;
	color: #94a3b8;
}
.sr-item__arrow {
	margin-left: 16rpx;
	font-size: 26rpx;
	color: #cbd5e1;
}
.sr-empty {
	padding: 100rpx 60rpx 40rpx;
	text-align: center;
}
.sr-empty__text {
	font-size: 28rpx;
	color: #94a3b8;
	line-height: 1.7;
}
.sr-tip {
	display: block;
	padding: 16rpx 40rpx;
	font-size: 24rpx;
	color: #94a3b8;
	text-align: center;
}
</style>
