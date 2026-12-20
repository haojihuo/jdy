<template>
	<view class="st" :class="{ 'st--large': largeFontMode }">
		<app-nav-bar :title="survey ? survey.title : '问卷统计'" :subtitle="survey ? STATUS_LABEL[survey.status] : ''" background="#f4f6fb" fallback-url="/pages/survey/index">
			<template #right>
				<view class="nav-btn" @click="refresh(true)">
					<app-icon name="refresh" :size="26" color="#065f46" />
				</view>
			</template>
		</app-nav-bar>

		<scroll-view scroll-y class="st-scroll" refresher-enabled :refresher-triggered="refreshing" @refresherrefresh="refresh(true)">
			<view v-if="loading && !stats" class="state"><text class="state-text">统计计算中…</text></view>
			<view v-else-if="error" class="state">
				<text class="state-text">{{ error }}</text>
				<view class="state-btn" @click="refresh(false)"><text class="state-btn-text">重试</text></view>
			</view>

			<template v-else-if="stats">
				<!-- 总览 -->
				<view class="kpis">
					<view class="kpi kpi--main">
						<text class="kpi-num">{{ stats.total }}</text>
						<text class="kpi-label">累计回收</text>
					</view>
					<view class="kpi">
						<text class="kpi-num">{{ stats.today }}</text>
						<text class="kpi-label">今日</text>
					</view>
					<view class="kpi">
						<text class="kpi-num">{{ durationLabel }}</text>
						<text class="kpi-label">平均用时</text>
					</view>
					<view class="kpi">
						<text class="kpi-num">{{ stats.login_count }}</text>
						<text class="kpi-label">登录填写</text>
					</view>
				</view>
				<text v-if="stats.last_at" class="kpi-foot">首份 {{ stats.first_at || '—' }} · 最近 {{ formatRelativeTime(stats.last_at) }}</text>

				<!-- 考试 -->
				<view v-if="stats.exam" class="panel">
					<view class="panel-head">
						<app-icon name="graduation-cap" :size="28" color="#dc2626" />
						<text class="panel-title">考试成绩</text>
						<text class="panel-sub">满分 {{ stats.exam.total_score }} · 及格 {{ stats.exam.pass_score }}</text>
					</view>
					<view class="exam-grid">
						<view class="exam-cell"><text class="exam-num">{{ stats.exam.avg }}</text><text class="exam-label">平均分</text></view>
						<view class="exam-cell"><text class="exam-num exam-num--good">{{ stats.exam.pass_rate }}%</text><text class="exam-label">及格率 {{ stats.exam.pass_count }}/{{ stats.exam.graded }}</text></view>
						<view class="exam-cell"><text class="exam-num">{{ stats.exam.max }}</text><text class="exam-label">最高分</text></view>
						<view class="exam-cell"><text class="exam-num">{{ stats.exam.min }}</text><text class="exam-label">最低分</text></view>
					</view>
					<view class="bands">
						<view v-for="b in stats.exam.bands" :key="b.label" class="band">
							<text class="band-label">{{ b.label }}</text>
							<view class="band-bar"><view class="band-fill" :style="{ width: pct(b.count, stats.exam.graded) + '%' }" /></view>
							<text class="band-count">{{ b.count }}</text>
						</view>
					</view>
				</view>

				<!-- 趋势 -->
				<view class="panel">
					<view class="panel-head">
						<app-icon name="trending-up" :size="28" color="#10b981" />
						<text class="panel-title">近 30 天回收</text>
						<text class="panel-sub">{{ trendTotal }} 份</text>
					</view>
					<view class="trend">
						<view v-for="t in stats.trend" :key="t.date" class="trend-col" @click="toast(`${t.date} · ${t.count} 份`)">
							<view class="trend-bar" :style="{ height: trendHeight(t.count) + '%' }" :class="{ 'trend-bar--on': t.count > 0 }" />
						</view>
					</view>
					<view class="trend-axis">
						<text class="trend-axis-text">{{ stats.trend[0] && stats.trend[0].date.slice(5) }}</text>
						<text class="trend-axis-text">{{ stats.trend[29] && stats.trend[29].date.slice(5) }}</text>
					</view>
					<view class="hours">
						<view v-for="(c, h) in stats.by_hour" :key="h" class="hour" :style="{ background: hourColor(c) }" @click="toast(`${h}:00 - ${h}:59 · ${c} 份`)" />
					</view>
					<view class="trend-axis">
						<text class="trend-axis-text">0 时</text>
						<text class="trend-axis-text">按小时分布</text>
						<text class="trend-axis-text">23 时</text>
					</view>
				</view>

				<!-- 逐题 -->
				<view v-for="(q, i) in stats.questions" :key="q.id" class="panel">
					<view class="q-head">
						<text class="q-no">Q{{ i + 1 }}</text>
						<view class="q-type"><text class="q-type-text">{{ TYPE_LABEL[q.type] || q.type }}</text></view>
						<text class="q-answered">{{ q.answered }} 人作答</text>
					</view>
					<text class="q-title">{{ q.title }}</text>

					<!-- 考试题正确率 -->
					<view v-if="q.exam" class="q-exam">
						<text class="q-exam-text">正确率 {{ q.exam.correct_rate }}% · 对 {{ q.exam.right }}{{ q.exam.partial ? ` · 半对 ${q.exam.partial}` : '' }} · 错 {{ q.exam.wrong }}</text>
						<text v-if="q.exam.answer" class="q-exam-ans">答案：{{ q.exam.answer }}</text>
					</view>

					<!-- 选项类 -->
					<view v-if="q.options" class="opts">
						<view v-for="o in q.options" :key="o.id" class="opt">
							<view class="opt-row">
								<text class="opt-label">{{ o.label }}</text>
								<text class="opt-val">{{ o.count }} · {{ o.percent }}%</text>
							</view>
							<view class="opt-bar"><view class="opt-fill" :style="{ width: o.percent + '%', background: themeColor }" /></view>
							<text v-if="o.others && o.others.length" class="opt-others">{{ o.others.slice(0, 3).join(' / ') }}{{ o.others.length > 3 ? ' …' : '' }}</text>
						</view>
					</view>

					<!-- 数值类 -->
					<view v-else-if="q.distribution" class="dist">
						<view class="dist-kpis">
							<text class="dist-kpi">均值 <text class="dist-kpi-num">{{ q.avg }}</text></text>
							<text v-if="q.min !== undefined" class="dist-kpi">区间 {{ q.min }} ~ {{ q.max }}</text>
							<text v-if="q.nps" class="dist-kpi">NPS <text class="dist-kpi-num" :class="q.nps.score >= 0 ? 'dist-kpi-num--good' : 'dist-kpi-num--bad'">{{ q.nps.score }}</text></text>
						</view>
						<view v-if="q.nps" class="nps">
							<view class="nps-seg nps-seg--det" :style="{ flex: q.nps.detractors || 0.01 }"><text class="nps-seg-text">贬 {{ q.nps.detractors }}</text></view>
							<view class="nps-seg nps-seg--pas" :style="{ flex: q.nps.passives || 0.01 }"><text class="nps-seg-text">中 {{ q.nps.passives }}</text></view>
							<view class="nps-seg nps-seg--pro" :style="{ flex: q.nps.promoters || 0.01 }"><text class="nps-seg-text">荐 {{ q.nps.promoters }}</text></view>
						</view>
						<view class="dist-bars">
							<view v-for="d in q.distribution" :key="d.value" class="dist-col" @click="toast(`${d.value} · ${d.count} 份`)">
								<view class="dist-bar" :style="{ height: pct(d.count, distMax(q)) + '%', background: themeColor }" />
								<text v-if="q.distribution.length <= 12" class="dist-x">{{ d.value }}</text>
							</view>
						</view>
					</view>

					<!-- 矩阵 -->
					<scroll-view v-else-if="q.columns" scroll-x class="matrix-scroll">
						<view class="matrix">
							<view class="m-row m-row--head">
								<view class="m-cell m-cell--row"><text class="m-text m-text--head"> </text></view>
								<view v-for="c in q.columns" :key="c.id" class="m-cell"><text class="m-text m-text--head">{{ c.label }}</text></view>
							</view>
							<view v-for="r in q.rows" :key="r.id" class="m-row">
								<view class="m-cell m-cell--row"><text class="m-text">{{ r.label }}</text></view>
								<view v-for="(c, ci) in r.cells" :key="ci" class="m-cell" :style="{ background: heat(c.percent) }"><text class="m-text">{{ c.count }}<text class="m-pct"> {{ c.percent }}%</text></text></view>
							</view>
						</view>
					</scroll-view>

					<!-- 排序 -->
					<view v-else-if="q.rows" class="sort">
						<view v-for="(r, ri) in q.rows" :key="r.id" class="sort-row">
							<text class="sort-rank">{{ ri + 1 }}</text>
							<text class="sort-label">{{ r.label }}</text>
							<text class="sort-val">平均第 {{ r.avg_rank }} 位 · 首选 {{ r.first_count }}</text>
						</view>
					</view>

					<!-- 文本样例 -->
					<view v-else-if="q.samples" class="samples">
						<view v-for="s in q.samples" :key="s.response_id" class="sample">
							<text class="sample-text">{{ s.text }}</text>
							<text class="sample-time">{{ formatRelativeTime(s.submitted_at) }}</text>
						</view>
						<text v-if="!q.samples.length" class="sample-empty">暂无作答</text>
						<text v-else-if="q.answered > q.samples.length" class="sample-more">仅展示前 {{ q.samples.length }} 条，完整答卷请在电脑端导出</text>
					</view>
				</view>

				<view v-if="!stats.questions.length" class="state"><text class="state-text">问卷还没有题目</text></view>
			</template>
			<view class="st-bottom" />
		</scroll-view>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { useUiModeStore } from '@/store/ui-mode.js'
import { fetchSurvey, fetchSurveyStats } from '@/api/survey.js'
import { TYPE_LABEL } from '@/utils/survey/logic.js'
import { formatRelativeTime } from '@/utils/ai/studio.js'

const uiStore = useUiModeStore()
const largeFontMode = computed(() => uiStore.largeFontMode)
const STATUS_LABEL = { draft: '草稿', published: '进行中', paused: '已暂停', ended: '已结束' }

const id = ref(0)
const survey = ref(null)
const stats = ref(null)
const loading = ref(false)
const refreshing = ref(false)
const error = ref('')

const themeColor = computed(() => (survey.value && survey.value.theme_color) || '#10b981')
const durationLabel = computed(() => {
	const s = Number((stats.value && stats.value.avg_duration_sec) || 0)
	if (!s) return '—'
	if (s < 60) return `${s}s`
	return `${Math.floor(s / 60)}m${s % 60 ? (s % 60) + 's' : ''}`
})
const trendTotal = computed(() => ((stats.value && stats.value.trend) || []).reduce((a, t) => a + t.count, 0))
const trendMax = computed(() => Math.max(1, ...((stats.value && stats.value.trend) || []).map((t) => t.count)))
const hourMax = computed(() => Math.max(1, ...((stats.value && stats.value.by_hour) || [])))

const toast = (title) => uni.showToast({ title, icon: 'none', duration: 1800 })
const pct = (n, total) => (total > 0 ? Math.round((Number(n) * 1000) / total) / 10 : 0)
const trendHeight = (c) => (c > 0 ? Math.max(8, (c / trendMax.value) * 100) : 4)
const hourColor = (c) => `rgba(16, 185, 129, ${c > 0 ? 0.18 + (c / hourMax.value) * 0.82 : 0.06})`
const heat = (p) => `rgba(16, 185, 129, ${Math.min(0.6, (Number(p) || 0) / 100) * 0.9})`
const distMax = (q) => Math.max(1, ...q.distribution.map((d) => d.count))

async function refresh(fresh) {
	if (!id.value) return
	if (fresh) refreshing.value = true
	loading.value = true
	try {
		const [s, st] = await Promise.all([survey.value ? Promise.resolve(survey.value) : fetchSurvey(id.value), fetchSurveyStats(id.value, !!fresh)])
		survey.value = s
		stats.value = st
		error.value = ''
	} catch (e) {
		error.value = (e && e.message) || '统计载入失败'
	} finally {
		loading.value = false
		refreshing.value = false
	}
}

onLoad((opts) => {
	id.value = Number(opts && opts.id) || 0
	if (!id.value) {
		error.value = '缺少问卷参数'
		return
	}
	refresh(false)
})
</script>

<style scoped>
.st {
	height: 100vh;
	background: #f4f6fb;
	display: flex;
	flex-direction: column;
}

.nav-btn {
	width: 56rpx;
	height: 56rpx;
	border-radius: 50%;
	background: #d1fae5;
	display: flex;
	align-items: center;
	justify-content: center;
}

.st-scroll {
	flex: 1;
	min-height: 0;
}

.state {
	padding: 120rpx 0;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.state-text {
	font-size: 24rpx;
	color: #94a3b8;
}

.state-btn {
	margin-top: 20rpx;
	padding: 12rpx 36rpx;
	border-radius: 999rpx;
	background: #10b981;
}

.state-btn-text {
	font-size: 24rpx;
	color: #fff;
	font-weight: 700;
}

.kpis {
	display: flex;
	flex-direction: row;
	gap: 12rpx;
	margin: 10rpx 28rpx 0;
}

.kpi {
	flex: 1;
	background: #fff;
	border-radius: 20rpx;
	padding: 20rpx 16rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.kpi--main {
	background: linear-gradient(135deg, #065f46, #10b981);
}

.kpi-num {
	font-size: 36rpx;
	font-weight: 800;
	color: #0f172a;
	line-height: 1;
}

.kpi--main .kpi-num { color: #fff; }

.kpi-label {
	margin-top: 8rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

.kpi--main .kpi-label { color: rgba(255, 255, 255, 0.85); }

.kpi-foot {
	display: block;
	margin: 10rpx 28rpx 0;
	font-size: 20rpx;
	color: #94a3b8;
}

.panel {
	margin: 16rpx 28rpx 0;
	background: #fff;
	border-radius: 24rpx;
	padding: 22rpx;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.04);
}

.panel-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
}

.panel-title {
	font-size: 28rpx;
	font-weight: 700;
	color: #0f172a;
}

.panel-sub {
	margin-left: auto;
	font-size: 21rpx;
	color: #94a3b8;
}

.exam-grid {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	margin-top: 16rpx;
}

.exam-cell {
	width: 50%;
	padding: 12rpx 0;
	display: flex;
	flex-direction: column;
}

.exam-num {
	font-size: 36rpx;
	font-weight: 800;
	color: #0f172a;
	line-height: 1;
}

.exam-num--good { color: #059669; }

.exam-label {
	margin-top: 6rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

.bands {
	margin-top: 10rpx;
}

.band {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 12rpx;
	margin-top: 10rpx;
}

.band-label {
	width: 110rpx;
	font-size: 21rpx;
	color: #64748b;
}

.band-bar {
	flex: 1;
	height: 14rpx;
	border-radius: 7rpx;
	background: #f1f5f9;
	overflow: hidden;
}

.band-fill {
	height: 100%;
	border-radius: 7rpx;
	background: linear-gradient(90deg, #f87171, #ef4444);
}

.band-count {
	width: 50rpx;
	text-align: right;
	font-size: 21rpx;
	color: #334155;
	font-weight: 600;
}

.trend {
	display: flex;
	flex-direction: row;
	align-items: flex-end;
	gap: 4rpx;
	height: 160rpx;
	margin-top: 20rpx;
}

.trend-col {
	flex: 1;
	height: 100%;
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
}

.trend-bar {
	width: 100%;
	border-radius: 4rpx 4rpx 0 0;
	background: #e2e8f0;
}

.trend-bar--on {
	background: linear-gradient(180deg, #34d399, #10b981);
}

.trend-axis {
	display: flex;
	flex-direction: row;
	justify-content: space-between;
	margin-top: 6rpx;
}

.trend-axis-text {
	font-size: 19rpx;
	color: #94a3b8;
}

.hours {
	display: flex;
	flex-direction: row;
	gap: 4rpx;
	margin-top: 22rpx;
}

.hour {
	flex: 1;
	height: 28rpx;
	border-radius: 6rpx;
}

.q-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
}

.q-no {
	font-size: 22rpx;
	font-weight: 800;
	color: #10b981;
}

.q-type {
	padding: 2rpx 12rpx;
	border-radius: 8rpx;
	background: #f1f5f9;
}

.q-type-text {
	font-size: 19rpx;
	color: #64748b;
}

.q-answered {
	margin-left: auto;
	font-size: 20rpx;
	color: #94a3b8;
}

.q-title {
	display: block;
	margin-top: 10rpx;
	font-size: 27rpx;
	font-weight: 700;
	color: #0f172a;
	line-height: 1.45;
}

.q-exam {
	margin-top: 10rpx;
	padding: 10rpx 14rpx;
	border-radius: 12rpx;
	background: #fef2f2;
	display: flex;
	flex-direction: column;
}

.q-exam-text {
	font-size: 21rpx;
	color: #b91c1c;
	font-weight: 600;
}

.q-exam-ans {
	margin-top: 4rpx;
	font-size: 21rpx;
	color: #7f1d1d;
}

.opts {
	margin-top: 14rpx;
}

.opt {
	margin-top: 12rpx;
}

.opt-row {
	display: flex;
	flex-direction: row;
	justify-content: space-between;
	align-items: center;
}

.opt-label {
	flex: 1;
	font-size: 23rpx;
	color: #334155;
}

.opt-val {
	font-size: 21rpx;
	color: #0f172a;
	font-weight: 600;
	margin-left: 12rpx;
}

.opt-bar {
	margin-top: 6rpx;
	height: 12rpx;
	border-radius: 6rpx;
	background: #f1f5f9;
	overflow: hidden;
}

.opt-fill {
	height: 100%;
	border-radius: 6rpx;
}

.opt-others {
	display: block;
	margin-top: 4rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

.dist {
	margin-top: 14rpx;
}

.dist-kpis {
	display: flex;
	flex-direction: row;
	gap: 24rpx;
	flex-wrap: wrap;
}

.dist-kpi {
	font-size: 22rpx;
	color: #64748b;
}

.dist-kpi-num {
	font-size: 26rpx;
	font-weight: 800;
	color: #0f172a;
}

.dist-kpi-num--good { color: #059669; }
.dist-kpi-num--bad { color: #dc2626; }

.nps {
	display: flex;
	flex-direction: row;
	height: 40rpx;
	border-radius: 10rpx;
	overflow: hidden;
	margin-top: 14rpx;
}

.nps-seg {
	display: flex;
	align-items: center;
	justify-content: center;
	min-width: 0;
	overflow: hidden;
}

.nps-seg--det { background: #fca5a5; }
.nps-seg--pas { background: #fde68a; }
.nps-seg--pro { background: #6ee7b7; }

.nps-seg-text {
	font-size: 19rpx;
	color: #0f172a;
	white-space: nowrap;
}

.dist-bars {
	display: flex;
	flex-direction: row;
	align-items: flex-end;
	gap: 6rpx;
	height: 140rpx;
	margin-top: 16rpx;
}

.dist-col {
	flex: 1;
	height: 100%;
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
	align-items: center;
}

.dist-bar {
	width: 100%;
	border-radius: 6rpx 6rpx 0 0;
	min-height: 4rpx;
	opacity: 0.85;
}

.dist-x {
	margin-top: 4rpx;
	font-size: 19rpx;
	color: #94a3b8;
}

.matrix-scroll {
	margin-top: 14rpx;
	width: 100%;
}

.matrix {
	display: inline-flex;
	flex-direction: column;
	min-width: 100%;
}

.m-row {
	display: flex;
	flex-direction: row;
}

.m-cell {
	min-width: 140rpx;
	padding: 12rpx 10rpx;
	border-bottom: 1rpx solid #f1f5f9;
	display: flex;
	align-items: center;
	justify-content: center;
}

.m-cell--row {
	min-width: 180rpx;
	justify-content: flex-start;
	background: #fff;
}

.m-text {
	font-size: 21rpx;
	color: #334155;
	white-space: nowrap;
}

.m-text--head {
	color: #94a3b8;
	font-weight: 600;
}

.m-pct {
	font-size: 18rpx;
	color: #94a3b8;
}

.sort {
	margin-top: 14rpx;
}

.sort-row {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 12rpx;
	padding: 12rpx 0;
	border-bottom: 1rpx solid #f1f5f9;
}

.sort-rank {
	width: 40rpx;
	height: 40rpx;
	border-radius: 50%;
	background: #d1fae5;
	color: #065f46;
	font-size: 20rpx;
	font-weight: 800;
	text-align: center;
	line-height: 40rpx;
}

.sort-label {
	flex: 1;
	font-size: 23rpx;
	color: #334155;
}

.sort-val {
	font-size: 20rpx;
	color: #94a3b8;
}

.samples {
	margin-top: 14rpx;
}

.sample {
	padding: 12rpx 14rpx;
	border-radius: 12rpx;
	background: #f8fafc;
	margin-top: 10rpx;
	display: flex;
	flex-direction: column;
}

.sample-text {
	font-size: 23rpx;
	color: #334155;
	line-height: 1.5;
}

.sample-time {
	margin-top: 4rpx;
	font-size: 19rpx;
	color: #94a3b8;
}

.sample-empty,
.sample-more {
	display: block;
	margin-top: 10rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

.st-bottom {
	height: calc(30rpx + env(safe-area-inset-bottom));
}

.st--large .q-title { font-size: 31rpx; }
.st--large .opt-label { font-size: 26rpx; }
.st--large .sample-text { font-size: 26rpx; }
</style>
