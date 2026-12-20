<template>
	<view class="app-loading-view" :class="{ 'app-loading-view--fullscreen': fullscreen }" @touchmove.stop.prevent>
		<view class="app-loading-view__panel">
			<view class="app-loading-view__visual">
				<view v-if="!assetsReady" class="app-loading-view__skeleton" aria-hidden="true">
					<view class="app-loading-view__skeleton-ring app-loading-view__skeleton-ring--outer" />
					<view class="app-loading-view__skeleton-ring app-loading-view__skeleton-ring--inner" />
					<view class="app-loading-view__skeleton-rocket" />
				</view>

				<view
					class="app-loading-view__stage-wrap"
					:class="{ 'app-loading-view__stage-wrap--ready': assetsReady }"
				>
					<view class="app-loading-view__stage">
						<view class="app-loading-view__orbit-wrap">
							<image
								class="app-loading-view__orbit"
								src="/static/images/loading/orbit.png"
								mode="aspectFit"
							/>
						</view>

						<view class="app-loading-view__rocket-wrap">
							<image
								class="app-loading-view__rocket"
								src="/static/images/loading/rocket.png"
								mode="aspectFit"
							/>
						</view>
					</view>
				</view>
			</view>

			<text class="app-loading-view__title">{{ title }}</text>
			<text class="app-loading-view__subtitle">{{ subtitle }}</text>

			<view class="app-loading-view__dots">
				<view
					v-for="index in 3"
					:key="index"
					class="app-loading-view__dot"
					:class="{ 'app-loading-view__dot--active': dotIndex === index - 1 }"
				/>
			</view>
		</view>

		<view
			class="app-loading-view__cloud-wrap"
			:class="{ 'app-loading-view__cloud-wrap--ready': assetsReady }"
		>
			<view v-if="!assetsReady" class="app-loading-view__cloud-skeleton" aria-hidden="true" />
			<image
				v-show="assetsReady"
				class="app-loading-view__cloud"
				src="/static/images/loading/cloud.png"
				mode="widthFix"
			/>
		</view>
	</view>
</template>

<script setup>
import { ref, onMounted, onUnmounted } from 'vue'
import { areLoadingAssetsReady, preloadLoadingAssets } from '@/utils/ui/loading-assets.js'

defineProps({
	title: {
		type: String,
		default: '加载中...'
	},
	subtitle: {
		type: String,
		default: '精彩即将呈现，请稍候'
	},
	fullscreen: {
		type: Boolean,
		default: true
	}
})

const assetsReady = ref(areLoadingAssetsReady())
const dotIndex = ref(0)
let dotTimer = null

function startDotTimer() {
	if (dotTimer) return
	dotTimer = setInterval(() => {
		dotIndex.value = (dotIndex.value + 1) % 3
	}, 500)
}

onMounted(async () => {
	startDotTimer()
	if (assetsReady.value) return
	await preloadLoadingAssets()
	assetsReady.value = true
})

onUnmounted(() => {
	if (dotTimer) {
		clearInterval(dotTimer)
		dotTimer = null
	}
})
</script>

<style scoped>
.app-loading-view {
	position: relative;
	box-sizing: border-box;
	background: #f5f7fb;
	min-height: 100vh;
}

.app-loading-view--fullscreen {
	position: fixed;
	top: 0;
	right: 0;
	bottom: 0;
	left: 0;
	z-index: 10000;
	min-height: 100%;
}

.app-loading-view__panel {
	width: 100%;
	min-height: 100vh;
	box-sizing: border-box;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding-bottom: 320rpx;
}

.app-loading-view__visual {
	position: relative;
	width: 750rpx;
	height: 560rpx;
	display: flex;
	justify-content: center;
}

.app-loading-view__skeleton {
	position: absolute;
	top: 0;
	left: 50%;
	width: 600rpx;
	height: 560rpx;
	transform: translateX(-50%);
	pointer-events: none;
}

.app-loading-view__skeleton-ring {
	position: absolute;
	left: 50%;
	top: 0;
	border-radius: 50%;
	transform: translateX(-50%);
	border: 2rpx solid rgba(190, 209, 255, 0.55);
}

.app-loading-view__skeleton-ring--outer {
	width: 520rpx;
	height: 520rpx;
}

.app-loading-view__skeleton-ring--inner {
	top: 60rpx;
	width: 420rpx;
	height: 420rpx;
	opacity: 0.7;
}

.app-loading-view__skeleton-rocket {
	position: absolute;
	left: 50%;
	top: 120rpx;
	width: 120rpx;
	height: 180rpx;
	transform: translateX(-50%);
	border-radius: 60rpx;
	background: linear-gradient(180deg, rgba(190, 209, 255, 0.45) 0%, rgba(190, 209, 255, 0.18) 100%);
	animation: app-loading-skeleton-pulse 1.4s ease-in-out infinite alternate;
}

.app-loading-view__stage-wrap {
	opacity: 0;
	transition: opacity 0.28s ease;
}

.app-loading-view__stage-wrap--ready {
	opacity: 1;
}

.app-loading-view__stage {
	position: relative;
	width: 750rpx;
	height: 560rpx;
}

.app-loading-view__orbit-wrap {
	position: absolute;
	top: 0;
	left: 50%;
	width: 600rpx;
	height: 600rpx;
	transform: translateX(-50%);
	animation: app-loading-orbit-spin 14s linear infinite;
	z-index: 1;
}

.app-loading-view__orbit {
	width: 600rpx;
	height: 600rpx;
	display: block;
	mix-blend-mode: lighten;
}

.app-loading-view__rocket-wrap {
	position: absolute;
	left: 50%;
	top: 28rpx;
	width: 400rpx;
	height: 500rpx;
	transform: translateX(-50%);
	pointer-events: none;
	z-index: 2;
	animation: app-loading-rocket-float 2.5s ease-in-out infinite alternate;
}

.app-loading-view__rocket {
	width: 400rpx;
	height: 500rpx;
	display: block;
	mix-blend-mode: lighten;
}

.app-loading-view__cloud-wrap {
	position: absolute;
	left: 0;
	right: 0;
	bottom: 0;
	width: 100%;
	line-height: 0;
	z-index: 1;
	pointer-events: none;
}

.app-loading-view__cloud-skeleton {
	width: 100%;
	height: 220rpx;
	background: linear-gradient(180deg, rgba(245, 247, 251, 0) 0%, rgba(190, 209, 255, 0.28) 100%);
}

.app-loading-view__cloud-wrap--ready .app-loading-view__cloud {
	animation: app-loading-cloud-in 0.28s ease;
}

.app-loading-view__cloud {
	width: 100%;
	display: block;
	mix-blend-mode: lighten;
}

.app-loading-view__title {
	margin-top: 8rpx;
	font-size: 52rpx;
	font-weight: 600;
	line-height: 1.35;
	color: #465a7d;
}

.app-loading-view__subtitle {
	margin-top: 20rpx;
	font-size: 28rpx;
	line-height: 1.5;
	color: #8a96ad;
}

.app-loading-view__dots {
	display: flex;
	align-items: center;
	justify-content: center;
	margin-top: 48rpx;
}

.app-loading-view__dot {
	width: 16rpx;
	height: 16rpx;
	margin: 0 16rpx;
	border-radius: 50%;
	background: #bed1ff;
	transition: background-color 0.3s ease;
}

.app-loading-view__dot--active {
	background: #1677ff;
}

@keyframes app-loading-skeleton-pulse {
	from {
		opacity: 0.55;
		transform: translateX(-50%) translateY(-8rpx);
	}
	to {
		opacity: 0.95;
		transform: translateX(-50%) translateY(8rpx);
	}
}

@keyframes app-loading-cloud-in {
	from {
		opacity: 0;
	}
	to {
		opacity: 1;
	}
}

@keyframes app-loading-orbit-spin {
	from {
		transform: translateX(-50%) rotate(0deg);
	}
	to {
		transform: translateX(-50%) rotate(360deg);
	}
}

@keyframes app-loading-rocket-float {
	from {
		transform: translateX(-50%) translateY(-18rpx);
	}
	to {
		transform: translateX(-50%) translateY(14rpx);
	}
}
</style>
