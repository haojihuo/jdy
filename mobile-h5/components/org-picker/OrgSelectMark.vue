<template>
	<view
		class="org-select-mark"
		:class="{
			'org-select-mark--radio': !multiple,
			'org-select-mark--checkbox': multiple,
			'org-select-mark--checked': checked
		}"
	>
		<view v-if="checked && !multiple" class="org-select-mark__dot"></view>
		<text v-if="checked && multiple" class="org-select-mark__tick">✓</text>
	</view>
</template>

<script setup>
defineProps({
	checked: {
		type: Boolean,
		default: false
	},
	multiple: {
		type: Boolean,
		default: false
	}
})
</script>

<style scoped lang="scss">
.org-select-mark {
	flex-shrink: 0;
	width: 52rpx;
	height: 52rpx;
	border: 3rpx solid #c8c9cc;
	box-sizing: border-box;
	display: flex;
	align-items: center;
	justify-content: center;
	background: #fff;
}

.org-select-mark--radio {
	border-radius: 50%;
}

.org-select-mark--checkbox {
	border-radius: 8rpx;
}

.org-select-mark--checked {
	border-color: #1989fa;
}

.org-select-mark--checked.org-select-mark--checkbox {
	background: #1989fa;
}

.org-select-mark__dot {
	width: 28rpx;
	height: 28rpx;
	border-radius: 50%;
	background: #1989fa;
}

.org-select-mark__tick {
	font-size: 32rpx;
	font-weight: 600;
	color: #fff;
	line-height: 1;
}
</style>
