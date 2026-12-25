<template>
	<view class="ps" :class="{ 'ps--large': large }">
		<view class="ps__icon"><app-icon :name="state.icon" :size="64" color="#2b6eff" /></view>
		<text class="ps__title">{{ state.title }}</text>
		<text v-for="(line, i) in state.lines" :key="i" class="ps__line">{{ line }}</text>
		<view v-if="state.sources.length" class="ps__sources">
			<view v-for="s in state.sources" :key="`${s.system_id}-${s.column_id}`" class="ps__source" hover-class="ps__source--hover" @click="emit('source', s)">
				<text class="ps__source-text">去看「{{ s.name }}」</text>
				<app-icon name="chevron-right" :size="30" color="#94a3b8" />
			</view>
		</view>
		<view
			v-for="(b, i) in state.buttons"
			:key="b.key"
			class="ps__btn"
			:class="{ 'ps__btn--ghost': i > 0 }"
			hover-class="ps__btn--hover"
			@click="emit('act', b.key)"
		><text class="ps__btn-text">{{ b.text }}</text></view>
	</view>
</template>

<script setup>
/** 统一的空页面：说清这里是什么、为什么空、下一步点哪。文字在 utils/app/page-state.js */
import { computed } from 'vue'
import AppIcon from '@/components/app-icon/app-icon.vue'
import { useUiModeStore } from '@/store/ui-mode.js'

defineProps({ state: { type: Object, required: true } })
const emit = defineEmits(['act', 'source'])
const ui = useUiModeStore()
const large = computed(() => ui.largeFontMode)
</script>

<style scoped>
.ps {
	--fs: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	padding: 96rpx 48rpx 64rpx;
	box-sizing: border-box;
}
.ps--large { --fs: 1.25; }
.ps__icon {
	width: 136rpx;
	height: 136rpx;
	border-radius: 50%;
	background: #e6eeff;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-bottom: 32rpx;
}
.ps__title {
	font-size: calc(36rpx * var(--fs));
	font-weight: 600;
	color: #0f172a;
	text-align: center;
	margin-bottom: 12rpx;
}
.ps__line {
	font-size: calc(29rpx * var(--fs));
	line-height: 1.65;
	color: #64748b;
	text-align: center;
}
.ps__sources { width: 100%; margin-top: 32rpx; }
.ps__source {
	display: flex;
	align-items: center;
	background: #fff;
	border-radius: 20rpx;
	padding: 28rpx;
	margin-bottom: 16rpx;
	box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.05);
}
.ps__source--hover { background: #f8fafc; }
.ps__source-text { flex: 1; min-width: 0; font-size: calc(30rpx * var(--fs)); color: #0f172a; }
.ps__btn {
	width: 100%;
	min-height: 92rpx;
	margin-top: 28rpx;
	border-radius: 46rpx;
	background: #2b6eff;
	display: flex;
	align-items: center;
	justify-content: center;
}
.ps__btn--hover { opacity: 0.85; }
.ps__btn-text { font-size: calc(32rpx * var(--fs)); font-weight: 600; color: #fff; }
.ps__btn--ghost { background: #fff; border: 1px solid #bcd2ff; box-sizing: border-box; margin-top: 20rpx; }
.ps__btn--ghost .ps__btn-text { color: #2b6eff; }
</style>
