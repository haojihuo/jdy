<template>
	<MobileChoiceSheet @cancel="onCancel" @confirm="onConfirm">
			<scroll-view
				scroll-y
				class="choice-sheet__body"
				:style="bodyStyle"
				:show-scrollbar="true"
			>
				<checkbox-group v-if="multiple" class="choice-sheet__group" @change="onMultiChange">
					<view
						v-for="(opt, idx) in options"
						:key="opt.value"
						class="choice-sheet__row"
					>
						<view
							class="choice-sheet__label"
							:style="resolveRuntimeOptionLabelStyle(field, idx)"
						>{{ opt.label }}</view>
						<view class="choice-sheet__mark">
							<checkbox
								class="choice-sheet__checkbox"
								:value="opt.value"
								:checked="draftMulti.includes(opt.value)"
								color="#1989fa"
							/>
						</view>
					</view>
				</checkbox-group>
				<view v-else>
					<view
						v-for="(opt, idx) in options"
						:key="opt.value"
						class="choice-sheet__row"
						:class="{ 'choice-sheet__row--active': draftSingle === opt.value }"
						@click="draftSingle = opt.value"
					>
						<view
							class="choice-sheet__label"
							:style="resolveRuntimeOptionLabelStyle(field, idx)"
						>{{ opt.label }}</view>
						<view class="choice-sheet__mark">
							<OrgSelectMark :checked="draftSingle === opt.value" :multiple="false" />
						</view>
					</view>
				</view>
			</scroll-view>
	</MobileChoiceSheet>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import MobileChoiceSheet from '@/components/mobile-choice-sheet/MobileChoiceSheet.vue'
import OrgSelectMark from '@/components/org-picker/OrgSelectMark.vue'
import {
	getRuntimeOptions,
	resolveRuntimeOptionLabelStyle,
	normalizeMultiSelectValue
} from '../../runtime-form.js'

const props = defineProps({
	field: {
		type: Object,
		required: true
	},
	multiple: {
		type: Boolean,
		default: false
	},
	modelValue: {
		type: [Array, String, Number],
		default: ''
	}
})

const emit = defineEmits(['cancel', 'confirm'])

const draftSingle = ref('')
const draftMulti = ref([])

const options = computed(() => getRuntimeOptions(props.field))

const bodyStyle = computed(() => {
	const windowHeight = uni.getSystemInfoSync().windowHeight || 667
	const bodyHeight = Math.floor(windowHeight * 0.36)
	return { height: `${bodyHeight}px` }
})

watch(
	() => props.modelValue,
	(value) => {
		if (props.multiple) {
			draftMulti.value = normalizeMultiSelectValue(value)
			return
		}
		draftSingle.value = value != null ? String(value) : ''
	},
	{ immediate: true }
)

function onCancel() {
	emit('cancel')
}

function onMultiChange(e) {
	draftMulti.value = e.detail.value || []
}

function onConfirm() {
	if (props.multiple) {
		emit('confirm', [...draftMulti.value])
		return
	}
	emit('confirm', draftSingle.value)
}
</script>

<style lang="scss">
@import '@/styles/mobile-choice-picker.scss';
</style>
