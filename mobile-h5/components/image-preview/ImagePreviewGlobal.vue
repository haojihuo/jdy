<template>
	<div
		v-if="imagePreviewState.visible"
		class="image-preview-global"
		@click="closeImagePreview"
	>
		<div class="image-preview-global__toolbar" @click.stop>
			<span class="image-preview-global__indicator">
				{{ imagePreviewState.urls.length > 1 ? `${imagePreviewState.currentIndex + 1} / ${imagePreviewState.urls.length}` : '查看大图' }}
			</span>
			<span class="image-preview-global__close" @click="closeImagePreview">×</span>
		</div>
		<div class="image-preview-global__body" @click.stop>
			<div
				v-if="imagePreviewState.urls.length > 1"
				class="image-preview-global__nav image-preview-global__nav--prev"
				@click="showPrev"
			>‹</div>
			<div class="image-preview-global__image-wrap">
				<img
					:src="displayUrl"
					class="image-preview-global__image"
					alt="preview"
					@click.stop
				/>
			</div>
			<div
				v-if="imagePreviewState.urls.length > 1"
				class="image-preview-global__nav image-preview-global__nav--next"
				@click="showNext"
			>›</div>
		</div>
	</div>
</template>

<script setup>
import { computed } from 'vue'
import {
	imagePreviewState,
	closeImagePreview
} from '@/utils/ui/imagePreview.js'

const displayUrl = computed(() => {
	return imagePreviewState.urls[imagePreviewState.currentIndex]
		|| imagePreviewState.current
})

const showPrev = () => {
	if (imagePreviewState.urls.length <= 1) return
	const nextIndex = (imagePreviewState.currentIndex - 1 + imagePreviewState.urls.length)
		% imagePreviewState.urls.length
	imagePreviewState.currentIndex = nextIndex
	imagePreviewState.current = imagePreviewState.urls[nextIndex]
}

const showNext = () => {
	if (imagePreviewState.urls.length <= 1) return
	const nextIndex = (imagePreviewState.currentIndex + 1) % imagePreviewState.urls.length
	imagePreviewState.currentIndex = nextIndex
	imagePreviewState.current = imagePreviewState.urls[nextIndex]
}
</script>

<style scoped>
.image-preview-global {
	position: fixed;
	top: 0;
	right: 0;
	bottom: 0;
	left: 0;
	z-index: 2147483646;
	background: rgba(0, 0, 0, 0.92);
	display: flex;
	flex-direction: column;
}

.image-preview-global__toolbar {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 20px 16px 12px;
	flex-shrink: 0;
}

.image-preview-global__indicator {
	font-size: 16px;
	color: rgba(255, 255, 255, 0.88);
}

.image-preview-global__close {
	width: 36px;
	height: 36px;
	line-height: 34px;
	text-align: center;
	font-size: 28px;
	color: #fff;
	cursor: pointer;
}

.image-preview-global__body {
	flex: 1;
	display: flex;
	align-items: center;
	justify-content: center;
	min-height: 0;
	padding: 16px;
	box-sizing: border-box;
}

.image-preview-global__image-wrap {
	flex: 1;
	display: flex;
	align-items: center;
	justify-content: center;
	max-width: calc(100% - 80px);
	max-height: 100%;
	padding: 16px;
	background: #fff;
	border-radius: 8px;
	box-sizing: border-box;
}

.image-preview-global__image {
	display: block;
	max-width: 100%;
	max-height: calc(100vh - 120px);
	width: auto;
	height: auto;
	object-fit: contain;
}

.image-preview-global__nav {
	width: 36px;
	height: 36px;
	line-height: 32px;
	text-align: center;
	font-size: 28px;
	color: #fff;
	cursor: pointer;
	flex-shrink: 0;
	user-select: none;
}
</style>
