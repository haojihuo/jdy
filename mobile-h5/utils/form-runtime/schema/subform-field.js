/** 子表单运行态工具（对齐 PC subform.ts / field-schema-walker） */

export const SUBFORM_UNSUPPORTED_CELL_TYPES = new Set([
	'query',
	'rich_text',
	'divider',
	'tabs',
	'subform',
	'serial_number'
])

export const SUBFORM_SUPPORTED_CELL_TYPES = new Set([
	'input_text',
	'textarea',
	'number',
	'date_time',
	'date_range',
	'radio',
	'checkbox',
	'select',
	'multi_select',
	'attachment',
	'image_upload',
	'member_picker',
	'member_multi',
	'department_picker',
	'department_multi',
	'select_data'
])

function toOptionalNumber(value) {
	if (value === null || value === undefined || value === '') return undefined
	const n = Number(value)
	return Number.isFinite(n) ? n : undefined
}

export function getSubformSpecialSettings(field) {
	const ss = field?.specialSettings || {}
	return {
		addable: ss.addable !== false,
		deletable: ss.deletable !== false,
		addButtonText: String(ss.addButtonText ?? '').trim() || '新增一行',
		// 控件自带的默认提示（拖拽左侧控件到这里…）是给设计人员看的，填单人不该看到
		emptyText: String(ss.emptyText ?? '').trim().replace(/^拖拽左侧控件[\s\S]*$/, '') || '暂无子表数据',
		defaultRows: Math.max(1, Math.floor(toOptionalNumber(ss.defaultRows) ?? 1)),
		minRows: Math.max(1, Math.floor(toOptionalNumber(ss.minRows) ?? 1)),
		maxRows: (() => {
			const n = toOptionalNumber(ss.maxRows)
			return n !== undefined && n >= 1 ? Math.floor(n) : Number.POSITIVE_INFINITY
		})()
	}
}

export function clampSubformRowCount(count, settings) {
	let n = Math.floor(Number(count) || 0)
	n = Math.max(settings.minRows, n)
	if (Number.isFinite(settings.maxRows)) {
		n = Math.min(settings.maxRows, n)
	}
	return n
}

export function isSubformCellUnsupported(field) {
	if (field?.subformCellUnsupported === true) return true
	const type = String(field?.type ?? '')
	if (SUBFORM_UNSUPPORTED_CELL_TYPES.has(type)) return true
	if (field?.type === 'subform' || field?.type === 'tabs') return true
	return !SUBFORM_SUPPORTED_CELL_TYPES.has(type)
}

/** 创建空行，键为列 field.id */
export function createSubformRow(columns, resolveInitialValue) {
	const row = {}
	for (const col of columns || []) {
		if (isSubformCellUnsupported(col)) continue
		row[col.id] = typeof resolveInitialValue === 'function'
			? resolveInitialValue(col)
			: ''
	}
	return row
}

export function readSubformRows(formData, subformFieldId) {
	const raw = formData?.[subformFieldId]
	return Array.isArray(raw) ? raw : []
}

export function writeSubformRows(formData, subformFieldId, rows) {
	formData[subformFieldId] = rows
}

export function updateSubformRowValue(rows, rowIndex, fieldId, value) {
	const next = rows.map((row, idx) => {
		if (idx !== rowIndex) return row
		return { ...row, [fieldId]: value }
	})
	return next
}
