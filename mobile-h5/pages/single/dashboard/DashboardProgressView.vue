<template>
	<view class="progress-view" :style="surfaceStyle">
		<view v-if="!items.length" class="progress-view__empty"><text>暂无进度数据</text></view>
		<view
			v-else-if="options.progressType === 'ring'"
			class="progress-ring-grid"
			:class="{ 'progress-ring-grid--single': items.length === 1 }"
		>
			<view
				v-for="(item, index) in items"
				:key="`${item.name}-${index}`"
				class="progress-ring-item"
			>
				<view class="progress-ring">
					<view class="progress-ring__donut" :style="[ringStyle(index, item), ringHoleStyle]">
						<text
							v-if="options.showPercent"
							class="progress-ring__text"
							:class="{ 'progress-ring__text--over': isOver(item), 'progress-ring__text--growth': item.isGrowth }"
						>{{ percentText(item) }}</text>
					</view>
				</view>
				<view class="progress-ring__detail">
					<text v-if="item.name" class="progress-item__name">{{ item.name }}</text>
					<text v-if="options.showCurrentValue" class="progress-ring__line">当前值 {{ formatValue(item.current, item) }}</text>
					<text v-if="options.showTargetValue" class="progress-ring__line">目标值 {{ formatValue(item.target, item, true) }}</text>
				</view>
			</view>
		</view>
		<template v-else>
			<view
				v-for="(item, index) in items"
				:key="`${item.name}-${index}`"
				class="progress-item"
			>
				<text v-if="item.name" class="progress-item__name">{{ item.name }}</text>
				<view class="progress-bar">
					<view class="progress-bar__track" :style="{ background: options.trackColor }">
						<view class="progress-bar__fill" :style="barFillStyle(index, item)" />
					</view>
					<view class="progress-bar__meta">
						<text v-if="options.showCurrentValue || options.showTargetValue" class="progress-bar__values">
							<template v-if="options.showCurrentValue">{{ formatValue(item.current, item) }}</template>
							<template v-if="options.showCurrentValue && options.showTargetValue"> / </template>
							<template v-if="options.showTargetValue">{{ formatValue(item.target, item, true) }}</template>
						</text>
						<text
							v-if="options.showPercent"
							class="progress-bar__percent"
							:class="{ 'progress-bar__percent--over': isOver(item), 'progress-bar__percent--growth': item.isGrowth }"
						>{{ percentText(item) }}</text>
					</view>
				</view>
			</view>
		</template>
		<text v-if="truncated" class="progress-view__hint">已显示 {{ items.length }} / {{ totalCount }} 条</text>
	</view>
</template>

<script setup>
import { computed } from 'vue'
import { resolveChartPalette } from './chart-render.js'
import { formatProgressPercentLabel, formatProgressValue } from './dashboard-display.js'

const props = defineProps({
	items: { type: Array, default: () => [] },
	totalCount: { type: Number, default: 0 },
	widget: { type: Object, required: true },
	options: { type: Object, required: true }
})

const palette = computed(() => resolveChartPalette(props.widget.style?.colorScheme))
const truncated = computed(() => props.totalCount > props.items.length)

const surfaceStyle = computed(() => ({
	background: props.options.plotBackground === 'transparent'
		? (props.options.progressSurface || 'transparent')
		: props.options.plotBackground,
	color: props.options.color
}))

const ringHoleStyle = computed(() => ({
	'--ring-hole': props.options.progressSurface || props.options.background || '#ffffff'
}))

function isOver(item) {
	return !item.isGrowth && (item.percent ?? 0) > 100
}

function itemColor(index, item) {
	if (isOver(item)) return '#f59e0b'
	if (item.isGrowth) {
		const value = Number(item.percent) || 0
		if (value < 0) return '#ef4444'
		if (value > 0) return '#22c55e'
	}
	return palette.value[index % palette.value.length] || '#3b82f6'
}

function percentText(item) {
	const value = item.percent
	if (item.isGrowth) {
		return formatProgressPercentLabel(value, props.options.decimalPlaces)
	}
	if (value === null || value === undefined || value === '') return '—'
	return formatProgressPercentLabel(value, props.options.decimalPlaces)
}

function formatValue(value, item, isTarget = false) {
	if (value === null || value === undefined || value === '') return '—'
	const calculation = isTarget ? item.targetCalculation : item.currentCalculation
	return formatProgressValue(value, props.widget, {
		calculation,
		decimalPlaces: props.options.decimalPlaces
	})
}

function progressBarPercent(item) {
	const raw = Number(item.percent) || 0
	return Math.max(0, Math.min(100, raw))
}

function barFillStyle(index, item) {
	const percent = progressBarPercent(item)
	return {
		width: `${percent}%`,
		background: itemColor(index, item)
	}
}

function ringStyle(index, item) {
	const percent = progressBarPercent(item)
	const color = itemColor(index, item)
	return {
		background: `conic-gradient(${color} 0 ${percent}%, ${props.options.trackColor} ${percent}% 100%)`
	}
}
</script>

<style scoped>
.progress-view__empty {
	padding: 24rpx 0;
	text-align: center;
	color: #94a3b8;
	font-size: 26rpx;
}

.progress-item {
	padding: 16rpx 0;
}

.progress-item + .progress-item {
	border-top: 1rpx solid #eef2f7;
}

.progress-item__name {
	display: block;
	margin-bottom: 12rpx;
	font-size: 26rpx;
	color: #475569;
}

.progress-bar__track {
	height: 16rpx;
	border-radius: 999rpx;
	overflow: hidden;
}

.progress-bar__fill {
	height: 100%;
	border-radius: 999rpx;
	transition: width 0.2s ease;
}

.progress-bar__meta {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 16rpx;
	margin-top: 10rpx;
}

.progress-bar__values,
.progress-bar__percent {
	font-size: 24rpx;
	color: #64748b;
}

.progress-bar__percent {
	flex-shrink: 0;
	font-weight: 600;
	color: inherit;
}

.progress-bar__percent--over {
	color: #f59e0b;
}

.progress-ring-grid {
	display: flex;
	flex-direction: column;
	gap: 24rpx;
}

.progress-ring-grid--single {
	align-items: center;
}

.progress-ring-item {
	display: flex;
	align-items: center;
	gap: 20rpx;
	width: 100%;
}

.progress-ring-grid--single .progress-ring-item {
	flex-direction: column;
	align-items: center;
	text-align: center;
}

.progress-ring__donut {
	width: 120rpx;
	height: 120rpx;
	border-radius: 50%;
	display: flex;
	align-items: center;
	justify-content: center;
	position: relative;
	flex-shrink: 0;
}

.progress-ring__donut::after {
	content: '';
	position: absolute;
	inset: 16rpx;
	border-radius: 50%;
	background: var(--ring-hole, #fff);
}

.progress-ring__text {
	position: relative;
	z-index: 1;
	font-size: 24rpx;
	font-weight: 700;
	color: inherit;
}

.progress-ring__text--over {
	color: #f59e0b;
}

.progress-ring__detail {
	display: flex;
	flex-direction: column;
	gap: 8rpx;
	min-width: 0;
}

.progress-ring__line {
	font-size: 24rpx;
	color: #64748b;
}

.progress-view__hint {
	display: block;
	margin-top: 8rpx;
	text-align: center;
	font-size: 22rpx;
	color: #94a3b8;
}
</style>
