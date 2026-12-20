/** AI 确认卡上的字怎么写、前后对比怎么摆（和电脑端 action-view.ts 同一套规则）。纯函数 */

/** 服务端还写着待确认，但时间已经过了：按过期算 */
export function actionState(action, now = Date.now()) {
	if (action.status !== 'pending') return action.status
	const until = action.expires_at ? Date.parse(action.expires_at) : NaN
	return !Number.isNaN(until) && until <= now ? 'expired' : 'pending'
}

export function isDeleting(action) {
	return action.risk === 'danger' || /_(delete|clear)$/.test(String(action.kind || ''))
}

const UNITS = { rule: '条规则', demo: '条演示数据', record: '条数据', memory: '条记忆' }
const unitOf = (action) => UNITS[String(action.kind || '').split('_')[0]] || '条'

export function impactText(action) {
	const total = Number(action.preview?.total) || 0
	return total > 0 ? `影响 ${total} ${unitOf(action)}` : ''
}

export function dangerText(action) {
	const total = Number(action.preview?.total) || 0
	const what = total > 0 ? `这 ${total} ${unitOf(action)}` : '这些内容'
	return action.kind === 'demo_clear' ? `确定清除${what}吗？` : `确定要删除${what}吗？`
}

function resultText(action) {
	const r = action.result || {}
	const pick = r.message ?? r.summary ?? r.error
	return typeof pick === 'string' ? pick.trim() : ''
}

/** 处理完以后收成的那一行 */
export function settledText(action, state) {
	const detail = resultText(action)
	if (state === 'done') return detail || `已执行：${action.title}`
	if (state === 'failed' && Number(action.result?.success) > 0) return `只执行了一部分：${detail || '其余的没有成功，可以再说一遍'}`
	if (state === 'failed') return `没有执行成功：${detail || '没有拿到原因，可以再说一遍'}`
	if (state === 'rejected') return `已取消：${action.title}`
	if (state === 'expired') return `已过期，没有执行：${action.title}`
	return action.title
}

export function cellText(value) {
	if (value === null || value === undefined || value === '') return '（空）'
	if (typeof value === 'boolean') return value ? '是' : '否'
	if (Array.isArray(value)) return value.length ? value.map(cellText).join('、') : '（空）'
	if (typeof value === 'object') {
		const named = value.label ?? value.name ?? value.text ?? value.value
		return named === undefined ? '（内容较多）' : cellText(named)
	}
	return String(value)
}

function columnsOf(action) {
	return (action.preview?.columns || []).map((c, i) =>
		typeof c === 'string' ? { key: c, label: c } : { key: c.key ?? String(i), label: c.label ?? c.key }
	)
}

function valueAt(cells, column, index) {
	if (!cells) return undefined
	if (Array.isArray(cells)) return cells[index]
	return column.key in cells ? cells[column.key] : cells[column.label]
}

/** 每一条影响到的数据：[{ kind: add|update|remove, title, cells: [{ label, before, after, changed }] }] */
export function diffRows(action) {
	const columns = columnsOf(action)
	return (action.preview?.rows || []).map((row) => {
		const kind = !row.before ? 'add' : !row.after ? 'remove' : 'update'
		const cells = columns.map((column, i) => {
			const b = valueAt(row.before, column, i)
			const a = valueAt(row.after, column, i)
			const before = cellText(b)
			// 修改时没提到的列就是不动
			const after = kind === 'update' && a === undefined ? before : cellText(a)
			return { label: column.label, before, after, changed: kind === 'update' && before !== after }
		})
		const changed = cells.filter((c) => c.changed)
		const same = cells.find((c) => !c.changed && c.before !== '（空）')
		return {
			kind,
			title: kind === 'update' && same ? same.before : '',
			// 修改只摆变了的；一项都没变就全摆出来
			cells: kind === 'update' && changed.length ? changed : cells
		}
	})
}
