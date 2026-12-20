<template>
	<view v-if="displayUrl" class="signature-image" @tap.stop="handlePreview">
		<image
			class="signature-image__img"
			:src="displayUrl"
			mode="aspectFit"
		/>
	</view>
</template>

<script setup>
import { ref, watch } from 'vue'
import { fetchOssFileAccessUrl } from '@/utils/approval/signature.js'

const props = defineProps({
	fileId: { type: [String, Number], default: '' },
	url: { type: String, default: '' }
})

const emit = defineEmits(['preview'])

const displayUrl = ref('')

const resolveUrl = async () => {
	if (props.url) {
		displayUrl.value = props.url
		return
	}
	const id = String(props.fileId ?? '').trim()
	if (!id) {
		displayUrl.value = ''
		return
	}
	try {
		displayUrl.value = await fetchOssFileAccessUrl(id)
	} catch {
		displayUrl.value = ''
	}
}

watch(
	() => [props.fileId, props.url],
	() => {
		resolveUrl()
	},
	{ immediate: true }
)

const handlePreview = () => {
	if (displayUrl.value) {
		emit('preview', displayUrl.value)
	}
}
</script>

<style scoped>
.signature-image {
	margin-top: 12rpx;
}

.signature-image__img {
	display: block;
	width: 280rpx;
	height: 120rpx;
	background: #fff;
	border: 1px solid #ebeef5;
	border-radius: 8rpx;
}
</style>
