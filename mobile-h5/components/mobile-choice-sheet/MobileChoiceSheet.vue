<template>
	<view class="choice-sheet">
		<view
			class="choice-sheet__mask"
			:class="{ 'choice-sheet__mask--visible': animated }"
			@click="handleCancel"
			@touchmove.stop.prevent="blockTouch"
		/>
		<view
			class="choice-sheet__panel"
			:class="{
				'choice-sheet__panel--visible': animated,
				'choice-sheet__panel--filter': mode === 'filter'
			}"
			:style="panelStyle"
			@click.stop
			@touchmove.stop.prevent="blockTouch"
		>
			<template v-if="mode === 'filter'">
				<view class="choice-sheet__handle" />
				<view class="choice-sheet__header">
					<text class="choice-sheet__title">{{ title }}</text>
					<text class="choice-sheet__close" @click="handleCancel">×</text>
				</view>
				<view class="choice-sheet__slot choice-sheet__slot--filter">
					<slot />
				</view>
				<view v-if="!hideFooter" class="choice-sheet__footer">
					<text v-if="!hideReset" class="choice-sheet__footer-reset" @click="handleReset">{{ resetText }}</text>
					<view class="choice-sheet__footer-confirm" @click="handleConfirm">
						<text class="choice-sheet__footer-confirm-text">{{ confirmText }}</text>
					</view>
				</view>
			</template>
			<template v-else>
				<view class="choice-sheet__toolbar">
					<text class="choice-sheet__btn" @click="handleCancel">{{ cancelText }}</text>
					<text class="choice-sheet__btn choice-sheet__btn--confirm" @click="handleConfirm">{{ confirmText }}</text>
				</view>
				<view class="choice-sheet__slot">
					<slot />
				</view>
			</template>
		</view>
	</view>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, nextTick } from 'vue'
import { onHide, onShow } from '@dcloudio/uni-app'
import { createScrollHold } from '@/utils/ui/page-scroll-lock.js'

const emit = defineEmits(['cancel', 'confirm', 'reset'])

const props = defineProps({
	mode: {
		type: String,
		default: 'toolbar'
	},
	title: {
		type: String,
		default: ''
	},
	cancelText: {
		type: String,
		default: '取消'
	},
	resetText: {
		type: String,
		default: '重置'
	},
	confirmText: {
		type: String,
		default: '完成'
	},
	hideFooter: {
		type: Boolean,
		default: false
	},
	hideReset: {
		type: Boolean,
		default: false
	}
})

const animated = ref(false)
const scrollHold = createScrollHold()
let sheetAlive = false

const panelStyle = computed(() => {
	if (props.mode === 'filter') return {}
	const safeBottom = uni.getSystemInfoSync().safeAreaInsets?.bottom || 0
	return safeBottom ? { paddingBottom: `${safeBottom}px` } : {}
})

onMounted(() => {
	sheetAlive = true
	scrollHold.hold()
	nextTick(() => {
		animated.value = true
	})
})

onUnmounted(() => {
	sheetAlive = false
	scrollHold.release()
})

onHide(() => {
	scrollHold.release()
})

onShow(() => {
	if (!sheetAlive) return
	scrollHold.hold()
})

function blockTouch() {}

function handleCancel() {
	if (!animated.value) {
		emit('cancel')
		return
	}
	animated.value = false
	setTimeout(() => emit('cancel'), 220)
}

function handleConfirm() {
	emit('confirm')
}

function handleReset() {
	emit('reset')
}
</script>

<style lang="scss">
@import '@/styles/mobile-choice-picker.scss';
</style>
