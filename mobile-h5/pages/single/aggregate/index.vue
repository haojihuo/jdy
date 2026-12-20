<template>
	<view class="redirect-page">
		<text class="redirect-text">正在跳转…</text>
	</view>
</template>

<script setup>
import { onLoad } from '@dcloudio/uni-app'
import { buildRuntimeImplRedirectUrl } from '@/api/form.js'

onLoad((options) => {
	const url = buildRuntimeImplRedirectUrl('aggregate', options || {})
	if (url) {
		uni.redirectTo({ url })
	}
})
</script>

<style scoped>
.redirect-page {
	min-height: 100vh;
	display: flex;
	align-items: center;
	justify-content: center;
	background: #f5f7fb;
}

.redirect-text {
	font-size: 28rpx;
	color: #969799;
}
</style>
