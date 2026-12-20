<template>
	<view v-if="!displayItems.length" class="rank-empty"><text>暂无数据</text></view>
	<view v-else-if="rankStyle === 'podium'">
		<view class="rank-podium">
			<view
				v-for="slot in podiumSlots"
				:key="`podium-${slot.rank}`"
				class="rank-podium__item"
				:class="`rank-podium__item--${slot.rank}`"
			>
				<view class="rank-podium__bar" :style="{ background: slot.color }">
					<text class="rank-podium__rank">{{ slot.rank }}</text>
				</view>
				<text class="rank-podium__name">{{ slot.name }}</text>
				<text v-if="showRankValue" class="rank-podium__value" :style="{ color: theme.themeColor }">{{ formatRankValue(slot.value) }}</text>
			</view>
		</view>
		<view
			v-for="(item, index) in tailItems"
			:key="`tail-${item.name}-${index}`"
			class="rank-row"
			:class="{ 'rank-row--divider': showDivider }"
			:style="rowStyle"
		>
			<view class="rank-badge">
				<text class="rank-badge__text">{{ index + 4 }}</text>
			</view>
			<text class="rank-row__name">{{ item.name }}</text>
			<text v-if="showRankValue" class="rank-row__value" :style="{ color: theme.themeColor }">{{ formatRankValue(item.value) }}</text>
		</view>
	</view>
	<view v-else>
		<view
			v-for="(item, index) in displayItems"
			:key="`${item.name}-${index}`"
			class="rank-row"
			:class="{ 'rank-row--bar': rankStyle === 'bar', 'rank-row--divider': showDivider }"
			:style="rowStyle"
		>
			<view class="rank-badge" :class="`rank-badge--${Math.min(index + 1, 3)}`">
				<text class="rank-badge__text">{{ index + 1 }}</text>
			</view>
			<view v-if="rankStyle === 'bar'" class="rank-bar-track">
				<text class="rank-row__name">{{ item.name }}</text>
				<view class="rank-bar-fill" :style="{ width: rankBarWidth(item.value), background: theme.themeColor }" />
			</view>
			<text v-else class="rank-row__name">{{ item.name }}</text>
			<text v-if="showRankValue" class="rank-row__value" :style="{ color: theme.themeColor }">{{ formatRankValue(item.value) }}</text>
		</view>
	</view>
</template>

<script setup>
import { computed } from 'vue'
import {
	formatChartValue,
	resolveRankStyle
} from './dashboard-display.js'

const props = defineProps({
	items: { type: Array, default: () => [] },
	widget: { type: Object, required: true },
	theme: { type: Object, required: true }
})

const rankStyle = computed(() => resolveRankStyle(props.widget))
const showRankValue = computed(() => props.widget.style?.showValue !== false && props.widget.style?.showValue !== 'false')
const showDivider = computed(() => props.widget.style?.showDivider !== false && props.widget.style?.showDivider !== 'false')
const rowStyle = computed(() => {
	const height = Number(props.widget.style?.rowHeight)
	return Number.isFinite(height) && height >= 28 ? { minHeight: `${height}px` } : {}
})
const rankMetric = computed(() => props.widget.dataBinding?.metrics?.[0] || {})
const displayItems = computed(() => props.items || [])
const tailItems = computed(() => displayItems.value.slice(3))
const rankMaxValue = computed(() => {
	const values = displayItems.value.map((item) => Number(item.value) || 0)
	return Math.max(...values, 1)
})
const podiumSlots = computed(() => {
	const ordered = displayItems.value.slice(0, 3)
	const layout = [ordered[1], ordered[0], ordered[2]].filter(Boolean)
	return layout.map((item, index) => {
		const rank = index === 0 ? 2 : (index === 1 ? 1 : 3)
		return {
			rank,
			name: item.name,
			value: item.value,
			color: rank === 1 ? '#f6c453' : (rank === 2 ? '#d5dbe6' : '#e7b48a')
		}
	})
})

function rankBarWidth(value) {
	const num = Number(value) || 0
	return `${Math.max(8, Math.round((num / rankMaxValue.value) * 100))}%`
}

function formatRankValue(value) {
	return formatChartValue(value, props.widget, { metric: rankMetric.value })
}
</script>

<style scoped>
.rank-empty {
	padding: 24rpx 0;
	text-align: center;
	color: #94a3b8;
	font-size: 26rpx;
}

.rank-podium {
	display: flex;
	align-items: flex-end;
	justify-content: center;
	gap: 16rpx;
	padding: 12rpx 0 20rpx;
}

.rank-podium__item {
	flex: 1;
	min-width: 0;
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 8rpx;
}

.rank-podium__item--1 { order: 2; }
.rank-podium__item--2 { order: 1; }
.rank-podium__item--3 { order: 3; }

.rank-podium__bar {
	width: 100%;
	border-radius: 16rpx 16rpx 0 0;
	display: flex;
	align-items: center;
	justify-content: center;
}

.rank-podium__item--1 .rank-podium__bar { height: 140rpx; }
.rank-podium__item--2 .rank-podium__bar { height: 100rpx; }
.rank-podium__item--3 .rank-podium__bar { height: 80rpx; }

.rank-podium__rank {
	font-size: 28rpx;
	font-weight: 700;
	color: #fff;
}

.rank-podium__name,
.rank-podium__value {
	max-width: 100%;
	font-size: 24rpx;
	text-align: center;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.rank-podium__value {
	font-size: 26rpx;
	font-weight: 700;
}

.rank-row {
	display: flex;
	align-items: center;
	gap: 16rpx;
	padding: 14rpx 0;
}

.rank-row--divider {
	border-bottom: 1px solid #eef2f7;
}

.rank-row--bar {
	align-items: stretch;
}

.rank-bar-track {
	flex: 1;
	min-width: 0;
	position: relative;
	display: flex;
	align-items: center;
	min-height: 48rpx;
	padding: 0 12rpx;
	border-radius: 12rpx;
	background: #f1f5f9;
	overflow: hidden;
}

.rank-bar-track .rank-row__name {
	position: relative;
	z-index: 1;
	flex: none;
	max-width: 70%;
}

.rank-bar-fill {
	position: absolute;
	left: 0;
	top: 0;
	bottom: 0;
	opacity: 0.22;
	border-radius: 12rpx;
}

.rank-badge {
	width: 44rpx;
	height: 44rpx;
	border-radius: 22rpx;
	background: #e8eef7;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
}

.rank-badge--1 { background: #f6c453; }
.rank-badge--2 { background: #d5dbe6; }
.rank-badge--3 { background: #e7b48a; }

.rank-badge__text {
	font-size: 22rpx;
	color: #64748b;
	font-weight: 700;
}

.rank-badge--1 .rank-badge__text,
.rank-badge--2 .rank-badge__text,
.rank-badge--3 .rank-badge__text {
	color: #fff;
}

.rank-row__name {
	flex: 1;
	min-width: 0;
	font-size: 28rpx;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.rank-row__value {
	font-size: 30rpx;
	font-weight: 700;
}
</style>
