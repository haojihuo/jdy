<template>
	<!-- 从底部弹出、能搜能滚的单选列表。系统自带的选择框最多放 6 个，选项多时用这个 -->
	<view v-if="visible" class="sp-mask" @click="close" @touchmove.stop.prevent>
		<view class="sp-panel" @click.stop @touchmove.stop>
			<view class="sp-head">
				<text class="sp-title">{{ title }}</text>
				<text class="sp-close" @click="close">关闭</text>
			</view>
			<view v-if="items.length > 6" class="sp-search">
				<input v-model="keyword" class="sp-input" type="text" confirm-type="search" :maxlength="40" :placeholder="placeholder" />
				<text v-if="keyword" class="sp-clear" @click="keyword = ''">清除</text>
			</view>
			<scroll-view scroll-y class="sp-list">
				<view v-for="item in shown" :key="item.value" class="sp-item" hover-class="sp-item--hover" @click="choose(item)">
					<text class="sp-item__name" :class="{ 'sp-item__name--on': item.value === value }">{{ item.label }}</text>
					<text v-if="item.value === value" class="sp-item__on">正在用</text>
				</view>
				<view v-if="!shown.length" class="sp-empty"><text class="sp-empty__text">没有找到，换个词试试</text></view>
			</scroll-view>
		</view>
	</view>
</template>

<script setup>
import { computed, ref, watch } from 'vue'

const props = defineProps({
	visible: { type: Boolean, default: false },
	title: { type: String, default: '请选择' },
	placeholder: { type: String, default: '输入名称查找' },
	/** [{ label, value }] */
	items: { type: Array, default: () => [] },
	value: { type: [String, Number], default: '' }
})
const emit = defineEmits(['update:visible', 'select'])

const keyword = ref('')
watch(() => props.visible, (open) => {
	if (open) keyword.value = ''
})

const shown = computed(() => {
	const kw = keyword.value.trim().toLowerCase()
	return kw ? props.items.filter((i) => String(i.label).toLowerCase().includes(kw)) : props.items
})

const close = () => emit('update:visible', false)
const choose = (item) => {
	close()
	if (item.value !== props.value) emit('select', item.value)
}
</script>

<style scoped>
.sp-mask {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 1000;
	background: rgba(15, 23, 42, 0.45);
	display: flex;
	align-items: flex-end;
}
.sp-panel {
	width: 100%;
	background: #fff;
	border-radius: 28rpx 28rpx 0 0;
	padding-bottom: env(safe-area-inset-bottom);
}
.sp-head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 28rpx 32rpx 16rpx;
}
.sp-title {
	font-size: 32rpx;
	font-weight: 600;
	color: #111827;
}
.sp-close {
	padding: 8rpx 0 8rpx 32rpx;
	font-size: 28rpx;
	color: #64748b;
}
.sp-search {
	display: flex;
	align-items: center;
	height: 76rpx;
	margin: 0 32rpx 12rpx;
	padding: 0 24rpx;
	border-radius: 38rpx;
	background: #f3f5f9;
}
.sp-input {
	flex: 1;
	min-width: 0;
	height: 76rpx;
	font-size: 28rpx;
}
.sp-clear {
	padding: 12rpx 0 12rpx 20rpx;
	font-size: 26rpx;
	color: #377fff;
}
.sp-list {
	height: 640rpx;
}
.sp-item {
	display: flex;
	align-items: center;
	padding: 28rpx 32rpx;
	border-bottom: 1px solid #f1f4f8;
}
.sp-item--hover {
	background: #f8fafc;
}
.sp-item__name {
	flex: 1;
	min-width: 0;
	font-size: 30rpx;
	color: #111827;
}
.sp-item__name--on {
	color: #2563eb;
	font-weight: 600;
}
.sp-item__on {
	margin-left: 16rpx;
	font-size: 24rpx;
	color: #2563eb;
}
.sp-empty {
	padding: 80rpx 32rpx;
	text-align: center;
}
.sp-empty__text {
	font-size: 28rpx;
	color: #94a3b8;
}
</style>
