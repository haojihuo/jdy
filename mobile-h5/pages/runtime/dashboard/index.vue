<template>
	<view class="dashboard-runtime" :style="runtimeShellStyle">
		<view v-if="missingScope" class="dashboard-runtime__empty">
			<text class="dashboard-runtime__empty-text">缺少栏目信息</text>
		</view>
		<DashboardPageDisplay
			v-else-if="routeReady"
			ref="displayRef"
			:system-app-id="routeParams.systemId"
			:column-id="routeParams.columnId"
			:node-name="routeParams.title"
			schema-view="published"
		/>
	</view>
</template>

<script setup>
import { computed, reactive, ref } from 'vue'
import { onLoad, onBackPress, onReady, onShow, onHide, onUnload } from '@dcloudio/uni-app'
import DashboardPageDisplay from '@/pages/single/dashboard/DashboardPageDisplay.vue'
import { normalizeQueryValue } from '@/utils/core/entry-url.js'
import { createScrollHold } from '@/utils/ui/page-scroll-lock.js'

const displayRef = ref(null)
const routeReady = ref(false)
const missingScope = ref(false)

const runtimeShellStyle = computed(() => {
	const height = uni.getSystemInfoSync().windowHeight || 667
	return {
		height: `${height}px`,
		minHeight: `${height}px`,
		maxHeight: `${height}px`
	}
})

const routeParams = reactive({
	systemId: '',
	columnId: '',
	title: ''
})

function applyOptions(options = {}) {
	routeParams.systemId = normalizeQueryValue(options.systemId ?? options.system_id ?? '')
	routeParams.columnId = normalizeQueryValue(options.columnId ?? options.column_id ?? '')
	routeParams.title = normalizeQueryValue(options.title ?? '')
}

onLoad((options) => {
	applyOptions(options || {})
	routeReady.value = !!(routeParams.systemId && routeParams.columnId)
	missingScope.value = !routeReady.value
})

const pageScrollHold = createScrollHold()
let pageAlive = true

onReady(() => {
	displayRef.value?.updatePageLayout?.()
})

onShow(() => {
	if (!pageAlive) return
	pageScrollHold.hold()
})

onHide(() => {
	pageScrollHold.release()
})

onUnload(() => {
	pageAlive = false
	pageScrollHold.release()
})

onBackPress(() => {
	if (displayRef.value?.isOverlayOpen?.()) {
		displayRef.value.closeTopOverlay()
		return true
	}
	return false
})
</script>

<style scoped>
.dashboard-runtime {
	width: 100%;
	overflow: hidden;
	background: #eef3fb;
	display: flex;
	flex-direction: column;
}

.dashboard-runtime__empty {
	flex: 1;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 48rpx;
}

.dashboard-runtime__empty-text {
	font-size: 28rpx;
	color: #64748b;
	text-align: center;
}
</style>
