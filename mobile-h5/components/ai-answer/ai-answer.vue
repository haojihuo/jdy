<template>
	<view class="aa" :class="{ 'aa--large': large }">
		<template v-for="(b, bi) in blocks" :key="bi">
			<!-- 标题 -->
			<view v-if="b.kind === 'heading'" class="aa-h" :class="`aa-h--${Math.min(b.level, 4)}`">
				<text v-for="(r, ri) in b.runs" :key="ri" class="aa-run" :class="`aa-run--${r.t}`">{{ r.s }}</text>
			</view>

			<!-- 段落 -->
			<view v-else-if="b.kind === 'para'" class="aa-p">
				<text v-for="(r, ri) in b.runs" :key="ri" class="aa-run" :class="`aa-run--${r.t}`">{{ r.s }}</text>
			</view>

			<!-- 列表 -->
			<view v-else-if="b.kind === 'list'" class="aa-list">
				<view v-for="(item, ii) in b.items" :key="ii" class="aa-li">
					<text class="aa-li-mark">{{ b.ordered ? `${ii + 1}.` : '•' }}</text>
					<view class="aa-li-body">
						<text v-for="(r, ri) in item" :key="ri" class="aa-run" :class="`aa-run--${r.t}`">{{ r.s }}</text>
					</view>
				</view>
			</view>

			<!-- 引用 -->
			<view v-else-if="b.kind === 'quote'" class="aa-quote">
				<text v-for="(r, ri) in b.runs" :key="ri" class="aa-run aa-run--quote" :class="`aa-run--${r.t}`">{{ r.s }}</text>
			</view>

			<view v-else-if="b.kind === 'hr'" class="aa-hr" />

			<view v-else-if="b.kind === 'code'" class="aa-code">
				<text class="aa-code-text">{{ b.text }}</text>
			</view>

			<!-- KPI 卡 -->
			<view v-else-if="b.kind === 'kpi'" class="aa-kpis">
				<view v-if="!b.complete" class="aa-pending"><view class="aa-pending-dot" /><text class="aa-pending-text">正在整理指标…</text></view>
				<template v-else-if="b.data && b.data.items">
					<view v-for="(k, ki) in b.data.items" :key="ki" class="aa-kpi">
						<text class="aa-kpi-label">{{ k.label }}</text>
						<view class="aa-kpi-value-row">
							<text class="aa-kpi-value">{{ fmtNumber(k.value) }}</text>
							<text v-if="k.unit" class="aa-kpi-unit">{{ k.unit }}</text>
						</view>
						<text v-if="k.delta" class="aa-kpi-delta" :class="k.trend ? `aa-kpi-delta--${k.trend}` : ''">{{ trendArrow(k.trend) }}{{ k.delta }}</text>
					</view>
				</template>
				<view v-else class="aa-code"><text class="aa-code-text">{{ b.raw }}</text></view>
			</view>

			<!-- 结构化表格 -->
			<view v-else-if="b.kind === 'tblock'" class="aa-tbl-wrap">
				<view v-if="!b.complete" class="aa-pending"><view class="aa-pending-dot" /><text class="aa-pending-text">正在整理表格…</text></view>
				<template v-else-if="b.data && b.data.columns">
					<text v-if="b.data.title" class="aa-tbl-title">{{ b.data.title }}</text>
					<scroll-view scroll-x class="aa-tbl-scroll">
						<view class="aa-tbl">
							<view class="aa-tr aa-tr--head">
								<text v-for="(c, ci) in b.data.columns" :key="ci" class="aa-td aa-td--head" :class="{ 'aa-td--first': ci === 0 }">{{ c }}</text>
							</view>
							<view v-for="(row, ri) in visibleRows(b, bi)" :key="ri" class="aa-tr">
								<text v-for="(cell, ci) in row" :key="ci" class="aa-td" :class="{ 'aa-td--first': ci === 0, 'aa-td--num': ci > 0 && b.data.formats && b.data.formats[ci] !== 'text' }">{{ fmtCell(cell, b.data.formats ? b.data.formats[ci] : undefined) }}</text>
							</view>
							<view v-if="b.data.total && b.data.total.length" class="aa-tr aa-tr--total">
								<text v-for="(cell, ci) in b.data.total" :key="ci" class="aa-td aa-td--total" :class="{ 'aa-td--first': ci === 0 }">{{ ci === 0 ? cell : fmtCell(cell, b.data.formats ? b.data.formats[ci] : undefined) }}</text>
							</view>
						</view>
					</scroll-view>
					<view v-if="(b.data.rows || []).length > COLLAPSE_ROWS" class="aa-tbl-more" @click="toggleRows(bi)">
						<text class="aa-tbl-more-text">{{ expandedRows[bi] ? '收起' : `展开全部 ${b.data.rows.length} 行` }}</text>
					</view>
					<text v-if="b.data.truncated && b.data.total_rows" class="aa-tbl-note">共 {{ b.data.total_rows }} 组，只显示前 {{ (b.data.rows || []).length }} 组</text>
				</template>
				<view v-else class="aa-code"><text class="aa-code-text">{{ b.raw }}</text></view>
			</view>

			<!-- 手写管道表格 -->
			<view v-else-if="b.kind === 'table'" class="aa-tbl-wrap">
				<scroll-view scroll-x class="aa-tbl-scroll">
					<view class="aa-tbl">
						<view class="aa-tr aa-tr--head">
							<text v-for="(c, ci) in b.columns" :key="ci" class="aa-td aa-td--head" :class="{ 'aa-td--first': ci === 0 }">{{ c }}</text>
						</view>
						<view v-for="(row, ri) in visibleRows(b, bi)" :key="ri" class="aa-tr" :class="{ 'aa-tr--total': ri === b.totalIndex }">
							<text v-for="(cell, ci) in row" :key="ci" class="aa-td" :class="{ 'aa-td--first': ci === 0, 'aa-td--total': ri === b.totalIndex }">{{ cell }}</text>
						</view>
					</view>
				</scroll-view>
				<view v-if="b.rows.length > COLLAPSE_ROWS" class="aa-tbl-more" @click="toggleRows(bi)">
					<text class="aa-tbl-more-text">{{ expandedRows[bi] ? '收起' : `展开全部 ${b.rows.length} 行` }}</text>
				</view>
			</view>

			<!-- 图表（纯 CSS 柱图 / 条图） -->
			<view v-else-if="b.kind === 'chart'" class="aa-chart">
				<view v-if="!b.complete" class="aa-pending"><view class="aa-pending-dot" /><text class="aa-pending-text">正在绘制图表…</text></view>
				<template v-else-if="charts[bi]">
					<text v-if="charts[bi].title" class="aa-chart-title">{{ charts[bi].title }}</text>
					<view v-if="charts[bi].series.length > 1" class="aa-legend">
						<view v-for="(s, si) in charts[bi].series" :key="si" class="aa-legend-item">
							<view class="aa-legend-dot" :style="{ background: SERIES_COLORS[si] }" />
							<text class="aa-legend-text">{{ s.name }}</text>
						</view>
					</view>
					<!-- 横向条图：类目多或类型 hbar / pie -->
					<view v-if="isHorizontal(charts[bi])" class="aa-hbars">
						<view v-for="(c, ci) in charts[bi].categories" :key="ci" class="aa-hbar">
							<text class="aa-hbar-label">{{ c }}</text>
							<view class="aa-hbar-track">
								<view class="aa-hbar-fill" :style="{ width: `${pct(charts[bi].series[0].data[ci], charts[bi].series[0].max)}%`, background: SERIES_COLORS[0] }" />
							</view>
							<text class="aa-hbar-val">{{ fmtCell(charts[bi].series[0].data[ci], charts[bi].series[0].format) }}</text>
						</view>
					</view>
					<view v-else class="aa-bars">
						<view v-for="(c, ci) in charts[bi].categories" :key="ci" class="aa-col">
							<view class="aa-col-bars">
								<view v-for="(s, si) in charts[bi].series" :key="si" class="aa-bar-wrap">
									<text class="aa-bar-val">{{ shortNumber(s.data[ci]) }}</text>
									<view class="aa-bar" :style="{ height: `${pct(s.data[ci], s.max)}%`, background: SERIES_COLORS[si] }" />
								</view>
							</view>
							<text class="aa-col-label">{{ c }}</text>
						</view>
					</view>
				</template>
				<view v-else class="aa-code"><text class="aa-code-text">{{ b.raw }}</text></view>
			</view>
		</template>

		<!-- 流式光标 -->
		<view v-if="streaming" class="aa-cursor" />
	</view>
</template>

<script setup>
import { computed, reactive } from 'vue'
import { parseAnswer, prepareChart, formatCell, formatNumber } from '@/utils/ai/markdown.js'

const props = defineProps({
	markdown: { type: String, default: '' },
	streaming: { type: Boolean, default: false },
	large: { type: Boolean, default: false }
})

const COLLAPSE_ROWS = 8
const SERIES_COLORS = ['#2b6eff', '#f59e0b', '#22c55e', '#8b5cf6']
const expandedRows = reactive({})

const blocks = computed(() => parseAnswer(props.markdown, { streaming: props.streaming }))

const charts = computed(() => {
	const out = {}
	blocks.value.forEach((b, i) => {
		if (b.kind === 'chart' && b.complete) out[i] = prepareChart(b)
	})
	return out
})

const fmtNumber = (v) => formatNumber(v)
const fmtCell = (v, f) => formatCell(v, f)
const trendArrow = (t) => (t === 'up' ? '↑ ' : t === 'down' ? '↓ ' : '')
const pct = (v, max) => (max > 0 ? Math.max(3, Math.round((Math.abs(Number(v) || 0) / max) * 100)) : 0)
const shortNumber = (v) => {
	const n = Number(v) || 0
	if (Math.abs(n) >= 10000) return `${Math.round(n / 1000) / 10}万`
	return formatNumber(n)
}
const isHorizontal = (chart) => chart.type === 'hbar' || chart.type === 'pie' || chart.categories.length > 7 || chart.categories.some((c) => c.length > 6)

const visibleRows = (b, bi) => {
	const rows = b.kind === 'tblock' ? b.data.rows || [] : b.rows
	return expandedRows[bi] || rows.length <= COLLAPSE_ROWS ? rows : rows.slice(0, COLLAPSE_ROWS)
}
const toggleRows = (bi) => {
	expandedRows[bi] = !expandedRows[bi]
}
</script>

<style scoped>
.aa {
	display: flex;
	flex-direction: column;
	gap: 14rpx;
}

.aa-run {
	font-size: 27rpx;
	color: #0f172a;
	line-height: 1.7;
}

.aa-run--bold {
	font-weight: 700;
}

.aa-run--code {
	font-family: Menlo, Consolas, monospace;
	font-size: 24rpx;
	background: #f1f5f9;
	color: #be185d;
	padding: 0 6rpx;
	border-radius: 6rpx;
}

.aa-h {
	margin-top: 8rpx;
}

.aa-h .aa-run {
	font-weight: 800;
	color: #0f172a;
}

.aa-h--1 .aa-run { font-size: 32rpx; }
.aa-h--2 .aa-run { font-size: 30rpx; }
.aa-h--3 .aa-run { font-size: 28rpx; }
.aa-h--4 .aa-run { font-size: 27rpx; }

.aa-h--3 {
	padding-left: 14rpx;
	border-left: 6rpx solid #2b6eff;
}

.aa-list {
	display: flex;
	flex-direction: column;
	gap: 8rpx;
}

.aa-li {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
}

.aa-li-mark {
	width: 36rpx;
	flex-shrink: 0;
	font-size: 26rpx;
	color: #2b6eff;
	line-height: 1.7;
	font-weight: 700;
}

.aa-li-body {
	flex: 1;
	min-width: 0;
}

.aa-quote {
	padding: 12rpx 18rpx;
	border-radius: 12rpx;
	background: #f8fafc;
	border-left: 6rpx solid #cbd5e1;
}

.aa-run--quote {
	font-size: 23rpx;
	color: #64748b;
}

.aa-hr {
	height: 1rpx;
	background: #e2e8f0;
	margin: 6rpx 0;
}

.aa-code {
	padding: 14rpx 18rpx;
	border-radius: 12rpx;
	background: #0f172a;
}

.aa-code-text {
	display: block;
	font-family: Menlo, Consolas, monospace;
	font-size: 21rpx;
	color: #e2e8f0;
	line-height: 1.6;
	white-space: pre-wrap;
	word-break: break-all;
}

.aa-pending {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
	padding: 14rpx 0;
}

.aa-pending-dot {
	width: 14rpx;
	height: 14rpx;
	border-radius: 50%;
	background: #2b6eff;
	animation: aa-pulse 1s ease-in-out infinite;
}

.aa-pending-text {
	font-size: 22rpx;
	color: #64748b;
}

@keyframes aa-pulse {
	0%, 100% { transform: scale(1); opacity: 1; }
	50% { transform: scale(1.5); opacity: 0.5; }
}

/* KPI */
.aa-kpis {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 12rpx;
}

.aa-kpi {
	flex: 1 1 40%;
	min-width: 40%;
	background: linear-gradient(180deg, #f8fbff, #eef4ff);
	border: 1rpx solid #dbe7ff;
	border-radius: 18rpx;
	padding: 16rpx 18rpx;
	display: flex;
	flex-direction: column;
}

.aa-kpi-label {
	font-size: 21rpx;
	color: #64748b;
}

.aa-kpi-value-row {
	display: flex;
	flex-direction: row;
	align-items: baseline;
	gap: 4rpx;
	margin-top: 4rpx;
}

.aa-kpi-value {
	font-size: 36rpx;
	font-weight: 800;
	color: #1d4ed8;
}

.aa-kpi-unit {
	font-size: 21rpx;
	color: #64748b;
}

.aa-kpi-delta {
	margin-top: 2rpx;
	font-size: 21rpx;
	color: #64748b;
	font-weight: 600;
}

.aa-kpi-delta--up { color: #dc2626; }
.aa-kpi-delta--down { color: #15803d; }

/* 表格 */
.aa-tbl-wrap {
	border-radius: 16rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
	overflow: hidden;
}

.aa-tbl-title {
	display: block;
	padding: 14rpx 18rpx 0;
	font-size: 24rpx;
	font-weight: 700;
	color: #0f172a;
}

.aa-tbl-scroll {
	width: 100%;
}

.aa-tbl {
	display: inline-flex;
	flex-direction: column;
	min-width: 100%;
	padding: 10rpx 0 6rpx;
}

.aa-tr {
	display: flex;
	flex-direction: row;
}

.aa-td {
	flex: 1 0 auto;
	min-width: 140rpx;
	max-width: 320rpx;
	padding: 12rpx 16rpx;
	font-size: 22rpx;
	color: #334155;
	border-top: 1rpx solid #f1f5f9;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.aa-td--first {
	min-width: 180rpx;
	font-weight: 600;
	color: #0f172a;
}

.aa-td--num {
	text-align: right;
}

.aa-td--head {
	border-top: none;
	background: #f8fafc;
	color: #64748b;
	font-weight: 600;
}

.aa-tr--total .aa-td,
.aa-td--total {
	background: #fffbeb;
	font-weight: 700;
	color: #92400e;
}

.aa-tbl-more {
	padding: 12rpx;
	text-align: center;
	border-top: 1rpx solid #f1f5f9;
}

.aa-tbl-more-text {
	font-size: 22rpx;
	color: #2b6eff;
	font-weight: 600;
}

.aa-tbl-note {
	display: block;
	padding: 6rpx 18rpx 12rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

/* 图表 */
.aa-chart {
	border-radius: 16rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
	padding: 16rpx 18rpx 14rpx;
}

.aa-chart-title {
	display: block;
	font-size: 24rpx;
	font-weight: 700;
	color: #0f172a;
	margin-bottom: 10rpx;
}

.aa-legend {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 16rpx;
	margin-bottom: 10rpx;
}

.aa-legend-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 6rpx;
}

.aa-legend-dot {
	width: 14rpx;
	height: 14rpx;
	border-radius: 4rpx;
}

.aa-legend-text {
	font-size: 20rpx;
	color: #64748b;
}

.aa-bars {
	display: flex;
	flex-direction: row;
	align-items: flex-end;
	height: 260rpx;
	gap: 8rpx;
}

.aa-col {
	flex: 1;
	min-width: 0;
	height: 100%;
	display: flex;
	flex-direction: column;
}

.aa-col-bars {
	flex: 1;
	display: flex;
	flex-direction: row;
	align-items: flex-end;
	justify-content: center;
	gap: 4rpx;
}

.aa-bar-wrap {
	flex: 1;
	max-width: 48rpx;
	height: 100%;
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
	align-items: center;
}

.aa-bar-val {
	font-size: 18rpx;
	color: #64748b;
	margin-bottom: 4rpx;
	white-space: nowrap;
}

.aa-bar {
	width: 100%;
	border-radius: 8rpx 8rpx 0 0;
	min-height: 6rpx;
	transition: height 0.4s ease;
}

.aa-col-label {
	margin-top: 8rpx;
	font-size: 19rpx;
	color: #64748b;
	text-align: center;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.aa-hbars {
	display: flex;
	flex-direction: column;
	gap: 12rpx;
}

.aa-hbar {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
}

.aa-hbar-label {
	width: 150rpx;
	flex-shrink: 0;
	font-size: 21rpx;
	color: #334155;
	text-align: right;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.aa-hbar-track {
	flex: 1;
	height: 22rpx;
	border-radius: 11rpx;
	background: #f1f5f9;
	overflow: hidden;
}

.aa-hbar-fill {
	height: 100%;
	border-radius: 11rpx;
	transition: width 0.4s ease;
}

.aa-hbar-val {
	width: 110rpx;
	flex-shrink: 0;
	font-size: 20rpx;
	color: #0f172a;
	font-weight: 600;
}

.aa-cursor {
	width: 14rpx;
	height: 30rpx;
	border-radius: 3rpx;
	background: #2b6eff;
	animation: aa-blink 0.9s step-end infinite;
}

@keyframes aa-blink {
	50% { opacity: 0; }
}

.aa--large .aa-run { font-size: 31rpx; }
.aa--large .aa-run--quote { font-size: 27rpx; }
.aa--large .aa-td { font-size: 26rpx; }
.aa--large .aa-kpi-value { font-size: 40rpx; }
</style>
