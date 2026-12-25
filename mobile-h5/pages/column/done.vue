<template>
	<view class="cd" :class="{ 'cd--large': large }">
		<view class="cd__icon"><app-icon name="check" :size="72" color="#fff" /></view>
		<text class="cd__title">提交好了</text>
		<text v-if="route.title" class="cd__sub">{{ route.title }}</text>

		<view v-if="flow" class="cd__card">
			<text class="cd__head">接下来会怎样</text>
			<view v-for="(s, i) in steps" :key="i" class="cd__step">
				<view class="cd__rail">
					<view class="cd__dot" :class="{ 'cd__dot--on': s.on }" />
					<view v-if="i < steps.length - 1" class="cd__bar" />
				</view>
				<view class="cd__step-main">
					<text class="cd__step-title">{{ s.title }}</text>
					<text v-if="s.desc" class="cd__step-desc">{{ s.desc }}</text>
				</view>
			</view>
		</view>

		<view v-if="canCreate" class="cd__btn" hover-class="cd__btn--hover" @click="again"><text class="cd__btn-text">再填一张</text></view>
		<view class="cd__btn" :class="{ 'cd__btn--ghost': canCreate }" hover-class="cd__btn--hover" @click="view">
			<text class="cd__btn-text">{{ flow ? '看这条的进度' : '看这条' }}</text>
		</view>
		<view class="cd__btn cd__btn--ghost" hover-class="cd__btn--hover" @click="backToProductHome(route.systemId)"><text class="cd__btn-text">回首页</text></view>
	</view>
</template>

<script setup>
/** 提交以后：告诉他交上了、现在到谁手里、下一步点哪 */
import { computed, reactive, ref } from 'vue'
import { onLoad, onUnload } from '@dcloudio/uni-app'
import AppIcon from '@/components/app-icon/app-icon.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { buildRuntimeFormUrl } from '@/api/form.js'
import { buildUniappPageUrl, normalizeRouteOptions } from '@/utils/core/entry-url.js'
import { backToProductHome, findHomeColumn } from '@/utils/app/product-home.js'
import { nextSteps } from '@/utils/app/product-home-core.js'
import { flowStates } from '@/utils/app/record-titles.js'
import { loadPlatformUserNameMap } from '@/utils/approval/list-display.js'

const ui = useUiModeStore()
const large = computed(() => ui.largeFontMode)
const route = reactive({ systemId: '', columnId: '', recordId: '', formType: '', title: '' })
const flow = ref(null)
const names = ref({})
const canCreate = ref(false)
const steps = computed(() => nextSteps(flow.value, names.value))
let timer = null

/** 审批是提交后几秒内建好的，刚打开没有就再问两次 */
async function loadFlow(left) {
	const got = (await flowStates(route.systemId, [route.recordId]))[route.recordId]
	if (got) {
		names.value = await loadPlatformUserNameMap().catch(() => ({}))
		flow.value = got
	} else if (left > 0) timer = setTimeout(() => loadFlow(left - 1), 1500)
}

const openForm = (extra) => buildRuntimeFormUrl({
	systemId: route.systemId, columnId: route.columnId, title: route.title, kind: 'form', formType: route.formType, source: 'home', ...extra
})
const again = () => uni.redirectTo({ url: openForm({ mode: 'create' }) })

function view() {
	uni.navigateTo({
		url: flow.value?.instance_id
			? buildUniappPageUrl('/pages/approval/detail', { approvalType: 2, mode: 'initiated', instanceId: flow.value.instance_id, systemId: route.systemId, columnId: route.columnId, recordId: route.recordId })
			: openForm({ mode: 'view', recordId: route.recordId })
	})
}

onLoad((options) => {
	Object.assign(route, normalizeRouteOptions(options))
	if (route.formType !== 'normal') loadFlow(2)
	findHomeColumn(route.systemId, route.columnId).then((c) => {
		canCreate.value = c?.kind === 'fill'
		if (!route.title) route.title = c?.name || ''
	}).catch(() => undefined)
})

onUnload(() => clearTimeout(timer))
</script>

<style scoped>
.cd { --fs: 1; min-height: 100vh; padding: 72rpx 40rpx 60rpx; background: #f4f6fb; display: flex; flex-direction: column; align-items: center; box-sizing: border-box; }
.cd--large { --fs: 1.25; }
.cd__icon { width: 132rpx; height: 132rpx; border-radius: 50%; background: #16a34a; display: flex; align-items: center; justify-content: center; }
.cd__title { margin-top: 28rpx; font-size: calc(42rpx * var(--fs)); font-weight: 600; color: #0f172a; }
.cd__sub { margin-top: 8rpx; font-size: calc(28rpx * var(--fs)); color: #64748b; text-align: center; }
.cd__card { width: 100%; margin-top: 40rpx; padding: 30rpx; border-radius: 24rpx; background: #fff; box-sizing: border-box; }
.cd__head { display: block; margin-bottom: 24rpx; font-size: calc(31rpx * var(--fs)); font-weight: 600; color: #0f172a; }
.cd__step { display: flex; }
.cd__rail { width: 40rpx; flex-shrink: 0; display: flex; flex-direction: column; align-items: center; }
.cd__dot { width: 20rpx; height: 20rpx; margin-top: 12rpx; border-radius: 50%; background: #cbd5e1; }
.cd__dot--on { background: #16a34a; }
.cd__bar { flex: 1; width: 4rpx; margin-top: 6rpx; background: #e2e8f0; }
.cd__step-main { flex: 1; min-width: 0; padding: 0 0 26rpx 14rpx; }
.cd__step-title { display: block; font-size: calc(29rpx * var(--fs)); line-height: 1.5; color: #0f172a; }
.cd__step-desc { display: block; font-size: calc(26rpx * var(--fs)); line-height: 1.5; color: #64748b; }
.cd__btn { width: 100%; min-height: 92rpx; margin-top: 28rpx; border-radius: 46rpx; background: #2b6eff; border: 1px solid #2b6eff; display: flex; align-items: center; justify-content: center; box-sizing: border-box; }
.cd__btn--hover { opacity: 0.85; }
.cd__btn-text { font-size: calc(32rpx * var(--fs)); font-weight: 600; color: #fff; }
.cd__btn--ghost { background: #fff; border-color: #bcd2ff; }
.cd__btn--ghost .cd__btn-text { color: #2b6eff; }
</style>
