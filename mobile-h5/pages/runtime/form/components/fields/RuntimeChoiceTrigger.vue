<template>
	<view
		class="choice-trigger"
		:class="rootClass"
		@click="$emit('click', $event)"
	>
		<view class="choice-trigger__main">
			<view v-if="!hasValue" class="choice-trigger__placeholder">{{ placeholder }}</view>
			<view v-else-if="displayMode === 'tags' && segments.length" class="choice-trigger__tags">
				<view
					v-for="seg in segments"
					:key="seg.value || seg.label"
					class="choice-trigger__tag"
				>
					<text class="choice-trigger__tag-text" :style="seg.style">{{ seg.label }}</text>
					<text
						v-if="tagRemovable"
						class="choice-trigger__tag-close"
						@click.stop="$emit('remove-tag', seg.value)"
					>×</text>
				</view>
			</view>
			<view
				v-else-if="segments.length"
				class="choice-trigger__segments"
				:class="{ 'choice-trigger__segments--wrap': displayMode === 'wrap' }"
			>
				<template v-for="(seg, idx) in segments" :key="`${seg.value || seg.label}-${idx}`">
					<text v-if="idx > 0 && displayMode !== 'wrap'" class="choice-trigger__sep">、</text>
					<text
						class="choice-trigger__segment"
						:class="{ 'choice-trigger__segment--wrap': displayMode === 'wrap' }"
						:style="seg.style"
					>{{ seg.label }}</text>
				</template>
			</view>
			<text v-else class="choice-trigger__value" :style="valueInlineStyle">{{ valueText }}</text>
		</view>
		<text
			v-if="clearable && hasValue"
			class="choice-trigger__clear"
			@click.stop="$emit('clear')"
		>×</text>
		<text v-if="showArrow" class="choice-trigger__arrow">{{ '>' }}</text>
	</view>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
	placeholder: {
		type: String,
		default: '请选择'
	},
	hasValue: {
		type: Boolean,
		default: false
	},
	valueText: {
		type: String,
		default: ''
	},
	valueStyle: {
		type: Object,
		default: () => ({})
	},
	segments: {
		type: Array,
		default: () => []
	},
	readonly: {
		type: Boolean,
		default: false
	},
	showArrow: {
		type: Boolean,
		default: true
	},
	clearable: {
		type: Boolean,
		default: false
	},
	tagRemovable: {
		type: Boolean,
		default: false
	},
	displayMode: {
		type: String,
		default: 'single',
		validator: (v) => ['single', 'tags', 'wrap'].includes(v)
	}
})

defineEmits(['click', 'clear', 'remove-tag'])

const valueInlineStyle = computed(() => ({
	fontSize: '28rpx',
	lineHeight: '1.4',
	color: props.valueStyle?.color || '#1f2937'
}))

const rootClass = computed(() => ({
	'choice-trigger--readonly': props.readonly,
	'choice-trigger--tags': props.displayMode === 'tags' && props.hasValue,
	'choice-trigger--wrap': props.displayMode === 'wrap' && props.hasValue
}))
</script>

<style lang="scss">
@import '@/styles/mobile-choice-picker.scss';
</style>
