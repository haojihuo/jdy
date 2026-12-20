<template>
	<!-- 没有 AI 权限的人从旧链接、收藏进到 AI 页面时盖住整页，说清楚找谁 -->
	<view v-if="blocked" class="gate">
		<app-icon name="lock" :size="72" color="#94a3b8" />
		<text class="gate-title">你还没有{{ name }}的权限</text>
		<text class="gate-desc">需要用的话，请联系企业管理员给你开通</text>
		<view class="gate-btn" @click="back"><text class="gate-btn-text">返回</text></view>
	</view>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { ensureAiAccess, useAiAccessStore } from '@/store/ai-access.js'

const props = defineProps({
	/** read 能看就行；write 要能搭建 */
	need: { type: String, default: 'read' },
	name: { type: String, default: '使用 AI' }
})

const access = useAiAccessStore()
const blocked = computed(() => access.known && !(props.need === 'write' ? access.canBuild : access.canUse))

onMounted(() => {
	ensureAiAccess()
})

const back = () => {
	if (getCurrentPages().length > 1) uni.navigateBack()
	else uni.reLaunch({ url: '/pages/home/index' })
}
</script>

<style scoped>
.gate {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 1200;
	background: #f4f6fb;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 0 60rpx;
}
.gate-title {
	margin-top: 32rpx;
	font-size: 34rpx;
	font-weight: 600;
	color: #111827;
}
.gate-desc {
	margin-top: 16rpx;
	font-size: 28rpx;
	color: #64748b;
	text-align: center;
}
.gate-btn {
	margin-top: 48rpx;
	padding: 20rpx 72rpx;
	border-radius: 999rpx;
	background: #2b6eff;
}
.gate-btn-text {
	font-size: 28rpx;
	color: #fff;
}
</style>
