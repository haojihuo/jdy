/**
 * 自检问题 → 手机端 AI 搭建页的栏目标色、分段提示、问题清单和跳转。
 *
 * 口径和电脑端 vueweb/src/views/ai-studio/modules/precheck-marks.ts 一致：
 * error = 要改（红，改好才能发布），其余 = 建议（橙，不影响发布）。改一边记得改另一边。
 * 纯函数，不碰界面，单测直接测。
 */

export const TAB_LABELS = {
	form: '表单字段',
	flow: '流转',
	print: '打印模板',
	data_flow: '数据工厂',
	page: '仪表盘'
}
const TAB_ORDER = ['form', 'flow', 'print', 'data_flow', 'page']

const list = (v) => (Array.isArray(v) ? v.filter((x) => x && typeof x === 'object') : [])
const str = (v) => (typeof v === 'string' ? v : typeof v === 'number' ? String(v) : '')
const locOf = (issue) => (issue && issue.locator && typeof issue.locator === 'object' ? issue.locator : {})

/** 这条问题归哪个分段 */
export function tabOf(issue) {
	const loc = locOf(issue)
	const kind = str(loc.artifact_kind)
	if (kind === 'approval_flow') return 'flow'
	if (kind === 'print_template') return 'print'
	if (kind === 'data_flow') return 'data_flow'
	if (kind === 'dashboard' || kind === 'aggregate_page') return 'page'
	if (loc.stage === 'fields' || loc.stage === 'relations') return 'form'
	if (issue.category === 'approval' && kind) return 'flow'
	if (issue.category === 'print') return 'print'
	if (issue.category === 'data_flow') return 'data_flow'
	return 'form'
}

/** 定位到的栏目 key：新口径 column_key，老的完整度缺项用 form */
export function columnKeyOf(issue) {
	const loc = locOf(issue)
	if (str(loc.column_key)) return str(loc.column_key)
	if (loc.stage === 'fields') return str(loc.form)
	return ''
}

const isForm = (column) => column.node_type === 'form' || column.node_type === 'flow_form'
const isPage = (column) => column.node_type === 'dashboard' || column.node_type === 'aggregate'
const tabFor = (issue, column) => {
	if (!column) return tabOf(issue)
	if (column.node_type === 'group') return ''
	const tab = tabOf(issue)
	return tab === 'form' && isPage(column) ? 'page' : tab
}
const tabLabel = (tab, column) => (tab === 'page' && column && column.node_type === 'aggregate' ? '报表页' : TAB_LABELS[tab] || '')

/** 后端有几句话里带着栏目的内部标识，换成人认得的名字 */
function plain(text, names) {
	return text.replace(/ ?「?\b([a-z]+_[a-z0-9_]+)\b」? ?/g, (all, key) => (names[key] ? `「${names[key]}」` : all))
}

/**
 * @returns {{ errors: object[], warnings: object[], byColumn: Record<string, {errors:number,warnings:number,items:object[]}>, total: number }}
 * errors / warnings 里没有栏目的（整套系统的问题）排最前，其余按目录顺序。
 */
export function buildPrecheckMarks(issues, columns) {
	const cols = list(columns)
	const order = {}
	const names = {}
	cols.forEach((c, i) => {
		if (!c.key || order[c.key] !== undefined) return
		order[c.key] = i
		names[c.key] = c.name || c.key
	})
	const byColumn = {}
	const all = list(issues).map((issue, i) => {
		const wanted = columnKeyOf(issue)
		const key = order[wanted] === undefined ? '' : wanted
		const column = key ? cols[order[key]] : null
		const tab = tabFor(issue, column)
		const loc = locOf(issue)
		return {
			id: `issue-${i}`,
			level: issue.level === 'error' ? 'error' : 'warning',
			key,
			gone: !key && !!wanted,
			columnName: key ? names[key] : '整体',
			tab,
			tabLabel: key ? tabLabel(tab, column) : '',
			fieldId: str(loc.field_id),
			fieldCode: str(loc.field_code) || str(loc.code),
			message: plain(str(issue.message).trim(), names) || '这里有问题，但没有给出说明。',
			suggestion: plain(str(issue.suggestion).trim(), names)
		}
	})
	const rank = (it) => (it.key ? order[it.key] : -1)
	const sorted = all.map((it, i) => [it, i]).sort((a, b) => rank(a[0]) - rank(b[0]) || a[1] - b[1]).map((x) => x[0])
	const errors = sorted.filter((it) => it.level === 'error')
	const warnings = sorted.filter((it) => it.level !== 'error')
	errors.concat(warnings).forEach((it) => {
		if (!it.key) return
		const mark = byColumn[it.key] || (byColumn[it.key] = { errors: 0, warnings: 0, items: [] })
		mark[it.level === 'error' ? 'errors' : 'warnings'] += 1
		mark.items.push(it)
	})
	return { errors, warnings, byColumn, total: all.length }
}

/** 分组下面的栏目一共有几处（不含分组自己的）；first 是该先看的那一条，要改的优先 */
export function childMark(groupKey, columns, byColumn) {
	const out = { errors: 0, warnings: 0, first: null }
	const cols = list(columns)
	const seen = new Set([groupKey])
	const walk = (key) =>
		cols.forEach((c) => {
			if (!c.key || c.parent_key !== key || seen.has(c.key)) return
			seen.add(c.key)
			const m = byColumn[c.key]
			if (m) {
				out.errors += m.errors
				out.warnings += m.warnings
				if (!out.first || (out.first.level !== 'error' && m.items[0].level === 'error')) out.first = m.items[0]
			}
			walk(c.key)
		})
	if (groupKey) walk(groupKey)
	return out
}

/** 展开一个栏目时有哪些分段，各有几处。没有成品但有问题的分段也要出现，不然问题没地方看 */
export function columnTabs(column, view, mark) {
	const v = view || {}
	const has = (rows) => list(rows).some((r) => r.column_key === column.key)
	const there = {
		form: isForm(column),
		flow: has(v.approval_flows),
		print: has(v.print_templates),
		data_flow: has(v.data_flows),
		page: isPage(column) || has(v.pages)
	}
	const items = (mark && mark.items) || []
	return TAB_ORDER.map((key) => {
		const mine = items.filter((it) => it.tab === key)
		const errors = mine.filter((it) => it.level === 'error').length
		return { key, label: tabLabel(key, column), errors, warnings: mine.length - errors, show: there[key] || mine.length > 0 }
	}).filter((t) => t.show)
}

/** 一张表单的字段，按显示顺序摊平；子表、标签页里的字段跟在容器后面、缩进一级 */
export function flatFields(form) {
	const rows = list(form && (form.fieldSchema || form.fields))
	const ids = new Set(rows.map((f) => str(f.id)).filter(Boolean))
	const out = []
	const seen = new Set()
	const walk = (parent, depth) =>
		rows
			.filter((f) => !seen.has(f) && (parent === '' ? !ids.has(str(f.parentId)) : str(f.parentId) === parent))
			.sort((a, b) => (Number(a.order) || 0) - (Number(b.order) || 0))
			.forEach((f) => {
				if (seen.has(f)) return
				seen.add(f)
				out.push({
					id: str(f.id),
					code: str(f.code),
					label: str(f.label) || str(f.typeLabel) || '没有名字的字段',
					type: str(f.typeLabel),
					required: f.required === true,
					hidden: f.visible === false,
					depth
				})
				if (str(f.id)) walk(str(f.id), depth + 1)
			})
	walk('', 0)
	return out
}

export function findField(fields, item) {
	return (
		(item.fieldId && fields.find((f) => f.id === item.fieldId)) ||
		(item.fieldCode && fields.find((f) => f.code === item.fieldCode)) ||
		null
	)
}

const HOW = '请在电脑上改，也可以在最下面用一句话告诉 AI。'

/**
 * 点一条问题该去哪：{ index, key, tab, fieldId, note }。index = -1 表示没有栏目可去，停在系统概况那里。
 * note 是到了以后要说清的话，任何情况都有，不会点了没反应。
 */
export function locateIssue(item, columns, view) {
	const cols = list(columns)
	const index = item.key ? cols.findIndex((c) => c.key === item.key) : -1
	if (index < 0) {
		const note = item.gone
			? `这条说的栏目已经不在目录里了，没有地方可以跳。${HOW}`
			: `这条说的是整套系统，不是某一个栏目。${HOW}`
		return { index: -1, key: '', tab: '', fieldId: '', note }
	}
	const base = { index, key: item.key, tab: item.tab, fieldId: '' }
	if (!item.tab) return { ...base, note: `这条说的是这个分组。${HOW}` }
	if (item.tab !== 'form') return { ...base, note: `手机上看不了${item.tabLabel}的设计。${HOW}` }
	const forms = (view && view.forms) || {}
	const field = findField(flatFields(forms[item.key]), item)
	if (field) return { ...base, fieldId: field.id, note: HOW }
	if (item.fieldId || item.fieldCode) return { ...base, note: `表单里没有这个字段，可能还没加上，也可能已经删了。${HOW}` }
	return { ...base, note: `这条说的是整张表单，没有指到某个字段。${HOW}` }
}

/** 剩下的错都能先不建时（canSkip），不再说「改好才能发布」 */
export const fixHint = (canSkip) => (canSkip ? '改好再发布，或有问题的先不建' : '改好才能发布')

export function headline(marks, canSkip = false) {
	const e = marks.errors.length
	const w = marks.warnings.length
	if (e) return { main: `自检：${e} 处要改（${fixHint(canSkip)}）`, soft: w ? `另有 ${w} 条建议` : '' }
	return { main: '自检：没有必须改的', soft: w ? `有 ${w} 条建议（不影响发布，可以不改）` : '' }
}

/** 发布被错误拦住时的那句话：哪几栏各几处，最多说三栏 */
export function blockingSummary(marks) {
	const count = {}
	marks.errors.forEach((it) => {
		const name = it.key ? `「${it.columnName}」` : '整体问题 '
		count[name] = (count[name] || 0) + 1
	})
	const parts = Object.keys(count).map((name) => `${name}${count[name]} 处`)
	return parts.slice(0, 3).join('、') + (parts.length > 3 ? ' 等' : '')
}
