import {
	hasUploadingFile,
	normalizeFileSubmitValue,
	isEmptyFileList,
	isUploadFieldType,
	parseFileListValue
} from '../field/upload-field.js'
import { isRichTextSemanticallyEmpty } from '../field/rich-text-field.js'
import {
	coerceSelectDataRecordValue,
	hasSelectDataDisplaySelection
} from './select-data/select-data-display-utils.js'
import { flattenRuntimeFields } from './schema/runtime-field-tree.js'
import { markNewSubformRow } from './schema/subform-row-identity.js'
import { applyStaticDefaultToRecord } from './generated/pc-form-engine.js'
import {
	createSubformRow,
	getSubformSpecialSettings,
	clampSubformRowCount,
	isSubformCellUnsupported,
	readSubformRows
} from './schema/subform-field.js'
import {
	isDeptFieldType,
	isEmptyOrgValue,
	isMemberFieldType,
	isDeptMultiple,
	isMemberMultiple,
	normalizeDeptSubmitValue,
	normalizeMemberSubmitValue,
	parseDeptValue,
	parseMemberValue
} from '../field/org-field.js'
import { SKIP_VALIDATE_TYPES, SKIP_PAYLOAD_TYPES } from './constants.js'
import { voiceInputBusyMessage } from '../voice-input/busy.js'
import {
	getPreviewFieldShellVisible,
	getPreviewRelationRuleVisible,
	isFieldVisible,
	resolveRuntimeFieldReadonly,
	shouldSkipRootPayloadField,
	shouldSkipSubformPayload
} from './field-visibility.js'
import {
	isChoiceArrayType,
	isChoiceScalarType,
	normalizeMultiSelectValue
} from './field-options.js'
import {
	coerceDateRangeValue,
	normalizeDateRangeValue,
	resolveDateRangeInitialValue,
	resolveDateTimeInitialValue
} from './date-time-field.js'
import { normalizeNumberValue } from './field-number.js'

export function resolveFieldInitialValue(field) {
	if (field.type === 'date_time') return resolveDateTimeInitialValue(field)
	if (field.type === 'date_range') return resolveDateRangeInitialValue(field)

	const ss = field.specialSettings || {}
	const mode = String(ss.defaultMode ?? 'custom')

	if (field.type === 'number') {
		if (mode !== 'linkage' && mode !== 'formula') {
			const custom = ss.defaultValue
			if (custom !== undefined && custom !== null && custom !== '') {
				return normalizeNumberValue(custom)
			}
		}
		return ''
	}

	if (field.type === 'input_text' || field.type === 'textarea') {
		if (mode !== 'linkage' && mode !== 'formula') {
			const custom = ss.defaultValue
			if (custom != null && String(custom).trim() !== '') {
				return String(custom)
			}
		}
		return ''
	}

	if (isChoiceScalarType(field.type)) {
		return ''
	}
	if (isChoiceArrayType(field.type)) {
		return []
	}

	if (isMemberFieldType(field.type)) {
		return isMemberMultiple(field) ? [] : null
	}
	if (isDeptFieldType(field.type)) {
		return isDeptMultiple(field) ? [] : null
	}

	if (field.type === 'rich_text') {
		return ''
	}
	if (isUploadFieldType(field.type)) {
		return []
	}
	if (field.type === 'select_data') {
		return null
	}

	if (field.type === 'subform') {
		return createDefaultSubformRows(field)
	}

	return ''
}

/** 字段类型对应的空值，不带任何默认值；编辑、查看已有数据时用 */
export function resolveFieldEmptyValue(field) {
	if (field.type === 'date_range' || field.type === 'subform') return []
	if (isChoiceArrayType(field.type) || isUploadFieldType(field.type)) return []
	if (isMemberFieldType(field.type)) return isMemberMultiple(field) ? [] : null
	if (isDeptFieldType(field.type)) return isDeptMultiple(field) ? [] : null
	if (field.type === 'select_data') return null
	return ''
}

/** 本次新增的子表行：带列上配置的默认值，并打上标记，编辑时只有这些行会继续算默认值 */
export function createNewSubformRow(subformField) {
	const columns = subformField?.subformColumnFields || []
	const row = createSubformRow(columns, resolveFieldInitialValue)
	for (const col of columns) {
		if (!isSubformCellUnsupported(col)) applyStaticDefaultToRecord(col, row)
	}
	return markNewSubformRow(row)
}

/** 子表按设计的默认行数给空白行 */
export function createDefaultSubformRows(subformField) {
	const settings = getSubformSpecialSettings(subformField)
	const count = clampSubformRowCount(settings.defaultRows, settings)
	return Array.from({ length: count }, () => createNewSubformRow(subformField))
}

function coerceSubformRowsFromRecord(subformField, rawRows, fillEmptySubform) {
	const columns = subformField.subformColumnFields || []
	if (!Array.isArray(rawRows) || !rawRows.length) {
		return fillEmptySubform && !subformField.readonly ? createDefaultSubformRows(subformField) : []
	}
	return rawRows.map((row) => {
		const next = createSubformRow(columns, resolveFieldEmptyValue)
		for (const col of columns) {
			if (isSubformCellUnsupported(col)) continue
			const raw = readRecordValue(col, row)
			if (raw !== undefined) next[col.id] = coerceRecordValue(col, raw)
		}
		return next
	})
}

/** 空值一律按「库里就是空」处理，不留给默认值去填 */
function readRecordValue(field, record) {
	return record?.[field.code] ?? record?.[field.id] ?? undefined
}

function coerceRecordValue(field, value) {
	if (field.type === 'date_range') return coerceDateRangeValue(value)
	if (isChoiceArrayType(field.type)) return normalizeMultiSelectValue(value)
	if (isMemberFieldType(field.type)) {
		return parseMemberValue(value, isMemberMultiple(field))
	}
	if (isDeptFieldType(field.type)) {
		return parseDeptValue(value, isDeptMultiple(field))
	}
	if (field.type === 'rich_text') {
		return value == null ? '' : String(value)
	}
	if (field.type === 'serial_number') {
		return value == null ? '' : String(value)
	}
	if (isUploadFieldType(field.type)) {
		return parseFileListValue(value)
	}
	if (field.type === 'select_data') {
		return coerceSelectDataRecordValue(value)
	}
	return value
}

function isEmptyValue(value, field) {
	if (field && (isMemberFieldType(field.type) || isDeptFieldType(field.type))) {
		return isEmptyOrgValue(field, value)
	}
	if (field?.type === 'rich_text') {
		return isRichTextSemanticallyEmpty(value)
	}
	if (field && isUploadFieldType(field.type)) {
		return isEmptyFileList(value)
	}
	if (field?.type === 'select_data') {
		return !hasSelectDataDisplaySelection(value)
	}
	if (value === undefined || value === null) return true
	if (typeof value === 'string') return value.trim() === ''
	if (Array.isArray(value)) return value.length === 0
	return false
}

function normalizeSubmitValue(field, raw) {
	if (field.type === 'input_text' || field.type === 'textarea') {
		return raw == null ? '' : String(raw)
	}
	if (field.type === 'number') {
		return normalizeNumberValue(raw)
	}
	if (field.type === 'date_time') {
		if (raw === null || raw === undefined) return null
		return String(raw)
	}
	if (field.type === 'date_range') {
		return normalizeDateRangeValue(raw)
	}
	if (isChoiceScalarType(field.type)) {
		if (raw === null || raw === undefined) return null
		return String(raw)
	}
	if (isChoiceArrayType(field.type)) {
		return normalizeMultiSelectValue(raw)
	}
	if (isMemberFieldType(field.type)) {
		return normalizeMemberSubmitValue(field, raw)
	}
	if (isDeptFieldType(field.type)) {
		return normalizeDeptSubmitValue(field, raw)
	}
	if (field.type === 'rich_text') {
		return raw == null ? '' : String(raw)
	}
	if (isUploadFieldType(field.type)) {
		return normalizeFileSubmitValue(raw)
	}
	return raw ?? ''
}

function resetRuntimeTreeModel(nodes, formData, resolveValue) {
	for (const field of nodes || []) {
		if (!isFieldVisible(field)) continue
		if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				resetRuntimeTreeModel(pane, formData, resolveValue)
			}
			continue
		}
		if (SKIP_PAYLOAD_TYPES.has(field.type)) continue
		formData[field.id] = resolveValue(field)
	}
}

/** 新增时带默认值；编辑、查看已有数据时只放空值，默认值不能盖到已存的空值上 */
export function resetFormModel(tree, formData, allFields, mode = 'create') {
	Object.keys(formData).forEach((key) => delete formData[key])
	resetRuntimeTreeModel(tree, formData, mode === 'create' ? resolveFieldInitialValue : resolveFieldEmptyValue)
}

function applyRecordToTree(nodes, recordValues, formData, fillEmptySubform) {
	for (const field of nodes || []) {
		if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				applyRecordToTree(pane, recordValues, formData, fillEmptySubform)
			}
			continue
		}
		if (field.type === 'subform') {
			const raw = recordValues[field.id] ?? recordValues[field.code]
			formData[field.id] = coerceSubformRowsFromRecord(field, raw, fillEmptySubform)
			continue
		}
		// 流水号提交时不带上，但查看/编辑需回显服务端已生成的编号
		if (field.type !== 'serial_number' && SKIP_PAYLOAD_TYPES.has(field.type)) continue
		const raw = readRecordValue(field, recordValues)
		formData[field.id] = raw === undefined ? resolveFieldEmptyValue(field) : coerceRecordValue(field, raw)
	}
}

/**
 * 把已存的数据放进表单。没有的字段放空值。
 * fillEmptySubform：编辑时空子表按设计的默认行数补空白行（对齐 PC），查看和审批不补。
 */
export function applyRecordToModel(tree, recordValues, formData, { fillEmptySubform = false } = {}) {
	if (!recordValues || typeof recordValues !== 'object') return
	applyRecordToTree(tree, recordValues, formData, fillEmptySubform)
}

/** 按容器逐层走，visible、readonly 都已算上外层标签页 / 子表；子表列逐行判断 */
function walkFieldSlots(tree, formData, lookup, visitor) {
	const walk = (nodes, parentVisible, parentReadonly) => {
		for (const field of nodes || []) {
			const visible = parentVisible && getPreviewFieldShellVisible(field, lookup, formData)
			const readonly = parentReadonly || resolveRuntimeFieldReadonly(field)
			if (field.type === 'tabs') {
				for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) walk(pane, visible, readonly)
				continue
			}
			if (field.type === 'subform') {
				readSubformRows(formData, field.id).forEach((row, rowIndex) => {
					for (const col of field.subformColumnFields || []) {
						visitor({
							field: col,
							record: row || {},
							visible: visible && getPreviewFieldShellVisible(col, lookup, formData, row || {}),
							readonly: readonly || resolveRuntimeFieldReadonly(col),
							subform: field,
							rowIndex
						})
					}
				})
				continue
			}
			visitor({ field, record: formData, visible, readonly, subform: null, rowIndex: -1 })
		}
	}
	walk(tree, true, false)
}

/** 还在上传的文件没有编号和地址，这时保存会丢附件：提交、存草稿、审批里保存都要拦。提示框只有两行，文案要短 */
export function findUploadingFieldMessage(tree, formData, allFields) {
	// 语音还没转完也先拦住，不然刚说的那句没填进来就提交走了
	const voiceBusy = voiceInputBusyMessage()
	if (voiceBusy) return voiceBusy
	const lookup = allFields || flattenRuntimeFields(tree)
	let message = ''
	walkFieldSlots(tree, formData, lookup, ({ field, record, subform, rowIndex }) => {
		if (message || !isUploadFieldType(field.type) || !hasUploadingFile(record[field.id])) return
		const where = subform ? `子表「${subform.label || '子表单'}」第 ${rowIndex + 1} 行` : ''
		message = `${where}「${field.label || '附件'}」上传中，传完再保存`
	})
	return message
}

export function validateFormModel(tree, formData, allFields) {
	const lookup = allFields || flattenRuntimeFields(tree)
	const uploading = findUploadingFieldMessage(tree, formData, lookup)
	if (uploading) return { ok: false, message: uploading }

	let invalid = null
	walkFieldSlots(tree, formData, lookup, ({ field, record, visible, readonly }) => {
		if (invalid || !visible || readonly) return
		if (SKIP_VALIDATE_TYPES.has(field.type)) return
		if (field.subformCellUnsupported) return
		if (!field.required) return
		if (isEmptyValue(record[field.id], field)) {
			invalid = {
				ok: false,
				message: `请填写${field.label || '必填项'}`
			}
		}
	})
	return invalid || { ok: true, message: '' }
}

/** 每一行都带齐所有列（隐藏的列已清成空）：子表是整表重写，少一列就等于把它抹掉 */
function buildSubformSubmitRows(subformField, formData, mode) {
	const rows = readSubformRows(formData, subformField.id)
	return rows.map((row) => {
		const rowPayload = {}
		for (const col of subformField.subformColumnFields || []) {
			if (col.subformCellUnsupported) continue
			if (SKIP_PAYLOAD_TYPES.has(col.type)) continue
			// 新增时设计器设为不可见的列没有值，不必带
			if (mode === 'create' && !isFieldVisible(col)) continue
			rowPayload[col.code] = normalizeSubmitValue(col, row[col.id])
		}
		return rowPayload
	})
}

function collectSubmitPayload(tree, formData, allFields, mode) {
	const root_values = {}
	const subform_values = {}
	const lookup = allFields || flattenRuntimeFields(tree)

	function walkNodes(nodes, containerReadonly) {
		for (const field of nodes || []) {
			// 设计器设为不可见的整块不提交，库里原值不动
			if (!isFieldVisible(field)) continue
			if (field.type === 'tabs') {
				for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
					walkNodes(pane, containerReadonly || field.readonly === true)
				}
				continue
			}
			if (field.type === 'subform') {
				if (shouldSkipSubformPayload(field, { containerReadonly })) continue
				subform_values[field.id] = buildSubformSubmitRows(field, formData, mode)
				continue
			}
			// 自己按关联规则隐藏的不提交；随外层标签页隐藏的已清空，照 PC 提交空值
			if (!getPreviewRelationRuleVisible(field, lookup, formData)) continue
			if (shouldSkipRootPayloadField(field, { mode, containerReadonly })) continue
			root_values[field.code] = normalizeSubmitValue(field, formData[field.id])
		}
	}

	walkNodes(tree, false)
	return { root_values, subform_values }
}

/** mode：create 新增 / edit 编辑 / approval 审批人按节点授权修改（决定只读字段交不交，见 shouldSkipRootPayloadField） */
export function buildSubmitPayload(tree, formData, allFields, { mode = 'create' } = {}) {
	return collectSubmitPayload(tree, formData, allFields, mode)
}
