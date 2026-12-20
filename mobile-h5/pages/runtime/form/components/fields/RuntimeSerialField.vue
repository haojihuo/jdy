<template>
	<view class="serial-field">
		<view
			class="serial-field__input-wrap runtime-control-box runtime-control-box--readonly"
			:class="{ 'serial-field__input-wrap--pending': isPending }"
		>
			<input
				class="serial-field__input"
				:class="{ 'serial-field__input--value': !isPending }"
				:value="displayText"
				disabled
			/>
			<text class="serial-field__suffix">自动</text>
		</view>
	</view>
</template>

<script setup>
import { computed } from 'vue'
import { getSerialDisplayText } from '@/utils/field/serial-field.js'

const props = defineProps({
	modelValue: {
		type: [String, null],
		default: ''
	}
})

const displayText = computed(() => getSerialDisplayText(props.modelValue))
const isPending = computed(() => !String(props.modelValue ?? '').trim())
</script>

<style scoped lang="scss">
.serial-field__input-wrap {
	display: flex;
	align-items: center;
	min-height: 80rpx;
	padding: 0 24rpx;
	background: #f3f4f6;
	box-sizing: border-box;
}

.serial-field__input {
	flex: 1;
	min-width: 0;
	font-size: 28rpx;
	color: #6b7280;
	background: transparent;
}

.serial-field__input--value {
	color: #1f2937;
}

.serial-field__suffix {
	flex-shrink: 0;
	margin-left: 16rpx;
	font-size: 24rpx;
	color: #94a3b8;
}
</style>
