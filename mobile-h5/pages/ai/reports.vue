<template>
	<view class="rpt" :class="{ 'rpt--large': largeFontMode }">
		<ai-gate name="看报告" />
		<app-nav-bar title="报告管理" :subtitle="loaded ? `${reports.length} 份报告` : '载入中…'" background="#f4f6fb" :fallback-url="'/pages/home/index'">
			<template #right>
				<view v-if="aiAccess.canInsightReport" class="nav-btn" @click="goInsight">
					<text class="nav-btn-text">+ 新建</text>
				</view>
			</template>
		</app-nav-bar>

		<view class="summary">
			<view class="summary-item">
				<text class="summary-num">{{ reports.length }}</text>
				<text class="summary-label">全部</text>
			</view>
			<view class="summary-item">
				<text class="summary-num">{{ doneCount }}</text>
				<text class="summary-label">已生成</text>
			</view>
			<view class="summary-item">
				<text class="summary-num summary-num--run">{{ runningCount }}</text>
				<text class="summary-label">撰写中</text>
			</view>
			<view class="summary-item">
				<text class="summary-num">{{ systemCount }}</text>
				<text class="summary-label">涉及系统</text>
			</view>
		</view>

		<view class="filters">
			<view v-for="f in FILTERS" :key="f.key" class="filter" :class="{ 'filter--on': filter === f.key }" @click="filter = f.key">
				<text class="filter-text">{{ f.label }}</text>
			</view>
			<view class="search">
				<app-icon class="search-icon" name="search" :size="24" color="#94a3b8" />
				<input v-model="keyword" class="search-input" type="text" placeholder="搜索报告" />
			</view>
		</view>

		<scroll-view scroll-y class="rpt-scroll" refresher-enabled :refresher-triggered="refreshing" @refresherrefresh="onRefresh">
			<view class="list">
				<view v-for="r in filtered" :key="r.id" class="card" @click="open(r)" @longpress="aiAccess.canInsightReport && confirmDelete(r)">
					<view class="card-cover" :class="`card-cover--${coverTone(r)}`">
						<app-icon class="card-cover-icon" :name="isRunning(r) ? 'hourglass' : r.status === 'failed' ? 'alert-circle' : 'file-text'" :size="52" :color="coverIconColor(r)" />
						<view class="card-cover-lines">
							<view class="card-cover-line" style="width: 70%" />
							<view class="card-cover-line" style="width: 90%" />
							<view class="card-cover-line" style="width: 55%" />
						</view>
					</view>
					<view class="card-body">
						<text class="card-title">{{ r.title }}</text>
						<text class="card-meta">{{ systemName(r.system_app_id) }}{{ r.duration_ms ? ` · 用时 ${Math.round(r.duration_ms / 1000)}s` : '' }}{{ r.has_docx ? ' · Word' : '' }}</text>
						<text class="card-summary">{{ r.summary || r.error || r.prompt }}</text>
						<view class="card-foot">
							<view class="card-status" :class="`card-status--${isRunning(r) ? 'running' : r.status}`">
								<text class="card-status-text">{{ STATUS_LABEL[r.status] || r.status }}</text>
							</view>
							<text class="card-time">{{ formatRelativeTime(r.finished_at || r.created_at) }}</text>
						</view>
					</view>
				</view>
				<view v-if="loaded && !filtered.length" class="empty">
					<text class="empty-text">{{ error || (reports.length ? '没有符合条件的报告' : '暂无报告，去 AI 问数后一键生成') }}</text>
					<view class="empty-btn" @click="goInsight"><text class="empty-btn-text">去 AI 问数</text></view>
				</view>
				<view class="list-bottom" />
			</view>
		</scroll-view>
	</view>
</template>

<script setup>
import { ref, computed, onUnmounted } from 'vue'
import { onShow, onHide } from '@dcloudio/uni-app'
import AiGate from '@/components/ai-gate/ai-gate.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { useAiAccessStore } from '@/store/ai-access.js'
import { fetchInsightReports, fetchInsightSystems, deleteInsightReport } from '@/api/insight.js'
import { formatRelativeTime } from '@/utils/ai/studio.js'

const uiStore = useUiModeStore()
const aiAccess = useAiAccessStore()
const largeFontMode = computed(() => uiStore.largeFontMode)

const FILTERS = [
	{ key: 'all', label: '全部' },
	{ key: 'done', label: '已生成' },
	{ key: 'running', label: '撰写中' },
	{ key: 'failed', label: '失败' }
]
const STATUS_LABEL = { queued: '排队中', running: 'AI 撰写中', done: '已生成', failed: '生成失败' }

const reports = ref([])
const systems = ref([])
const loaded = ref(false)
const refreshing = ref(false)
const error = ref('')
const filter = ref('all')
const keyword = ref('')
let pollTimer = null

const isRunning = (r) => r.status === 'queued' || r.status === 'running'
const doneCount = computed(() => reports.value.filter((r) => r.status === 'done').length)
const runningCount = computed(() => reports.value.filter(isRunning).length)
const systemCount = computed(() => new Set(reports.value.map((r) => r.system_app_id)).size)

const systemName = (id) => {
	const s = systems.value.find((x) => x.system_app_id === id)
	return s ? s.name : `系统 #${id}`
}

const filtered = computed(() => {
	const kw = keyword.value.trim().toLowerCase()
	return reports.value.filter((r) => {
		if (filter.value === 'running' && !isRunning(r)) return false
		if ((filter.value === 'done' || filter.value === 'failed') && r.status !== filter.value) return false
		if (kw && !String(r.title).toLowerCase().includes(kw) && !systemName(r.system_app_id).toLowerCase().includes(kw) && !String(r.summary || '').toLowerCase().includes(kw)) return false
		return true
	})
})

const coverTone = (r) => {
	if (isRunning(r)) return 'amber'
	if (r.status === 'failed') return 'red'
	return ['blue', 'purple', 'green'][Number(r.id) % 3]
}
const coverIconColor = (r) => ({ blue: '#1d4ed8', purple: '#5b21b6', green: '#15803d', amber: '#b45309', red: '#b91c1c' })[coverTone(r)]

async function load(silent = false) {
	try {
		const [list, sys] = await Promise.all([fetchInsightReports(), systems.value.length ? Promise.resolve(systems.value) : fetchInsightSystems().catch(() => [])])
		reports.value = Array.isArray(list) ? list : []
		systems.value = Array.isArray(sys) ? sys : []
		error.value = ''
	} catch (e) {
		if (!silent) error.value = (e && e.message) || '载入报告失败'
	} finally {
		loaded.value = true
	}
	schedulePoll()
}

/** 有报告在生成时每 5 秒刷新一次 */
function schedulePoll() {
	if (pollTimer) clearTimeout(pollTimer)
	pollTimer = null
	if (!reports.value.some(isRunning)) return
	pollTimer = setTimeout(() => load(true), 5000)
}

async function onRefresh() {
	refreshing.value = true
	await load()
	refreshing.value = false
}

const open = (r) => uni.navigateTo({ url: `/pages/ai/report-detail?id=${r.id}` })
const goInsight = () => uni.navigateTo({ url: '/pages/ai/insight' })

const confirmDelete = (r) => {
	uni.showModal({
		title: '删除报告',
		content: `确定删除《${r.title}》？删除后不可恢复。`,
		confirmColor: '#dc2626',
		success: async (res) => {
			if (!res.confirm) return
			try {
				await deleteInsightReport(r.id)
				reports.value = reports.value.filter((x) => x.id !== r.id)
				uni.showToast({ title: '已删除', icon: 'none' })
			} catch (e) {
				uni.showToast({ title: (e && e.message) || '删除失败', icon: 'none' })
			}
		}
	})
}

onShow(() => {
	load(loaded.value)
})

onHide(() => {
	if (pollTimer) clearTimeout(pollTimer)
	pollTimer = null
})

onUnmounted(() => {
	if (pollTimer) clearTimeout(pollTimer)
})
</script>

<style scoped>
.rpt {
	height: 100vh;
	background: #f4f6fb;
	display: flex;
	flex-direction: column;
}

.nav-btn {
	padding: 6rpx 18rpx;
	border-radius: 999rpx;
	background: #7c4dff;
}

.nav-btn-text {
	font-size: 22rpx;
	color: #fff;
	font-weight: 700;
}

.summary {
	margin: 10rpx 28rpx 0;
	border-radius: 28rpx;
	background: linear-gradient(135deg, #5b3df5, #7c4dff 60%, #a78bfa);
	padding: 26rpx 20rpx;
	display: flex;
	flex-direction: row;
	box-shadow: 0 14rpx 32rpx rgba(92, 61, 245, 0.3);
}

.summary-item {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.summary-num {
	font-size: 40rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1;
}

.summary-num--run { color: #fde68a; }

.summary-label {
	margin-top: 8rpx;
	font-size: 20rpx;
	color: rgba(255, 255, 255, 0.8);
}

.filters {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
	padding: 20rpx 28rpx 10rpx;
}

.filter {
	padding: 10rpx 18rpx;
	border-radius: 999rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
}

.filter--on {
	background: #ede9fe;
	border-color: #7c4dff;
}

.filter-text {
	font-size: 22rpx;
	color: #334155;
}

.filter--on .filter-text {
	color: #5b21b6;
	font-weight: 700;
}

.search {
	flex: 1;
	min-width: 160rpx;
	height: 60rpx;
	border-radius: 999rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 0 18rpx;
	box-sizing: border-box;
}

.search-icon {
	margin-right: 8rpx;
}

.search-input {
	flex: 1;
	font-size: 22rpx;
	color: #0f172a;
	height: 60rpx;
}

.rpt-scroll {
	flex: 1;
	min-height: 0;
}

.list {
	padding: 6rpx 28rpx 0;
}

.card {
	display: flex;
	flex-direction: row;
	background: #fff;
	border-radius: 24rpx;
	padding: 20rpx;
	margin-bottom: 16rpx;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.04);
}

.card-cover {
	width: 150rpx;
	height: 190rpx;
	border-radius: 16rpx;
	flex-shrink: 0;
	margin-right: 20rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 16rpx;
	box-sizing: border-box;
}

.card-cover--blue { background: linear-gradient(160deg, #dbeafe, #bfdbfe); }
.card-cover--purple { background: linear-gradient(160deg, #ede9fe, #ddd6fe); }
.card-cover--green { background: linear-gradient(160deg, #dcfce7, #bbf7d0); }
.card-cover--amber { background: linear-gradient(160deg, #fef3c7, #fde68a); }
.card-cover--red { background: linear-gradient(160deg, #fee2e2, #fecaca); }

.card-cover-icon {
	margin-bottom: 14rpx;
}

.card-cover-lines {
	width: 100%;
	display: flex;
	flex-direction: column;
	gap: 8rpx;
}

.card-cover-line {
	height: 6rpx;
	border-radius: 3rpx;
	background: rgba(15, 23, 42, 0.15);
}

.card-body {
	flex: 1;
	min-width: 0;
	display: flex;
	flex-direction: column;
}

.card-title {
	font-size: 27rpx;
	font-weight: 700;
	color: #0f172a;
	line-height: 1.4;
	display: -webkit-box;
	-webkit-box-orient: vertical;
	-webkit-line-clamp: 2;
	overflow: hidden;
}

.card-meta {
	margin-top: 6rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

.card-summary {
	margin-top: 8rpx;
	font-size: 22rpx;
	color: #64748b;
	line-height: 1.5;
	display: -webkit-box;
	-webkit-box-orient: vertical;
	-webkit-line-clamp: 2;
	overflow: hidden;
}

.card-foot {
	margin-top: auto;
	padding-top: 10rpx;
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
}

.card-status {
	padding: 4rpx 14rpx;
	border-radius: 999rpx;
	background: #dcfce7;
}

.card-status--running { background: #fef3c7; }
.card-status--failed { background: #fee2e2; }

.card-status-text {
	font-size: 19rpx;
	color: #15803d;
	font-weight: 600;
}

.card-status--running .card-status-text { color: #b45309; }
.card-status--failed .card-status-text { color: #b91c1c; }

.card-time {
	font-size: 20rpx;
	color: #94a3b8;
}

.empty {
	padding: 100rpx 0;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.empty-text {
	font-size: 24rpx;
	color: #94a3b8;
}

.empty-btn {
	margin-top: 20rpx;
	padding: 14rpx 36rpx;
	border-radius: 999rpx;
	background: #7c4dff;
}

.empty-btn-text {
	font-size: 24rpx;
	color: #fff;
	font-weight: 700;
}

.list-bottom {
	height: calc(30rpx + env(safe-area-inset-bottom));
}

.rpt--large .card-title { font-size: 31rpx; }
.rpt--large .card-summary { font-size: 25rpx; }
.rpt--large .card-meta,
.rpt--large .card-time { font-size: 23rpx; }
</style>
