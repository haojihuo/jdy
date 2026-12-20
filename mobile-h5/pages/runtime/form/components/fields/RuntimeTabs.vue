<template>
	<view class="runtime-tabs">
		<view class="runtime-tabs__head">
			<text class="runtime-tabs__label">
				{{ field.label || '多标签' }}<text v-if="field.required" class="runtime-tabs__required">*</text>
			</text>
		</view>
		<text v-if="field.description" class="runtime-tabs__desc">{{ field.description }}</text>

		<view class="runtime-tabs__panel" :style="panelStyle">
			<scroll-view scroll-x class="runtime-tabs__nav" :show-scrollbar="false">
				<view class="runtime-tabs__nav-inner">
					<view
						v-for="tab in tabItems"
						:key="tab.id"
						class="runtime-tabs__tab"
						:class="{ 'runtime-tabs__tab--active': tab.id === activeTabId }"
						@click="activeTabId = tab.id"
					>
						<text class="runtime-tabs__tab-text">{{ tab.label }}</text>
					</view>
				</view>
			</scroll-view>

			<view class="runtime-tabs__body">
				<RuntimeWidget
					nested
					:fields="activePaneFields"
					:form-data="formData"
					:root-form-data="rootFormData"
					:editable="editable && !field.readonly"
					:form-mode="formMode"
					:flat-fields="flatFields"
				/>
			</view>
		</view>
	</view>
</template>

<script setup>
import { computed, ref, watch, defineAsyncComponent } from 'vue'

const RuntimeWidget = defineAsyncComponent(() => import('../RuntimeWidget.vue'))

const props = defineProps({
	field: { type: Object, required: true },
	formData: { type: Object, required: true },
	rootFormData: { type: Object, default: null },
	editable: { type: Boolean, default: true },
	formMode: { type: String, default: 'create' },
	flatFields: { type: Array, default: () => [] }
})

const tabItems = computed(() => {
	const items = props.field?.tabItems
	if (Array.isArray(items) && items.length) return items
	const panes = props.field?.tabsPaneFieldsByTabId || {}
	return Object.keys(panes).map((id) => ({ id, label: id }))
})

const activeTabId = ref('')

const customColorEnabled = computed(() => props.field?.specialSettings?.enableCustomColor === true)
const accentColor = computed(() => {
	const custom = String(props.field?.specialSettings?.customColor || '').trim()
	if (customColorEnabled.value && custom) return custom
	return '#1989fa'
})

const panelStyle = computed(() => {
	if (!customColorEnabled.value) return {}
	return { '--runtime-tabs-accent': accentColor.value }
})

watch(
	tabItems,
	(items) => {
		if (!items.length) {
			activeTabId.value = ''
			return
		}
		if (!items.some((item) => item.id === activeTabId.value)) {
			activeTabId.value = items[0].id
		}
	},
	{ immediate: true }
)

const activePaneFields = computed(() => {
	const map = props.field?.tabsPaneFieldsByTabId || {}
	return map[activeTabId.value] || []
})
</script>

<style scoped lang="scss">
.runtime-tabs {
	margin-bottom: 32rpx;
}

.runtime-tabs__head {
	margin-bottom: 14rpx;
}

.runtime-tabs__label {
	font-size: 28rpx;
	font-weight: 400;
	color: #1f2937;
	line-height: 1.4;
}

.runtime-tabs__required {
	color: #ee0a24;
	margin-left: 2rpx;
}

.runtime-tabs__desc {
	display: block;
	font-size: 24rpx;
	color: #86909c;
	line-height: 1.4;
	margin: -6rpx 0 10rpx;
}

.runtime-tabs__panel {
	padding: 12rpx 12rpx 20rpx;
	border-radius: 16rpx;
	background: #f0f7ff;
	border: 1rpx solid #d9e9ff;
	box-sizing: border-box;
}

.runtime-tabs__nav {
	width: 100%;
	white-space: nowrap;
	padding: 0 4rpx;
	box-sizing: border-box;
}

.runtime-tabs__nav-inner {
	position: relative;
	isolation: isolate;
	display: inline-flex;
	align-items: flex-end;
	min-width: 100%;
	padding-top: 8rpx;
}

.runtime-tabs__tab {
	position: relative;
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-width: 140rpx;
	max-width: 280rpx;
	margin-right: 8rpx;
	padding: 18rpx 28rpx 16rpx;
	border: 1rpx solid #c5daf5;
	border-bottom: none;
	border-radius: 12rpx 12rpx 0 0;
	background: rgba(255, 255, 255, 0.55);
	box-sizing: border-box;
}

.runtime-tabs__tab:last-child {
	margin-right: 0;
}

.runtime-tabs__tab-text {
	font-size: 26rpx;
	color: #646566;
	line-height: 1.4;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	max-width: 220rpx;
}

.runtime-tabs__tab--active {
	z-index: 1;
	padding-bottom: 17rpx;
	margin-bottom: -1rpx;
	background: #fff;
	border-color: #eef0f3;
	box-shadow: inset 0 4rpx 0 var(--runtime-tabs-accent, #1989fa);
}

.runtime-tabs__tab--active .runtime-tabs__tab-text {
	color: var(--runtime-tabs-accent, #1989fa);
	font-weight: 500;
}

.runtime-tabs__body {
	position: relative;
	z-index: 1;
	// padding: 20rpx;
	border: 1rpx solid #eef0f3;
	border-radius: 0 12rpx 12rpx 12rpx;
	background: #fff;
	box-sizing: border-box;
}
</style>
