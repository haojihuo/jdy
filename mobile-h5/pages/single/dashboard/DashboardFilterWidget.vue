<template>

	<view class="filter-card" :style="cardStyle">

		<text v-if="showCardTitle" class="filter-card__title">{{ widget.title }}</text>

		<view class="filter-head">

			<text class="filter-card__field">{{ fieldLabel }}</text>

			<picker

				v-if="fieldReady"

				mode="selector"

				:range="operatorLabels"

				:value="operatorIndex"

				@change="onOperatorChange"

			>

				<view class="filter-operator">

					<text class="filter-operator__text">{{ operatorLabel }}</text>

					<text class="filter-operator__arrow">▾</text>

				</view>

			</picker>

			<view v-else class="filter-operator filter-operator--disabled">

				<text class="filter-operator__text">{{ operatorLabel }}</text>

				<text class="filter-operator__arrow">▾</text>

			</view>

		</view>

		<text v-if="!fieldReady" class="filter-hint filter-hint--empty">请先配置筛选字段</text>

		<template v-else>

			<text v-if="mode === 'none'" class="filter-hint">无需选择筛选值</text>

			<view

				v-else-if="mode === 'multi' || (mode === 'single' && widget.filterMeta.kind === 'dropdown' && options.length)"

				class="filter-trigger"

				@click="emit('pick-options')"

			>

				<text class="filter-trigger__text" :class="{ 'filter-trigger__text--placeholder': !summary }">{{ summary || '请输入筛选条件' }}</text>

				<text class="filter-operator__arrow">▾</text>

			</view>

			<view v-else-if="mode === 'range'" class="filter-range">
				<view v-if="isTimeKind" class="filter-range__item">
					<picker
						mode="date"
						:value="rangeStartValue"
						@change="setRange(0, $event.detail.value, true)"
					>
						<view class="filter-box" :class="{ 'filter-box--placeholder': !values[0] }">{{ values[0] || '开始日期' }}</view>
					</picker>
				</view>
				<input
					v-else-if="isRangeKind"
					class="filter-box filter-input filter-range__item"
					type="digit"
					:value="values[0] || ''"
					placeholder="最小值"
					@input="setRange(0, $event.detail.value)"
					@blur="commitRange"
					@confirm="commitRange"
				/>
				<text class="filter-range__sep">至</text>
				<view v-if="isTimeKind" class="filter-range__item">
					<picker
						mode="date"
						:value="rangeEndValue"
						@change="setRange(1, $event.detail.value, true)"
					>
						<view class="filter-box" :class="{ 'filter-box--placeholder': !values[1] }">{{ values[1] || '结束日期' }}</view>
					</picker>
				</view>
				<input
					v-else-if="isRangeKind"
					class="filter-box filter-input filter-range__item"
					type="digit"
					:value="values[1] || ''"
					placeholder="最大值"
					@input="setRange(1, $event.detail.value)"
					@blur="commitRange"
					@confirm="commitRange"
				/>
			</view>

			<view v-else-if="mode === 'single'" class="filter-single">
				<picker
					v-if="isTimeKind"
					mode="date"
					:value="singleDateValue"
					@change="setSingle($event.detail.value, true)"
				>
					<view class="filter-trigger">
						<text class="filter-trigger__text" :class="{ 'filter-trigger__text--placeholder': !values[0] }">{{ values[0] || '选择日期' }}</text>
						<text class="filter-operator__arrow">▾</text>
					</view>
				</picker>
				<input
					v-else
					class="filter-box filter-input filter-input--full"
					:type="isRangeKind ? 'digit' : 'text'"
					:value="values[0] || ''"
					placeholder="请输入筛选条件"
					@input="setSingle($event.detail.value)"
					@blur="commitSingle"
					@confirm="commitSingle"
				/>
			</view>

			<text
				v-if="showTextRangeHint"
				class="filter-hint filter-hint--warn"
			>仅当内容为阿拉伯数字时参与比较，非数字行将被排除</text>
		</template>
		<text v-if="showOverlapHint" class="filter-hint filter-hint--overlap">多个筛选条件同时生效，可能无数据</text>
	</view>
</template>



<script setup>

import { computed } from 'vue'

import {

	filterOperatorLabel,

	filterValueMode,

	filterValues,

	operatorsForKind,

	resolveFilterCardStyle

} from './dashboard-display.js'



const emit = defineEmits(['change', 'pick-options'])



const props = defineProps({

	widget: { type: Object, required: true },

	theme: { type: Object, required: true },

	state: { type: Object, default: () => ({ operator: 'in', values: [] }) },

	options: { type: Array, default: () => [] },

	summary: { type: String, default: '' },

	active: { type: Boolean, default: false },
	showOverlapHint: { type: Boolean, default: false }
})



const GENERIC_FIELD_LABELS = new Set(['筛选字段', '筛选', '字段'])



const cardStyle = computed(() => resolveFilterCardStyle(props.widget.style || {}, props.theme))

const fieldReady = computed(() => !!String(props.widget.filterMeta?.fieldId || '').trim())

const fieldLabel = computed(() => {

	const raw = String(props.widget.filterMeta?.fieldName || '').trim()

	if (raw && !GENERIC_FIELD_LABELS.has(raw)) return raw

	return String(props.widget.title || raw || '筛选').trim()

})

const showCardTitle = computed(() => {

	const title = String(props.widget.title || '').trim()

	if (!title || title === fieldLabel.value) return false

	return true

})

const operatorList = computed(() => operatorsForKind(props.widget.filterMeta.kind))

const operatorLabels = computed(() => operatorList.value.map((item) => item.label))

const operatorIndex = computed(() => {

	const index = operatorList.value.findIndex((item) => item.id === props.state.operator)

	return index >= 0 ? index : 0

})

const operatorLabel = computed(() => filterOperatorLabel(props.widget.filterMeta.kind, props.state.operator))

const isTimeKind = computed(() => props.widget.filterMeta?.kind === 'time')
const isRangeKind = computed(() => props.widget.filterMeta?.kind === 'range')
const mode = computed(() => filterValueMode(props.state.operator))

const values = computed(() => {
	if (props.state.operator === 'between') {
		return filterValues(props.state.values || [], 'between')
	}
	return props.state.values || []
})

const rangeStartValue = computed(() => normalizePickerDate(values.value[0]))
const rangeEndValue = computed(() => normalizePickerDate(values.value[1]))
const singleDateValue = computed(() => normalizePickerDate(values.value[0]))

const showTextRangeHint = computed(() => {
	if (props.widget.filterMeta?.kind !== 'range') return false
	const fieldType = String(props.widget.filterMeta?.fieldType || props.widget.style?.filterFieldType || '').toLowerCase()
	return fieldType === 'text' && mode.value !== 'none'
})



function normalizePickerDate(value) {
	const text = String(value ?? '').trim()
	return /^\d{4}-\d{2}-\d{2}$/.test(text) ? text : ''
}

function emitChange(next, immediate = false) {
	emit('change', immediate ? { ...next, immediate: true } : next)
}



function onOperatorChange(event) {

	if (!fieldReady.value) return

	const item = operatorList.value[Number(event?.detail?.value)]

	if (!item) return

	emitChange({ operator: item.id, values: [] }, filterValueMode(item.id) === 'none')

}



function setSingle(value, immediate = false) {
	const text = String(value ?? '').trim()
	const operator = props.state.operator
	if (!text) {
		emitChange({ ...props.state, values: [] }, immediate)
		return
	}
	emitChange({
		...props.state,
		values: filterValues([text], operator)
	}, immediate)
}

function setRange(index, value, immediate = false) {
	const next = filterValues(values.value.length ? values.value : ['', ''], 'between')
	next[index] = String(value ?? '').trim()
	emitChange({ ...props.state, values: next }, immediate)
}

function commitSingle() {
	emitChange({
		...props.state,
		values: filterValues(props.state.values || [], props.state.operator)
	}, true)
}

function commitRange() {
	emitChange({
		...props.state,
		values: filterValues(props.state.values || [], 'between')
	}, true)
}

</script>



<style scoped>

.filter-card {

	width: 100%;

	margin-bottom: 16rpx;

	padding: 24rpx 28rpx;

	box-sizing: border-box;

}



.filter-card__title {

	display: block;

	margin-bottom: 16rpx;

	font-size: 30rpx;

	font-weight: 600;

	line-height: 1.35;

}



.filter-head {

	display: flex;

	align-items: center;

	justify-content: space-between;

	gap: 20rpx;

	margin-bottom: 12rpx;

}



.filter-card__field {

	flex-shrink: 0;

	max-width: 38%;

	font-size: 28rpx;

	font-weight: 600;

	line-height: 1.35;

}



.filter-operator {

	display: flex;

	align-items: center;

	justify-content: flex-end;

	flex: 1;

	min-width: 0;

	min-height: 64rpx;

	padding: 0 16rpx;

	border-radius: 12rpx;

	background: rgba(148, 163, 184, 0.14);

	box-sizing: border-box;

}



.filter-operator--disabled {

	opacity: 0.55;

}



.filter-operator__text {

	flex: 1;

	min-width: 0;

	font-size: 26rpx;

	line-height: 1.35;

	text-align: right;

	white-space: nowrap;

	overflow: hidden;

	text-overflow: ellipsis;

}



.filter-trigger {

	display: flex;

	align-items: center;

	justify-content: space-between;

	width: 100%;

	min-height: 72rpx;

	padding: 0 20rpx;

	border-radius: 12rpx;

	background: rgba(148, 163, 184, 0.14);

	box-sizing: border-box;

}



.filter-trigger__text {

	flex: 1;

	min-width: 0;

	font-size: 26rpx;

	line-height: 1.35;

	color: #334155;

	overflow: hidden;

	white-space: nowrap;

	text-overflow: ellipsis;

}



.filter-operator__arrow {

	flex-shrink: 0;

	margin-left: 12rpx;

	color: #94a3b8;

	font-size: 22rpx;

}



.filter-trigger__text--placeholder {

	color: #94a3b8;

}



.filter-hint {

	font-size: 24rpx;

	color: #94a3b8;

}

.filter-hint--overlap {
	display: block;
	margin-top: 12rpx;
	color: #d97706;
	line-height: 1.45;
}

.filter-hint--empty {

	display: block;

	min-height: 72rpx;

	line-height: 72rpx;

}

.filter-hint--warn {
	display: block;
	margin-top: 12rpx;
	color: #d97706;
	line-height: 1.45;
}



.filter-range {

	display: flex;

	align-items: center;

	width: 100%;

	gap: 12rpx;

}



.filter-range__item {

	flex: 1;

	min-width: 0;

	width: 100%;

}



.filter-box {

	width: 100%;

	height: 72rpx;

	line-height: 72rpx;

	padding: 0 20rpx;

	border-radius: 12rpx;

	background: rgba(148, 163, 184, 0.14);

	font-size: 26rpx;

	color: #334155;

	box-sizing: border-box;

	overflow: hidden;

	white-space: nowrap;

	text-overflow: ellipsis;

}



.filter-box--placeholder {

	color: #94a3b8;

}



.filter-input {

	width: 100%;

	height: 72rpx;

	line-height: normal;

}



.filter-input--full {

	width: 100%;

}



.filter-range__sep {

	flex-shrink: 0;

	padding: 0 4rpx;

	color: #94a3b8;

	font-size: 26rpx;

}

</style>

