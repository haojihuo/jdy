<template>
	<view class="aggregate-runtime" :style="runtimeShellStyle">
		<AggregatePageDisplay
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
import AggregatePageDisplay from '@/pages/single/aggregate/AggregatePageDisplay.vue'
import { normalizeQueryValue } from '@/utils/core/entry-url.js'
import { createScrollHold } from '@/utils/ui/page-scroll-lock.js'

const displayRef = ref(null)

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

onLoad((options) => {
	routeParams.systemId = normalizeQueryValue(options.systemId ?? options.system_id ?? '')
	routeParams.columnId = normalizeQueryValue(options.columnId ?? options.column_id ?? '')
	routeParams.title = normalizeQueryValue(options.title ?? '')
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
	if (displayRef.value?.isDetailOpen?.()) {
		displayRef.value.closeDetail()
		return true
	}
	return false
})
</script>

<style scoped>
.aggregate-runtime {
	width: 100%;
	overflow: hidden;
	background: #f5f6f8;
	display: flex;
	flex-direction: column;
}
</style>
