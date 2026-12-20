<template>
	<view :class="rootClass" :style="cardStyle">
		<view v-if="state.loading" class="widget-loading">
			<view class="widget-loading__line" />
			<view class="widget-loading__line widget-loading__line--short" />
		</view>
		<view v-else-if="state.error && state.refused" class="widget-error widget-error--refused">
			<text class="widget-head__title">{{ widget.title || '未命名组件' }}</text>
			<text class="widget-error__text">{{ state.error }}</text>
		</view>
		<view v-else-if="state.error" class="widget-error" @click="emit('retry')">
			<text class="widget-error__text">{{ state.error }}</text>
			<text class="widget-error__retry">点击重试</text>
		</view>

		<template v-else-if="widget.widgetType === 'metric'">
			<text class="widget-head__title">{{ widget.title || '未命名组件' }}</text>
			<view v-if="!metricItems.length" class="widget-empty"><text>暂无指标数据</text></view>
			<view v-else class="metric-body" :style="metricBodyStyle">
				<view v-if="metricItems.length === 1" class="metric-single">
					<text class="metric-value" :style="metricValueStyle">{{ displayMetric(metricItems[0]) }}</text>
					<text
						v-if="trendOf(metricItems[0])"
						class="metric-trend"
						:class="trendOf(metricItems[0]).up ? 'is-up' : 'is-down'"
					>{{ trendOf(metricItems[0]).text }}</text>
				</view>
				<view v-else class="metric-multi">
					<view
						v-for="(item, index) in metricItems"
						:key="`${item.name}-${index}`"
						class="metric-multi__item"
					>
						<text class="metric-label" :style="metricLabelStyle">{{ item.name }}</text>
						<text class="metric-value" :style="metricValueStyle">{{ displayMetric(item) }}</text>
						<text
							v-if="trendOf(item)"
							class="metric-trend"
							:class="trendOf(item).up ? 'is-up' : 'is-down'"
						>{{ trendOf(item).text }}</text>
					</view>
				</view>
			</view>
		</template>

		<template v-else-if="widget.widgetType === 'text'">
			<view class="text-block" :style="textBlockStyle">
				<text class="text-block__content" :style="textContentStyle">{{ textContent }}</text>
			</view>
		</template>

		<template v-else-if="widget.widgetType === 'clock'">
			<view class="clock-block" :style="clockBlockStyle">
				<text class="clock-line" :style="clockTextStyle">{{ clockText }}</text>
			</view>
		</template>

		<template v-else-if="widget.widgetType === 'counter' || widget.widgetType === 'countdown'">
			<view class="counter-body" :style="counterAlignStyle">
				<text class="counter-title" :style="counterAlignStyle">{{ widget.title || '未命名组件' }}</text>
				<view class="counter-main" :style="counterMainStyle">
					<text class="counter-primary" :style="counterPrimaryViewStyle">{{ counterView.primaryText }}</text>
					<text v-if="counterView.secondaryText" class="counter-secondary">{{ counterView.secondaryText }}</text>
				</view>
				<text v-if="counterView.ruleHint" class="counter-hint" :style="counterAlignStyle">{{ counterView.ruleHint }}</text>
			</view>
		</template>

		<template v-else-if="widget.widgetType === 'progress'">
			<view class="widget-head">
				<text class="widget-head__title">{{ widget.title }}</text>
			</view>
			<view v-if="!progressResult.items.length" class="widget-empty">
				<text>{{ progressEmptyText }}</text>
			</view>
			<DashboardProgressView
				v-else
				:items="progressResult.items"
				:total-count="progressResult.totalCount"
				:widget="widget"
				:options="progressViewOptions"
			/>
		</template>

		<template v-else-if="widget.widgetType === 'ranking'">
			<view class="widget-head" @click="onOpen">
				<text class="widget-head__title">{{ widget.title }}</text>
				<text class="widget-head__more">查看</text>
			</view>
			<DashboardRankView :items="rankItems" :widget="widget" :theme="theme" />
		</template>

		<template v-else-if="isChart">
			<view class="widget-head" @click="onOpen">
				<text class="widget-head__title">{{ widget.title }}</text>
				<text class="widget-head__more">查看</text>
			</view>
			<view @click="onOpen">
				<DashboardChart
					:chart-id="widget.widgetId"
					:type="widget.widgetType"
					:widget="widget"
					:categories="chartModel.categories"
					:series="chartModel.series"
					:colors="chartColors"
					:height="200"
					:background="chartCardStyle.background"
					:font-color="chartRenderOptions.fontColor"
					:show-center="pieCenterDisplay.show"
					:center-main="pieCenterDisplay.main"
					:center-sub="pieCenterDisplay.sub"
					:show-legend="chartRenderOptions.showLegend"
					:show-data-label="chartRenderOptions.showDataLabel"
					:bar-mode="chartRenderOptions.barMode"
					:line-smooth="chartRenderOptions.lineSmooth"
					:line-area="chartRenderOptions.lineArea"
					:line-width="chartRenderOptions.lineWidth"
					:line-point="chartRenderOptions.linePoint"
					:pie-type="chartRenderOptions.pieType"
					:y-axis-min="chartRenderOptions.yAxisMin"
					:y-axis-max="chartRenderOptions.yAxisMax"
					:split-number="chartRenderOptions.splitNumber"
					:percent-axis="chartRenderOptions.percentAxis"
				/>
			</view>
		</template>

		<template v-else-if="widget.widgetType === 'table'">
			<view class="widget-head">
				<text class="widget-head__title">{{ widget.title }}</text>
			</view>
			<view v-if="!tableHasApiColumns" class="widget-empty">
				<text>{{ tableEmptyText }}</text>
			</view>
			<DashboardTableView
				v-else
				:widget="widget"
				:result="viewState.result || emptyResult()"
				:options="tableViewOptions"
			/>
		</template>

		<template v-else>
			<text class="widget-head__title">{{ widget.title }}</text>
			<text class="widget-empty">移动端暂不支持该组件</text>
		</template>
		<!-- 网关说明有些数没显示（只给总合计等），和电脑端图表下的提示一样 -->
		<text v-if="state.notice && !state.loading && !state.error" class="widget-notice">{{ state.notice }}</text>
	</view>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import DashboardChart from './DashboardChart.vue'
import DashboardProgressView from './DashboardProgressView.vue'
import DashboardRankView from './DashboardRankView.vue'
import DashboardTableView from './DashboardTableView.vue'
import { formatBeijingClock, readCounterConfig, computeCounter } from './clock-counter.js'
import { resolveChartPalette } from './chart-render.js'
import {
	canOpenDetail,
	emptyResult,
	formatMetricValue,
	formatTrend,
	resolveProgressResult,
	resolveRankItems,
	resolveRankPreviewLimit,
	resolveChartRenderOptions,
	resolveChartCardStyle,
	resolvePieCenterDisplay,
	metricChangeFromSeries,
	resolveClockViewStyle,
	resolveCounterCardStyle,
	resolveCounterPrimaryStyle,
	resolveMetricCardStyle,
	resolveMetricViewStyle,
	resolveProgressViewOptions,
	resolveTableViewOptions,
	resolveTextViewStyle,
	formatTableEmptyHint,
	formatProgressEmptyHint,
	toChartModel
} from './dashboard-display.js'

const emit = defineEmits(['retry', 'open'])

const props = defineProps({
	widget: { type: Object, required: true },
	state: { type: Object, default: () => ({ loading: false, error: '', result: null }) },
	theme: { type: Object, required: true },
	compact: { type: Boolean, default: false },
	accentIndex: { type: Number, default: 0 },
	showConfigHints: { type: Boolean, default: false }
})

const now = ref(Date.now())
let clockDelay = null
let clockTimer = null

const viewState = computed(() => props.state || { loading: false, error: '', result: null })
const isChart = computed(() => ['bar', 'line', 'pie'].includes(props.widget.widgetType))
const rootClass = computed(() => {
	const type = props.widget.widgetType
	if (type === 'text' || type === 'clock') return 'text-widget'
	if (type === 'table') return 'table-widget'
	return 'widget-card'
})

const cardStyle = computed(() => {
	const type = props.widget.widgetType
	if (type === 'text' || type === 'clock') return {}
	if (type === 'table') return resolveChartCardStyle(props.widget.style || {}, props.theme)
	if (type === 'progress') return resolveProgressViewOptions(props.widget, props.theme)
	if (type === 'counter' || type === 'countdown') {
		return resolveCounterCardStyle(props.widget.style || {}, props.theme)
	}
	if (type === 'metric') {
		return resolveMetricCardStyle(props.widget.style || {}, props.theme)
	}
	if (['bar', 'line', 'pie', 'ranking', 'progress'].includes(type)) {
		return resolveChartCardStyle(props.widget.style || {}, props.theme)
	}
	return {
		color: props.theme.fontColor,
		background: props.theme.cardBackground,
		borderRadius: `${props.theme.radius}px`,
		border: props.theme.borderColor ? `1px solid ${props.theme.borderColor}` : 'none',
		boxShadow: props.theme.shadow ? '0 8rpx 24rpx rgba(31, 56, 88, 0.06)' : 'none'
	}
})

const chartCardStyle = computed(() => resolveChartCardStyle(props.widget.style || {}, props.theme))

const metricItems = computed(() => {
	const result = viewState.value.result
	const metrics = props.widget.dataBinding?.metrics || []
	const items = result?.items || []
	if (items.length) {
		return items.slice(0, 3).map((item, index) => {
			const series = result?.series?.[index]
				|| result?.series?.find((entry) => entry.fieldId && entry.fieldId === metrics[index]?.fieldId)
			return {
				...item,
				name: item.name || metrics[index]?.alias || metrics[index]?.fieldName || metrics[index]?.name || props.widget.title,
				format: item.format || metrics[index]?.format || '',
				calculation: metrics[index]?.calculation || item.calculation || '',
				trend: item.trend ?? metricChangeFromSeries(series)
			}
		})
	}
	if (result && result.value !== undefined && result.value !== null) {
		return [{
			name: props.widget.title,
			value: result.value,
			trend: result.trend,
			format: metrics[0]?.format || '',
			calculation: metrics[0]?.calculation || ''
		}]
	}
	return []
})

const metricViewStyle = computed(() => resolveMetricViewStyle(props.widget.style || {}, props.theme, { compact: props.compact }))
const metricBodyStyle = computed(() => ({
	color: metricViewStyle.value.color,
	textAlign: metricViewStyle.value.textAlign
}))
const metricValueStyle = computed(() => ({
	fontSize: metricViewStyle.value.valueSize,
	color: metricViewStyle.value.color,
	fontWeight: '700',
	lineHeight: '1.15'
}))
const metricLabelStyle = computed(() => ({
	fontSize: metricViewStyle.value.labelSize,
	color: metricViewStyle.value.color,
	lineHeight: '1.4'
}))

const chartModel = computed(() => toChartModel(viewState.value.result || emptyResult(), props.widget))
const chartColors = computed(() => {
	const custom = props.widget.style?.colors || props.widget.style?.palette
	if (Array.isArray(custom) && custom.length) return custom
	return resolveChartPalette(props.widget.style?.colorScheme)
})
const chartRenderOptions = computed(() => resolveChartRenderOptions(props.widget, props.theme))
const pieTotal = computed(() => {
	const raw = viewState.value.result?.series?.[0]?.data || chartModel.value.series?.[0]?.data || []
	return raw.reduce((sum, value) => sum + (Number(value) || 0), 0)
})
const pieCenterDisplay = computed(() => resolvePieCenterDisplay(props.widget, pieTotal.value))
const rankAllItems = computed(() => resolveRankItems(viewState.value.result || emptyResult(), props.widget))
const rankItems = computed(() => rankAllItems.value.slice(0, resolveRankPreviewLimit(props.widget)))

const progressResult = computed(() => resolveProgressResult(viewState.value.result || emptyResult(), props.widget))
const progressViewOptions = computed(() => resolveProgressViewOptions(props.widget, props.theme))
const progressEmptyText = computed(() => formatProgressEmptyHint(
	props.widget,
	viewState.value.result || emptyResult()
))

const tableViewOptions = computed(() => resolveTableViewOptions(props.widget, props.theme))
const tableResultColumns = computed(() => viewState.value.result?.columns || [])
const tableHasRows = computed(() => (viewState.value.result?.rows || []).length > 0)
/** PC：columns.length > 0 即渲染表格（允许空 tbody） */
const tableHasApiColumns = computed(() => tableResultColumns.value.length > 0)
const tableEmptyText = computed(() => formatTableEmptyHint(
	viewState.value.result || {},
	props.widget,
	viewState.value.result?._queryMeta || {},
	{
		usePcEmptyOrder: true,
		loading: viewState.value.loading,
		error: viewState.value.error || '',
		showConfigHints: props.showConfigHints
	}
))

const clockText = computed(() => formatBeijingClock(now.value, props.widget.style || {}))
const clockBlockStyle = computed(() => resolveClockViewStyle(props.widget.style || {}, props.theme))
const clockTextStyle = computed(() => ({
	fontSize: clockBlockStyle.value.fontSize,
	fontWeight: clockBlockStyle.value.fontWeight,
	color: clockBlockStyle.value.color,
	textAlign: clockBlockStyle.value.textAlign,
	lineHeight: clockBlockStyle.value.lineHeight
}))
const counterPrimaryStyle = computed(() => resolveCounterPrimaryStyle(props.widget.style || {}, props.theme))
const counterAlignStyle = computed(() => ({
	textAlign: counterPrimaryStyle.value.textAlign
}))
const counterMainStyle = computed(() => {
	const align = counterPrimaryStyle.value.textAlign
	return {
		justifyContent: align === 'left' ? 'flex-start' : align === 'right' ? 'flex-end' : 'center'
	}
})
const textContent = computed(() => props.widget.content || props.widget.title || '请输入文本')
const textBlockStyle = computed(() => resolveTextViewStyle(props.widget.style || {}, props.theme))
const textContentStyle = computed(() => ({
	fontSize: textBlockStyle.value.fontSize,
	fontWeight: textBlockStyle.value.fontWeight,
	color: textBlockStyle.value.color,
	textAlign: textBlockStyle.value.textAlign,
	lineHeight: textBlockStyle.value.lineHeight
}))
const counterView = computed(() => computeCounter(
	readCounterConfig(props.widget.style || {}, props.widget.widgetType),
	now.value
))
const counterPrimaryViewStyle = computed(() => ({
	...counterPrimaryStyle.value,
	color: counterView.value.expired ? '#ef4444' : counterPrimaryStyle.value.color
}))

function trendOf(item) {
	return formatTrend(item?.trend)
}

function displayMetric(item) {
	return formatMetricValue(item?.value, props.widget.style || {}, item)
}

function onOpen() {
	if (!canOpenDetail(props.widget)) return
	emit('open')
}

onMounted(() => {
	const type = props.widget.widgetType
	if (type !== 'clock' && type !== 'counter' && type !== 'countdown') return
	const tick = () => {
		now.value = Date.now()
	}
	clockDelay = setTimeout(() => {
		tick()
		clockTimer = setInterval(tick, 1000)
	}, 1000 - (Date.now() % 1000))
})

onUnmounted(() => {
	if (clockDelay) clearTimeout(clockDelay)
	if (clockTimer) clearInterval(clockTimer)
})
</script>

<style scoped>
.widget-card,
.table-widget,
.text-widget {
	width: 100%;
	margin-bottom: 20rpx;
	box-sizing: border-box;
}

.table-widget {
	padding: 28rpx;
}

.text-widget {
	margin-bottom: 8rpx;
	padding: 0;
	background: transparent;
	border: none;
	box-shadow: none;
}

.text-block {
	display: flex;
	width: 100%;
	box-sizing: border-box;
}

.text-block__content {
	width: 100%;
	white-space: pre-wrap;
	word-break: break-word;
}

.clock-block {
	display: flex;
	width: 100%;
	box-sizing: border-box;
	overflow: hidden;
}

.clock-line {
	display: block;
	width: 100%;
	overflow: hidden;
	white-space: nowrap;
	text-overflow: ellipsis;
}

.counter-body {
	width: 100%;
}

.counter-title {
	display: block;
	width: 100%;
	margin-bottom: 8rpx;
	font-size: 28rpx;
	font-weight: 600;
	line-height: 1.4;
}

.counter-main {
	display: flex;
	flex-direction: row;
	align-items: baseline;
	width: 100%;
}

.counter-primary {
	line-height: 1.2;
}

.counter-secondary {
	margin-left: 6rpx;
	font-size: 24rpx;
	line-height: 1.2;
}

.counter-hint {
	display: block;
	width: 100%;
	margin-top: 8rpx;
	font-size: 24rpx;
	line-height: 1.4;
}

.widget-card {
	padding: 28rpx;
}

.widget-head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 16rpx;
	margin-bottom: 20rpx;
}

.widget-head__title {
	font-size: 30rpx;
	font-weight: 600;
	line-height: 1.4;
}

.widget-head__more {
	flex-shrink: 0;
	font-size: 24rpx;
	color: #64748b;
}

.widget-loading__line {
	height: 28rpx;
	border-radius: 12rpx;
	background: #eef2f7;
	margin-bottom: 16rpx;
}

.widget-loading__line--short {
	width: 48%;
	margin-bottom: 0;
}

.widget-error,
.widget-empty {
	padding: 24rpx 0;
	text-align: center;
}

.widget-error__text,
.widget-empty {
	font-size: 26rpx;
	color: #94a3b8;
}

.widget-error__retry {
	display: block;
	margin-top: 8rpx;
	font-size: 26rpx;
	color: #2563eb;
}

.widget-error--refused {
	text-align: left;
	padding-top: 0;
}

.widget-error--refused .widget-head__title {
	display: block;
	margin-bottom: 12rpx;
}

.widget-notice {
	display: block;
	margin-top: 12rpx;
	font-size: 22rpx;
	line-height: 1.5;
	color: #94a3b8;
}

.metric-body {
	width: 100%;
	background: transparent;
}

.metric-single,
.metric-multi__item {
	display: flex;
	flex-direction: column;
	align-items: center;
	text-align: center;
}

.metric-multi {
	display: flex;
	flex-direction: row;
	justify-content: center;
	align-items: flex-start;
	gap: 24rpx;
	width: 100%;
}

.metric-multi__item {
	flex: 1;
	min-width: 0;
}

.metric-label {
	display: block;
	margin-bottom: 8rpx;
	width: 100%;
}

.metric-value {
	display: block;
	width: 100%;
}

.metric-trend {
	display: block;
	margin-top: 8rpx;
	font-size: 24rpx;
	line-height: 1.4;
}

.metric-trend.is-up { color: #16a34a; }
.metric-trend.is-down { color: #ef4444; }

.record__label,
.progress-meta,
.clock-date {
	font-size: 24rpx;
	color: #64748b;
}

.progress-percent {
	font-size: 28rpx;
	font-weight: 600;
	color: #2563eb;
}

.progress-track {
	height: 16rpx;
	border-radius: 999rpx;
	background: #e8eef7;
	overflow: hidden;
}

.progress-fill {
	height: 100%;
	border-radius: 999rpx;
}

.progress-meta {
	display: block;
	margin-top: 12rpx;
}

.table-search {
	display: flex;
	align-items: center;
	gap: 8rpx;
	height: 72rpx;
	padding: 0 20rpx;
	margin-bottom: 16rpx;
	border-radius: 16rpx;
	background: #fff;
	box-sizing: border-box;
}

.table-search__icon {
	color: #94a3b8;
	font-size: 28rpx;
}

.table-search__input {
	flex: 1;
	font-size: 26rpx;
	height: 72rpx;
}

.record {
	background: #fff;
	border-radius: 20rpx;
	padding: 24rpx;
	margin-bottom: 16rpx;
	box-shadow: 0 8rpx 24rpx rgba(31, 56, 88, 0.06);
	box-sizing: border-box;
}

.record__title {
	display: block;
	font-size: 30rpx;
	font-weight: 600;
	margin-bottom: 16rpx;
}

.record__grid,
.record__emphasis {
	display: flex;
	flex-wrap: wrap;
	gap: 16rpx 12rpx;
}

.record__cell,
.record__em-item {
	width: 31%;
	min-width: 0;
}

.record__value,
.record__em {
	display: block;
	margin-top: 4rpx;
	font-size: 28rpx;
	font-weight: 600;
}

.record__em {
	font-size: 34rpx;
	color: #2563eb;
}

.record__emphasis {
	margin-top: 16rpx;
	padding-top: 16rpx;
	border-top: 1rpx solid #eef2f7;
}

.pager {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12rpx;
	padding: 8rpx 0 12rpx;
}

.table-foot {
	display: block;
	margin-top: 16rpx;
	font-size: 24rpx;
	color: #94a3b8;
	text-align: center;
}

.pager__total {
	font-size: 24rpx;
	color: #64748b;
	flex-shrink: 0;
}

.pager__pages {
	display: flex;
	align-items: center;
	gap: 8rpx;
}

.pager__nav,
.pager__num {
	min-width: 52rpx;
	height: 52rpx;
	padding: 0 8rpx;
	border-radius: 12rpx;
	background: #fff;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 24rpx;
	color: #334155;
	box-sizing: border-box;
}

.pager__num.is-active {
	background: #2563eb;
	color: #fff;
}

.pager__nav.is-disabled {
	opacity: 0.35;
}

.pager__num.is-ellipsis {
	background: transparent;
}
</style>
