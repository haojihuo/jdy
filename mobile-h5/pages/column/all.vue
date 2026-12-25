<template>
	<view class="ca" :class="{ 'ca--large': large }">
		<view v-if="problem" class="ca__scroll"><page-state :state="problem" @act="act" /></view>
		<template v-else>
			<view class="ca__search">
				<app-icon name="search" :size="32" color="#94a3b8" />
				<input v-model="keyword" class="ca__input" type="text" confirm-type="search" :maxlength="30" placeholder="搜功能" />
				<text v-if="keyword" class="ca__clear" @click="keyword = ''">清除</text>
			</view>
			<scroll-view scroll-y class="ca__scroll">
				<view class="ca__body">
					<text v-if="!columns" class="ca__line">加载中…</text>
					<text v-else-if="!groups.length" class="ca__line">没有找到「{{ keyword }}」</text>
					<view v-for="g in groups" :key="g.kind" class="ca__card">
						<text class="ca__title">{{ g.title }}</text>
						<home-row v-for="c in g.items" :key="c.id" :title="c.name" :desc="c.group" :tag="{ text: c.tag, tone: c.tone }" @tap="openColumn(toOpenNode(c), route.systemId)" />
					</view>
				</view>
			</scroll-view>
		</template>
		<product-tab v-if="route.systemId" current="all" :system-id="route.systemId" :system-name="route.systemName" />
	</view>
</template>

<script setup>
/** 一个系统的全部功能：按「能填、能看、自动生成、电脑上用」分好，不用懂栏目树 */
import { computed, reactive, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppIcon from '@/components/app-icon/app-icon.vue'
import HomeRow from '@/components/home-row/home-row.vue'
import PageState from '@/components/page-state/page-state.vue'
import ProductTab from '@/components/product-tab/product-tab.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { normalizeRouteOptions } from '@/utils/core/entry-url.js'
import { resolveSystemName } from '@/utils/app/session-gate.js'
import { describeState, kindOfError } from '@/utils/app/page-state.js'
import { backToProductHome, loadProductHome } from '@/utils/app/product-home.js'
import { groupColumns, toOpenNode } from '@/utils/app/product-home-core.js'
import { openColumn } from '@/utils/app/open-column.js'

const ui = useUiModeStore()
const large = computed(() => ui.largeFontMode)
const route = reactive({ systemId: '', systemName: '' })
const keyword = ref('')
const columns = ref(null)
const problem = ref(null)
const groups = computed(() => groupColumns(columns.value, keyword.value))

async function load() {
	problem.value = null
	try {
		const home = await loadProductHome(route.systemId)
		if (home?.enabled !== true) backToProductHome(route.systemId)
		else if (!home.columns.length) problem.value = describeState('nothing')
		else columns.value = home.columns
	} catch (e) {
		problem.value = describeState(kindOfError(e))
	}
}

function act(key) {
	if (key === 'retry') load()
	else if (key === 'desk') uni.reLaunch({ url: '/pages/work/index' })
	else backToProductHome(route.systemId)
}

onLoad((options) => {
	const o = normalizeRouteOptions(options)
	route.systemId = o.systemId || ''
	route.systemName = resolveSystemName(route.systemId, o.systemName || '')
	load()
})
</script>

<style scoped>
.ca {
	--fs: 1;
	height: 100vh;
	/* #ifdef H5 */
	height: calc(100vh - var(--window-top, 0px));
	height: calc(100dvh - var(--window-top, 0px));
	/* #endif */
	display: flex;
	flex-direction: column;
	background: #f4f6fb;
	overflow: hidden;
}
.ca--large { --fs: 1.25; }
.ca__search { flex-shrink: 0; display: flex; align-items: center; height: 84rpx; margin: 20rpx 28rpx 0; padding: 0 28rpx; border-radius: 42rpx; background: #fff; }
.ca__input { flex: 1; min-width: 0; height: 84rpx; margin-left: 14rpx; font-size: calc(29rpx * var(--fs)); }
.ca__clear { padding: 16rpx 0 16rpx 20rpx; font-size: calc(27rpx * var(--fs)); color: #2b6eff; }
.ca__scroll { flex: 1; min-height: 0; height: 0; }
.ca__body { padding: 20rpx 28rpx 40rpx; }
.ca__line { display: block; padding: 80rpx 0; text-align: center; font-size: calc(28rpx * var(--fs)); color: #64748b; }
.ca__card { margin-bottom: 24rpx; padding: 28rpx 28rpx 10rpx; border-radius: 24rpx; background: #fff; box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.05); }
.ca__title { display: block; margin-bottom: 14rpx; font-size: calc(31rpx * var(--fs)); font-weight: 600; color: #0f172a; }
</style>
