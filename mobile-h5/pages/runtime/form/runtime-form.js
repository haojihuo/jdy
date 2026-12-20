/**
 * 表单运行态契约门面（实现已下沉至 utils/form-runtime/）
 * HTTP 仍在 api/form.js。
 */

export {
	RUNTIME_V2_TYPES,
	SKIP_VALIDATE_TYPES,
	SKIP_PAYLOAD_TYPES
} from '@/utils/form-runtime/constants.js'

export { parseDefinitionId, parseDefinitionSchema } from '@/utils/form-runtime/schema/definition-schema.js'

export {
	buildRuntimeFieldTree,
	buildRuntimeFieldList,
	buildRuntimeFieldTreeFromSchema,
	flattenRuntimeFields,
	forEachRuntimeFieldSlot
} from '@/utils/form-runtime/schema/runtime-field-tree.js'

export {
	isFieldVisible,
	isFieldReadonly,
	hasFormulaText,
	hasDefaultFormulaText,
	hasFormulaField,
	resolveRuntimeFieldReadonly,
	shouldSkipRootPayloadField,
	shouldSkipSubformPayload,
	getVisibleFields,
	getPreviewRelationRuleVisible,
	getPreviewFieldShellVisible,
	getShellVisibleFields,
	pruneHiddenRelationValues,
	canUseRuntimeWidget
} from '@/utils/form-runtime/field-visibility.js'

export {
	getInputTextPlaceholder,
	getInputTextMaxLength,
	getTextareaPlaceholder,
	getTextareaRows
} from '@/utils/form-runtime/field-text.js'

export {
	normalizeRadioOption,
	getRuntimeOptions,
	findRuntimeOptionIndex,
	isRuntimeOptionColorEnabled,
	hasRuntimeOptionColors,
	shouldApplyOptionColor,
	buildRuntimeOptionDisplaySegments,
	resolveSelectDisplayStyle,
	resolveRuntimeOptionLabelStyle,
	resolveRuntimeOptionLabelStyleByValue,
	getChoiceDirection,
	getSelectPlaceholder,
	resolveOptionLabelByValue,
	formatSelectReadonlyDisplay,
	formatMultiSelectReadonlyDisplay,
	normalizeMultiSelectValue
} from '@/utils/form-runtime/field-options.js'

export {
	normalizeDateTypeFormat,
	formatDateTimeNow,
	resolveDateTimePickerKind,
	resolveDateRangePickerKind,
	getDateRangeDefaultPlaceholder,
	resolveDateRangeStartPlaceholder,
	resolveDateRangeEndPlaceholder,
	normalizeDateRangeValue,
	coerceDateRangeValue,
	getDateTimePlaceholder,
	resolveDateTimeInitialValue,
	splitDateTimeValue,
	combineDateTimeParts,
	getDatePickerFields,
	dateTimeFormatHasSeconds,
	dateTimeFormatHasTime,
	buildDateTimeMultiSelectorRange,
	dateTimeValueToMultiSelectorIndices,
	clampDateTimeMultiSelectorIndices,
	multiSelectorIndicesToDateTime
} from '@/utils/form-runtime/date-time-field.js'

export {
	isPercentNumberFormat,
	getNumberFieldConfig,
	toPercentDisplayNumber,
	toPercentModelNumber,
	formatThousandsDisplay,
	parseThousandsInput,
	formatNumberForDisplay,
	formatNumberReadonlyText,
	parseNumberFromDisplay,
	stepNumberValue,
	normalizeNumberValue
} from '@/utils/form-runtime/field-number.js'

export {
	resolveFieldInitialValue,
	createNewSubformRow,
	createDefaultSubformRows,
	resetFormModel,
	applyRecordToModel,
	findUploadingFieldMessage,
	validateFormModel,
	buildSubmitPayload
} from '@/utils/form-runtime/runtime-model.js'
