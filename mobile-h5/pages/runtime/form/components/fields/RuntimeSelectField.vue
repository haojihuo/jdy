<template>
	<view class="sf-field">
		<RuntimeChoiceTrigger
			v-if="!readonly"
			clearable
			:placeholder="placeholder"
			:has-value="hasValue"
			:value-text="displayText"
			:value-style="displayStyle"
			@click="pickerVisible = true"
			@clear="onClear"
		/>
		<RuntimeChoiceTrigger
			v-else
			readonly
			:show-arrow="false"
			:placeholder="placeholder"
			:has-value="hasValue"
			:value-text="displayText || placeholder"
			:value-style="readonlyStyle"
		/>

		<RuntimeChoicePickerSheet
			v-if="pickerVisible"
			:field="field"
			:multiple="false"
			:model-value="modelValue"
			@cancel="pickerVisible = false"
			@confirm="onConfirm"
		/>
	</view>
</template>

<script setup>
import { computed, ref } from 'vue'
import RuntimeChoiceTrigger from './RuntimeChoiceTrigger.vue'
import RuntimeChoicePickerSheet from './RuntimeChoicePickerSheet.vue'
import {
	getSelectPlaceholder,
	resolveSelectDisplayStyle,
	resolveRuntimeOptionLabelStyleByValue,
	resolveOptionLabelByValue
} from '../../runtime-form.js'

const props = defineProps({
	field: {
		type: Object,
		required: true
	},
	modelValue: {
		type: [String, Number],
		default: ''
	},
	readonly: {
		type: Boolean,
		default: false
	}
})

const emit = defineEmits(['update:modelValue'])

const pickerVisible = ref(false)

const placeholder = computed(() => getSelectPlaceholder(props.field))
const displayText = computed(() => {
	const text = String(props.modelValue ?? '').trim()
	if (!text) return ''
	return resolveOptionLabelByValue(props.field, text)
})
const hasValue = computed(() => !!displayText.value)
const displayStyle = computed(() => resolveSelectDisplayStyle(props.field, props.modelValue))
const readonlyStyle = computed(() => {
	if (!hasValue.value) return { color: '#6b7280' }
	const custom = resolveRuntimeOptionLabelStyleByValue(props.field, props.modelValue, { readonly: true })
	return custom.color ? custom : { color: '#6b7280' }
})

function onClear() {
	emit('update:modelValue', '')
}

function onConfirm(value) {
	emit('update:modelValue', value != null ? String(value) : '')
	pickerVisible.value = false
}
</script>

<style scoped lang="scss">
.sf-field {
	width: 100%;
	box-sizing: border-box;
}
</style>
