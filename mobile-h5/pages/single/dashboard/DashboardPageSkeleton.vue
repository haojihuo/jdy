<template>
	<view class="dashboard-skeleton">
		<view class="dashboard-skeleton__hero">
			<view class="skeleton-block skeleton-block--title" />
			<view class="skeleton-block skeleton-block--desc" />
		</view>
		<view class="dashboard-skeleton__metrics">
			<view class="dashboard-skeleton__metric">
				<view class="skeleton-block skeleton-block--label" />
				<view class="skeleton-block skeleton-block--number" />
			</view>
			<view class="dashboard-skeleton__metric">
				<view class="skeleton-block skeleton-block--label" />
				<view class="skeleton-block skeleton-block--number" />
			</view>
		</view>
		<view class="dashboard-skeleton__card">
			<view class="skeleton-block skeleton-block--card-title" />
			<view class="skeleton-block skeleton-block--chart" />
		</view>
		<view class="dashboard-skeleton__card">
			<view class="skeleton-block skeleton-block--card-title" />
			<view v-for="idx in 4" :key="idx" class="dashboard-skeleton__row">
				<view class="skeleton-block skeleton-block--rank" />
				<view class="skeleton-block skeleton-block--rank-text" />
			</view>
		</view>
	</view>
</template>

<style scoped>
.dashboard-skeleton {
	padding: 24rpx;
	box-sizing: border-box;
}

.dashboard-skeleton__hero,
.dashboard-skeleton__card,
.dashboard-skeleton__metric {
	background: #fff;
	border-radius: 24rpx;
	padding: 28rpx;
	margin-bottom: 20rpx;
	box-sizing: border-box;
}

.dashboard-skeleton__metrics {
	display: flex;
	gap: 16rpx;
}

.dashboard-skeleton__metric {
	flex: 1;
	min-height: 180rpx;
}

.dashboard-skeleton__row {
	display: flex;
	align-items: center;
	gap: 16rpx;
	margin-top: 20rpx;
}

.skeleton-block {
	height: 28rpx;
	border-radius: 12rpx;
	background: linear-gradient(90deg, #eef2f7 25%, #f8fafc 37%, #eef2f7 63%);
	background-size: 400% 100%;
	animation: dashboard-skeleton 1.4s ease infinite;
}

.skeleton-block--title {
	width: 46%;
	height: 40rpx;
}

.skeleton-block--desc {
	width: 62%;
	margin-top: 16rpx;
}

.skeleton-block--label {
	width: 50%;
}

.skeleton-block--number {
	width: 70%;
	height: 56rpx;
	margin-top: 24rpx;
}

.skeleton-block--card-title {
	width: 36%;
	height: 32rpx;
}

.skeleton-block--chart {
	height: 280rpx;
	margin-top: 24rpx;
}

.skeleton-block--rank {
	width: 48rpx;
	height: 48rpx;
	border-radius: 24rpx;
	flex-shrink: 0;
}

.skeleton-block--rank-text {
	flex: 1;
}

@keyframes dashboard-skeleton {
	0% { background-position: 100% 50%; }
	100% { background-position: 0 50%; }
}
</style>
