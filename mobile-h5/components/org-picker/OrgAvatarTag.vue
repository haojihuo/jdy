<template>
	<view class="org-tag" :class="{ 'org-tag--readonly': readonly }">
		<view
			class="org-tag__avatar"
			:style="{ background: avatarColorFromName(displayName) }"
		>
			<text class="org-tag__avatar-text">{{ avatarInitial(displayName) }}</text>
		</view>
		<text class="org-tag__name">{{ displayName }}</text>
		<text
			v-if="removable && !readonly"
			class="org-tag__remove"
			@click.stop="$emit('remove')"
		>×</text>
	</view>
</template>

<script setup>
import { computed } from 'vue'
import { avatarColorFromName, avatarInitial } from '@/utils/field/org-field.js'

const props = defineProps({
	item: {
		type: Object,
		default: null
	},
	readonly: {
		type: Boolean,
		default: false
	},
	removable: {
		type: Boolean,
		default: true
	}
})

defineEmits(['remove'])

const displayName = computed(() => String(props.item?.name || props.item?.id || ''))
</script>

<style scoped lang="scss">
.org-tag {
	display: inline-flex;
	align-items: center;
	max-width: 100%;
	padding: 6rpx 16rpx 6rpx 8rpx;
	margin: 0 12rpx 12rpx 0;
	background: #f3f4ff;
	border-radius: 999rpx;
	box-sizing: border-box;
}

.org-tag--readonly {
	background: #f3f4f6;
}

.org-tag__avatar {
	flex-shrink: 0;
	width: 40rpx;
	height: 40rpx;
	border-radius: 50%;
	display: flex;
	align-items: center;
	justify-content: center;
}

.org-tag__avatar-text {
	font-size: 22rpx;
	color: #fff;
	line-height: 1;
}

.org-tag__name {
	flex: 1;
	min-width: 0;
	margin-left: 8rpx;
	font-size: 26rpx;
	color: #1f2937;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.org-tag__remove {
	flex-shrink: 0;
	width: 32rpx;
	margin-left: 4rpx;
	font-size: 28rpx;
	color: #94a3b8;
	text-align: center;
	line-height: 1;
}
</style>
