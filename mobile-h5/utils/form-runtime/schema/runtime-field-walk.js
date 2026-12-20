/** 运行态字段树遍历（无 API 依赖，供 defaultFormula / linkage 共用） */

/** 仅根级 + tabs 内叶子（不进入 subform） */
export function walkRootAndTabsFields(nodes, visitor) {
	for (const field of nodes || []) {
		if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				walkRootAndTabsFields(pane, visitor)
			}
			continue
		}
		if (field.type === 'subform' || field.type === 'divider' || field.type === 'query') {
			continue
		}
		visitor(field)
	}
}

export function walkRuntimeTree(nodes, visitor) {
	for (const field of nodes || []) {
		visitor(field)
		if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				walkRuntimeTree(pane, visitor)
			}
		} else if (field.type === 'subform') {
			walkRuntimeTree(field.subformColumnFields || [], visitor)
		}
	}
}
