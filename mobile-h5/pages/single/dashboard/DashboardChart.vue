<template>

	<view class="dash-chart">

		<view v-if="!hasData" class="dash-chart__empty">

			<text class="dash-chart__empty-text">暂无数据</text>

		</view>

		<template v-else-if="type === 'bar'">

			<view class="bar-layout">

				<view class="bar-y-axis-col">

					<view class="bar-y-axis">

						<text

							v-for="tick in valueAxisExtent.tickValues"

							:key="`y-${tick}`"

							class="bar-y-axis__label"

							:style="yAxisLabelStyle(tick)"

						>{{ formatAxisTick(tick) }}</text>

					</view>

					<view class="bar-y-axis-spacer" />

				</view>

				<view class="bar-scroll-wrap">

					<view v-if="barScrollable && canScrollLeft" class="bar-scroll-fade bar-scroll-fade--left" :style="barScrollFadeStyle('left')" />

					<view v-if="barScrollable && canScrollRight" class="bar-scroll-fade bar-scroll-fade--right" :style="barScrollFadeStyle('right')" />

					<view

						v-if="barScrollable && canScrollLeft"

						class="bar-scroll-btn bar-scroll-btn--left"

						@click.stop="scrollBar('left')"

					>

						<text class="bar-scroll-btn__icon">‹</text>

					</view>

					<view

						v-if="barScrollable && canScrollRight"

						class="bar-scroll-btn bar-scroll-btn--right"

						@click.stop="scrollBar('right')"

					>

						<text class="bar-scroll-btn__icon">›</text>

					</view>

					<scroll-view

						scroll-x

						class="bar-scroll"

						:show-scrollbar="false"

						:scroll-left="barScrollLeft"

						scroll-with-animation

						@scroll="onBarScroll"

					>

						<view class="bar-plot-wrap" :style="barPlotStyle">

							<view class="bar-plot-area">

								<view class="bar-grid">

									<view

										v-for="tick in valueAxisExtent.tickValues"

										:key="`grid-${tick}`"

										class="bar-grid__line"

										:style="{ bottom: axisPercent(tick) }"

									/>

								</view>

								<view class="bar-plot" :class="{ 'bar-plot--spread': !barScrollable }">

									<view v-for="(category, index) in categories" :key="`${category}-${index}`" class="bar-col">

										<view v-if="useStack" class="bar-col__stack">

											<view

												v-for="(item, seriesIndex) in series"

												:key="`${item.name}-${seriesIndex}`"

												class="bar-col__segment"

												:style="stackSegmentStyle(seriesIndex, index)"

											/>

										</view>

										<view v-else class="bar-col__bars">

											<view

												v-for="(item, seriesIndex) in series"

												:key="`${item.name}-${seriesIndex}`"

												class="bar-col__bar-wrap"

											>

												<text v-if="showDataLabel" class="bar-col__value">{{ formatValue(item.data?.[index], item) }}</text>

												<view

													class="bar-col__bar"

													:style="{ height: barHeight(seriesIndex, index), background: seriesColor(item, seriesIndex) }"

												/>

											</view>

										</view>

										<text v-if="showDataLabel && useStack" class="bar-col__value bar-col__value--stack">{{ stackTopLabel(index) }}</text>

									</view>

								</view>

							</view>

							<view class="bar-labels" :class="{ 'bar-labels--spread': !barScrollable }">

								<text

									v-for="(category, index) in categories"

									:key="`label-${category}-${index}`"

									class="bar-labels__item"

								>{{ shortCategory(category) }}</text>

							</view>

						</view>

					</scroll-view>

				</view>

			</view>

			<view v-if="barScrollable" class="bar-scroll-hint">

				<text class="bar-scroll-hint__text">左右滑动查看更多 · 共 {{ categories.length }} 项</text>

			</view>

			<view v-if="showLegend && series.length > 1" class="dash-legend">

				<view v-for="(item, index) in series" :key="item.name" class="dash-legend__item">

					<view class="dash-legend__dot" :style="{ background: seriesColor(item, index) }" />

					<text class="dash-legend__text">{{ item.name }}</text>

				</view>

			</view>

		</template>

		<template v-else-if="type === 'pie'">

			<view class="pie-layout">

				<!-- #ifdef H5 -->

				<image class="pie-image" :src="pieUri" mode="widthFix" />

				<!-- #endif -->

				<!-- #ifndef H5 -->

				<view :id="boxId" class="pie-canvas-box">

					<canvas

						:canvas-id="canvasId"

						:id="canvasId"

						class="chart-canvas"

						:style="{ width: canvasWidth + 'px', height: canvasWidth + 'px' }"

					/>

				</view>

				<!-- #endif -->

				<view v-if="showLegend" class="dash-legend dash-legend--pie">

					<view v-for="item in pieLegend" :key="item.name" class="dash-legend__item">

						<view class="dash-legend__dot" :style="{ background: item.color }" />

						<text class="dash-legend__text">{{ item.name }}</text>

						<text class="dash-legend__extra">{{ item.extra }}</text>

					</view>

				</view>

			</view>

		</template>

		<template v-else>

			<!-- #ifdef H5 -->

			<image class="chart-image" :src="lineUri" mode="widthFix" />

			<!-- #endif -->

			<!-- #ifndef H5 -->

			<view :id="boxId" class="line-box" :style="{ height: height + 'px' }">

				<canvas

					:canvas-id="canvasId"

					:id="canvasId"

					class="chart-canvas"

					:style="{ width: canvasWidth + 'px', height: height + 'px' }"

				/>

			</view>

			<!-- #endif -->

			<view v-if="showLegend && series.length" class="dash-legend">

				<view v-for="(item, index) in series" :key="`${item.name}-${index}`" class="dash-legend__item">

					<view class="dash-legend__dot" :style="{ background: seriesColor(item, index) }" />

					<text class="dash-legend__text">{{ item.name }}</text>

				</view>

			</view>

		</template>

	</view>

</template>



<script setup>

import { computed, getCurrentInstance, nextTick, onMounted, ref, watch } from 'vue'

import {

	CHART_COLORS,

	buildLineSvg,

	buildPieSvg,

	computeValueAxisExtent,

	drawLineCanvas,

	drawPieCanvas,

	formatAxis,

	resolveValueAxisOptions,

	svgToDataUri

} from './chart-render.js'

import { formatChartValue, formatPiePercent } from './dashboard-display.js'



const props = defineProps({

	chartId: { type: String, default: 'chart' },

	type: { type: String, default: 'line' },

	widget: { type: Object, default: null },

	categories: { type: Array, default: () => [] },

	series: { type: Array, default: () => [] },

	colors: { type: Array, default: () => CHART_COLORS },

	height: { type: Number, default: 200 },

	background: { type: String, default: '#ffffff' },

	fontColor: { type: String, default: '#64748b' },

	centerLabel: { type: String, default: '合计' },

	showCenter: { type: Boolean, default: true },

	centerMain: { type: String, default: '' },

	centerSub: { type: String, default: '' },

	showLegend: { type: Boolean, default: true },

	showDataLabel: { type: Boolean, default: false },

	barMode: { type: String, default: 'normal' },

	lineSmooth: { type: Boolean, default: true },

	lineArea: { type: Boolean, default: false },

	lineWidth: { type: Number, default: 2 },

	linePoint: { type: Boolean, default: true },

	pieType: { type: String, default: 'donut' },

	yAxisMin: { type: [Number, String], default: undefined },

	yAxisMax: { type: [Number, String], default: undefined },

	splitNumber: { type: Number, default: 5 },

	percentAxis: { type: Boolean, default: false }

})



const instance = getCurrentInstance()

const safeId = computed(() => String(props.chartId || 'chart').replace(/[^a-zA-Z0-9]/g, '') || 'chart')

const canvasId = computed(() => `dc${safeId.value}`)

const boxId = computed(() => `box${safeId.value}`)

const canvasWidth = ref(320)

const BAR_COL_WIDTH_RPX = 88

const BAR_COL_GAP_RPX = 12

const barScrollLeft = ref(0)

const barScrollable = ref(false)

const canScrollLeft = ref(false)

const canScrollRight = ref(false)

const barScrollStep = ref(200)

const barMaxScrollLeft = ref(0)



const useStack = computed(() => {

	const mode = String(props.barMode || 'normal').toLowerCase()

	return props.series.length > 1 && (mode === 'stack' || mode === 'percent_stack')

})



const hasData = computed(() => {

	if (props.type === 'pie') {

		return (props.series[0]?.data || []).some((value) => Number(value) > 0) || props.categories.length > 0

	}

	return props.categories.length > 0 && props.series.some((item) => (item.data || []).length)

})



const valueAxisOptions = computed(() => resolveValueAxisOptions({

	yAxisMin: props.yAxisMin,

	yAxisMax: props.yAxisMax,

	splitNumber: props.splitNumber,

	percentMode: props.percentAxis || String(props.barMode || '').toLowerCase() === 'percent_stack',

	chartKind: props.type === 'bar' ? 'bar' : 'line'

}))



const chartAxisValues = computed(() => {

	if (valueAxisOptions.value.percentMode) return [0, 100]

	if (props.type === 'bar' && useStack.value) {

		return props.categories.map((_, index) => categoryTotal(index))

	}

	return props.series.flatMap((item) => (item.data || []).map((value) => Number(value) || 0))

})



const valueAxisExtent = computed(() => computeValueAxisExtent(chartAxisValues.value, valueAxisOptions.value))



const barMin = computed(() => Number(valueAxisExtent.value.min) || 0)

const barMax = computed(() => Math.max(valueAxisExtent.value.max || 1, 1))

const barSpan = computed(() => Math.max(barMax.value - barMin.value, 1))



const barPlotStyle = computed(() => {

	const count = props.categories.length

	if (count <= 0) return {}

	const col = uni.upx2px(BAR_COL_WIDTH_RPX)

	const gap = uni.upx2px(BAR_COL_GAP_RPX)

	const padding = uni.upx2px(24)

	const contentWidth = count * col + Math.max(0, count - 1) * gap + padding

	return {

		width: `${contentWidth}px`,

		minWidth: '100%'

	}

})



const formatTick = (value) => {

	if (!props.widget) return String(value ?? '')

	const metric = props.widget.dataBinding?.metrics?.[0] || {}

	return formatChartValue(value, props.widget, { metric, calculation: metric.calculation || props.series[0]?.calculation })

}



function formatAxisTick(value) {

	return formatAxis(value)

}



function axisPercent(value) {

	const ratio = (Number(value) - barMin.value) / barSpan.value

	return `${Math.max(0, Math.min(100, ratio * 100))}%`

}



function yAxisLabelStyle(tick) {

	return {

		bottom: axisPercent(tick),

		transform: 'translateY(50%)'

	}

}



const lineUri = computed(() => svgToDataUri(buildLineSvg({

	categories: props.categories,

	series: props.series,

	colors: props.colors,

	fontColor: props.fontColor,

	smooth: props.lineSmooth,

	area: props.lineArea,

	lineWidth: props.lineWidth,

	showPoint: props.linePoint,

	formatTick,

	axisOptions: valueAxisOptions.value

})))



const pieCenterMain = computed(() => props.centerMain || props.centerLabel || '')

const pieCenterSub = computed(() => props.centerSub || '')



const pieUri = computed(() => svgToDataUri(buildPieSvg({

	categories: props.categories,

	series: props.series,

	colors: props.colors,

	fontColor: props.fontColor === '#64748b' ? '#1f2937' : props.fontColor,

	showCenter: props.showCenter,

	centerMain: pieCenterMain.value,

	centerSub: pieCenterSub.value,

	pieType: props.pieType

})))



const pieLegend = computed(() => {

	const data = props.series[0]?.data || []

	const total = data.reduce((sum, value) => sum + (Number(value) || 0), 0) || 1

	const metric = props.widget?.dataBinding?.metrics?.[0] || {}

	return props.categories.map((name, index) => {

		const value = Number(data[index]) || 0

		return {

			name,

			color: props.colors[index % props.colors.length] || CHART_COLORS[index % CHART_COLORS.length],

			extra: `${formatValue(value, { calculation: metric.calculation })}  ${formatPiePercent(value, total)}`

		}

	})

})



function formatValue(value, seriesItem = {}) {

	if (!props.widget) return String(value ?? '')

	const metrics = props.widget.dataBinding?.metrics || []

	const metric = metrics.find((item) => item.fieldId && item.fieldId === seriesItem.fieldId) || metrics[0] || {}

	return formatChartValue(value, props.widget, {

		metric,

		calculation: seriesItem.calculation || metric.calculation

	})

}



function seriesColor(item, index) {

	return item?.color || props.colors[index % props.colors.length] || CHART_COLORS[index % CHART_COLORS.length]

}



function categoryTotal(categoryIndex) {

	return props.series.reduce((sum, item) => sum + (Number(item.data?.[categoryIndex]) || 0), 0)

}



function barHeight(seriesIndex, categoryIndex) {

	const value = Number(props.series[seriesIndex]?.data?.[categoryIndex]) || 0

	if (value <= barMin.value) return '0%'

	const ratio = (value - barMin.value) / barSpan.value

	return `${Math.max(ratio * 100, value > barMin.value ? 4 : 0)}%`

}



function stackSegmentStyle(seriesIndex, categoryIndex) {
	const value = Number(props.series[seriesIndex]?.data?.[categoryIndex]) || 0
	const total = categoryTotal(categoryIndex) || 1
	const percent = total > 0 ? (value / total) * 100 : 0
	return {
		height: `${percent}%`,
		background: seriesColor(props.series[seriesIndex], seriesIndex),
		width: '100%'
	}
}



function stackTopLabel(categoryIndex) {

	if (String(props.barMode || '').toLowerCase() === 'percent_stack') return '100%'

	const total = categoryTotal(categoryIndex)

	return formatValue(total, props.series[0] || {})

}



function shortCategory(value) {

	const text = String(value ?? '')

	return text.length > 6 ? `${text.slice(0, 6)}…` : text

}



function barScrollFadeStyle(side) {

	const color = props.background || '#ffffff'

	const angle = side === 'left' ? '90deg' : '270deg'

	return {

		background: `linear-gradient(${angle}, ${color} 0%, rgba(255, 255, 255, 0) 100%)`

	}

}



function updateBarScrollState(left) {

	canScrollLeft.value = left > 4

	canScrollRight.value = left < barMaxScrollLeft.value - 4

}



function measureBarScroll() {

	if (props.type !== 'bar' || !hasData.value) {

		barScrollable.value = false

		canScrollLeft.value = false

		canScrollRight.value = false

		return

	}

	nextTick(() => {

		setTimeout(() => {

			const proxy = instance?.proxy

			uni.createSelectorQuery()

				.in(proxy)

				.select('.bar-scroll')

				.boundingClientRect()

				.select('.bar-plot-wrap')

				.boundingClientRect()

				.exec((res) => {

					const viewport = res?.[0]

					const content = res?.[1]

					if (!viewport?.width || !content?.width) return

					const maxScroll = Math.max(0, content.width - viewport.width)

					barMaxScrollLeft.value = maxScroll

					barScrollable.value = maxScroll > 8

					barScrollStep.value = Math.max(

						uni.upx2px(BAR_COL_WIDTH_RPX + BAR_COL_GAP_RPX) * 2,

						Math.round(viewport.width * 0.55)

					)

					if (barScrollLeft.value > maxScroll) {

						barScrollLeft.value = maxScroll

					}

					updateBarScrollState(barScrollLeft.value)

				})

		}, 80)

	})

}



function onBarScroll(event) {

	const left = Number(event?.detail?.scrollLeft) || 0

	barScrollLeft.value = left

	updateBarScrollState(left)

}



function scrollBar(direction) {

	const delta = direction === 'right' ? barScrollStep.value : -barScrollStep.value

	const next = Math.max(0, Math.min(barMaxScrollLeft.value, barScrollLeft.value + delta))

	if (next === barScrollLeft.value) return

	barScrollLeft.value = next + (direction === 'right' ? 0.01 : -0.01)

	nextTick(() => {

		barScrollLeft.value = next

		updateBarScrollState(next)

	})

}



function scheduleDraw() {

	// #ifdef H5

	return

	// #endif

	if (props.type === 'bar' || !hasData.value) return

	nextTick(() => {

		setTimeout(measureAndDraw, 80)

	})

}



function measureAndDraw() {

	const proxy = instance?.proxy

	uni.createSelectorQuery()

		.in(proxy)

		.select(`#${boxId.value}`)

		.boundingClientRect((rect) => {

			if (!rect || rect.width < 10) return

			canvasWidth.value = rect.width

			nextTick(() => {

				const ctx = uni.createCanvasContext(canvasId.value, proxy)

				if (props.type === 'pie') {

					drawPieCanvas(ctx, {

						categories: props.categories,

						series: props.series,

						colors: props.colors,

						size: rect.width,

						fontColor: props.fontColor === '#64748b' ? '#1f2937' : props.fontColor,

						holeColor: props.background,

						showCenter: props.showCenter,

						centerMain: pieCenterMain.value,

						centerSub: pieCenterSub.value,

						pieType: props.pieType

					})

					return

				}

				drawLineCanvas(ctx, {

					categories: props.categories,

					series: props.series,

					colors: props.colors,

					width: rect.width,

					height: props.height,

					fontColor: props.fontColor,

					smooth: props.lineSmooth,

					area: props.lineArea,

					lineWidth: props.lineWidth,

					showPoint: props.linePoint,

					formatTick,

					axisOptions: valueAxisOptions.value

				})

			})

		})

		.exec()

}



onMounted(() => {

	scheduleDraw()

	measureBarScroll()

})



watch(

	() => [

		props.type,

		props.categories,

		props.series,

		props.showCenter,

		props.centerMain,

		props.centerSub,

		props.centerLabel,

		props.background,

		props.lineSmooth,

		props.lineArea,

		props.lineWidth,

		props.linePoint,

		props.pieType,

		props.barMode,

		props.showDataLabel,

		props.yAxisMin,

		props.yAxisMax,

		props.splitNumber,

		props.percentAxis

	],

	scheduleDraw,

	{ deep: true }

)



watch(

	() => [props.type, props.categories.length, props.series.length, hasData.value],

	() => {

		barScrollLeft.value = 0

		measureBarScroll()

	},

	{ deep: true }

)

</script>



<style scoped>

.dash-chart__empty {

	height: 220rpx;

	display: flex;

	align-items: center;

	justify-content: center;

}



.dash-chart__empty-text {

	font-size: 26rpx;

	color: #94a3b8;

}



.chart-image,

.pie-image {

	width: 100%;

	display: block;

}



.pie-image {

	width: 280rpx;

	flex-shrink: 0;

}



.pie-layout {

	display: flex;

	align-items: center;

	gap: 12rpx;

}



.pie-canvas-box,

.line-box {

	width: 100%;

}



.pie-canvas-box {

	width: 280rpx;

	flex-shrink: 0;

}



.chart-canvas {

	display: block;

}



.bar-layout {

	display: flex;

	align-items: stretch;

	width: 100%;

}



.bar-y-axis-col {

	flex-shrink: 0;

	width: 64rpx;

	display: flex;

	flex-direction: column;

}



.bar-y-axis {

	position: relative;

	flex-shrink: 0;

	width: 100%;

	height: 300rpx;

}



.bar-y-axis-spacer {

	flex-shrink: 0;

	height: 48rpx;

}



.bar-y-axis__label {

	position: absolute;

	right: 0;

	left: 0;

	font-size: 20rpx;

	color: #94a3b8;

	text-align: right;

	line-height: 1;

	padding-right: 8rpx;

	box-sizing: border-box;

}



.bar-scroll-wrap {

	position: relative;

	flex: 1;

	min-width: 0;

}



.bar-scroll {

	width: 100%;

	height: 348rpx;

	white-space: nowrap;

}



.bar-scroll-fade {

	position: absolute;

	top: 0;

	bottom: 48rpx;

	width: 56rpx;

	z-index: 2;

	pointer-events: none;

}



.bar-scroll-fade--left {

	left: 0;

}



.bar-scroll-fade--right {

	right: 0;

}



.bar-scroll-btn {

	position: absolute;

	top: 150rpx;

	z-index: 3;

	width: 44rpx;

	height: 44rpx;

	transform: translateY(-50%);

	border-radius: 999rpx;

	background: rgba(255, 255, 255, 0.96);

	box-shadow: 0 4rpx 16rpx rgba(15, 23, 42, 0.12);

	display: flex;

	align-items: center;

	justify-content: center;

}



.bar-scroll-btn--left {

	left: 4rpx;

}



.bar-scroll-btn--right {

	right: 4rpx;

}



.bar-scroll-btn__icon {

	font-size: 34rpx;

	line-height: 1;

	color: #64748b;

	font-weight: 600;

}



.bar-scroll-hint {

	margin-top: 12rpx;

	text-align: center;

}



.bar-scroll-hint__text {

	font-size: 22rpx;

	color: #94a3b8;

	line-height: 1.4;

}



.bar-plot-wrap {

	position: relative;

	min-width: 100%;

	box-sizing: border-box;

	padding-right: 8rpx;

}



.bar-plot-area {

	position: relative;

	height: 300rpx;

}



.bar-grid {

	position: absolute;

	left: 0;

	right: 0;

	top: 0;

	bottom: 0;

	pointer-events: none;

}



.bar-grid__line {

	position: absolute;

	left: 0;

	right: 0;

	height: 1rpx;

	background: #e5e7eb;

}



.bar-plot {

	position: relative;

	z-index: 1;

	height: 100%;

	min-width: 100%;

	display: flex;

	align-items: stretch;

	gap: 12rpx;

	box-sizing: border-box;

}



.bar-plot--spread {

	justify-content: space-between;

}



.bar-plot--spread .bar-col {

	flex: 1;

	width: auto;

	max-width: 120rpx;

}



.bar-col {

	flex: 0 0 88rpx;

	width: 88rpx;

	height: 100%;

	display: flex;

	flex-direction: column;

	align-items: center;

}



.bar-col__bars {

	flex: 1;

	width: 100%;

	display: flex;

	align-items: flex-end;

	justify-content: center;

	gap: 6rpx;

}



.bar-col__bar-wrap {

	flex: 1;

	height: 100%;

	display: flex;

	flex-direction: column;

	align-items: center;

	justify-content: flex-end;

	min-width: 18rpx;

}



.bar-col__stack {

	flex: 1;

	width: 36rpx;

	display: flex;

	flex-direction: column-reverse;

	justify-content: flex-start;

	border-radius: 10rpx 10rpx 0 0;

	overflow: hidden;

}



.bar-col__segment {

	width: 100%;

}



.bar-col__bar {

	width: 24rpx;

	border-radius: 12rpx 12rpx 0 0;

	min-height: 0;

}



.bar-col__value {

	font-size: 18rpx;

	color: #64748b;

	line-height: 1.2;

	margin-bottom: 4rpx;

	max-width: 72rpx;

	overflow: hidden;

	text-overflow: ellipsis;

	white-space: nowrap;

}



.bar-col__value--stack {

	margin-top: 6rpx;

	margin-bottom: 0;

}



.bar-labels {

	display: flex;

	align-items: flex-start;

	gap: 12rpx;

	height: 48rpx;

	padding-top: 8rpx;

	box-sizing: border-box;

}



.bar-labels--spread {

	justify-content: space-between;

}



.bar-labels--spread .bar-labels__item {

	flex: 1;

	width: auto;

	max-width: 120rpx;

}



.bar-labels__item {

	flex: 0 0 88rpx;

	width: 88rpx;

	font-size: 22rpx;

	color: #64748b;

	line-height: 1.2;

	text-align: center;

	overflow: hidden;

	text-overflow: ellipsis;

	white-space: nowrap;

}



.dash-legend {

	display: flex;

	flex-wrap: wrap;

	gap: 8rpx 20rpx;

	margin-top: 12rpx;

}



.dash-legend--pie {

	flex: 1;

	flex-direction: column;

	margin-top: 0;

	min-width: 0;

}



.dash-legend__item {

	display: flex;

	align-items: center;

	gap: 8rpx;

	min-width: 0;

}



.dash-legend__dot {

	width: 16rpx;

	height: 16rpx;

	border-radius: 8rpx;

	flex-shrink: 0;

}



.dash-legend__text,

.dash-legend__extra {

	font-size: 24rpx;

	color: #475569;

}



.dash-legend__extra {

	margin-left: auto;

	color: #64748b;

}

</style>


