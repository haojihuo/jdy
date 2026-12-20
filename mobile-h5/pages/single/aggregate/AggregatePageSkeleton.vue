<template>
	<view class="aggregate-skeleton" :class="{ 'aggregate-skeleton--body-only': bodyOnly }">
		<view v-if="!bodyOnly" class="aggregate-skeleton__header">
			<view class="aggregate-skeleton__toolbar">
				<view class="aggregate-skeleton__search-row">
					<view class="skeleton-block skeleton-block--search" />
					<view class="skeleton-block skeleton-block--filter" />
				</view>
			</view>
			<view class="aggregate-skeleton__meta">
				<view class="skeleton-block skeleton-block--count" />
				<view class="aggregate-skeleton__meta-actions">
					<view class="skeleton-block skeleton-block--sort" />
					<view class="skeleton-block skeleton-block--switch" />
				</view>
			</view>
		</view>

		<view v-if="variant === 'table'" class="aggregate-skeleton__table">
			<view class="aggregate-skeleton__table-head">
				<view class="skeleton-block skeleton-block--table-index" />
				<view
					v-for="idx in 4"
					:key="`head-${idx}`"
					class="skeleton-block skeleton-block--table-cell"
				/>
			</view>
			<view
				v-for="row in rowCount"
				:key="`row-${row}`"
				class="aggregate-skeleton__table-row"
			>
				<view class="skeleton-block skeleton-block--table-index" />
				<view
					v-for="idx in 4"
					:key="`cell-${row}-${idx}`"
					class="skeleton-block skeleton-block--table-cell"
				/>
			</view>
		</view>

		<view v-else class="aggregate-skeleton__body">
			<view
				v-for="idx in cardCount"
				:key="idx"
				class="aggregate-skeleton__card"
			>
				<view class="aggregate-skeleton__card-header">
					<view class="aggregate-skeleton__card-meta">
						<view class="skeleton-block skeleton-block--serial" />
						<view class="skeleton-block skeleton-block--id" />
					</view>
					<view class="skeleton-block skeleton-block--arrow" />
				</view>
				<view class="skeleton-block skeleton-block--title" />
				<view class="aggregate-skeleton__grid">
					<view
						v-for="cell in 6"
						:key="cell"
						class="aggregate-skeleton__grid-item"
					>
						<view class="skeleton-block skeleton-block--label" />
						<view class="skeleton-block skeleton-block--value" />
					</view>
				</view>
				<view class="aggregate-skeleton__divider" />
				<view class="aggregate-skeleton__grid aggregate-skeleton__grid--emphasis">
					<view
						v-for="cell in 3"
						:key="`emphasis-${cell}`"
						class="aggregate-skeleton__grid-item"
					>
						<view class="skeleton-block skeleton-block--label" />
						<view class="skeleton-block skeleton-block--value skeleton-block--value-lg" />
					</view>
				</view>
			</view>
		</view>
	</view>
</template>

<script setup>
defineProps({
	bodyOnly: {
		type: Boolean,
		default: false
	},
	variant: {
		type: String,
		default: 'card'
	},
	cardCount: {
		type: Number,
		default: 3
	},
	rowCount: {
		type: Number,
		default: 8
	}
})
</script>

<style scoped>
.aggregate-skeleton {
	flex: 1;
	display: flex;
	flex-direction: column;
	width: 100%;
	height: 100%;
	min-height: 0;
	overflow: hidden;
	background: #f5f6f8;
	box-sizing: border-box;
}

.aggregate-skeleton__header {
	flex-shrink: 0;
	background: #fff;
	box-shadow: 0 2rpx 12rpx rgba(0, 0, 0, 0.04);
}

.aggregate-skeleton__toolbar {
	padding: 20rpx 24rpx 12rpx;
}

.aggregate-skeleton__search-row {
	display: flex;
	align-items: center;
	gap: 16rpx;
}

.aggregate-skeleton__meta {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 0 24rpx 16rpx;
}

.aggregate-skeleton__meta-actions {
	display: flex;
	align-items: center;
	gap: 20rpx;
}

.aggregate-skeleton--body-only {
	flex: 1;
	min-height: 0;
	height: 100%;
}

.aggregate-skeleton__body {
	flex: 1;
	min-height: 0;
	overflow: hidden;
	padding: 20rpx 24rpx 24rpx;
	box-sizing: border-box;
}

.aggregate-skeleton__table {
	flex: 1;
	min-height: 0;
	overflow: hidden;
	background: #fff;
}

.aggregate-skeleton__table-head,
.aggregate-skeleton__table-row {
	display: flex;
	align-items: center;
	gap: 16rpx;
	padding: 0 24rpx;
	border-bottom: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.aggregate-skeleton__table-head {
	min-height: 72rpx;
	background: #f2f3f5;
}

.aggregate-skeleton__table-row {
	min-height: 88rpx;
	background: #fff;
}

.skeleton-block--table-index {
	width: 56rpx;
	height: 28rpx;
	flex-shrink: 0;
}

.skeleton-block--table-cell {
	flex: 1;
	height: 28rpx;
	min-width: 120rpx;
}

.aggregate-skeleton__card {
	background: #fff;
	border-radius: 12rpx;
	padding: 24rpx;
	margin-bottom: 16rpx;
	border: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.aggregate-skeleton__card-header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12rpx;
	margin-bottom: 12rpx;
}

.aggregate-skeleton__card-meta {
	display: flex;
	align-items: center;
	gap: 12rpx;
	flex: 1;
	min-width: 0;
}

.aggregate-skeleton__grid {
	display: flex;
	flex-wrap: wrap;
	margin-bottom: 16rpx;
}

.aggregate-skeleton__grid--emphasis {
	margin-bottom: 0;
}

.aggregate-skeleton__grid-item {
	width: 33.33%;
	padding-right: 12rpx;
	box-sizing: border-box;
	margin-bottom: 16rpx;
}

.aggregate-skeleton__divider {
	height: 1rpx;
	background: #ebedf0;
	margin: 8rpx 0 20rpx;
}

.skeleton-block {
	background: #eceff3;
	border-radius: 8rpx;
	animation: aggregate-skeleton-pulse 1.4s ease-in-out infinite;
}

.skeleton-block--search {
	flex: 1;
	height: 72rpx;
	border-radius: 8rpx;
}

.skeleton-block--filter {
	width: 72rpx;
	height: 72rpx;
	border-radius: 8rpx;
	flex-shrink: 0;
}

.skeleton-block--count {
	width: 120rpx;
	height: 24rpx;
}

.skeleton-block--sort {
	width: 140rpx;
	height: 24rpx;
}

.skeleton-block--switch {
	width: 128rpx;
	height: 56rpx;
	border-radius: 8rpx;
}

.skeleton-block--serial {
	width: 44rpx;
	height: 40rpx;
	flex-shrink: 0;
}

.skeleton-block--id {
	flex: 1;
	height: 24rpx;
	max-width: 220rpx;
}

.skeleton-block--arrow {
	width: 28rpx;
	height: 28rpx;
	border-radius: 50%;
	flex-shrink: 0;
}

.skeleton-block--title {
	width: 38%;
	height: 36rpx;
	margin-bottom: 20rpx;
}

.skeleton-block--label {
	width: 72%;
	height: 20rpx;
	margin-bottom: 8rpx;
}

.skeleton-block--value {
	width: 56%;
	height: 28rpx;
}

.skeleton-block--value-lg {
	width: 68%;
	height: 30rpx;
}

@keyframes aggregate-skeleton-pulse {
	0% {
		opacity: 0.55;
	}
	50% {
		opacity: 0.92;
	}
	100% {
		opacity: 0.55;
	}
}
</style>
