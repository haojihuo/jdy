/** 退回给发起人时的特殊 node_id */
export const ROLLBACK_TARGET_INITIATOR = '__initiator__'

function branchChildren(node) {
	if (!Array.isArray(node?.branches)) return []
	return node.branches.flatMap((branch) => {
		const children = branch?.children
		return Array.isArray(children) ? children : []
	})
}

function findSnapshotNode(nodes, nodeId) {
	const queue = Array.isArray(nodes) ? [...nodes] : []
	while (queue.length) {
		const node = queue.shift()
		if (!node || typeof node !== 'object') continue
		if (String(node.id ?? '') === nodeId) return node
		queue.push(...branchChildren(node))
	}
	return null
}

/** 审批节点「退回」按钮配置（对齐 PC readRollbackConfig） */
export function readRollbackConfig(flowSnapshot, nodeId) {
	const off = {
		enabled: false,
		label: '退回',
		commentRequired: true,
		resumeMode: 'restart'
	}
	const id = String(nodeId || '').trim()
	if (!id) return off

	const node = findSnapshotNode(flowSnapshot?.nodes, id)
	if (!node || !Array.isArray(node.buttons)) return off

	const raw = node.buttons.find((b) => b && typeof b === 'object' && b.key === 'rollback')
	if (!raw || raw.enabled !== true) return off

	const mode = String(raw.resumeMode ?? 'restart')
	return {
		enabled: true,
		label: String(raw.label || '') || '退回',
		commentRequired: raw.commentRequired !== false,
		resumeMode: mode === 'current' || mode === 'actor' ? mode : 'restart'
	}
}

/** 流程快照中节点配置为 hidden 的字段 id */
export function collectHiddenFieldIds(flowSnapshot, nodeId) {
	const hidden = new Set()
	const id = String(nodeId || '').trim()
	if (!id) return hidden

	const node = findSnapshotNode(flowSnapshot?.nodes, id)
	if (!node || !Array.isArray(node.fields)) return hidden

	for (const raw of node.fields) {
		if (!raw || typeof raw !== 'object') continue
		const fieldId = String(raw.fieldId ?? '').trim()
		if (fieldId && raw.visibility === 'hidden') hidden.add(fieldId)
	}
	return hidden
}

function mapRuntimeFields(fields, mapper) {
	return (fields || []).map((field) => mapper(field)).filter(Boolean)
}

/** 节点隐藏的字段整个拿掉；容器隐藏时里面的字段一起拿掉。返回新树，不改原来的 */
function removeHiddenFields(fields, hiddenIds) {
	return mapRuntimeFields(fields, (field) => {
		if (hiddenIds.has(field.id)) return null
		const next = { ...field }
		if (field.type === 'tabs') {
			next.tabsPaneFieldsByTabId = Object.fromEntries(
				Object.entries(field.tabsPaneFieldsByTabId || {}).map(([tabId, pane]) => [tabId, removeHiddenFields(pane, hiddenIds)])
			)
		} else if (field.type === 'subform') {
			const columns = field.subformColumnFields || []
			next.subformColumnFields = removeHiddenFields(columns, hiddenIds)
			next.hasNodeHiddenColumn = next.subformColumnFields.length < columns.length
		}
		return next
	})
}

/**
 * 没授权的字段压成只读，授权的压过设计器里的只读设置（对齐 PC approval-form-view）。
 * 容器里只要有授权的字段就不能压成只读，否则提交时整个容器被跳过；
 * 子表自己没授权、或有对本人隐藏的列时，只能改格子，不能增删行（服务端也会拒）。
 */
function applyEditableFields(fields, editableIds) {
	return mapRuntimeFields(fields, (field) => {
		const granted = editableIds.has(field.id)
		if (field.type === 'tabs') {
			const panes = Object.entries(field.tabsPaneFieldsByTabId || {}).map(([tabId, pane]) => [tabId, applyEditableFields(pane, editableIds)])
			const unlocked = granted || panes.some(([, pane]) => pane.some((child) => !child.readonly))
			return { ...field, readonly: !unlocked, tabsPaneFieldsByTabId: Object.fromEntries(panes) }
		}
		if (field.type === 'subform') {
			const columns = applyEditableFields(field.subformColumnFields, editableIds)
			const unlocked = granted || columns.some((child) => !child.readonly)
			const next = { ...field, readonly: !unlocked, subformColumnFields: columns }
			if (!granted || field.hasNodeHiddenColumn) {
				next.specialSettings = { ...field.specialSettings, addable: false, deletable: false }
			}
			return next
		}
		return { ...field, readonly: !granted }
	})
}

/**
 * 公式引用了对本人隐藏的字段时算不出正确结果，重算会把存好的值改错，一律不重算：
 * 实时公式去掉公式并压成只读，只显示库里的值，也不提交；
 * 默认值公式和子表列只打 formulaFrozen 标记，能不能手填仍按原来的授权。
 */
function freezeFormulasUsingHidden(fields, hiddenLabels) {
	if (!hiddenLabels.length) return fields
	return mapRuntimeFields(fields, (field) => {
		if (field.type === 'tabs') {
			const panes = Object.entries(field.tabsPaneFieldsByTabId || {})
			return {
				...field,
				tabsPaneFieldsByTabId: Object.fromEntries(panes.map(([tabId, pane]) => [tabId, freezeFormulasUsingHidden(pane, hiddenLabels)]))
			}
		}
		const usesHidden = (text) => {
			const formula = String(text ?? '')
			return formula !== '' && hiddenLabels.some((label) => formula.includes(label))
		}
		const markFrozen = (item) => (usesHidden(item.specialSettings?.formulaText) || usesHidden(item.specialSettings?.defaultFormulaText)
			? { ...item, formulaFrozen: true }
			: item)
		if (field.type === 'subform') return { ...field, subformColumnFields: (field.subformColumnFields || []).map(markFrozen) }
		if (!usesHidden(field.specialSettings?.formulaText)) return markFrozen(field)
		return { ...field, readonly: true, specialSettings: { ...field.specialSettings, formulaText: '' } }
	})
}

/** 隐藏字段（含隐藏容器里的字段）的名称，公式按名称引用 */
function collectHiddenLabels(fields, hiddenIds, parentHidden = false, out = []) {
	for (const field of fields || []) {
		const hidden = parentHidden || hiddenIds.has(field.id)
		const label = String(field.label || field.title || '').trim()
		if (hidden && label) out.push(label)
		const children = field.type === 'tabs'
			? Object.values(field.tabsPaneFieldsByTabId || {}).flat()
			: field.subformColumnFields
		collectHiddenLabels(children, hiddenIds, hidden, out)
	}
	return out
}

/** 按节点的隐藏 / 可编辑字段调整字段树；editAll 为发起人整表可改，设计器自己设的只读仍有效 */
export function applyApprovalFieldPermissions(fields, { hiddenIds = new Set(), editableIds = null, editAll = false } = {}) {
	const visibleFields = removeHiddenFields(fields, hiddenIds)
	const restrict = !editAll && editableIds instanceof Set && editableIds.size > 0
	const permitted = restrict ? applyEditableFields(visibleFields, editableIds) : visibleFields
	return freezeFormulasUsingHidden(permitted, collectHiddenLabels(fields, hiddenIds))
}

export function resolveHiddenFieldIds(instance, myTask) {
	if (Array.isArray(instance?.hidden_field_ids)) {
		return new Set(instance.hidden_field_ids.map(String))
	}
	return collectHiddenFieldIds(instance?.flow_snapshot, myTask?.node_id)
}

export function resolveEditableFieldIds(instance) {
	const ids = instance?.editable_field_ids
	if (!Array.isArray(ids)) return new Set()
	return new Set(ids.map(String))
}

/**
 * 从 flow_snapshot 读取节点手写签名配置（对齐 PC readSignatureConfig）
 * @returns {{ enabled: boolean, required: boolean }}
 */
export function readSignatureConfig(flowSnapshot, nodeId) {
	const off = { enabled: false, required: false }
	const id = String(nodeId || '').trim()
	if (!id) return off

	const node = findSnapshotNode(flowSnapshot?.nodes, id)
	const raw =
		node?.signature && typeof node.signature === 'object'
			? node.signature
			: null
	const enabled = raw?.enabled === true
	return { enabled, required: enabled && raw?.required === true }
}
