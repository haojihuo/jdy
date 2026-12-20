/**
 * UniApp 运行态字段树 → PC FieldSchema（children）适配，供 default-value-formula-runtime 使用
 */

function mapRuntimeFieldToSchema(field) {
	const base = {
		id: field.id,
		label: field.label || field.title || '',
		type: field.type,
		specialSettings: field.specialSettings || {},
		children: []
	}

	if (field.type === 'tabs') {
		const children = []
		for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
			for (const child of pane || []) {
				children.push(mapRuntimeFieldToSchema(child))
			}
		}
		base.children = children
		return base
	}

	if (field.type === 'subform') {
		base.children = (field.subformColumnFields || []).map(mapRuntimeFieldToSchema)
		return base
	}

	return base
}

export function runtimeTreeToSchemaFields(tree) {
	return (tree || []).map(mapRuntimeFieldToSchema)
}
