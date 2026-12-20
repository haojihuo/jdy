import { RUNTIME_V2_TYPES, SKIP_PAYLOAD_TYPES } from './constants.js'
import { flattenRuntimeFields } from './schema/runtime-field-tree.js'
import { getRuntimeOptions } from './field-options.js'
import { hasConfiguredFieldDefault, readDefaultMode } from './generated/pc-form-engine.js'

export function isFieldVisible(field) {
	return field?.visible !== false
}

export function isFieldReadonly(field) {
	return field?.readonly === true
}

export function hasFormulaText(field) {
	const formulaText = String(field?.specialSettings?.formulaText || '').trim()
	return !!formulaText
}

export function hasDefaultFormulaText(field) {
	const defaultFormulaText = String(field?.specialSettings?.defaultFormulaText || '').trim()
	return !!defaultFormulaText
}

/** @deprecated 请使用 hasFormulaText / hasDefaultFormulaText */
export function hasFormulaField(field) {
	return hasFormulaText(field) || hasDefaultFormulaText(field)
}

export function resolveRuntimeFieldReadonly(field) {
	return isFieldReadonly(field) || hasFormulaText(field)
}

/**
 * 只读字段要不要随提交保存（对齐 PC runtime/instance.ts，与服务端 FormReadonlyValueGuard 同一套规则）。
 * 新增：公式、配了默认值的只读字段都要存；编辑：只存公式，其余只读字段保持库里原值；
 * 审批按节点授权：没授权的字段已被压成只读，一律不提交。
 */
export function shouldSkipRootPayloadField(field, { mode = 'create', containerReadonly = false } = {}) {
	if (!field) return true
	if (SKIP_PAYLOAD_TYPES.has(field.type)) return true
	const readonly = containerReadonly || isFieldReadonly(field)
	if (mode === 'approval') return readonly
	if (hasFormulaText(field)) return false
	if (!readonly) return false
	// jdy2-g6：编辑时默认值按公式生效的只读字段也提交（随依赖重算），服务端 FormReadonlyValueGuard 同样放行
	if (mode === 'edit' && readDefaultMode(field.specialSettings) === 'formula') return false
	return !(mode === 'create' && hasConfiguredFieldDefault(field))
}

export function shouldSkipSubformPayload(field, { containerReadonly = false } = {}) {
	return field?.type === 'subform' && (containerReadonly || isFieldReadonly(field))
}

export function getVisibleFields(fields) {
	return (fields || []).filter(isFieldVisible)
}

/** 字段 id → { field, ownerSubform }；allFields 可以是树或已展平的列表 */
const relationIndexCache = new WeakMap()

function buildRelationIndex(fields) {
	const index = new Map()
	const walk = (nodes, ownerSubform) => {
		for (const node of nodes || []) {
			if (ownerSubform || !index.has(node.id)) index.set(node.id, { field: node, ownerSubform })
			if (node.type === 'tabs') {
				for (const pane of Object.values(node.tabsPaneFieldsByTabId || {})) walk(pane, ownerSubform)
			} else if (node.type === 'subform') {
				walk(node.subformColumnFields, node)
			}
		}
	}
	walk(fields, null)
	return index
}

function getRelationIndex(fields) {
	if (!Array.isArray(fields)) return new Map()
	let index = relationIndexCache.get(fields)
	if (!index) {
		index = buildRelationIndex(fields)
		relationIndexCache.set(fields, index)
	}
	return index
}

/**
 * 字段关联规则（对齐 PC relation-attribute-utils.ts）。
 * - 源字段已删、不再是单选、或选项已删：关联失效，照常显示；
 * - 源字段与本字段在同一子表：看当前这一行（rowData）；
 * - 源字段在别的子表：任意一行匹配即可。
 */
export function getPreviewRelationRuleVisible(field, rootFields, formData, rowData = null) {
	const cfg = field?.relationConfig
	if (!cfg?.enabled) return true

	const index = getRelationIndex(rootFields)
	const source = index.get(cfg.sourceFieldId)
	if (!source || source.field.type !== 'radio') return true
	if (!getRuntimeOptions(source.field).some((opt) => opt.value === cfg.value)) return true

	const matches = (record) => String(record?.[cfg.sourceFieldId] ?? '') === cfg.value
	if (!source.ownerSubform) return matches(formData)
	if (rowData && index.get(field.id)?.ownerSubform?.id === source.ownerSubform.id) return matches(rowData)
	const rows = formData?.[source.ownerSubform.id]
	return Array.isArray(rows) && rows.some(matches)
}

export function getPreviewFieldShellVisible(field, rootFields, formData, rowData = null) {
	if (!isFieldVisible(field)) return false
	return getPreviewRelationRuleVisible(field, rootFields, formData, rowData)
}

export function getShellVisibleFields(fields, formData, allFields, rowData = null) {
	const lookup = allFields || fields
	return (fields || []).filter((field) => getPreviewFieldShellVisible(field, lookup, formData, rowData))
}

function walkRuntimeTreeNodes(nodes, visitor) {
	for (const node of nodes || []) {
		visitor(node)
		if (node.type === 'tabs') {
			for (const pane of Object.values(node.tabsPaneFieldsByTabId || {})) {
				walkRuntimeTreeNodes(pane, visitor)
			}
		} else if (node.type === 'subform') {
			walkRuntimeTreeNodes(node.subformColumnFields || [], visitor)
		}
	}
}

/**
 * 清掉隐藏字段的值（对齐 PC clearHiddenFieldValues）：外层标签页、子表隐藏时，里面的字段一起清；
 * 子表逐行判断；清值可能让别的关联跟着隐藏，重复到稳定为止。
 * 编辑时，设计器直接设为「不可见」的子表列保留原值：子表是整表重写，丢了就抹掉库里的数据。
 */
export function pruneHiddenRelationValues(tree, formData, mode = 'create', allFields) {
	if (mode !== 'create' && mode !== 'edit') return
	const lookup = allFields || flattenRuntimeFields(tree)

	const clearIn = (nodes, record, rowData, parentHidden) => {
		let changed = false
		for (const field of nodes || []) {
			const ruleVisible = getPreviewRelationRuleVisible(field, lookup, formData, rowData)
			const keepValue = mode === 'edit' && rowData
			const hidden = parentHidden || !ruleVisible || (!isFieldVisible(field) && !keepValue)
			if (hidden && Object.prototype.hasOwnProperty.call(record, field.id)) {
				delete record[field.id]
				changed = true
			}
			if (field.type === 'tabs') {
				for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
					changed = clearIn(pane, record, rowData, hidden) || changed
				}
			} else if (field.type === 'subform') {
				for (const row of Array.isArray(record[field.id]) ? record[field.id] : []) {
					if (row && typeof row === 'object') {
						changed = clearIn(field.subformColumnFields, row, row, false) || changed
					}
				}
			}
		}
		return changed
	}

	while (clearIn(tree, formData, null, false)) { /* 直到没有新的隐藏 */ }
}

export function canUseRuntimeWidget(tree) {
	const list = tree || []
	if (!list.length) return false
	let supported = true
	walkRuntimeTreeNodes(list, (node) => {
		if (node.type === 'tabs' || node.type === 'subform') {
			if (!RUNTIME_V2_TYPES.has(node.type)) supported = false
			return
		}
		if (node.subformCellUnsupported) return
		if (!RUNTIME_V2_TYPES.has(node.type)) supported = false
	})
	return supported
}
