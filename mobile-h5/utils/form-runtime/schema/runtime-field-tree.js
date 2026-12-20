/**
 * 表单 schema 树构建（tabs / subform 容器）
 * model：tabs 不入 model；subform → formData[subform.id] = Row[]
 */

import { normalizeSpecialSettingsObject } from '../../field/upload-field.js'
import { isSubformCellUnsupported } from './subform-field.js'

function normalizeRelationConfig(raw) {
	if (!raw || raw.enabled !== true) return null
	const sourceFieldId = String(raw.sourceFieldId || raw.sourceFieldKey || '').trim()
	const value = raw.value != null ? String(raw.value) : ''
	if (!sourceFieldId) return null
	return {
		enabled: true,
		sourceFieldId,
		sourceFieldKey: raw.sourceFieldKey != null ? String(raw.sourceFieldKey) : '',
		value
	}
}

export function normalizeRawRuntimeField(raw) {
	const id = raw?.id != null ? String(raw.id) : ''
	const code = raw?.code != null ? String(raw.code) : ''
	if (!id || !code) return null

	const parentIdRaw = raw.parentId ?? raw.parent_id
	const tabIdRaw = raw.tabId ?? raw.tab_id
	const schemaFieldId = raw.schemaFieldId != null ? String(raw.schemaFieldId) : ''

	return {
		id,
		code,
		schemaFieldId: schemaFieldId || id,
		type: String(raw.type || ''),
		title: raw.title || raw.label || raw.name || '',
		label: raw.label || raw.name || raw.title || '',
		description: raw.description || '',
		required: raw.required === true || raw.isRequired === true,
		readonly: raw.readonly === true,
		visible: raw.visible !== false,
		specialSettings: normalizeSpecialSettingsObject(raw.specialSettings ?? raw.special_settings),
		relationConfig: normalizeRelationConfig(raw.relationConfig),
		order: raw.order ?? 0,
		parentId: parentIdRaw != null && parentIdRaw !== '' ? String(parentIdRaw) : '',
		tabId: tabIdRaw != null && tabIdRaw !== '' ? String(tabIdRaw) : ''
	}
}

export function normalizeAllFields(fieldSchema) {
	const list = Array.isArray(fieldSchema) ? [...fieldSchema] : []
	return list
		.sort((a, b) => (a.order ?? 0) - (b.order ?? 0))
		.map(normalizeRawRuntimeField)
		.filter(Boolean)
}

function sortByOrder(fields) {
	return [...(fields || [])].sort((a, b) => (a.order ?? 0) - (b.order ?? 0))
}

function enrichFieldNode(field, childrenByParent, parentType) {
	const node = { ...field }

	if (parentType === 'subform') {
		node.subformCellUnsupported = isSubformCellUnsupported(field)
	}

	if (field.type === 'tabs') {
		const children = sortByOrder(childrenByParent.get(field.id) || [])
		const tabDefs = Array.isArray(field.specialSettings?.tabs) ? field.specialSettings.tabs : []
		const paneMap = {}
		for (const tab of tabDefs) {
			const tabId = String(tab?.id ?? tab?.tabId ?? '').trim()
			if (!tabId) continue
			paneMap[tabId] = children
				.filter((child) => child.tabId === tabId)
				.map((child) => enrichFieldNode(child, childrenByParent, child.type === 'subform' ? 'subform' : field.type))
		}
		node.tabsPaneFieldsByTabId = paneMap
		node.tabItems = tabDefs.map((tab) => ({
			id: String(tab?.id ?? tab?.tabId ?? '').trim(),
			label: String(tab?.label ?? tab?.title ?? tab?.name ?? '标签').trim() || '标签'
		})).filter((tab) => tab.id)
	}

	if (field.type === 'subform') {
		node.subformColumnFields = sortByOrder(childrenByParent.get(field.id) || [])
			.map((child) => enrichFieldNode(child, childrenByParent, 'subform'))
	}

	return node
}

/** 解析为运行态字段树（根级节点；tabs/subform 含 children；model key = id） */
export function buildRuntimeFieldList(fieldSchema) {
	return buildRuntimeFieldTree(fieldSchema)
}

/** @deprecated 请使用 buildRuntimeFieldList / buildRuntimeFieldTree */
export function buildRuntimeFieldTreeFromSchema(fieldSchema) {
	return buildRuntimeFieldTree(fieldSchema)
}

/** 根级运行态字段树（含 tabs / subform 子节点） */
export function buildRuntimeFieldTree(fieldSchema) {
	const normalized = normalizeAllFields(fieldSchema)
	const childrenByParent = new Map()

	for (const field of normalized) {
		if (!field.parentId) continue
		if (!childrenByParent.has(field.parentId)) {
			childrenByParent.set(field.parentId, [])
		}
		childrenByParent.get(field.parentId).push(field)
	}

	const roots = sortByOrder(normalized.filter((field) => !field.parentId))
	return roots.map((field) => enrichFieldNode(field, childrenByParent, ''))
}

/** 扁平化所有字段节点（含容器），供 relation 查找 */
export function flattenRuntimeFields(tree) {
	const out = []

	function walk(nodes) {
		for (const node of nodes || []) {
			out.push(node)
			if (node.type === 'tabs') {
				for (const pane of Object.values(node.tabsPaneFieldsByTabId || {})) {
					walk(pane)
				}
			} else if (node.type === 'subform') {
				walk(node.subformColumnFields || [])
			}
		}
	}

	walk(Array.isArray(tree) ? tree : [])
	return out
}

/** 遍历所有可提交/可校验的叶子槽位 */
export function forEachRuntimeFieldSlot(tree, rootFormData, allFields, visitor) {
	const lookup = allFields || flattenRuntimeFields(tree)

	function walkNodes(nodes, rowFormData) {
		for (const field of nodes || []) {
			if (field.type === 'tabs') {
				for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
					walkNodes(pane, rowFormData)
				}
				continue
			}

			if (field.type === 'subform') {
				const rows = Array.isArray(rootFormData?.[field.id]) ? rootFormData[field.id] : []
				for (let rowIndex = 0; rowIndex < rows.length; rowIndex++) {
					walkNodes(field.subformColumnFields || [], rows[rowIndex])
				}
				continue
			}

			visitor({
				field,
				valueFormData: rowFormData || rootFormData,
				rootFormData,
				allFields: lookup,
				inSubform: !!rowFormData
			})
		}
	}

	walkNodes(tree, null)
}
