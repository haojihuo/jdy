<template>
	<view class="page">
		<text class="code">404</text>
		<text class="message">链接无效或缺少企业参数（cid）</text>
	</view>
</template>

<script setup>
</script>

<style scoped>
.page {
	min-height: 100vh;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 48rpx;
	background: #f5f7fb;
}

.code {
	font-size: 96rpx;
	font-weight: 600;
	color: #969799;
	line-height: 1.2;
}

.message {
	margin-top: 24rpx;
	font-size: 28rpx;
	color: #646566;
	text-align: center;
	line-height: 1.6;
}
</style>
