<template>
	<view class="select-data-field" :class="{ 'select-data-field--readonly': readonly }">
		<!-- 未选择：虚线触发区（对齐成员选择器样式） -->
		<view
			v-if="!hasSelection && !readonly"
			class="select-data-field__trigger"
			@click="openPicker"
		>
			<text class="select-data-field__plus">+</text>
			<text class="select-data-field__trigger-text">{{ buttonLabel }}</text>
			<text v-if="triggerHint" class="select-data-field__trigger-hint">{{ triggerHint }}</text>
		</view>

		<!-- 已选择：数据卡片 -->
		<view v-else-if="hasSelection" class="select-data-field__card">
			<view v-if="showPreviewHeader" class="select-data-field__card-head">
				<text class="select-data-field__card-title">已选数据</text>
				<view v-if="!readonly" class="select-data-field__card-actions">
					<text class="select-data-field__link" @click.stop="openPicker">重新选择</text>
					<text class="select-data-field__link-divider">|</text>
					<text class="select-data-field__link select-data-field__link--muted" @click.stop="clearSelection">清空</text>
				</view>
			</view>

			<view
				v-if="formDisplayGroups.length"
				class="select-data-field__preview"
				:class="{ 'select-data-field__preview--clickable': !readonly }"
				@click="!readonly && openPicker()"
			>
				<template v-for="(group, gi) in formDisplayGroups" :key="gi">
					<view v-if="group.kind === 'root'" class="select-data-field__kv">
						<text class="select-data-field__kv-label">{{ group.column.label }}</text>
						<text class="select-data-field__kv-value">{{ cellDisplayText(group.column.key) }}</text>
					</view>
					<view v-else class="select-data-field__subform">
						<view class="select-data-field__subform-head">
							<text class="select-data-field__subform-title">{{ group.label }}</text>
						</view>
						<scroll-view scroll-x class="select-data-field__table-scroll">
							<view class="select-data-field__table">
								<view class="select-data-field__table-tr select-data-field__table-tr--head">
									<text
										v-for="col in group.columns"
										:key="col.key"
										class="select-data-field__table-th"
									>{{ col.label }}</text>
								</view>
								<view
									v-for="(row, ri) in subformDisplayRows(group)"
									:key="ri"
									class="select-data-field__table-tr"
								>
									<text
										v-for="(cell, ci) in row"
										:key="ci"
										class="select-data-field__table-td"
									>{{ cell }}</text>
								</view>
							</view>
						</scroll-view>
					</view>
				</template>
			</view>

			<view
				v-else
				class="select-data-field__summary"
				:class="{ 'select-data-field__summary--clickable': !readonly }"
				@click="!readonly && openPicker()"
			>
				<text class="select-data-field__summary-text">已选择 1 条关联数据</text>
				<text v-if="!readonly" class="select-data-field__summary-arrow">{{ '>' }}</text>
			</view>
		</view>

		<!-- 只读且无数据 -->
		<view v-else class="select-data-field__readonly-empty">{{ effectiveEmptyText }}</view>

		<OrgPickerOverlay :visible="pickerVisible">
			<SelectDataPickerPanel
				:special-settings="field.specialSettings || {}"
				:form-model="pickerFormModel"
				:fields="fields"
				:system-id="scopeSystemId"
				:column-id="scopeColumnId"
				:owner-subform-key="ownerSubformKey"
				@confirm="onPickerConfirm"
				@cancel="pickerVisible = false"
			/>
		</OrgPickerOverlay>
	</view>
</template>

<script setup>
import { computed, inject, ref } from 'vue'
import OrgPickerOverlay from '@/components/org-picker/OrgPickerOverlay.vue'
import SelectDataPickerPanel from './select-data-picker/SelectDataPickerPanel.vue'
import {
	buildPreviewGroupsFromDisplayPaths,
	collectSelectDataDisplaySnapshots,
	collectSelectDataSubformDisplayRows,
	formatSelectDataPathDisplayText,
	hasSelectDataDisplaySelection,
	resolveSelectDataEmptyText
} from '@/utils/form-runtime/select-data/select-data-display-utils.js'
import { readSelectDataSpecialSettings } from '@/utils/form-runtime/select-data/select-data-runtime-utils.js'

const props = defineProps({
	field: { type: Object, required: true },
	modelValue: { type: [Object, String, null], default: null },
	formData: { type: Object, default: () => ({}) },
	rootFormData: { type: Object, default: null },
	fields: { type: Array, default: () => [] },
	ownerSubformKey: { type: String, default: '' },
	readonly: { type: Boolean, default: false }
})

const emit = defineEmits(['update:modelValue'])

const runtimeScope = inject('runtimeUploadScope', () => ({ systemId: '', columnId: '' }))
const pickerVisible = ref(false)

const settings = computed(() => readSelectDataSpecialSettings(props.field?.specialSettings))

/** 子表内筛选：合并根表单 + 当前行（对齐 PC 子表 select_data 过滤上下文） */
const pickerFormModel = computed(() => {
	if (!props.ownerSubformKey) return props.formData
	const root = props.rootFormData || {}
	return { ...root, ...props.formData }
})

const scopeSystemId = computed(() => {
	const scope = typeof runtimeScope === 'function' ? runtimeScope() : runtimeScope
	return scope?.systemId ?? ''
})

const scopeColumnId = computed(() => {
	const scope = typeof runtimeScope === 'function' ? runtimeScope() : runtimeScope
	return scope?.columnId ?? ''
})

const buttonLabel = computed(() => {
	const custom = String(props.field?.specialSettings?.buttonText ?? '').trim()
	return custom || '选择数据'
})

const formDisplayGroups = computed(() => {
	const paths = settings.value.formDisplayFields
	return buildPreviewGroupsFromDisplayPaths(paths)
})

const displaySnapshots = computed(() => collectSelectDataDisplaySnapshots(props.modelValue))
const hasSelection = computed(() => hasSelectDataDisplaySelection(props.modelValue))
const effectiveEmptyText = computed(() =>
	resolveSelectDataEmptyText(props.field?.specialSettings, '暂无内容')
)

const placeholderHint = computed(() => {
	const text = String(props.field?.specialSettings?.placeholder ?? '').trim()
	if (!text || hasSelection.value || formDisplayGroups.value.length) return ''
	return text
})

const triggerHint = computed(() => placeholderHint.value || '')

const showPreviewHeader = computed(() => formDisplayGroups.value.length > 0 || !props.readonly)

function cellDisplayText(path) {
	return formatSelectDataPathDisplayText(
		displaySnapshots.value,
		path,
		effectiveEmptyText.value
	)
}

function subformDisplayRows(group) {
	return collectSelectDataSubformDisplayRows(
		displaySnapshots.value,
		group,
		effectiveEmptyText.value
	)
}

function applyFillUpdates(updates) {
	if (!updates || typeof updates !== 'object') return
	for (const [key, value] of Object.entries(updates)) {
		const target = props.fields.find((f) => f.id === key || f.code === key)
		if (target) {
			props.formData[target.id] = value
		} else {
			props.formData[key] = value
		}
	}
}

function openPicker() {
	if (props.readonly) return
	pickerVisible.value = true
}

function onPickerConfirm(payload) {
	if (!payload) return
	emit('update:modelValue', payload.storedValue ?? null)
	applyFillUpdates(payload.fillUpdates)
	pickerVisible.value = false
}

function clearSelection() {
	if (props.readonly) return
	emit('update:modelValue', null)
}
</script>

<style scoped lang="scss">
.select-data-field {
	width: 100%;
	box-sizing: border-box;
}

/* 未选：虚线触发 */
.select-data-field__trigger {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	min-height: 80rpx;
	padding: 16rpx 24rpx;
	border: 1rpx dashed #b8c4e6;
	border-radius: 16rpx;
	background: #fff;
	box-sizing: border-box;
}

.select-data-field__plus {
	flex-shrink: 0;
	margin-right: 8rpx;
	font-size: 32rpx;
	color: #1989fa;
	line-height: 1;
}

.select-data-field__trigger-text {
	font-size: 28rpx;
	color: #1989fa;
	line-height: 1.4;
}

.select-data-field__trigger-hint {
	flex: 1;
	min-width: 0;
	margin-left: 16rpx;
	font-size: 26rpx;
	color: #b8bec9;
	text-align: right;
	line-height: 1.4;
}

/* 已选：卡片 */
.select-data-field__card {
	border: 1rpx solid #e5e7eb;
	border-radius: 16rpx;
	background: #fff;
	overflow: hidden;
	box-sizing: border-box;
}

.select-data-field__card-head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 16rpx 24rpx;
	background: #f7f8fa;
	border-bottom: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.select-data-field__card-title {
	font-size: 24rpx;
	color: #86909c;
	line-height: 1.4;
}

.select-data-field__card-actions {
	display: flex;
	align-items: center;
	flex-shrink: 0;
}

.select-data-field__link {
	font-size: 24rpx;
	color: #1989fa;
	line-height: 1.4;
}

.select-data-field__link--muted {
	color: #969799;
}

.select-data-field__link-divider {
	margin: 0 12rpx;
	font-size: 22rpx;
	color: #dcdee0;
}

.select-data-field__preview {
	padding: 0 24rpx;
	box-sizing: border-box;
}

.select-data-field__preview--clickable:active {
	background: #fafbfc;
}

.select-data-field__kv {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	gap: 24rpx;
	padding: 20rpx 0;
	border-bottom: 1rpx solid #f0f1f5;
	box-sizing: border-box;
}

.select-data-field__kv:last-child {
	border-bottom: none;
}

.select-data-field__kv-label {
	flex: 0 0 38%;
	max-width: 38%;
	font-size: 26rpx;
	color: #86909c;
	line-height: 1.5;
}

.select-data-field__kv-value {
	flex: 1;
	min-width: 0;
	font-size: 28rpx;
	color: #1f2937;
	line-height: 1.5;
	text-align: right;
	word-break: break-word;
}

.select-data-field__subform {
	padding: 16rpx 0 20rpx;
	border-bottom: 1rpx solid #f0f1f5;
	box-sizing: border-box;
}

.select-data-field__subform:last-child {
	border-bottom: none;
}

.select-data-field__subform-head {
	margin-bottom: 12rpx;
}

.select-data-field__subform-title {
	font-size: 26rpx;
	color: #86909c;
	line-height: 1.4;
}

.select-data-field__table-scroll {
	width: 100%;
}

.select-data-field__table {
	min-width: 100%;
	border: 1rpx solid #ebedf0;
	border-radius: 8rpx;
	overflow: hidden;
}

.select-data-field__table-tr {
	display: flex;
	flex-direction: row;
	border-bottom: 1rpx solid #ebedf0;
}

.select-data-field__table-tr--head {
	background: #f7f8fa;
}

.select-data-field__table-th,
.select-data-field__table-td {
	flex: 1;
	min-width: 140rpx;
	padding: 12rpx 16rpx;
	font-size: 24rpx;
	line-height: 1.4;
	border-right: 1rpx solid #ebedf0;
	box-sizing: border-box;
	word-break: break-word;
}

.select-data-field__table-th {
	color: #646566;
	font-weight: 600;
}

.select-data-field__table-td {
	color: #323233;
}

.select-data-field__summary {
	display: flex;
	align-items: center;
	min-height: 80rpx;
	padding: 20rpx 24rpx;
	box-sizing: border-box;
}

.select-data-field__summary--clickable:active {
	background: #fafbfc;
}

.select-data-field__summary-text {
	flex: 1;
	font-size: 28rpx;
	color: #1f2937;
	line-height: 1.5;
}

.select-data-field__summary-arrow {
	flex-shrink: 0;
	margin-left: 8rpx;
	font-size: 28rpx;
	color: #c8c9cc;
}

.select-data-field__readonly-empty {
	display: flex;
	align-items: center;
	min-height: 80rpx;
	padding: 0 24rpx;
	font-size: 28rpx;
	color: #6b7280;
	background: #f3f4f6;
	border-radius: 16rpx;
	box-sizing: border-box;
}

.select-data-field__placeholder {
	display: block;
	margin-top: 12rpx;
	font-size: 24rpx;
	color: #969799;
	line-height: 1.5;
}

.select-data-field--readonly .select-data-field__card {
	background: #f3f4f6;
	border-color: transparent;
}

.select-data-field--readonly .select-data-field__card-head {
	background: transparent;
	border-bottom-color: #e5e7eb;
}

.select-data-field--readonly .select-data-field__kv-value,
.select-data-field--readonly .select-data-field__summary-text {
	color: #6b7280;
}

</style>
