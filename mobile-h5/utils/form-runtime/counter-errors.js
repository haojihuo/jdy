/**
 * 「自动加减」拦下提交时的说法：哪一项不够；规则开了「告诉填表人还剩多少」，后端才给数，才说还剩多少、差多少。纯函数，和电脑端 counter-text.ts 同一个口径。
 */
const TITLES = {
	COUNTER_NOT_ENOUGH: '数量不够，没有提交',
	COUNTER_INVALID_AMOUNT: '数量填得不对',
	COUNTER_TARGET_INVALID: '选中的数据不能用',
	COUNTER_BUSY: '没有提交，请再点一次',
	COUNTER_PAUSED: '暂时不能提交',
	COUNTER_SHARE: '不能从分享链接提交',
	COUNTER_CONFLICT: '别人先改过了，没有提交',
	COUNTER_NO_ANSWER: '没有等到结果'
}
/** 这几种不是填错了，不叫人「回去改」 */
const NOT_FILLED_WRONG = ['COUNTER_BUSY', 'COUNTER_PAUSED', 'COUNTER_SHARE', 'COUNTER_CONFLICT', 'COUNTER_NO_ANSWER']

const has = (v) => v !== null && v !== undefined && v !== ''

function numText(value) {
	const s = String(value).trim()
	if (!/^[+-]?\d+(\.\d+)?$/.test(s)) return s
	const out = s.replace(/^\+/, '').replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '')
	return out === '-0' ? '0' : out
}

export function shortageText(item = {}) {
	// 没带名称的（那一格只存了编号）也要说清是第几行的哪个数
	if (!item.target && !item.field) return item.message || ''
	const where = `${item.row ? `第 ${item.row} 行` : ''}${item.target ? `「${item.target}」` : ''}${item.field ? `${item.row || item.target ? '的' : ''}「${item.field}」` : ''}`
	const nums = []
	if (item.out === false) {
		if (has(item.available)) nums.push(`最多还能加 ${numText(item.available)}`)
		if (has(item.need)) nums.push(`这次要加 ${numText(item.need)}`)
		if (has(item.short)) nums.push(`多出 ${numText(item.short)}`)
		return `${where}会超过上限${nums.length ? `：${nums.join('，')}` : ''}`
	}
	if (has(item.available)) nums.push(`还剩 ${numText(item.available)}`)
	if (has(item.need)) nums.push(`这次要 ${numText(item.need)}`)
	if (has(item.short)) nums.push(`差 ${numText(item.short)}`)
	return `${where}不够${nums.length ? `：${nums.join('，')}` : ''}`
}

/** 不是这类错误返回 null，由原来的提示接着处理 */
export function readCounterError(e) {
	const body = e?.body || {}
	const code = String(e?.code || body.code || '')
	if (!code.startsWith('COUNTER_')) return null
	// 单子其实已经存好，只是另一张表的数稍后才算完：不能说成没提交，不然会重复提交
	if (code === 'COUNTER_LATE') return { saved: true, title: '已经保存', content: body.message || e?.message || '单子已经保存，数量稍后会自动算好，请不要重复提交', confirmText: '知道了' }
	const raw = body.errors || body.data?.errors
	const items = Array.isArray(raw) ? raw : []
	const over = code === 'COUNTER_NOT_ENOUGH' ? items.filter((x) => x?.out === false).length : 0
	const title = over ? (over === items.length ? '超过上限，没有提交' : '有的不够，有的超过上限，没有提交') : TITLES[code] || '没有提交'
	const lines = items
		.map((x) => (code === 'COUNTER_NOT_ENOUGH' ? shortageText(x || {}) : x?.message || ''))
		.filter(Boolean)
	const content = lines.slice(0, 8).join('\n') + (lines.length > 8 ? `\n还有 ${lines.length - 8} 处` : '')
	return { title, content: content || body.message || e?.message || '请稍后再试', confirmText: NOT_FILLED_WRONG.includes(code) ? '知道了' : '回去改' }
}

/**
 * 断网、超时、网关没等到：可能已经存好，不能一闪而过，也不能说没保存。
 * lastUnsure：这一页上次保存就没等到结果；紧接着又说「别人改过」，多半就是自己上次已经存好了。
 */
export function readUnsure(e, lastUnsure) {
	if (e?.code === 'INSTANCE_STALE' && lastUnsure) return { title: '可能上次已经存好了', content: '上次保存没有等到结果，之后这张单子有了改动：可能就是您上次存好的，也可能是别人改的。请先记下现在填的内容，再重新打开核对。', confirmText: '知道了' }
	const lost = !e?.code && ([502, 503, 504].includes(e?.statusCode) || (!e?.statusCode && /^网络(太慢|连接不上)/.test(e?.message || '')))
	return lost ? { title: '没有等到结果', content: '网络断了或者太慢，可能已经存好，也可能没有。请先回列表看一下，确认没有再提交。', confirmText: '知道了' } : null
}

export function readCounterWarnings(saved) {
	const list = (v) => (Array.isArray(v) ? v : [])
	return [
		...list(saved?.counter_warnings).map((x) => (typeof x === 'string' ? x : shortageText(x || {}))),
		// 由系统计算、没有收的
		...list(saved?.counter_ignored).map((x) => x?.message || '')
	].filter(Boolean).slice(0, 5).join('\n')
}
