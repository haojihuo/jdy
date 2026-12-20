<template>
	<view class="approval-detail-skeleton">
		<view class="approval-detail-skeleton__header">
			<view class="approval-detail-skeleton__card">
				<view class="skeleton-block skeleton-block--title" />
				<view class="approval-detail-skeleton__meta-list">
					<view v-for="idx in 5" :key="idx" class="approval-detail-skeleton__meta-row">
						<view class="skeleton-block skeleton-block--label" />
						<view class="skeleton-block skeleton-block--value" />
					</view>
				</view>
			</view>
		</view>

		<view class="approval-detail-skeleton__body">
			<view class="approval-detail-skeleton__tabs">
				<view class="skeleton-block skeleton-block--tab skeleton-block--tab-active" />
				<view class="skeleton-block skeleton-block--tab" />
			</view>

			<view class="approval-detail-skeleton__form">
				<view v-for="idx in 4" :key="idx" class="approval-detail-skeleton__field">
					<view class="skeleton-block skeleton-block--field-label" />
					<view class="skeleton-block skeleton-block--field-input" />
				</view>
			</view>
		</view>

		<view v-if="showFooter" class="approval-detail-skeleton__footer">
			<view class="approval-detail-skeleton__footer-secondary">
				<view v-for="idx in 3" :key="idx" class="approval-detail-skeleton__footer-secondary-item">
					<view class="skeleton-block skeleton-block--footer-icon" />
					<view class="skeleton-block skeleton-block--footer-label" />
				</view>
			</view>
			<view class="approval-detail-skeleton__footer-primary">
				<view class="skeleton-block skeleton-block--footer-btn" />
				<view class="skeleton-block skeleton-block--footer-btn skeleton-block--footer-btn-primary" />
			</view>
		</view>
	</view>
</template>

<script setup>
defineProps({
	showFooter: {
		type: Boolean,
		default: false
	}
})
</script>

<style scoped>
.approval-detail-skeleton {
	display: flex;
	flex-direction: column;
	height: 100%;
	min-height: 0;
	background: #f5f7fb;
	box-sizing: border-box;
	overflow: hidden;
}

.approval-detail-skeleton__header {
	padding: 24rpx 24rpx 20rpx;
	background: linear-gradient(180deg, #1989fa 0%, #dbeafe 42%, #f5f7fb 100%);
	flex-shrink: 0;
}

.approval-detail-skeleton__card {
	background: #fff;
	border-radius: 16rpx;
	padding: 32rpx 28rpx;
	box-shadow: 0 8rpx 24rpx rgba(25, 137, 250, 0.08);
	box-sizing: border-box;
}

.skeleton-block {
	background: #eceff3;
	border-radius: 8rpx;
	animation: approval-detail-skeleton-pulse 1.4s ease-in-out infinite;
}

.skeleton-block--title {
	width: 52%;
	height: 36rpx;
	margin-bottom: 24rpx;
}

.approval-detail-skeleton__meta-list {
	display: flex;
	flex-direction: column;
	gap: 16rpx;
}

.approval-detail-skeleton__meta-row {
	display: flex;
	align-items: center;
	gap: 16rpx;
}

.skeleton-block--label {
	width: 120rpx;
	height: 24rpx;
	flex-shrink: 0;
}

.skeleton-block--value {
	flex: 1;
	height: 24rpx;
}

.approval-detail-skeleton__body {
	flex: 1;
	display: flex;
	flex-direction: column;
	min-height: 0;
	background: #f5f7fb;
}

.approval-detail-skeleton__tabs {
	display: flex;
	gap: 48rpx;
	padding: 0 32rpx;
	background: #fff;
	border-bottom: 1px solid #eee;
	flex-shrink: 0;
}

.skeleton-block--tab {
	width: 120rpx;
	height: 28rpx;
	margin: 24rpx 0 20rpx;
	border-radius: 6rpx;
}

.skeleton-block--tab-active {
	position: relative;
}

.skeleton-block--tab-active::after {
	content: '';
	position: absolute;
	left: 0;
	right: 0;
	bottom: -20rpx;
	height: 4rpx;
	background: #dbeafe;
	border-radius: 4rpx;
}

.approval-detail-skeleton__form {
	flex: 1;
	padding: 24rpx;
	box-sizing: border-box;
}

.approval-detail-skeleton__field + .approval-detail-skeleton__field {
	margin-top: 28rpx;
}

.skeleton-block--field-label {
	width: 28%;
	height: 24rpx;
	margin-bottom: 12rpx;
}

.skeleton-block--field-input {
	width: 100%;
	height: 88rpx;
	border-radius: 12rpx;
}

.approval-detail-skeleton__footer {
	flex-shrink: 0;
	padding: 16rpx 24rpx calc(16rpx + env(safe-area-inset-bottom));
	background: #fff;
	border-top: 1px solid #eef1f5;
	box-sizing: border-box;
}

.approval-detail-skeleton__footer-secondary {
	display: flex;
	justify-content: space-around;
	padding-bottom: 16rpx;
	margin-bottom: 16rpx;
	border-bottom: 1px solid #eef1f5;
}

.approval-detail-skeleton__footer-secondary-item {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 8rpx;
	width: 33.33%;
}

.skeleton-block--footer-icon {
	width: 40rpx;
	height: 40rpx;
	border-radius: 10rpx;
}

.skeleton-block--footer-label {
	width: 72rpx;
	height: 20rpx;
}

.approval-detail-skeleton__footer-primary {
	display: flex;
	gap: 20rpx;
}

.skeleton-block--footer-btn {
	flex: 1;
	height: 88rpx;
	border-radius: 16rpx;
}

.skeleton-block--footer-btn-primary {
	background: #dbeafe;
}

@keyframes approval-detail-skeleton-pulse {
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
