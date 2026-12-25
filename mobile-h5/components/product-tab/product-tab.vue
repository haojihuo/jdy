<template>
	<view class="pt" :class="{ 'pt--large': large }">
		<view v-for="t in tabs" :key="t.key" class="pt__item" @click="go(t.key)">
			<app-icon :name="t.icon" :size="44" :color="current === t.key ? '#2b6eff' : '#94a3b8'" />
			<text class="pt__text" :class="{ 'pt__text--on': current === t.key }">{{ t.text }}</text>
		</view>
	</view>
</template>

<script setup>
/** 产品首页底部两个按钮：首页、全部功能 */
import { computed } from 'vue'
import AppIcon from '@/components/app-icon/app-icon.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'
import { ALL_PATH, backToProductHome } from '@/utils/app/product-home.js'

const props = defineProps({
	current: { type: String, required: true },
	systemId: { type: [String, Number], required: true },
	systemName: { type: String, default: '' }
})
const ui = useUiModeStore()
const large = computed(() => ui.largeFontMode)
const tabs = [{ key: 'home', text: '首页', icon: 'home' }, { key: 'all', text: '全部功能', icon: 'grid' }]

function go(key) {
	if (key === props.current) return
	if (key === 'home') backToProductHome(props.systemId)
	else uni.navigateTo({ url: buildUniappPageUrl(ALL_PATH, { systemId: props.systemId, systemName: props.systemName }) })
}
</script>

<style scoped>
.pt {
	--fs: 1;
	flex-shrink: 0;
	display: flex;
	background: #fff;
	border-top: 1px solid #eef1f5;
	padding-bottom: env(safe-area-inset-bottom);
}
.pt--large { --fs: 1.25; }
.pt__item { flex: 1; min-height: 112rpx; display: flex; flex-direction: column; align-items: center; justify-content: center; }
.pt__text { font-size: calc(24rpx * var(--fs)); color: #94a3b8; margin-top: 4rpx; }
.pt__text--on { color: #2b6eff; font-weight: 600; }
</style>
