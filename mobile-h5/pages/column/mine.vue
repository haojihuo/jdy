<template>
	<view class="cm" :class="{ 'cm--large': large }">
		<page-state v-if="problem" :state="problem" @act="act" />
		<text v-else-if="!home" class="cm__line">加载中…</text>
		<view v-else class="cm__card">
			<my-records :system-id="systemId" :rows="home.recent" :columns="home.columns" />
			<text class="cm__foot">{{ home.recent.length >= 25 ? '这里是最近填的，更早的请到「全部功能」里打开对应的表查' : '就这些了' }}</text>
		</view>
	</view>
</template>

<script setup>
/** 我在这个系统里填过的，最近的在前 */
import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import MyRecords from '@/components/my-records/my-records.vue'
import PageState from '@/components/page-state/page-state.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { normalizeRouteOptions } from '@/utils/core/entry-url.js'
import { describeState, kindOfError } from '@/utils/app/page-state.js'
import { backToProductHome, loadProductHome } from '@/utils/app/product-home.js'

const ui = useUiModeStore()
const large = computed(() => ui.largeFontMode)
const systemId = ref('')
const home = ref(null)
const problem = ref(null)

async function load() {
	if (!systemId.value) return
	try {
		const got = await loadProductHome(systemId.value)
		if (got?.enabled !== true) {
			backToProductHome(systemId.value)
			return
		}
		home.value = got
		const failed = got.partial.includes('forms')
		problem.value = got.recent.length ? null : describeState(failed ? 'failed' : 'mine')
	} catch (e) {
		problem.value = describeState(kindOfError(e))
	}
}

function act(key) {
	if (key === 'retry') {
		problem.value = null
		loadProductHome(systemId.value, { force: true }).catch(() => undefined).then(load)
	} else if (key === 'desk') uni.reLaunch({ url: '/pages/work/index' })
	else backToProductHome(systemId.value)
}

onLoad((options) => {
	systemId.value = normalizeRouteOptions(options).systemId || ''
})
onShow(load)
</script>

<style scoped>
.cm { --fs: 1; min-height: 100vh; background: #f4f6fb; padding: 24rpx 28rpx 60rpx; box-sizing: border-box; }
.cm--large { --fs: 1.25; }
.cm__card { padding: 10rpx 28rpx; border-radius: 24rpx; background: #fff; }
.cm__line, .cm__foot { display: block; padding: 36rpx 0; text-align: center; font-size: calc(26rpx * var(--fs)); line-height: 1.5; color: #94a3b8; }
</style>
