<template>
	<view class="appnav" :class="{ 'appnav--dark': dark, 'appnav--transparent': transparent }">
		<view class="appnav-fixed" :style="{ paddingTop: statusBarHeight + 'px', background: transparent ? 'transparent' : background }">
			<view class="appnav-bar" :style="{ height: navBarHeight + 'px' }">
				<view class="appnav-back" hover-class="appnav-back--hover" @click="handleBack">
					<app-icon name="chevron-left" :size="48" :color="dark ? '#ffffff' : '#0f172a'" :stroke-width="2.6" />
				</view>
				<view class="appnav-title-wrap">
					<text class="appnav-title">{{ title }}</text>
					<text v-if="subtitle" class="appnav-subtitle">{{ subtitle }}</text>
				</view>
				<view class="appnav-right">
					<slot name="right" />
				</view>
			</view>
		</view>
		<view v-if="!transparent" class="appnav-placeholder" :style="{ height: statusBarHeight + navBarHeight + 'px' }" />
	</view>
</template>

<script setup>
import { getStatusBarHeight, getNavBarHeight } from '@/utils/ui/nav.js'

const props = defineProps({
	title: { type: String, default: '' },
	subtitle: { type: String, default: '' },
	dark: { type: Boolean, default: false },
	transparent: { type: Boolean, default: false },
	background: { type: String, default: '#ffffff' },
	fallbackUrl: { type: String, default: '/pages/home/index' }
})

const statusBarHeight = getStatusBarHeight()
const navBarHeight = getNavBarHeight()

const handleBack = () => {
	const pages = getCurrentPages()
	if (pages.length > 1) {
		uni.navigateBack({ delta: 1 })
		return
	}
	uni.reLaunch({ url: props.fallbackUrl })
}
</script>

<style scoped>
/* #ifdef MP-WEIXIN */
:host { display: block; }
/* #endif */

.appnav-fixed {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	z-index: 900;
}

.appnav-bar {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 0 16rpx;
	box-sizing: border-box;
	position: relative;
}

.appnav-back {
	width: 72rpx;
	height: 72rpx;
	border-radius: 50%;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
	margin-left: -8rpx;
	position: relative;
	z-index: 1;
}

.appnav-back--hover {
	background: rgba(15, 23, 42, 0.06);
}

.appnav--dark .appnav-back--hover {
	background: rgba(255, 255, 255, 0.16);
}

.appnav-title-wrap {
	position: absolute;
	left: 50%;
	top: 50%;
	transform: translate(-50%, -50%);
	display: flex;
	flex-direction: column;
	align-items: center;
	max-width: 55%;
}

.appnav-title {
	font-size: 32rpx;
	font-weight: 700;
	color: #0f172a;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	max-width: 100%;
}

.appnav-subtitle {
	font-size: 20rpx;
	color: #64748b;
	margin-top: 2rpx;
	white-space: nowrap;
}

.appnav--dark .appnav-title {
	color: #fff;
}

.appnav--dark .appnav-subtitle {
	color: rgba(255, 255, 255, 0.72);
}

.appnav-right {
	margin-left: auto;
	display: flex;
	flex-direction: row;
	align-items: center;
	/* #ifdef MP-WEIXIN */
	/* 预留小程序右上角胶囊宽度 */
	margin-right: 180rpx;
	/* #endif */
}
</style>
