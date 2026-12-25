<template>
	<view class="hr" :class="{ 'hr--large': large }" hover-class="hr--hover" @click="emit('tap')">
		<view class="hr__main">
			<text class="hr__title">{{ title }}</text>
			<text v-if="desc" class="hr__desc">{{ desc }}</text>
		</view>
		<text v-if="tag" class="hr__tag" :class="`hr__tag--${tag.tone}`">{{ tag.text }}</text>
		<app-icon name="chevron-right" :size="30" color="#cbd5e1" />
	</view>
</template>

<script setup>
/** 产品首页各处的一行：标题、小字、右边的状态 */
import { computed } from 'vue'
import AppIcon from '@/components/app-icon/app-icon.vue'
import { useUiModeStore } from '@/store/ui-mode.js'

defineProps({
	title: { type: String, default: '' },
	desc: { type: String, default: '' },
	tag: { type: Object, default: null }
})
const emit = defineEmits(['tap'])
const ui = useUiModeStore()
const large = computed(() => ui.largeFontMode)
</script>

<style scoped>
.hr {
	--fs: 1;
	display: flex;
	align-items: center;
	min-height: 96rpx;
	padding: 18rpx 0;
	border-top: 1px solid #f1f5f9;
	box-sizing: border-box;
}
.hr--large { --fs: 1.25; }
.hr--hover { opacity: 0.7; }
.hr__main { flex: 1; min-width: 0; margin-right: 16rpx; }
.hr__title {
	display: block;
	font-size: calc(30rpx * var(--fs));
	line-height: 1.4;
	color: #0f172a;
	word-break: break-all;
}
.hr__desc { display: block; margin-top: 4rpx; font-size: calc(25rpx * var(--fs)); line-height: 1.4; color: #64748b; }
.hr__tag {
	flex-shrink: 0;
	margin-right: 8rpx;
	padding: 4rpx 16rpx;
	border-radius: 10rpx;
	font-size: calc(24rpx * var(--fs));
	color: #2563eb;
	background: #eff6ff;
}
.hr__tag--gray { color: #64748b; background: #f1f5f9; }
.hr__tag--green { color: #15803d; background: #ecfdf3; }
.hr__tag--orange { color: #c2410c; background: #fff7ed; }
.hr__tag--red { color: #dc2626; background: #fef2f2; }
</style>
