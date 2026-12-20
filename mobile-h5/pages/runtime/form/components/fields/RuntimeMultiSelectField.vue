<template>
	<view class="ms-field">
		<RuntimeChoiceTrigger
			v-if="!readonly"
			display-mode="tags"
			tag-removable
			:placeholder="placeholder"
			:has-value="values.length > 0"
			:segments="displaySegments"
			@click="pickerVisible = true"
			@remove-tag="removeOne"
		/>
		<RuntimeChoiceTrigger
			v-else
			readonly
			display-mode="wrap"
			:show-arrow="false"
			:placeholder="placeholder"
			:has-value="values.length > 0"
			:segments="readonlySegments"
		/>

		<RuntimeChoicePickerSheet
			v-if="pickerVisible"
			:field="field"
			:multiple="true"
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
	buildRuntimeOptionDisplaySegments,
	normalizeMultiSelectValue
} from '../../runtime-form.js'

const props = defineProps({
	field: {
		type: Object,
		required: true
	},
	modelValue: {
		type: [Array, String],
		default: () => []
	},
	readonly: {
		type: Boolean,
		default: false
	}
})

const emit = defineEmits(['update:modelValue'])

const pickerVisible = ref(false)

const placeholder = computed(() => getSelectPlaceholder(props.field))
const values = computed(() => normalizeMultiSelectValue(props.modelValue))

const displaySegments = computed(() =>
	buildRuntimeOptionDisplaySegments(props.field, values.value)
)

const readonlySegments = computed(() =>
	buildRuntimeOptionDisplaySegments(props.field, values.value, { readonly: true })
)

function removeOne(rawValue) {
	const key = String(rawValue ?? '')
	const next = values.value.filter((v) => String(v) !== key)
	emit('update:modelValue', next)
}

function onConfirm(next) {
	emit('update:modelValue', Array.isArray(next) ? next : [])
	pickerVisible.value = false
}
</script>

<style scoped lang="scss">
.ms-field {
	width: 100%;
	box-sizing: border-box;
}
</style>
