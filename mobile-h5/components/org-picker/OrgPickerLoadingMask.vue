<template>
	<view class="org-mask" @click.stop @touchmove.stop.prevent>
		<view class="org-mask__box">
			<view class="org-mask__spinner"></view>
			<text class="org-mask__text">{{ text }}</text>
		</view>
	</view>
</template>

<script setup>
defineProps({
	text: {
		type: String,
		default: '加载中…'
	}
})
</script>

<style scoped lang="scss">
.org-mask {
	position: absolute;
	top: 0;
	left: 0;
	right: 0;
	bottom: 0;
	z-index: 30;
	display: flex;
	align-items: center;
	justify-content: center;
	background: rgba(255, 255, 255, 0.72);
}

.org-mask__box {
	display: flex;
	flex-direction: column;
	align-items: center;
}

.org-mask__spinner {
	width: 56rpx;
	height: 56rpx;
	border: 4rpx solid #e5e7eb;
	border-top-color: #1989fa;
	border-radius: 50%;
	animation: org-mask-spin 0.8s linear infinite;
}

.org-mask__text {
	margin-top: 20rpx;
	font-size: 28rpx;
	color: #646566;
}

@keyframes org-mask-spin {
	to {
		transform: rotate(360deg);
	}
}
</style>
