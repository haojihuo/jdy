<template>
	<view class="org-nav" :style="{ paddingTop: statusBarHeight + 'px' }">
		<view class="org-nav__inner" :style="{ height: navBarHeight + 'px' }">
			<view class="org-nav__back" @click="$emit('back')">
				<view class="org-nav__back-arrow"></view>
			</view>
			<text class="org-nav__title">{{ title }}</text>
			<text class="org-nav__confirm" @click="$emit('confirm')">确定</text>
		</view>
	</view>
</template>

<script setup>
import { getNavLayout } from '@/utils/ui/nav.js'

defineProps({
	title: {
		type: String,
		default: ''
	}
})

defineEmits(['back', 'confirm'])

const { statusBarHeight, navBarHeight } = getNavLayout()
</script>

<style scoped lang="scss">
.org-nav {
	flex-shrink: 0;
	background: #fff;
	border-bottom: 1rpx solid #ebedf0;
}

.org-nav__inner {
	display: flex;
	align-items: center;
	padding: 0 24rpx;
	box-sizing: border-box;
}

.org-nav__back {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 88rpx;
	height: 88rpx;
	margin-left: -12rpx;
	flex-shrink: 0;
}

.org-nav__back-arrow {
	width: 20rpx;
	height: 20rpx;
	border-left: 4rpx solid #323233;
	border-bottom: 4rpx solid #323233;
	transform: rotate(45deg);
	margin-left: 6rpx;
	box-sizing: border-box;
}

.org-nav__title {
	flex: 1;
	text-align: center;
	font-size: 32rpx;
	font-weight: 600;
	color: #323233;
}

.org-nav__confirm {
	flex-shrink: 0;
	min-width: 88rpx;
	text-align: right;
	font-size: 30rpx;
	color: #1989fa;
}
</style>
