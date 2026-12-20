function toUiKind(nodeType) {
	if (nodeType === 'flow_form') return 'form'
	return nodeType
}

function toFormSubType(nodeType) {
	if (nodeType === 'flow_form') return 'flow'
	if (nodeType === 'form') return 'normal'
	return null
}

export function mapSystemColumnNodeToUi(dto) {
	const nodeType = dto?.node_type
	const kind = toUiKind(nodeType)
	const node = {
		id: String(dto.id),
		name: dto.name || '',
		kind,
		formType: toFormSubType(nodeType),
		version: dto.version
	}

	if (kind !== 'group') {
		node.column_id = dto.id
	}

	if (dto.children?.length) {
		node.children = dto.children.map(mapSystemColumnNodeToUi)
	} else if (kind === 'group') {
		node.children = []
	}

	return node
}

export function mapSystemColumnTreeToUi(list) {
	return (Array.isArray(list) ? list : []).map(mapSystemColumnNodeToUi)
}

export const RUNTIME_LEAF_KINDS = ['form', 'aggregate', 'dashboard']

export function isRuntimeLeafNode(node) {
	return node && RUNTIME_LEAF_KINDS.includes(node.kind)
}
