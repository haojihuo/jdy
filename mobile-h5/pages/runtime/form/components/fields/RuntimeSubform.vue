<template>
	<view class="runtime-subform">
		<view class="runtime-subform__head">
			<view class="runtime-subform__head-main">
				<text class="runtime-subform__label">
					{{ field.label || '子表单' }}<text v-if="field.required" class="runtime-subform__required">*</text>
				</text>
			</view>
			<view v-if="rows.length" class="runtime-subform__meta">
				<text class="runtime-subform__count">共 {{ rows.length }} 行</text>
				<text class="runtime-subform__expand-all" @click="toggleExpandAll">
					{{ expandAll ? '全部收起' : '全部展开' }}
					<text class="runtime-subform__expand-all-icon">{{ expandAll ? '∧' : '∨' }}</text>
				</text>
			</view>
		</view>
		<text v-if="field.description" class="runtime-subform__desc">{{ field.description }}</text>

		<view class="runtime-subform__panel">
			<view v-if="!rows.length" class="runtime-subform__empty">
				<text class="runtime-subform__empty-text">{{ settings.emptyText }}</text>
			</view>

			<view v-else class="runtime-subform__list">
				<view
					v-for="(row, rowIndex) in rows"
					:key="rowIndex"
					class="runtime-subform__row"
					:class="{ 'runtime-subform__row--expanded': isRowExpanded(rowIndex) }"
				>
					<view class="runtime-subform__row-head">
						<view class="runtime-subform__row-head-main">
							<view class="runtime-subform__row-index">{{ rowIndex + 1 }}</view>

							<text
								v-if="!isRowExpanded(rowIndex)"
								class="runtime-subform__row-brief"
								@click="toggleRow(rowIndex)"
							>{{ buildRowBrief(row) }}</text>
						</view>

						<view class="runtime-subform__row-actions">
							<view
								v-if="isRowExpanded(rowIndex) && canDeleteRow"
								class="runtime-subform__delete"
								@click.stop="removeRow(rowIndex)"
							>
								<app-image
									class="runtime-subform__delete-icon"
									src="/static/images/subform-delete.svg"
									mode="aspectFit"
									:preview="false"
								/>
								<text class="runtime-subform__delete-text">删除</text>
							</view>
							<text
								class="runtime-subform__row-chevron"
								:class="{ 'runtime-subform__row-chevron--open': isRowExpanded(rowIndex) }"
								@click="toggleRow(rowIndex)"
							>{{ isRowExpanded(rowIndex) ? '∧' : '∨' }}</text>
						</view>
					</view>

					<view v-show="isRowExpanded(rowIndex)" class="runtime-subform__row-body">
						<RuntimeWidget
							nested
							:fields="columnFields"
							:form-data="row"
							:root-form-data="rootFormData"
							:editable="editable && !field.readonly"
							:form-mode="formMode"
							:flat-fields="flatFields"
							:owner-subform-key="field.id"
						/>
					</view>
				</view>
			</view>

			<view
				v-if="canAddRow"
				class="runtime-subform__footer-add"
				@click="addRow"
			>
				<text class="runtime-subform__footer-add-icon">+</text>
				<text class="runtime-subform__footer-add-text">{{ settings.addButtonText || '新增一行' }}</text>
			</view>
		</view>
	</view>
</template>

<script setup>
import { computed, ref, watch, defineAsyncComponent } from 'vue'
import {
	getSubformSpecialSettings,
	readSubformRows,
	writeSubformRows
} from '@/utils/form-runtime/schema/subform-field.js'
import { createDefaultSubformRows, createNewSubformRow, getNumberFieldConfig, formatNumberReadonlyText } from '../../runtime-form.js'

const RuntimeWidget = defineAsyncComponent(() => import('../RuntimeWidget.vue'))

const BRIEF_SKIP_TYPES = new Set([
	'attachment',
	'image_upload',
	'query',
	'select_data',
	'rich_text',
	'divider',
	'tabs',
	'subform',
	'serial_number'
])

const props = defineProps({
	field: { type: Object, required: true },
	formData: { type: Object, required: true },
	rootFormData: { type: Object, default: null },
	editable: { type: Boolean, default: true },
	formMode: { type: String, default: 'create' },
	flatFields: { type: Array, default: () => [] }
})

const settings = computed(() => getSubformSpecialSettings(props.field))
const columnFields = computed(() => props.field?.subformColumnFields || [])
const rootFormData = computed(() => props.rootFormData || props.formData)
const rows = computed(() => readSubformRows(props.formData, props.field.id))

const expandedRows = ref([])
const expandAll = ref(false)

const briefColumns = computed(() =>
	(columnFields.value || [])
		.filter((col) => !col.subformCellUnsupported && !BRIEF_SKIP_TYPES.has(col.type))
		.slice(0, 3)
)

const canAddRow = computed(() => {
	if (!props.editable || props.field?.readonly) return false
	if (!settings.value.addable) return false
	return rows.value.length < settings.value.maxRows
})

const canDeleteRow = computed(() => {
	if (!props.editable || props.field?.readonly) return false
	if (!settings.value.deletable) return false
	return rows.value.length > settings.value.minRows
})

function formatBriefCell(field, value) {
	if (value === null || value === undefined || value === '') return ''
	if (field?.type === 'number') {
		const text = formatNumberReadonlyText(field, value)
		return text && getNumberFieldConfig(field).isPercent ? `${text}%` : text
	}
	if (typeof value === 'string') return value.trim()
	if (typeof value === 'number') return String(value)
	if (Array.isArray(value)) {
		if (!value.length) return ''
		return value
			.map((item) => {
				if (item && typeof item === 'object') {
					return item.name || item.label || ''
				}
				return String(item ?? '')
			})
			.filter(Boolean)
			.join('、')
	}
	if (typeof value === 'object') {
		return value.name || value.label || ''
	}
	return String(value)
}

function buildRowBrief(row) {
	if (!briefColumns.value.length) return '点击展开填写'
	const parts = briefColumns.value.map((col) => {
		const text = formatBriefCell(col, row[col.id])
		return text || '暂无内容'
	})
	return parts.join(' · ')
}

function isRowExpanded(rowIndex) {
	return expandedRows.value.includes(rowIndex)
}

function toggleRow(rowIndex) {
	const idx = expandedRows.value.indexOf(rowIndex)
	if (idx > -1) {
		expandedRows.value.splice(idx, 1)
		expandAll.value = false
		return
	}
	expandedRows.value.push(rowIndex)
	if (expandedRows.value.length === rows.value.length) {
		expandAll.value = true
	}
}

function toggleExpandAll() {
	if (!rows.value.length) return
	if (expandAll.value) {
		expandedRows.value = []
		expandAll.value = false
		return
	}
	expandedRows.value = rows.value.map((_, index) => index)
	expandAll.value = true
}

function addRow() {
	if (!canAddRow.value) return
	const next = [...rows.value, createNewSubformRow(props.field)]
	writeSubformRows(props.formData, props.field.id, next)
	const newIndex = next.length - 1
	expandedRows.value.push(newIndex)
}

function removeRow(rowIndex) {
	if (!canDeleteRow.value) return
	const next = rows.value.filter((_, idx) => idx !== rowIndex)
	writeSubformRows(props.formData, props.field.id, next)
	expandedRows.value = expandedRows.value
		.filter((idx) => idx !== rowIndex)
		.map((idx) => (idx > rowIndex ? idx - 1 : idx))
	if (!expandedRows.value.length) {
		expandAll.value = false
	}
}

// 按关联规则隐藏时整张子表已被清掉，重新显示时补回默认行（对齐 PC）
watch(
	() => props.editable && !props.field?.readonly && props.formData[props.field.id] === undefined,
	(missing) => {
		if (missing) writeSubformRows(props.formData, props.field.id, createDefaultSubformRows(props.field))
	},
	{ immediate: true }
)

watch(
	() => rows.value.length,
	(count) => {
		expandedRows.value = expandedRows.value.filter((idx) => idx < count)
		if (expandAll.value && count > 0) {
			expandedRows.value = Array.from({ length: count }, (_, index) => index)
		}
		if (!count) {
			expandAll.value = false
		}
	}
)
</script>

<style scoped lang="scss">
.runtime-subform {
	margin-bottom: 32rpx;
}

.runtime-subform__panel {
	padding: 12rpx;
	border-radius: 16rpx;
	background: #f0f7ff;
	border: 1rpx solid #d9e9ff;
	box-sizing: border-box;
}

.runtime-subform__head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 16rpx;
	margin-bottom: 14rpx;
}

.runtime-subform__head-main {
	min-width: 0;
	flex: 1;
}

.runtime-subform__label {
	font-size: 28rpx;
	font-weight: 400;
	color: #1f2937;
	line-height: 1.4;
}

.runtime-subform__required {
	color: #ee0a24;
	margin-left: 2rpx;
}

.runtime-subform__desc {
	display: block;
	font-size: 24rpx;
	color: #86909c;
	line-height: 1.4;
	margin: -6rpx 0 10rpx;
}

.runtime-subform__meta {
	display: flex;
	align-items: center;
	flex-shrink: 0;
	gap: 16rpx;
}

.runtime-subform__count {
	font-size: 24rpx;
	color: #969799;
	line-height: 1.4;
}

.runtime-subform__expand-all {
	font-size: 24rpx;
	color: #1989fa;
	line-height: 1.4;
}

.runtime-subform__expand-all-icon {
	margin-left: 4rpx;
}

.runtime-subform__empty {
	padding: 28rpx 24rpx;
	background: #fff;
	border: 1rpx solid #eef0f3;
	border-radius: 12rpx;
	text-align: center;
}

.runtime-subform__empty-text {
	font-size: 26rpx;
	color: #969799;
}

.runtime-subform__list {
	display: flex;
	flex-direction: column;
	gap: 12rpx;
}

.runtime-subform__row {
	background: #fff;
	border: 1rpx solid #eef0f3;
	border-radius: 12rpx;
	overflow: hidden;
}

.runtime-subform__row--expanded {
	border-color: #d9e9ff;
	box-shadow: 0 2rpx 8rpx rgba(25, 137, 250, 0.08);
}

.runtime-subform__row-head {
	display: flex;
	align-items: center;
	padding: 20rpx;
	min-height: 80rpx;
	box-sizing: border-box;
}

.runtime-subform__row-head-main {
	display: flex;
	align-items: center;
	flex: 1;
	min-width: 0;
}

.runtime-subform__row-index {
	flex-shrink: 0;
	width: 44rpx;
	height: 44rpx;
	margin-right: 16rpx;
	border-radius: 50%;
	background: #1989fa;
	color: #fff;
	font-size: 24rpx;
	font-weight: 600;
	line-height: 44rpx;
	text-align: center;
}

.runtime-subform__row-brief {
	flex: 1;
	min-width: 0;
	font-size: 26rpx;
	color: #646566;
	line-height: 1.5;
	word-break: break-word;
}

.runtime-subform__row-actions {
	display: flex;
	align-items: center;
	flex-shrink: 0;
	gap: 16rpx;
	margin-left: auto;
}

.runtime-subform__delete {
	display: flex;
	align-items: center;
	gap: 4rpx;
}

.runtime-subform__delete-icon {
	width: 28rpx;
	height: 28rpx;
	flex-shrink: 0;
}

.runtime-subform__delete-text {
	font-size: 26rpx;
	color: #ee0a24;
	line-height: 1.4;
}

.runtime-subform__row-chevron {
	font-size: 28rpx;
	color: #969799;
	line-height: 1;
	padding: 8rpx;
}

.runtime-subform__row-body {
	// padding: 0 16rpx 16rpx;
	border-top: 1rpx solid #f0f2f5;
}

.runtime-subform__footer-add {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 8rpx;
	min-height: 80rpx;
	margin-top: 16rpx;
	padding: 16rpx 24rpx;
	background: #fff;
	border: 1rpx dashed #b8c4e6;
	border-radius: 12rpx;
	box-sizing: border-box;
}

.runtime-subform__footer-add-icon {
	font-size: 32rpx;
	color: #1989fa;
	line-height: 1;
}

.runtime-subform__footer-add-text {
	font-size: 28rpx;
	color: #1989fa;
	line-height: 1.4;
}
</style>
