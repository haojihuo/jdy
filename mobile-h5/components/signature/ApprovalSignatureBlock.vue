<template>
	<view v-if="enabled" class="approval-signature-block">
		<text class="approval-signature-block__label">
			手写签名<text v-if="required" class="approval-signature-block__required">*</text>
		</text>
		<view class="approval-signature-block__pad-wrap">
			<SignaturePad
				v-if="showCanvas"
				ref="padRef"
				class="approval-signature-block__pad"
				@change="onPadChange"
			/>
			<view
				v-else
				class="approval-signature-block__preview"
				@tap.stop="emit('preview', previewUrl)"
			>
				<image
					class="approval-signature-block__preview-img"
					:src="previewUrl"
					mode="aspectFit"
				/>
			</view>
		</view>
		<view class="approval-signature-block__actions">
			<text
				v-if="!showCanvas && previewUrl"
				class="approval-signature-block__link"
				@click="handleResign"
			>重签</text>
			<text
				v-if="showCanvas"
				class="approval-signature-block__link approval-signature-block__link--danger"
				@click="handleClear"
			>清空</text>
			<text
				v-if="showCanvas && hasDrawn"
				class="approval-signature-block__link"
				@click="handleConfirm"
			>确认签名</text>
		</view>
	</view>
</template>

<script setup>
import { ref, watch, nextTick } from 'vue'
import SignaturePad from '@/components/signature/SignaturePad.vue'

const props = defineProps({
	enabled: { type: Boolean, default: false },
	required: { type: Boolean, default: false },
	modelValue: { type: String, default: '' }
})

const emit = defineEmits(['update:modelValue', 'preview', 'change'])

const padRef = ref(null)
const showCanvas = ref(true)
const previewUrl = ref('')
const hasDrawn = ref(false)

const syncFromModel = () => {
	if (props.modelValue) {
		previewUrl.value = props.modelValue
		showCanvas.value = false
		hasDrawn.value = true
	} else {
		previewUrl.value = ''
		showCanvas.value = true
		hasDrawn.value = false
	}
}

watch(
	() => props.modelValue,
	() => syncFromModel(),
	{ immediate: true }
)

watch(
	() => props.enabled,
	(val) => {
		if (val && showCanvas.value) {
			nextTick(() => padRef.value?.init())
		}
	}
)

const initPad = () => {
	nextTick(() => {
		nextTick(() => padRef.value?.init())
	})
}

const onPadChange = (val) => {
	hasDrawn.value = val
	emit('change', val)
}

const handleClear = () => {
	padRef.value?.clear()
	hasDrawn.value = false
	emit('change', false)
}

const handleConfirm = async () => {
	try {
		const url = await padRef.value?.confirm()
		previewUrl.value = url
		showCanvas.value = false
		emit('update:modelValue', url)
		emit('change', true)
	} catch (err) {
		uni.showToast({ title: err?.message || '请先手写签名', icon: 'none' })
	}
}

const handleResign = () => {
	showCanvas.value = true
	previewUrl.value = ''
	hasDrawn.value = false
	emit('update:modelValue', '')
	emit('change', false)
	initPad()
}

const reset = () => {
	previewUrl.value = ''
	showCanvas.value = true
	hasDrawn.value = false
	emit('update:modelValue', '')
	emit('change', false)
	padRef.value?.clear()
}

defineExpose({ reset, initPad })
</script>

<style scoped>
.approval-signature-block {
	margin-top: 8rpx;
}

.approval-signature-block__label {
	display: block;
	margin-bottom: 12rpx;
	font-size: 26rpx;
	color: #64748b;
	line-height: 1.4;
}

.approval-signature-block__required {
	margin-left: 4rpx;
	color: #f5222d;
}

.approval-signature-block__pad-wrap {
	height: 280rpx;
	border: 1px solid #e5eaf0;
	border-radius: 16rpx;
	overflow: hidden;
	background: #f8fafc;
}

.approval-signature-block__pad {
	width: 100%;
	height: 100%;
}

.approval-signature-block__preview {
	width: 100%;
	height: 100%;
	display: flex;
	align-items: center;
	justify-content: center;
	background: #fff;
}

.approval-signature-block__preview-img {
	width: 100%;
	height: 100%;
}

.approval-signature-block__actions {
	display: flex;
	justify-content: flex-end;
	gap: 24rpx;
	margin-top: 12rpx;
}

.approval-signature-block__link {
	font-size: 26rpx;
	color: #1677ff;
	line-height: 1.4;
}

.approval-signature-block__link--danger {
	color: #f5222d;
}
</style>
