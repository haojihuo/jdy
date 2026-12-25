<template>
	<view class="runtime-field">
		<view class="runtime-field__head">
			<text class="runtime-field__label">
				{{ field.label }}<text v-if="field.required" class="runtime-field__required">*</text>
			</text>
		</view>
		<text v-if="field.description" class="runtime-field__desc">{{ field.description }}</text>
		<view class="runtime-field__control">
			<slot />
		</view>
		<!-- #ifdef H5 -->
		<ExtBar :field="field" />
		<!-- #endif -->
	</view>
</template>

<script setup>
// #ifdef H5
import ExtBar from '@/components/extension/ExtBar.vue'
// #endif

defineProps({
	field: {
		type: Object,
		required: true
	}
})
</script>

<style scoped lang="scss">
.runtime-field {
	margin-bottom: 32rpx;
}

.runtime-field:last-child {
	margin-bottom: 0;
}

.runtime-field__head {
	margin-bottom: 14rpx;
}

.runtime-field__label {
	font-size: 28rpx;
	font-weight: 400;
	color: #1f2937;
	line-height: 1.4;
}

.runtime-field__required {
	color: #ee0a24;
	margin-left: 2rpx;
}

.runtime-field__desc {
	display: block;
	font-size: 24rpx;
	color: #86909c;
	line-height: 1.4;
	margin: -6rpx 0 10rpx;
}

.runtime-field__control {
	width: 100%;
}
</style>
