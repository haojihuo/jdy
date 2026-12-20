/** select_data 运行时共用：路径分组、detail 取值、索引 */

export function buildPreviewGroupsFromDisplayPaths(paths) {
	const groups = []
	for (const path of paths) {
		const trimmed = String(path || '').trim()
		if (!trimmed) continue
		const dotIndex = trimmed.indexOf('.')
		if (dotIndex === -1) {
			groups.push({
				kind: 'root',
				column: { key: trimmed, label: trimmed }
			})
		} else {
			const subformLabel = trimmed.slice(0, dotIndex)
			const childLabel = trimmed.slice(dotIndex + 1)
			const last = groups[groups.length - 1]
			const column = { key: trimmed, label: childLabel || trimmed }
			if (last?.kind === 'subform' && last.label === subformLabel) {
				last.columns.push(column)
			} else {
				groups.push({
					kind: 'subform',
					label: subformLabel,
					columns: [column]
				})
			}
		}
	}
	return groups
}

export function indexDisplayFieldItems(items) {
	const byId = new Map()
	const byPath = new Map()
	for (const item of items) {
		byId.set(item.field_id, item)
		byPath.set(item.display_path, item)
	}
	return { byId, byPath }
}

export function formatSelectDataCellValue(raw) {
	if (raw === null || raw === undefined) return ''
	if (Array.isArray(raw)) {
		return raw.map((v) => String(v ?? '')).filter(Boolean).join(', ')
	}
	return String(raw)
}

export function extractFieldValueFromDetail(detail, item) {
	if (!item.subform_field_id) {
		const code = String(item.code ?? '').trim()
		if (code && detail.root_values[code] !== undefined) {
			return detail.root_values[code]
		}
		const fieldId = String(item.field_id ?? '').trim()
		if (fieldId && detail.root_values[fieldId] !== undefined) {
			return detail.root_values[fieldId]
		}
		return code ? detail.root_values[code] ?? '' : ''
	}
	const lines = detail.subform_values[item.subform_field_id] || []
	const childCode = String(item.code ?? '').trim()
	if (!childCode) return ''
	const vals = lines
		.map((line) => line[childCode])
		.filter((v) => v !== null && v !== undefined && v !== '')
	if (vals.length <= 1) return vals[0] ?? ''
	return vals.map((v) => String(v)).join(', ')
}

export function itemToDetailShape(item) {
	return {
		index_id: item.index_id,
		mongo_instance_id: item.mongo_instance_id,
		definition_id: item.definition_id,
		status: item.status,
		created_by: item.created_by,
		created_at: item.created_at,
		updated_at: item.updated_at,
		root_values: item.root_values || {},
		subform_values: {}
	}
}
