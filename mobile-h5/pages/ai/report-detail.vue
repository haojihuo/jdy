<template>
	<view class="rd" :class="{ 'rd--large': largeFontMode }">
		<ai-gate name="看报告" />
		<app-nav-bar title="报告预览" :subtitle="report ? STATUS_LABEL[report.status] || '' : ''" background="#f4f6fb" :fallback-url="'/pages/ai/reports'">
			<template #right>
				<view v-if="report && report.status === 'done'" class="nav-btn" @click="copySummary">
					<text class="nav-btn-text">复制摘要</text>
				</view>
			</template>
		</app-nav-bar>

		<scroll-view v-if="report" scroll-y class="rd-scroll" refresher-enabled :refresher-triggered="refreshing" @refresherrefresh="onRefresh">
			<view class="paper">
				<view class="paper-band" />
				<text class="paper-kicker">{{ systemLabel }} · AI 自动生成</text>
				<text class="paper-title">{{ (structure && structure.title) || report.title }}</text>
				<view class="paper-meta">
					<text class="paper-meta-item">生成：{{ formatDate(report.finished_at || report.created_at) }}</text>
					<text v-if="report.duration_ms" class="paper-meta-item">用时 {{ Math.round(report.duration_ms / 1000) }}s</text>
					<text v-if="structure && structure.meta && structure.meta.scope" class="paper-meta-item">{{ structure.meta.scope }}</text>
				</view>

				<!-- 生成中 -->
				<view v-if="isRunning" class="running">
					<view class="running-bar"><view class="running-fill running-fill--indeterminate" /></view>
					<text class="running-text">{{ report.status === 'queued' ? '已排队，马上开始撰写…' : 'AI 正在取数、核对数字并撰写，通常需要 1~3 分钟' }}</text>
					<view v-if="report.steps && report.steps.length" class="running-steps">
						<view v-for="(st, i) in report.steps.slice(-4)" :key="i" class="running-step">
							<app-icon :name="st.status === 'done' ? 'check' : st.status === 'failed' ? 'x' : 'loader'" :size="20" :color="st.status === 'done' ? '#16a34a' : st.status === 'failed' ? '#dc2626' : '#b45309'" :stroke-width="3" />
							<text class="running-step-text">{{ st.title }}</text>
						</view>
					</view>
				</view>

				<!-- 失败 -->
				<view v-if="report.status === 'failed'" class="failed">
					<app-icon name="alert-circle" :size="28" color="#b91c1c" />
					<text class="failed-text">{{ report.error || '报告生成失败，可以重新生成' }}</text>
				</view>

				<!-- 提纲 / 需求 -->
				<view class="sec sec--prompt">
					<text class="sec-heading">报告需求</text>
					<text class="sec-body">{{ report.prompt }}</text>
				</view>

				<template v-if="structure">
					<view v-if="structure.summary" class="sec">
						<text class="sec-heading">摘要</text>
						<text class="sec-body">{{ structure.summary }}</text>
					</view>

					<view v-for="(s, i) in structure.sections || []" :key="i" class="sec">
						<text class="sec-heading">{{ s.heading }}</text>
						<view class="sec-md">
							<ai-answer :markdown="s.body || ''" :large="largeFontMode" />
						</view>
						<view v-if="s.table && s.table.columns" class="tbl-wrap">
							<scroll-view scroll-x class="tbl-scroll">
								<view class="tbl">
									<view class="tbl-row tbl-row--head">
										<text v-for="(c, ci) in s.table.columns" :key="ci" class="tbl-cell tbl-cell--head" :class="{ 'tbl-cell--first': ci === 0 }">{{ c }}</text>
									</view>
									<view v-for="(row, ri) in s.table.rows || []" :key="ri" class="tbl-row">
										<text v-for="(cell, ci) in row" :key="ci" class="tbl-cell" :class="{ 'tbl-cell--first': ci === 0 }">{{ cell }}</text>
									</view>
								</view>
							</scroll-view>
						</view>
					</view>

					<view v-if="structure.conclusions && structure.conclusions.length" class="sec sec--concl">
						<text class="sec-heading">结论</text>
						<view v-for="(c, i) in structure.conclusions" :key="i" class="concl">
							<view class="concl-dot" />
							<text class="concl-text">{{ c }}</text>
						</view>
					</view>

					<view v-if="structure.suggestions && structure.suggestions.length" class="sec sec--sugg">
						<text class="sec-heading">建议</text>
						<view v-for="(c, i) in structure.suggestions" :key="i" class="concl">
							<text class="concl-num">{{ i + 1 }}</text>
							<text class="concl-text">{{ c }}</text>
						</view>
					</view>

					<view v-if="structure.caveats && structure.caveats.length" class="sec">
						<text class="sec-heading sec-heading--muted">口径与说明</text>
						<view v-for="(c, i) in structure.caveats" :key="i" class="caveat">
							<text class="caveat-text">{{ c }}</text>
						</view>
					</view>
				</template>

				<view class="paper-foot">
					<text class="paper-foot-text">本报告由津点云 AI 基于「{{ systemLabel }}」业务数据自动生成，所有数字均经工具取数核对。</text>
					<text v-if="structure && structure.meta && structure.meta.generated_at" class="paper-foot-text">生成时间 {{ structure.meta.generated_at }}</text>
				</view>
			</view>
			<view class="rd-bottom" />
		</scroll-view>

		<view v-else-if="loadError" class="missing">
			<text class="missing-text">{{ loadError }}</text>
		</view>
		<view v-else class="missing">
			<text class="missing-text">载入中…</text>
		</view>

		<view v-if="report" class="actions">
			<view class="act act--ghost" :class="{ 'act--disabled': report.status !== 'done' || exporting }" @click="exportDocx">
				<text class="act-ghost-text">{{ exporting ? '准备中…' : '导出 Word' }}</text>
			</view>
			<view v-if="aiAccess.canInsightReport" class="act act--ghost" :class="{ 'act--disabled': isRunning }" @click="regenerate">
				<text class="act-ghost-text">重新生成</text>
			</view>
			<view class="act act--primary" @click="askMore">
				<text class="act-primary-text">继续问数</text>
			</view>
		</view>
	</view>
</template>

<script setup>
import { ref, computed, onUnmounted } from 'vue'
// #ifdef H5
import { triggerH5Download, showInAppDownloadHint } from '@/utils/ui/h5-download.js'
// #endif
import { onLoad } from '@dcloudio/uni-app'
import AiGate from '@/components/ai-gate/ai-gate.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { useAiAccessStore } from '@/store/ai-access.js'
import { useUserStore } from '@/store/user.js'
import { fetchInsightReport, fetchInsightSystems, regenerateInsightReport, downloadInsightReportDocx } from '@/api/insight.js'
import { isQuotaError, showQuotaModal } from '@/api/ai.js'

const uiStore = useUiModeStore()
const aiAccess = useAiAccessStore()
const userStore = useUserStore()
const largeFontMode = computed(() => uiStore.largeFontMode)

const STATUS_LABEL = { queued: '排队中', running: 'AI 撰写中', done: '已生成', failed: '生成失败' }

const reportId = ref(0)
const report = ref(null)
const systems = ref([])
const loadError = ref('')
const refreshing = ref(false)
const exporting = ref(false)
let pollTimer = null

const structure = computed(() => (report.value && report.value.structure && typeof report.value.structure === 'object' ? report.value.structure : null))
const isRunning = computed(() => !!report.value && (report.value.status === 'queued' || report.value.status === 'running'))
const systemLabel = computed(() => {
	const r = report.value
	if (!r) return ''
	if (structure.value && structure.value.meta && structure.value.meta.system) return structure.value.meta.system
	const s = systems.value.find((x) => x.system_app_id === r.system_app_id)
	return s ? s.name : `系统 #${r.system_app_id}`
})

const toast = (title) => uni.showToast({ title, icon: 'none', duration: 2200 })

const formatDate = (iso) => {
	if (!iso) return '—'
	const d = new Date(String(iso).replace(' ', 'T'))
	if (Number.isNaN(d.getTime())) return String(iso)
	const pad = (n) => String(n).padStart(2, '0')
	return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
}

async function load() {
	try {
		report.value = await fetchInsightReport(reportId.value)
		loadError.value = ''
	} catch (e) {
		if (!report.value) loadError.value = (e && e.statusCode === 404 ? '报告不存在或已删除' : (e && e.message) || '载入失败')
	}
	schedulePoll()
}

function schedulePoll() {
	if (pollTimer) clearTimeout(pollTimer)
	pollTimer = null
	if (!isRunning.value) return
	pollTimer = setTimeout(load, 3000)
}

async function onRefresh() {
	refreshing.value = true
	await load()
	refreshing.value = false
}

const copySummary = () => {
	const text = (structure.value && structure.value.summary) || (report.value && report.value.summary) || ''
	if (!text) return
	uni.setClipboardData({ data: text, success: () => toast('已复制摘要') })
}

async function exportDocx() {
	if (!report.value || report.value.status !== 'done' || exporting.value) return
	exporting.value = true
	uni.showLoading({ title: '正在生成 Word…', mask: true })
	try {
		const downloader = (userStore.userInfo && (userStore.userInfo.name || userStore.userInfo.nickname || userStore.userInfo.username)) || ''
		const { tempFilePath, filename } = await downloadInsightReportDocx(report.value, downloader)
		uni.hideLoading()
		// #ifdef H5
		// 手机浏览器：没有 openDocument，直接下载 .docx（系统会用 WPS/Office/文件 App 打开）
		if (!triggerH5Download(tempFilePath, filename)) showInAppDownloadHint('Word 文档')
		return
		// #endif
		uni.openDocument({
			filePath: tempFilePath,
			fileType: 'docx',
			showMenu: true,
			fail: () => toast('打开文档失败，可在 PC 端下载')
		})
	} catch (e) {
		uni.hideLoading()
		toast((e && e.message) || '导出失败')
	} finally {
		exporting.value = false
	}
}

const regenerate = () => {
	if (!report.value || isRunning.value) return
	uni.showModal({
		title: '重新生成',
		content: '将基于最新数据重新取数、撰写本报告，会消耗 AI 点数。',
		success: async (res) => {
			if (!res.confirm) return
			try {
				report.value = await regenerateInsightReport(report.value.id)
				toast('已开始重新生成')
				schedulePoll()
			} catch (e) {
				if (isQuotaError(e)) {
					showQuotaModal(e, '看点数') // G2：点数模式说清差几点
					return
				}
				toast((e && e.message) || '操作失败')
			}
		}
	})
}

const askMore = () => {
	const r = report.value
	if (!r) return
	if (r.session_id) {
		uni.navigateTo({ url: `/pages/ai/insight?session=${r.session_id}` })
		return
	}
	uni.navigateTo({ url: `/pages/ai/insight?q=${encodeURIComponent(`围绕《${r.title}》继续分析`)}` })
}

onLoad(async (query) => {
	reportId.value = Number(query && query.id) || 0
	if (!reportId.value) {
		loadError.value = '报告不存在或已删除'
		return
	}
	fetchInsightSystems().then((list) => {
		systems.value = Array.isArray(list) ? list : []
	}).catch(() => {})
	await load()
})

onUnmounted(() => {
	if (pollTimer) clearTimeout(pollTimer)
})
</script>

<style scoped>
.rd {
	height: 100vh;
	background: #f4f6fb;
	display: flex;
	flex-direction: column;
}

.nav-btn {
	padding: 6rpx 18rpx;
	border-radius: 999rpx;
	background: #eff6ff;
}

.nav-btn-text {
	font-size: 22rpx;
	color: #2b6eff;
	font-weight: 600;
}

.rd-scroll {
	flex: 1;
	min-height: 0;
}

.paper {
	margin: 14rpx 28rpx 0;
	background: #fff;
	border-radius: 20rpx;
	padding: 36rpx 32rpx 30rpx;
	box-shadow: 0 10rpx 30rpx rgba(15, 23, 42, 0.06);
	position: relative;
	overflow: hidden;
}

.paper-band {
	position: absolute;
	left: 0;
	top: 0;
	right: 0;
	height: 12rpx;
	background: linear-gradient(90deg, #5b3df5, #7c4dff, #00d2ff);
}

.paper-kicker {
	display: block;
	font-size: 20rpx;
	color: #7c4dff;
	font-weight: 700;
	letter-spacing: 2rpx;
}

.paper-title {
	display: block;
	margin-top: 10rpx;
	font-size: 36rpx;
	font-weight: 800;
	color: #0f172a;
	line-height: 1.35;
}

.paper-meta {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 8rpx 20rpx;
	margin-top: 14rpx;
	padding-bottom: 20rpx;
	border-bottom: 1rpx solid #eef2f7;
}

.paper-meta-item {
	font-size: 20rpx;
	color: #94a3b8;
}

.running {
	margin-top: 20rpx;
	padding: 16rpx 18rpx;
	border-radius: 16rpx;
	background: #fffbeb;
	border: 1rpx solid #fde68a;
}

.running-bar {
	height: 10rpx;
	border-radius: 5rpx;
	background: #fef3c7;
	overflow: hidden;
	position: relative;
}

.running-fill {
	height: 100%;
	background: linear-gradient(90deg, #f59e0b, #fbbf24);
}

.running-fill--indeterminate {
	position: absolute;
	left: 0;
	width: 40%;
	animation: run-slide 1.4s ease-in-out infinite;
}

@keyframes run-slide {
	from { transform: translateX(-100%); }
	to { transform: translateX(260%); }
}

.running-text {
	display: block;
	margin-top: 8rpx;
	font-size: 21rpx;
	color: #b45309;
	font-weight: 600;
}

.running-steps {
	margin-top: 10rpx;
	display: flex;
	flex-direction: column;
	gap: 6rpx;
}

.running-step {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 8rpx;
}

.running-step-text {
	font-size: 20rpx;
	color: #92400e;
}

.failed {
	margin-top: 20rpx;
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 10rpx;
	padding: 16rpx 18rpx;
	border-radius: 16rpx;
	background: #fef2f2;
	border: 1rpx solid #fecaca;
}

.failed-text {
	flex: 1;
	font-size: 23rpx;
	color: #991b1b;
	line-height: 1.5;
}

.sec {
	margin-top: 28rpx;
}

.sec--prompt .sec-heading {
	border-left-color: #cbd5e1;
	color: #64748b;
	font-size: 24rpx;
}

.sec--prompt .sec-body {
	font-size: 23rpx;
	color: #64748b;
}

.sec-heading {
	display: block;
	font-size: 29rpx;
	font-weight: 800;
	color: #0f172a;
	padding-left: 16rpx;
	border-left: 6rpx solid #7c4dff;
	line-height: 1.3;
}

.sec-heading--muted {
	border-left-color: #cbd5e1;
	color: #64748b;
	font-size: 25rpx;
}

.sec-body {
	display: block;
	margin-top: 12rpx;
	font-size: 26rpx;
	color: #334155;
	line-height: 1.75;
	white-space: pre-wrap;
}

.sec-md {
	margin-top: 12rpx;
}

.tbl-wrap {
	margin-top: 16rpx;
	border-radius: 14rpx;
	overflow: hidden;
	border: 1rpx solid #e2e8f0;
}

.tbl-scroll {
	width: 100%;
}

.tbl {
	display: inline-flex;
	flex-direction: column;
	min-width: 100%;
}

.tbl-row {
	display: flex;
	flex-direction: row;
	border-top: 1rpx solid #eef2f7;
}

.tbl-row--head {
	border-top: none;
	background: #f5f3ff;
}

.tbl-cell {
	flex: 1 0 auto;
	min-width: 130rpx;
	max-width: 300rpx;
	padding: 12rpx 14rpx;
	font-size: 21rpx;
	color: #334155;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.tbl-cell--first {
	min-width: 190rpx;
	font-weight: 600;
	color: #0f172a;
}

.tbl-cell--head {
	font-weight: 700;
	color: #4c1d95;
}

.sec--concl,
.sec--sugg {
	padding: 20rpx;
	border-radius: 16rpx;
	background: #f5f3ff;
}

.sec--sugg {
	background: #ecfeff;
}

.sec--concl .sec-heading {
	border-left-color: #5b21b6;
}

.sec--sugg .sec-heading {
	border-left-color: #0e7490;
}

.concl {
	display: flex;
	flex-direction: row;
	margin-top: 12rpx;
}

.concl-dot {
	width: 12rpx;
	height: 12rpx;
	border-radius: 50%;
	background: #7c4dff;
	margin-right: 14rpx;
	margin-top: 14rpx;
	flex-shrink: 0;
}

.concl-num {
	width: 36rpx;
	height: 36rpx;
	border-radius: 50%;
	background: #0e7490;
	color: #fff;
	font-size: 20rpx;
	font-weight: 700;
	text-align: center;
	line-height: 36rpx;
	margin-right: 12rpx;
	margin-top: 2rpx;
	flex-shrink: 0;
}

.concl-text {
	flex: 1;
	font-size: 25rpx;
	color: #3b0764;
	line-height: 1.65;
}

.sec--sugg .concl-text {
	color: #164e63;
}

.caveat {
	margin-top: 10rpx;
	padding-left: 16rpx;
	border-left: 3rpx solid #e2e8f0;
}

.caveat-text {
	font-size: 21rpx;
	color: #64748b;
	line-height: 1.6;
}

.paper-foot {
	margin-top: 30rpx;
	padding-top: 16rpx;
	border-top: 1rpx dashed #e2e8f0;
	display: flex;
	flex-direction: column;
	gap: 6rpx;
}

.paper-foot-text {
	font-size: 19rpx;
	color: #94a3b8;
	line-height: 1.5;
}

.rd-bottom {
	height: 30rpx;
}

.missing {
	flex: 1;
	display: flex;
	align-items: center;
	justify-content: center;
}

.missing-text {
	font-size: 26rpx;
	color: #94a3b8;
}

.actions {
	flex-shrink: 0;
	display: flex;
	flex-direction: row;
	gap: 12rpx;
	padding: 16rpx 24rpx;
	padding-bottom: calc(16rpx + env(safe-area-inset-bottom));
	background: #fff;
	border-top: 1rpx solid #eef2f7;
}

.act {
	flex: 1;
	height: 76rpx;
	border-radius: 38rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.act--ghost {
	background: #f1f5f9;
}

.act--disabled {
	opacity: 0.45;
}

.act--primary {
	flex: 1.4;
	background: linear-gradient(135deg, #5b3df5, #7c4dff);
	box-shadow: 0 8rpx 20rpx rgba(92, 61, 245, 0.3);
}

.act-ghost-text {
	font-size: 24rpx;
	color: #334155;
	font-weight: 600;
}

.act-primary-text {
	font-size: 25rpx;
	color: #fff;
	font-weight: 700;
}

.rd--large .paper-title { font-size: 42rpx; }
.rd--large .sec-heading { font-size: 33rpx; }
.rd--large .sec-body { font-size: 30rpx; }
.rd--large .tbl-cell { font-size: 24rpx; }
.rd--large .concl-text { font-size: 29rpx; }
</style>
