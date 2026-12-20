<template>
	<!-- #ifdef H5 -->
	<teleport to="body">
		<view v-if="visible" class="org-picker-overlay" @touchmove.stop.prevent>
			<slot />
		</view>
	</teleport>
	<!-- #endif -->
	<!-- #ifndef H5 -->
	<view v-if="visible" class="org-picker-overlay">
		<slot />
	</view>
	<!-- #endif -->
</template>

<script setup>
import { watch, onBeforeUnmount } from 'vue'

const props = defineProps({
	visible: {
		type: Boolean,
		default: false
	}
})

function setBodyScrollLocked(locked) {
	// #ifdef H5
	if (typeof document === 'undefined') return
	document.body.style.overflow = locked ? 'hidden' : ''
	// #endif
}

watch(
	() => props.visible,
	(visible) => setBodyScrollLocked(visible),
	{ immediate: true }
)

onBeforeUnmount(() => setBodyScrollLocked(false))
</script>

<style scoped lang="scss">
.org-picker-overlay {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 10000;
	height: 100vh;
	/* #ifdef H5 */
	height: 100dvh; /* WXSS 不认 dvh 单位，整份样式会被丢弃 */
	/* #endif */
	display: flex;
	flex-direction: column;
	overflow: hidden;
	overscroll-behavior: none;
	background: #f5f7fa;
	box-sizing: border-box;
}

/* 小程序 WXSS 不支持 * 选择器，按面板根 class 显式列出 */
.org-picker-overlay > :deep(.org-page),
.org-picker-overlay > :deep(.sdp-page) {
	flex: 1;
	min-height: 0;
	width: 100%;
	max-height: 100%;
}
</style>
