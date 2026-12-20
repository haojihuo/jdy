<template>
	<image
		:src="src"
		:mode="mode"
		:class="imageClass"
		:style="imageStyle"
		:lazy-load="lazyLoad"
		:show-menu-by-longpress="showMenuByLongpress"
		@tap="onTap"
		@click="onTap"
		@error="(e) => emit('error', e)"
		@load="(e) => emit('load', e)"
	/>
</template>

<script setup>
import { computed, useAttrs } from 'vue'
import { openImagePreview } from '@/utils/ui/imagePreview.js'

defineOptions({
	inheritAttrs: false
})

const props = defineProps({
	src: {
		type: String,
		default: ''
	},
	mode: {
		type: String,
		default: 'scaleToFill'
	},
	preview: {
		type: Boolean,
		default: true
	},
	previewSrc: {
		type: String,
		default: ''
	},
	previewUrls: {
		type: Array,
		default: () => []
	},
	lazyLoad: {
		type: Boolean,
		default: false
	},
	showMenuByLongpress: {
		type: Boolean,
		default: false
	}
})

const emit = defineEmits(['tap', 'click', 'error', 'load'])

const attrs = useAttrs()

const imageClass = computed(() => attrs.class)
const imageStyle = computed(() => attrs.style)

let lastPreviewAt = 0

const onTap = (e) => {
	const now = Date.now()
	if (now - lastPreviewAt < 300) return
	lastPreviewAt = now

	emit('tap', e)
	emit('click', e)

	if (!props.preview || !props.src) return

	e?.stopPropagation?.()

	const current = props.previewSrc || props.src
	const urls = props.previewUrls.length ? props.previewUrls : [current]
	openImagePreview(current, urls)
}
</script>

<!-- #ifdef MP-WEIXIN -->
<!-- 小程序里父页面的 class（宽高、圆角、定位）落在自定义组件宿主节点上，
     宿主默认 inline 且内部 image 默认 320x240，这里让宿主成块、image 撑满宿主 -->
<style>
:host {
	display: block;
}
image {
	display: block;
	width: 100%;
	height: 100%;
}
</style>
<!-- #endif -->
