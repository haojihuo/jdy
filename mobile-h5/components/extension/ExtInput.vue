<template>
	<view v-if="choices.length" class="ext-input__chips">
		<text
			v-for="c in choices"
			:key="String(c.value)"
			class="ext-input__chip"
			:class="{ 'ext-input__chip--on': isOn(c.value) }"
			role="button"
			:aria-pressed="isOn(c.value)"
			@click="choose(c.value)"
		>{{ c.label }}</text>
	</view>
	<picker v-else-if="type === 'date'" mode="date" :value="dateValue" @change="emit('update:modelValue', $event.detail.value)">
		<view class="ext-input">{{ modelValue || '选日期' }}</view>
	</picker>
	<input
		v-else-if="type === 'number'"
		class="ext-input"
		type="digit"
		:value="String(modelValue ?? '')"
		:focus="autoFocus"
		@input="emit('update:modelValue', $event.detail.value)"
	/>
	<textarea
		v-else
		class="ext-input ext-input--area"
		auto-height
		:maxlength="-1"
		:value="String(modelValue ?? '')"
		:focus="autoFocus"
		@input="emit('update:modelValue', $event.detail.value)"
	/>
</template>

<script setup>
/** 对照卡里改一项、运行前补一项，都用它 */
import { computed } from 'vue'

const props = defineProps({
	type: { type: String, default: 'text' },
	options: { type: Array, default: () => [] },
	modelValue: { type: [String, Number, Boolean, Array], default: undefined },
	autoFocus: { type: Boolean, default: false }
})
const emit = defineEmits(['update:modelValue'])

const choices = computed(() => {
	if (props.type === 'boolean') return [{ value: true, label: '是' }, { value: false, label: '否' }]
	return props.type === 'enum' || props.type === 'multi_enum' ? props.options.map((o) => ({ value: o, label: o })) : []
})
const multi = computed(() => props.type === 'multi_enum')
const dateValue = computed(() => (/^\d{4}-\d{2}-\d{2}/.test(String(props.modelValue || '')) ? String(props.modelValue).slice(0, 10) : new Date().toLocaleDateString('sv')))
const isOn = (v) => (multi.value ? (props.modelValue || []).includes(v) : props.modelValue === v)

function choose(v) {
	if (!multi.value) return emit('update:modelValue', v)
	const now = props.modelValue || []
	return emit('update:modelValue', now.includes(v) ? now.filter((x) => x !== v) : [...now, v])
}
</script>

<style scoped lang="scss">
.ext-input {
	width: 100%;
	min-height: 44px;
	margin: 8rpx 0;
	padding: 16rpx 20rpx;
	border: 1px solid #94a3b8;
	border-radius: 12rpx;
	box-sizing: border-box;
	background: #fff;
	color: #1f2937;
	/* 小于 16px 时苹果手机点进去会自动放大页面 */
	font-size: max(16px, 1em);
	line-height: 1.5;
}

.ext-input--area {
	max-height: 300rpx;
}

.ext-input__chips {
	display: flex;
	flex-wrap: wrap;
	gap: 16rpx;
	padding: 12rpx 0;
}

.ext-input__chip {
	min-height: 44px;
	padding: 12rpx 28rpx;
	border: 1px solid #94a3b8;
	border-radius: 36rpx;
	box-sizing: border-box;
	background: #fff;
}

.ext-input__chip--on {
	border-color: #2b6eff;
	background: #2b6eff;
	color: #fff;
}
</style>
