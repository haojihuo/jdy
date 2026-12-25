<template>
	<view :class="nested ? 'runtime-widget--nested' : 'pf-mobile-form'">
		<view v-if="showEmpty" class="runtime-widget__empty">
			<app-image
				class="runtime-widget__empty-img"
				src="/static/images/zwsj.svg"
				mode="aspectFit"
				:preview="false"
			/>
			<text class="runtime-widget__empty-text">{{ emptyText }}</text>
		</view>
		<view v-else :class="nested ? 'runtime-widget__nested-group' : 'pf-form-group pf-form-group--unified'">
			<template v-for="field in visibleFields" :key="field.id">
				<RuntimeDivider v-if="field.type === 'divider'" :field="field" />
				<RuntimeField
					v-else-if="field.type === 'input_text'"
					:field="field"
				>
						<view
							v-if="editable && !resolveRuntimeFieldReadonly(field)"
							class="runtime-control-box runtime-control-box--input"
						>
							<input
								v-model="formData[field.id]"
								class="runtime-input"
								placeholder-class="runtime-input__placeholder"
								:placeholder="getInputTextPlaceholder(field)"
								:maxlength="getInputTextMaxLength(field) || -1"
							/>
						</view>
						<view v-else class="runtime-readonly runtime-control-box runtime-control-box--readonly">
							{{ formData[field.id] || '' }}
						</view>
						<!-- #ifdef H5 -->
						<RuntimeVoiceInput v-if="editable && !resolveRuntimeFieldReadonly(field)" :field="field" :record="formData" />
						<!-- #endif -->
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'textarea'"
						:field="field"
					>
						<view
							v-if="editable && !resolveRuntimeFieldReadonly(field)"
							class="runtime-textarea-wrap runtime-control-box runtime-control-box--textarea"
						>
							<textarea
								v-model="formData[field.id]"
								class="runtime-textarea"
								placeholder-class="runtime-input__placeholder"
								:placeholder="getTextareaPlaceholder(field)"
								:style="textareaStyle(field)"
								:maxlength="getTextareaMaxLength(field)"
							/>
							<text class="runtime-textarea-count">
								{{ textareaCharCount(field) }}/{{ getTextareaMaxLength(field) }}
							</text>
						</view>
						<view v-else class="runtime-readonly runtime-control-box runtime-control-box--readonly runtime-control-box--textarea-readonly runtime-readonly--multiline">
							{{ formData[field.id] || '—' }}
						</view>
						<!-- #ifdef H5 -->
						<RuntimeVoiceInput v-if="editable && !resolveRuntimeFieldReadonly(field)" :field="field" :record="formData" />
						<!-- #endif -->
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'number'"
						:field="field"
					>
						<view
							v-if="editable && !resolveRuntimeFieldReadonly(field)"
							class="runtime-number-box runtime-control-box"
						>
							<input
								v-if="!getNumberFieldConfig(field).useFormatted"
								v-model="formData[field.id]"
								class="runtime-number-box__input"
								type="text"
								inputmode="decimal"
								placeholder-class="runtime-input__placeholder"
								:placeholder="getNumberFieldConfig(field).placeholder"
							/>
							<input
								v-else
								class="runtime-number-box__input"
								type="text"
								inputmode="decimal"
								placeholder-class="runtime-input__placeholder"
								:value="getNumberDisplay(field)"
								:placeholder="getNumberFieldConfig(field).placeholder"
								@input="(e) => onNumberDisplayInput(field, e)"
								@focus="() => onNumberDisplayFocus(field)"
								@blur="() => onNumberDisplayBlur(field)"
							/>
							<view class="runtime-number-box__affordance">
								<view class="runtime-number-box__stepper">
									<text class="runtime-number-box__stepper-btn" @click.stop="stepNumber(field, 1)">▲</text>
									<text class="runtime-number-box__stepper-btn" @click.stop="stepNumber(field, -1)">▼</text>
								</view>
							</view>
						</view>
						<view v-else class="runtime-readonly runtime-control-box runtime-control-box--readonly">
							{{ formatNumberReadonly(field) }}
						</view>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'date_time'"
						:field="field"
					>
						<template v-if="editable && !resolveRuntimeFieldReadonly(field)">
							<picker
								v-if="resolveDateTimePickerKind(field.specialSettings?.format) !== 'datetime'"
								mode="date"
								:fields="getDatePickerFields(field.specialSettings?.format)"
								:value="datePickerValue(field)"
								@change="(e) => onDatePickerChange(field, e)"
							>
								<view class="runtime-picker runtime-picker--date">
									<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
									<text
										class="runtime-picker__text"
										:class="formData[field.id] ? 'runtime-picker__value' : 'runtime-picker__placeholder'"
									>
										{{ formData[field.id] || getDateTimePlaceholder(field) }}
									</text>
									<text class="runtime-picker__arrow">{{ '>' }}</text>
								</view>
							</picker>
							<picker
								v-else
								mode="multiSelector"
								:range="dateTimeMultiRange(field)"
								:value="dateTimeMultiIndices(field)"
								@columnchange="(e) => onDateTimeMultiColumnChange(field, e)"
								@change="(e) => onDateTimeMultiChange(field, e)"
							>
								<view class="runtime-picker runtime-picker--date">
									<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
									<text
										class="runtime-picker__text"
										:class="formData[field.id] ? 'runtime-picker__value' : 'runtime-picker__placeholder'"
									>
										{{ dateTimeDisplayText(field) }}
									</text>
									<text class="runtime-picker__arrow">{{ '>' }}</text>
								</view>
							</picker>
						</template>
						<view v-else class="runtime-picker runtime-picker--date runtime-picker--readonly">
							<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
							<text class="runtime-picker__text runtime-picker__value">{{ formData[field.id] || '—' }}</text>
						</view>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'date_range'"
						:field="field"
					>
						<view
							v-if="editable && !resolveRuntimeFieldReadonly(field)"
							class="runtime-date-range-stack"
						>
							<picker
								v-if="isDateRangeDatetime(field)"
								mode="multiSelector"
								:range="dateTimeMultiRange(field, 0)"
								:value="dateTimeMultiIndices(field, 0)"
								@columnchange="(e) => onDateTimeMultiColumnChange(field, e, 0)"
								@change="(e) => onDateTimeMultiChange(field, e, 0)"
							>
								<view class="runtime-picker runtime-picker--date">
									<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
									<text
										class="runtime-picker__text"
										:class="dateRangeEdgeValue(field, 0) ? 'runtime-picker__value' : 'runtime-picker__placeholder'"
									>{{ dateRangeStartDisplayText(field) }}</text>
									<text class="runtime-picker__arrow">{{ '>' }}</text>
								</view>
							</picker>
							<picker
								v-else
								mode="date"
								:fields="getDatePickerFields(field.specialSettings?.format)"
								:value="dateRangePickerValue(field, 0)"
								@change="(e) => onDateRangePickerChange(field, 0, e)"
							>
								<view class="runtime-picker runtime-picker--date">
									<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
									<text
										class="runtime-picker__text"
										:class="dateRangeEdgeValue(field, 0) ? 'runtime-picker__value' : 'runtime-picker__placeholder'"
									>{{ dateRangeStartDisplayText(field) }}</text>
									<text class="runtime-picker__arrow">{{ '>' }}</text>
								</view>
							</picker>
							<picker
								v-if="isDateRangeDatetime(field)"
								mode="multiSelector"
								:range="dateTimeMultiRange(field, 1)"
								:value="dateTimeMultiIndices(field, 1)"
								@columnchange="(e) => onDateTimeMultiColumnChange(field, e, 1)"
								@change="(e) => onDateTimeMultiChange(field, e, 1)"
							>
								<view class="runtime-picker runtime-picker--date">
									<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
									<text
										class="runtime-picker__text"
										:class="dateRangeEdgeValue(field, 1) ? 'runtime-picker__value' : 'runtime-picker__placeholder'"
									>{{ dateRangeEndDisplayText(field) }}</text>
									<text class="runtime-picker__arrow">{{ '>' }}</text>
								</view>
							</picker>
							<picker
								v-else
								mode="date"
								:fields="getDatePickerFields(field.specialSettings?.format)"
								:value="dateRangePickerValue(field, 1)"
								@change="(e) => onDateRangePickerChange(field, 1, e)"
							>
								<view class="runtime-picker runtime-picker--date">
									<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
									<text
										class="runtime-picker__text"
										:class="dateRangeEdgeValue(field, 1) ? 'runtime-picker__value' : 'runtime-picker__placeholder'"
									>{{ dateRangeEndDisplayText(field) }}</text>
									<text class="runtime-picker__arrow">{{ '>' }}</text>
								</view>
							</picker>
						</view>
						<view v-else class="runtime-date-range-stack">
							<view class="runtime-picker runtime-picker--date runtime-picker--readonly">
								<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
								<text class="runtime-picker__text runtime-picker__value">
									{{ dateRangeEdgeValue(field, 0) || '—' }}
								</text>
							</view>
							<view class="runtime-picker runtime-picker--date runtime-picker--readonly">
								<view :class="['runtime-picker__icon', `runtime-picker__icon--${datePickerIconKind(field)}`]" />
								<text class="runtime-picker__text runtime-picker__value">
									{{ dateRangeEdgeValue(field, 1) || '—' }}
								</text>
							</view>
						</view>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'radio'"
						:field="field"
					>
						<radio-group
							v-if="editable && !resolveRuntimeFieldReadonly(field)"
							:class="choiceGroupClass(field)"
							@change="(e) => onRadioChange(field, e)"
						>
							<label
								v-for="(opt, idx) in getRuntimeOptions(field)"
								:key="opt.value"
								class="runtime-choice-item"
							>
								<radio
									:value="opt.value"
									:checked="formData[field.id] === opt.value"
									color="#1989fa"
								/>
								<text class="runtime-choice-item__text" :style="resolveRuntimeOptionLabelStyle(field, idx)">
									{{ opt.label }}
								</text>
							</label>
						</radio-group>
						<radio-group
							v-else
							:class="[choiceGroupClass(field), 'runtime-choice-group--readonly']"
						>
							<label
								v-for="(opt, idx) in getRuntimeOptions(field)"
								:key="opt.value"
								class="runtime-choice-item"
							>
								<radio
									:value="opt.value"
									:checked="formData[field.id] === opt.value"
									color="#1989fa"
									disabled
								/>
								<text
									class="runtime-choice-item__text"
									:style="resolveRuntimeOptionLabelStyle(field, idx, { readonly: true })"
								>
									{{ opt.label }}
								</text>
							</label>
						</radio-group>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'checkbox'"
						:field="field"
					>
						<checkbox-group
							v-if="editable && !resolveRuntimeFieldReadonly(field)"
							:class="choiceGroupClass(field)"
							@change="(e) => onCheckboxChange(field, e)"
						>
							<label
								v-for="(opt, idx) in getRuntimeOptions(field)"
								:key="opt.value"
								class="runtime-choice-item"
							>
								<checkbox
									:value="opt.value"
									:checked="(formData[field.id] || []).includes(opt.value)"
									color="#1989fa"
								/>
								<text class="runtime-choice-item__text" :style="resolveRuntimeOptionLabelStyle(field, idx)">
									{{ opt.label }}
								</text>
							</label>
						</checkbox-group>
						<checkbox-group
							v-else
							:class="[choiceGroupClass(field), 'runtime-choice-group--readonly']"
						>
							<label
								v-for="opt in getRuntimeOptions(field)"
								:key="opt.value"
								class="runtime-choice-item"
							>
								<checkbox
									:value="opt.value"
									:checked="(formData[field.id] || []).includes(opt.value)"
									color="#1989fa"
									disabled
								/>
								<text class="runtime-choice-item__text runtime-choice-item__text--readonly">
									{{ opt.label }}
								</text>
							</label>
						</checkbox-group>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'select'"
						:field="field"
					>
						<RuntimeSelectField
							:field="field"
							v-model="formData[field.id]"
							:readonly="!editable || resolveRuntimeFieldReadonly(field)"
						/>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'member_picker' || field.type === 'member_multi'"
						:field="field"
					>
						<OrgMemberField
							:field="field"
							v-model="formData[field.id]"
							:form-model="formData"
							:fields="fields"
							:apply-default="applyDefault"
							:readonly="!editable || resolveRuntimeFieldReadonly(field)"
						/>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'department_picker' || field.type === 'department_multi'"
						:field="field"
					>
						<OrgDeptField
							:field="field"
							v-model="formData[field.id]"
							:form-model="formData"
							:fields="fields"
							:apply-default="applyDefault"
							:readonly="!editable || resolveRuntimeFieldReadonly(field)"
						/>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'multi_select'"
						:field="field"
					>
						<RuntimeMultiSelectField
							:field="field"
							v-model="formData[field.id]"
							:readonly="!editable || resolveRuntimeFieldReadonly(field)"
						/>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'rich_text'"
						:field="field"
					>
						<RuntimeRichTextField
							:field="field"
							v-model="formData[field.id]"
							:readonly="!editable || resolveRuntimeFieldReadonly(field)"
						/>
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'serial_number'"
						:field="field"
					>
						<RuntimeSerialField v-model="formData[field.id]" />
					</RuntimeField>

					<RuntimeField
						v-else-if="field.type === 'attachment' || field.type === 'image_upload'"
						:field="field"
					>
						<RuntimeUploadField
							:field="field"
							v-model="formData[field.id]"
							:record="formData"
							:readonly="!editable || resolveRuntimeFieldReadonly(field)"
						/>
					</RuntimeField>

					<RuntimeQueryField
						v-else-if="field.type === 'query'"
						:field="field"
						:form-data="rootData"
						:fields="flatFieldList"
					/>

					<RuntimeField
						v-else-if="field.type === 'select_data'"
						:field="field"
					>
						<RuntimeSelectDataField
							v-model="formData[field.id]"
							:field="field"
							:form-data="formData"
							:root-form-data="rootData"
							:fields="flatFieldList"
							:owner-subform-key="ownerSubformKey"
							:readonly="!editable || resolveRuntimeFieldReadonly(field)"
						/>
					</RuntimeField>

					<RuntimeTabs
						v-else-if="field.type === 'tabs'"
						:field="field"
						:form-data="formData"
						:root-form-data="rootData"
						:editable="editable"
						:form-mode="formMode"
						:flat-fields="flatFieldList"
					/>

					<RuntimeSubform
						v-else-if="field.type === 'subform'"
						:field="field"
						:form-data="formData"
						:root-form-data="rootData"
						:editable="editable"
						:form-mode="formMode"
						:flat-fields="flatFieldList"
					/>

				<RuntimeField
					v-else-if="field.subformCellUnsupported"
					:field="field"
				>
					<view class="runtime-readonly runtime-control-box runtime-control-box--readonly">—</view>
				</RuntimeField>

				<view v-else class="runtime-unsupported">
					<text class="runtime-unsupported__label">{{ field.label || field.type }}</text>
					<text class="runtime-unsupported__tip">该字段类型暂不支持移动端编辑</text>
				</view>
			</template>
		</view>
	</view>
</template>

<script setup>
import { reactive, computed, watch, onMounted, inject, provide } from 'vue'
import RuntimeField from './RuntimeField.vue'
import RuntimeTabs from './fields/RuntimeTabs.vue'
import RuntimeSubform from './fields/RuntimeSubform.vue'
import OrgMemberField from '@/components/org-picker/OrgMemberField.vue'
import OrgDeptField from '@/components/org-picker/OrgDeptField.vue'
import RuntimeRichTextField from './fields/RuntimeRichTextField.vue'
import RuntimeSerialField from './fields/RuntimeSerialField.vue'
import RuntimeUploadField from './fields/RuntimeUploadField.vue'
import RuntimeDivider from './fields/RuntimeDivider.vue'
import RuntimeQueryField from './fields/RuntimeQueryField.vue'
import RuntimeSelectDataField from './fields/RuntimeSelectDataField.vue'
import RuntimeMultiSelectField from './fields/RuntimeMultiSelectField.vue'
import RuntimeSelectField from './fields/RuntimeSelectField.vue'
// #ifdef H5
import RuntimeVoiceInput from './fields/RuntimeVoiceInput.vue'
import { EXT_CONTEXT_KEY } from '@/utils/extension/host.js'
// #endif
import {
	getShellVisibleFields,
	pruneHiddenRelationValues,
	resolveRuntimeFieldReadonly,
	getInputTextPlaceholder,
	getInputTextMaxLength,
	getTextareaPlaceholder,
	getTextareaRows,
	getNumberFieldConfig,
	formatNumberForDisplay,
	formatNumberReadonlyText,
	parseNumberFromDisplay,
	stepNumberValue,
	normalizeDateTypeFormat,
	resolveDateTimePickerKind,
	resolveDateRangePickerKind,
	resolveDateRangeStartPlaceholder,
	resolveDateRangeEndPlaceholder,
	getDateTimePlaceholder,
	getDatePickerFields,
	buildDateTimeMultiSelectorRange,
	dateTimeValueToMultiSelectorIndices,
	clampDateTimeMultiSelectorIndices,
	multiSelectorIndicesToDateTime,
	getRuntimeOptions,
	getChoiceDirection,
	resolveRuntimeOptionLabelStyle
} from '../runtime-form.js'
import { isNewSubformRow } from '@/utils/form-runtime/schema/subform-row-identity.js'

const props = defineProps({
	fields: {
		type: Array,
		default: () => []
	},
	formData: {
		type: Object,
		required: true
	},
	editable: {
		type: Boolean,
		default: true
	},
	formMode: {
		type: String,
		default: 'create'
	},
	emptyText: {
		type: String,
		default: '暂无表单字段'
	},
	nested: {
		type: Boolean,
		default: false
	},
	rootFormData: {
		type: Object,
		default: null
	},
	flatFields: {
		type: Array,
		default: () => []
	},
	ownerSubformKey: {
		type: String,
		default: ''
	}
})

const injectedFlatFields = inject('runtimeFlatFields', null)

// #ifdef H5
/** 字段下面的「识别并填写」要知道值写在哪条记录里：主表是整张表单，明细里是这一行 */
provide(EXT_CONTEXT_KEY, () => ({ record: props.formData, editable: props.editable }))
// #endif

const numberDisplayDraft = reactive({})
const numberFieldFocused = reactive({})
const dateTimeMultiState = reactive({})

const flatFieldList = computed(() => {
	if (props.flatFields?.length) return props.flatFields
	const injected = injectedFlatFields?.value ?? injectedFlatFields
	if (Array.isArray(injected) && injected.length) return injected
	return props.fields
})

const rootData = computed(() => props.rootFormData || props.formData)
/** 「默认当前账号 / 部门」只给新增的表单和新增的子表行填，已有数据的空值保持空 */
const applyDefault = computed(() => props.formMode === 'create' || (!!props.ownerSubformKey && isNewSubformRow(props.formData)))
/** 在子表里时 formData 就是当前行，同一子表内的关联条件按这一行判断 */
const rowData = computed(() => (props.ownerSubformKey ? props.formData : null))
const visibleFields = computed(() => getShellVisibleFields(props.fields, rootData.value, flatFieldList.value, rowData.value))
const showEmpty = computed(() => !props.nested && !visibleFields.value.length)

function syncRelationVisibility() {
	if (props.nested) return
	pruneHiddenRelationValues(props.fields, props.formData, props.formMode, flatFieldList.value)
}

onMounted(() => {
	syncRelationVisibility()
})

watch(
	() => {
		if (props.nested) return ''
		const radioIds = flatFieldList.value.filter((field) => field.type === 'radio').map((field) => field.id)
		const subformIds = flatFieldList.value.filter((field) => field.type === 'subform').map((field) => field.id)
		const pick = (record) => radioIds.map((id) => record?.[id] ?? '')
		return JSON.stringify([
			pick(rootData.value),
			// 子表里的单选也会控制同一行的列
			subformIds.map((id) => {
				const rows = rootData.value[id]
				return Array.isArray(rows) ? rows.map(pick) : []
			})
		])
	},
	() => {
		syncRelationVisibility()
	}
)

function choiceGroupClass(field) {
	return getChoiceDirection(field) === 'horizontal'
		? 'runtime-choice-group runtime-choice-group--horizontal'
		: 'runtime-choice-group runtime-choice-group--vertical'
}

function onRadioChange(field, e) {
	props.formData[field.id] = e.detail.value
}

function onCheckboxChange(field, e) {
	props.formData[field.id] = e.detail.value || []
}

function isDateRangeDatetime(field) {
	return resolveDateRangePickerKind(field.specialSettings?.format) === 'datetimerange'
}

function datePickerIconKind(field) {
	if (field.type === 'date_range') {
		return isDateRangeDatetime(field) ? 'clock' : 'calendar'
	}
	return resolveDateTimePickerKind(field.specialSettings?.format) === 'datetime' ? 'clock' : 'calendar'
}

function dateRangeStartDisplayText(field) {
	if (isDateRangeDatetime(field)) {
		return dateTimeDisplayText(field, 0)
	}
	return dateRangeEdgeValue(field, 0) || resolveDateRangeStartPlaceholder(field)
}

function dateRangeEndDisplayText(field) {
	if (isDateRangeDatetime(field)) {
		return dateTimeDisplayText(field, 1)
	}
	return dateRangeEdgeValue(field, 1) || resolveDateRangeEndPlaceholder(field)
}

function textareaStyle(field) {
	const rows = getTextareaRows(field)
	const computed = rows * 44
	const height = Math.min(Math.max(computed, 220), 260)
	return { minHeight: `${height}rpx`, height: `${height}rpx` }
}

function getTextareaMaxLength(field) {
	const raw = Number(field?.specialSettings?.maxLength)
	return Number.isFinite(raw) && raw > 0 ? raw : 500
}

function textareaCharCount(field) {
	return String(props.formData[field.id] || '').length
}

function stepNumber(field, delta) {
	commitNumberDisplay(field)
	props.formData[field.id] = stepNumberValue(field, props.formData[field.id], delta)
}

function getNumberDisplay(field) {
	if (numberDisplayDraft[field.id] !== undefined) {
		return numberDisplayDraft[field.id]
	}
	const text = formatNumberForDisplay(field, props.formData[field.id])
	if (!text) return ''
	if (getNumberFieldConfig(field).isPercent && !numberFieldFocused[field.id]) {
		return `${text}%`
	}
	return text
}

function onNumberDisplayInput(field, e) {
	const text = String(e.detail.value ?? '').replace(/%/g, '')
	numberDisplayDraft[field.id] = text
	if (getNumberFieldConfig(field).isPercent) {
		props.formData[field.id] = parseNumberFromDisplay(field, text)
	}
}

function onNumberDisplayFocus(field) {
	if (getNumberFieldConfig(field).isPercent) {
		numberFieldFocused[field.id] = true
	}
}

function onNumberDisplayBlur(field) {
	commitNumberDisplay(field)
	delete numberFieldFocused[field.id]
}

function commitNumberDisplay(field) {
	const text = numberDisplayDraft[field.id]
	if (text !== undefined) {
		props.formData[field.id] = parseNumberFromDisplay(field, String(text).replace(/%/g, ''))
		delete numberDisplayDraft[field.id]
	}
}

function formatNumberReadonly(field) {
	const cfg = getNumberFieldConfig(field)
	const text = formatNumberReadonlyText(field, props.formData[field.id])
	if (!text) return '—'
	return cfg.isPercent ? `${text}%` : text
}

function datePickerValue(field) {
	const fmt = normalizeDateTypeFormat(field.specialSettings?.format)
	const val = String(props.formData[field.id] || '')
	if (!val) return todayPickerValue(fmt)
	if (fmt === 'YYYY-MM') return val.length >= 7 ? val.slice(0, 7) : val
	return val
}

/**
 * 空值时 picker 的初始定位：今天。
 * uni-h5 的 date picker 在 value 为空时年份列会错位（实测停在今天 +3 年），确定后写进错误年份；
 * 这里只影响弹层初始位置，不改字段值。
 */
function todayPickerValue(fmt) {
	const d = new Date()
	const p = (n) => String(n).padStart(2, '0')
	const ym = `${d.getFullYear()}-${p(d.getMonth() + 1)}`
	return fmt === 'YYYY-MM' ? ym : `${ym}-${p(d.getDate())}`
}

function onDatePickerChange(field, e) {
	const fmt = normalizeDateTypeFormat(field.specialSettings?.format)
	let val = e.detail.value || ''
	if (fmt === 'YYYY-MM' && val.length > 7) {
		val = val.slice(0, 7)
	}
	props.formData[field.id] = val
}

function dateTimeMultiKey(field, edgeIndex = null) {
	return edgeIndex == null ? field.id : `${field.id}_${edgeIndex}`
}

function getDateTimeMultiValue(field, edgeIndex = null) {
	if (edgeIndex == null) return props.formData[field.id]
	return dateRangeEdgeValue(field, edgeIndex)
}

function computeDateTimeMultiState(field, edgeIndex = null) {
	const format = field.specialSettings?.format
	const value = getDateTimeMultiValue(field, edgeIndex)
	const indices = dateTimeValueToMultiSelectorIndices(value, format)
	const range = buildDateTimeMultiSelectorRange(format, indices)
	const safeIndices = clampDateTimeMultiSelectorIndices(indices, range)
	return { indices: safeIndices, range }
}

function getDateTimeMultiDraft(field, edgeIndex = null) {
	return dateTimeMultiState[dateTimeMultiKey(field, edgeIndex)]
}

function dateTimeMultiRange(field, edgeIndex = null) {
	const draft = getDateTimeMultiDraft(field, edgeIndex)
	if (draft?.range) return draft.range
	return computeDateTimeMultiState(field, edgeIndex).range
}

function dateTimeMultiIndices(field, edgeIndex = null) {
	const draft = getDateTimeMultiDraft(field, edgeIndex)
	if (draft?.indices) return draft.indices
	return computeDateTimeMultiState(field, edgeIndex).indices
}

function onDateTimeMultiColumnChange(field, e, edgeIndex = null) {
	const key = dateTimeMultiKey(field, edgeIndex)
	const state = getDateTimeMultiDraft(field, edgeIndex) || computeDateTimeMultiState(field, edgeIndex)
	const nextIndices = [...state.indices]
	nextIndices[e.detail.column] = e.detail.value
	const nextRange = buildDateTimeMultiSelectorRange(field.specialSettings?.format, nextIndices)
	const safeIndices = clampDateTimeMultiSelectorIndices(nextIndices, nextRange)
	dateTimeMultiState[key] = { indices: safeIndices, range: nextRange }
}

function onDateTimeMultiChange(field, e, edgeIndex = null) {
	const key = dateTimeMultiKey(field, edgeIndex)
	const state = getDateTimeMultiDraft(field, edgeIndex) || computeDateTimeMultiState(field, edgeIndex)
	const indices = clampDateTimeMultiSelectorIndices(e.detail.value, state.range)
	const val = multiSelectorIndicesToDateTime(
		indices,
		field.specialSettings?.format,
		state.range
	)
	delete dateTimeMultiState[key]
	if (edgeIndex == null) {
		props.formData[field.id] = val
	} else {
		setDateRangeEdge(field, edgeIndex, val)
	}
}

function dateTimeDisplayText(field, edgeIndex = null) {
	const val = getDateTimeMultiValue(field, edgeIndex)
	if (val) return String(val)
	if (edgeIndex != null) {
		return edgeIndex === 0
			? resolveDateRangeStartPlaceholder(field)
			: resolveDateRangeEndPlaceholder(field)
	}
	return getDateTimePlaceholder(field)
}

function dateRangeEdgeValue(field, index) {
	const arr = props.formData[field.id]
	if (!Array.isArray(arr)) return ''
	return String(arr[index] || '')
}

function ensureDateRangeArray(field) {
	const current = props.formData[field.id]
	if (!Array.isArray(current)) {
		props.formData[field.id] = ['', '']
		return props.formData[field.id]
	}
	const next = [...current]
	while (next.length < 2) next.push('')
	return next
}

function setDateRangeEdge(field, index, value) {
	const next = ensureDateRangeArray(field)
	next[index] = value
	if (!next[0] && !next[1]) {
		props.formData[field.id] = []
	} else {
		props.formData[field.id] = next
	}
}

function dateRangePickerValue(field, index) {
	const fmt = normalizeDateTypeFormat(field.specialSettings?.format)
	const val = dateRangeEdgeValue(field, index)
	if (!val) return todayPickerValue(fmt)
	if (fmt === 'YYYY-MM') return val.length >= 7 ? val.slice(0, 7) : val
	return val
}

function onDateRangePickerChange(field, index, e) {
	const fmt = normalizeDateTypeFormat(field.specialSettings?.format)
	let val = e.detail.value || ''
	if (fmt === 'YYYY-MM' && val.length > 7) {
		val = val.slice(0, 7)
	}
	setDateRangeEdge(field, index, val)
}

</script>

<style scoped lang="scss">
@import '@/styles/project-form-shared.scss';
@import '@/styles/project-form-mobile.scss';
@import '@/styles/mobile-choice-picker.scss';

.runtime-widget__empty {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 80rpx 32rpx;
}

.runtime-widget__empty-img {
	width: 200rpx;
	height: 200rpx;
	margin-bottom: 24rpx;
}

.runtime-widget__empty-text {
	font-size: 28rpx;
	color: #969799;
}

.runtime-control-box {
	width: 100%;
	min-height: 80rpx;
	padding: 0 24rpx;
	background: #fff;
	border: 1rpx solid #e5e7eb;
	border-radius: 16rpx;
	box-sizing: border-box;
}

.runtime-control-box--input {
	display: flex;
	align-items: center;
}

.runtime-control-box--readonly {
	background: #f3f4f6;
	border: none;
}

.runtime-control-box--textarea {
	min-height: 240rpx;
	padding: 16rpx 24rpx 48rpx;
}

.runtime-control-box--textarea-readonly {
	min-height: 112rpx;
	height: auto;
	padding: 16rpx 24rpx;
}

.runtime-input {
	flex: 1;
	width: 100%;
	height: 80rpx;
	line-height: 80rpx;
	font-size: 28rpx;
	color: #1f2937;
	box-sizing: border-box;
	background: transparent;
	-moz-appearance: textfield;
	appearance: textfield;
}

.runtime-input::-webkit-inner-spin-button,
.runtime-input::-webkit-outer-spin-button {
	-webkit-appearance: none;
	margin: 0;
}

.runtime-input__placeholder {
	color: #b8bec9;
	font-size: 28rpx;
}

.runtime-input--with-suffix {
	flex: 1;
	min-width: 0;
}

.runtime-textarea-wrap {
	position: relative;
	width: 100%;
}

.runtime-textarea {
	width: 100%;
	font-size: 28rpx;
	color: #1f2937;
	line-height: 1.5;
	box-sizing: border-box;
	background: transparent;
}

.runtime-textarea-count {
	position: absolute;
	right: 20rpx;
	bottom: 20rpx;
	font-size: 24rpx;
	color: #a8afbb;
	line-height: 1.4;
}

.runtime-readonly {
	display: flex;
	align-items: center;
	min-height: 80rpx;
	font-size: 28rpx;
	line-height: 1.5;
}

.runtime-readonly__value {
	font-size: 28rpx;
	line-height: 1.5;
	color: #6b7280;
}

.runtime-readonly__placeholder {
	font-size: 28rpx;
	line-height: 1.5;
	color: #6b7280;
}

.runtime-readonly--multiline {
	align-items: flex-start;
	min-height: 112rpx;
	height: auto;
	white-space: pre-wrap;
	word-break: break-all;
}

.runtime-number-box.runtime-control-box {
	padding: 0;
}

.runtime-number-box {
	display: flex;
	align-items: center;
	width: 100%;
	box-sizing: border-box;
}

.runtime-number-box__input {
	flex: 1;
	min-width: 0;
	height: 80rpx;
	line-height: 80rpx;
	font-size: 28rpx;
	color: #1f2937;
	box-sizing: border-box;
	background: transparent;
	padding: 0 24rpx;
	-moz-appearance: textfield;
	appearance: textfield;
}

.runtime-number-box__input::-webkit-inner-spin-button,
.runtime-number-box__input::-webkit-outer-spin-button {
	-webkit-appearance: none;
	margin: 0;
}

.runtime-number-box__affordance {
	flex-shrink: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	min-width: 88rpx;
	height: 80rpx;
	padding: 0 16rpx;
	border-left: 1rpx solid #e5e7eb;
	box-sizing: border-box;
}

.runtime-number-box__stepper {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	width: 100%;
	height: 100%;
}

.runtime-number-box__stepper-btn {
	width: 56rpx;
	height: 38rpx;
	line-height: 38rpx;
	text-align: center;
	font-size: 22rpx;
	color: #86909c;
}

.runtime-datetime {
	display: flex;
	gap: 16rpx;
	width: 100%;
}

.runtime-date-range-stack {
	display: flex;
	flex-direction: column;
	gap: 16rpx;
	width: 100%;
}

.runtime-choice-group {
	display: flex;
	width: 100%;
	gap: 16rpx;
	background: transparent;
	border: none;
}

.runtime-choice-group--vertical {
	flex-direction: column;
}

.runtime-choice-group--horizontal {
	flex-direction: row;
	flex-wrap: wrap;
	align-items: center;
}

.runtime-choice-item {
	display: flex;
	align-items: center;
	margin-bottom: 12rpx;
	font-size: 28rpx;
	line-height: 1.4;
}

.runtime-choice-group--horizontal .runtime-choice-item {
	margin-right: 24rpx;
	margin-bottom: 8rpx;
}

.runtime-choice-item__text {
	margin-left: 8rpx;
}

.runtime-choice-item__text--readonly {
	color: #6b7280;
}

.runtime-choice-group--readonly {
	pointer-events: none;
}

.runtime-unsupported {
	margin-bottom: 32rpx;
}

.pf-form-group--unified :deep(.runtime-field:last-child),
.pf-form-group--unified .runtime-unsupported:last-child {
	margin-bottom: 0;
}

.runtime-unsupported__label {
	display: block;
	font-size: 28rpx;
	color: #323233;
	margin-bottom: 8rpx;
}

.runtime-unsupported__tip {
	font-size: 24rpx;
	color: #969799;
}

.runtime-widget__nested-group {
	box-sizing: border-box;
	padding: 16rpx 16rpx 8rpx;
}

.runtime-widget__nested-group :deep(.runtime-field) {
	margin-bottom: 24rpx;
}

.runtime-widget__nested-group :deep(.runtime-field:last-child) {
	margin-bottom: 0;
}
</style>
