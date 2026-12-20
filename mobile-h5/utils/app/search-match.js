/** 全局搜索的纯函数：栏目树摊平、关键词命中 */

/** 栏目树 → 一层清单，带上所在分组名（「生产管理 / 巡检」） */
export function flattenColumns(tree, system, parents = []) {
	const out = []
	;(Array.isArray(tree) ? tree : []).forEach((node) => {
		if (!node) return
		if (node.kind !== 'group') {
			out.push({
				id: String(node.column_id ?? node.id ?? ''),
				name: node.name || '',
				kind: node.kind || 'form',
				formType: node.formType || '',
				systemId: String(system.id),
				systemName: system.name || '',
				path: [system.name || '', ...parents].filter(Boolean).join(' / ')
			})
		}
		if (node.children?.length) out.push(...flattenColumns(node.children, system, [...parents, node.name || '']))
	})
	return out
}

/** 空格分开的词都要命中；返回 0 表示没命中，越大越靠前 */
export function matchScore(keyword, main, ...others) {
	const words = String(keyword || '').trim().toLowerCase().split(/\s+/).filter(Boolean)
	if (!words.length) return 0
	const title = String(main || '').toLowerCase()
	const all = [title, ...others.map((o) => String(o ?? '').toLowerCase())].join('\n')
	if (!words.every((w) => all.includes(w))) return 0
	if (title === words.join(' ')) return 4
	if (title.startsWith(words[0])) return 3
	return title.includes(words[0]) ? 2 : 1
}

export function pickMatches(list, keyword, fieldsOf, limit = 20) {
	return (Array.isArray(list) ? list : [])
		.map((item, i) => ({ item, i, score: matchScore(keyword, ...fieldsOf(item)) }))
		.filter((x) => x.score > 0)
		.sort((a, b) => b.score - a.score || a.i - b.i)
		.slice(0, limit)
		.map((x) => x.item)
}
