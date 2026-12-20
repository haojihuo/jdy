/** 选择数据「显示在表单中」展示工具（对齐 PC select-data-display-utils.ts） */

import { buildPreviewGroupsFromDisplayPaths } from './select-data-core.js'

export function readSelectDataDisplayPaths(specialSettings) {
	const raw = specialSettings?.formDisplayFields
	if (!Array.isArray(raw)) return []
	return raw.map((item) => String(item ?? '').trim()).filter(Boolean)
}

export { buildPreviewGroupsFromDisplayPaths }

function flattenDisplayPathGroups(groups) {
	const cols = []
	for (const group of groups) {
		if (group.kind === 'root') cols.push(group.column)
		else cols.push(...group.columns)
	}
	return cols
}

export function buildSelectDataSubformDisplayColumns(fieldId, specialSettings) {
	const paths = readSelectDataDisplayPaths(specialSettings)
	if (!paths.length) return []
	return flattenDisplayPathGroups(buildPreviewGroupsFromDisplayPaths(paths)).map((column) => ({
		key: `${fieldId}::${column.key}`,
		label: column.label,
		path: column.key
	}))
}

export function normalizeSelectDataDisplaySnapshot(value) {
	if (!value || typeof value !== 'object' || Array.isArray(value)) return null
	if (value.displaySnapshot && typeof value.displaySnapshot === 'object') {
		return value.displaySnapshot
	}
	if (value.snapshot && typeof value.snapshot === 'object') {
		return value.snapshot
	}
	if (value.mongoInstanceId) {
		return value.displaySnapshot && typeof value.displaySnapshot === 'object'
			? value.displaySnapshot
			: null
	}
	return value
}

function parseSelectDataDisplayValue(modelValue) {
	if (typeof modelValue !== 'string') return modelValue
	const text = modelValue.trim()
	if (!text.startsWith('{') && !text.startsWith('[')) return null
	try {
		return JSON.parse(text)
	} catch {
		return null
	}
}

export function collectSelectDataDisplaySnapshots(modelValue) {
	const parsed = parseSelectDataDisplayValue(modelValue)
	if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return []
	if (parsed.multiple === true && Array.isArray(parsed.items)) {
		return parsed.items
			.map((item) => normalizeSelectDataDisplaySnapshot(item))
			.filter(Boolean)
	}
	const single = normalizeSelectDataDisplaySnapshot(parsed)
	return single ? [single] : []
}

export function hasSelectDataDisplaySelection(modelValue) {
	return collectSelectDataDisplaySnapshots(modelValue).length > 0
}

export function resolveSelectDataEmptyText(specialSettings, fallback = '暂无内容') {
	const placeholder = String(specialSettings?.placeholder ?? '').trim()
	return placeholder || fallback
}

const MULTI_DISPLAY_SEPARATOR = '、'

export function formatSelectDataPathDisplayText(snapshots, path, emptyText) {
	if (!snapshots.length) return emptyText
	const texts = snapshots
		.map((snap) => {
			const raw = snap[path]
			if (raw === null || raw === undefined || raw === '') return ''
			if (Array.isArray(raw)) return raw.length ? String(raw[0]) : ''
			return String(raw)
		})
		.filter(Boolean)
	return texts.length ? texts.join(MULTI_DISPLAY_SEPARATOR) : emptyText
}

export function collectSelectDataSubformDisplayRows(snapshots, group, emptyText) {
	const allRows = []
	for (const snapshot of snapshots) {
		const subformVal = snapshot[group.label]
		if (Array.isArray(subformVal) && subformVal.length) {
			for (const row of subformVal) {
				if (!row || typeof row !== 'object' || Array.isArray(row)) {
					allRows.push(group.columns.map(() => emptyText))
				} else {
					allRows.push(
						group.columns.map((col) => {
							const childKey = col.key.includes('.')
								? col.key.slice(col.key.indexOf('.') + 1)
								: col.label
							const raw = row[childKey] ?? row[col.label]
							if (raw === null || raw === undefined || raw === '') return emptyText
							return String(raw)
						})
					)
				}
			}
		}
	}
	if (!allRows.length) return [group.columns.map(() => emptyText)]
	return allRows
}

/** 编辑回显：兼容后端 JSON 字符串与对象 */
export function coerceSelectDataRecordValue(value) {
	if (value == null || value === '') return null
	const parsed = parseSelectDataDisplayValue(value)
	if (parsed && typeof parsed === 'object') return parsed
	if (typeof value === 'object') return value
	return null
}

export function formatSelectDataSubformCellText(modelValue, path, emptyText) {
	const snapshots = collectSelectDataDisplaySnapshots(modelValue)
	if (!snapshots.length) return emptyText

	const dotIndex = path.indexOf('.')
	if (dotIndex === -1) return formatSelectDataPathDisplayText(snapshots, path, emptyText)

	const rows = collectSelectDataSubformDisplayRows(
		snapshots,
		{
			kind: 'subform',
			label: path.slice(0, dotIndex),
			columns: [{ key: path, label: path.slice(dotIndex + 1) || path }]
		},
		emptyText
	)
	const texts = rows.map((row) => row[0] ?? '').filter((text) => text !== '' && text !== emptyText)
	return texts.length ? texts.join(MULTI_DISPLAY_SEPARATOR) : emptyText
}
