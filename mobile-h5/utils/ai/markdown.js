/**
 * AI 问数回答的轻量解析（小程序版，输出渲染树而不是 HTML）。
 *
 * 回答是 Markdown，里面夹着 ```jdy:kpi / ```jdy:table / ```jdy:chart 围栏（JSON，服务端已用真实数据回填）。
 * 这里把它切成按顺序排列的块：
 *   { kind:'heading', level, runs } / { kind:'para', runs } / { kind:'list', ordered, items:[runs] }
 *   { kind:'quote', runs } / { kind:'hr' } / { kind:'code', text }
 *   { kind:'table', columns, rows } （模型手写的管道表格）
 *   { kind:'kpi'|'tblock'|'chart', data, raw, complete } （结构化块）
 * runs 是行内片段：{ t:'text'|'bold'|'code', s }
 *
 * 与 PC 端 `views/ai-insight/utils/markdown.ts` 的分段规则一致。
 */

const BLOCK_OPEN = /^```jdy:(kpi|table|chart)\s*$/
const FENCE_OPEN = /^```/
const FENCE_CLOSE = /^```\s*$/
const TOTAL_ROW = /^(合计|总计|小计|汇总|总和|总数)/

/** 行内：**加粗**、`代码`，其余按文本 */
export function parseInline(text) {
	const runs = []
	const src = String(text || '')
	const re = /(\*\*([^*]+)\*\*|`([^`]+)`)/g
	let last = 0
	let m
	while ((m = re.exec(src))) {
		if (m.index > last) runs.push({ t: 'text', s: src.slice(last, m.index) })
		if (m[2] !== undefined) runs.push({ t: 'bold', s: m[2] })
		else runs.push({ t: 'code', s: m[3] })
		last = m.index + m[0].length
	}
	if (last < src.length) runs.push({ t: 'text', s: src.slice(last) })
	return runs.map((r) => ({ ...r, s: r.s.replace(/\*([^*]+)\*/g, '$1').replace(/<br\s*\/?>/gi, '\n') }))
}

export const plainText = (runs) => (runs || []).map((r) => r.s).join('')

function splitPipes(line) {
	const trimmed = line.trim().replace(/^\|/, '').replace(/\|$/, '')
	const cells = []
	let cur = ''
	for (let i = 0; i < trimmed.length; i += 1) {
		const ch = trimmed[i]
		if (ch === '\\' && trimmed[i + 1] === '|') {
			cur += '|'
			i += 1
		} else if (ch === '|') {
			cells.push(cur.trim())
			cur = ''
		} else {
			cur += ch
		}
	}
	cells.push(cur.trim())
	return cells
}

const isTableSep = (line) => /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/.test(line)

/** 把回答末尾的「> 口径：…」引用拆出来，单独做口径卡 */
export function splitTrailingCaliber(markdown) {
	const lines = String(markdown || '').replace(/\r\n?/g, '\n').split('\n')
	let end = lines.length
	while (end > 0 && !lines[end - 1].trim()) end -= 1
	let start = end
	while (start > 0 && lines[start - 1].trim().startsWith('>')) start -= 1
	if (start === end) return { body: markdown, caliber: null }
	const quote = lines
		.slice(start, end)
		.map((l) => l.trim().replace(/^>\s?/, ''))
		.join('\n')
		.trim()
	if (!/^(\*\*)?(口径|数据口径|说明|统计口径)/.test(quote)) return { body: markdown, caliber: null }
	return {
		body: lines.slice(0, start).join('\n'),
		caliber: quote.replace(/^(\*\*)?(口径|数据口径|说明|统计口径)(\*\*)?[:：]\s*/, '')
	}
}

/** 判断回答里有没有结构化块 */
export const hasBlocks = (markdown) => /^```jdy:(kpi|table|chart)\s*$/m.test(String(markdown || ''))

/**
 * 解析整段回答为渲染块列表。
 * @param {string} markdown
 * @param {{ streaming?: boolean }} opts streaming 时未闭合的表格 / 围栏按「进行中」处理
 */
export function parseAnswer(markdown, opts = {}) {
	const lines = String(markdown || '').replace(/\r\n?/g, '\n').split('\n')
	const blocks = []
	let para = []
	let list = null

	const flushPara = () => {
		if (para.length) {
			blocks.push({ kind: 'para', runs: parseInline(para.join(' ')) })
			para = []
		}
	}
	const flushList = () => {
		if (list) {
			blocks.push(list)
			list = null
		}
	}
	const flushAll = () => {
		flushPara()
		flushList()
	}

	let i = 0
	while (i < lines.length) {
		const raw = lines[i]
		const line = raw.trim()

		// 结构化块
		const open = BLOCK_OPEN.exec(line)
		if (open) {
			flushAll()
			const type = open[1]
			const body = []
			let j = i + 1
			let complete = false
			while (j < lines.length) {
				if (FENCE_CLOSE.test(lines[j].trim())) {
					complete = true
					break
				}
				body.push(lines[j])
				j += 1
			}
			const rawJson = body.join('\n').trim()
			let data = null
			if (complete && rawJson) {
				try {
					const parsed = JSON.parse(rawJson)
					data = parsed && typeof parsed === 'object' ? parsed : null
				} catch (e) {
					data = null
				}
			}
			blocks.push({ kind: type === 'table' ? 'tblock' : type, data, raw: rawJson, complete })
			i = complete ? j + 1 : j
			continue
		}

		// 普通围栏代码
		if (FENCE_OPEN.test(line)) {
			flushAll()
			const body = []
			let j = i + 1
			while (j < lines.length && !FENCE_CLOSE.test(lines[j].trim())) {
				body.push(lines[j])
				j += 1
			}
			blocks.push({ kind: 'code', text: body.join('\n') })
			i = j + 1
			continue
		}

		// 管道表格
		if (line.startsWith('|') && i + 1 < lines.length && isTableSep(lines[i + 1])) {
			flushAll()
			const columns = splitPipes(line)
			const rows = []
			let j = i + 2
			while (j < lines.length && lines[j].trim().startsWith('|')) {
				const cells = splitPipes(lines[j])
				rows.push(columns.map((_, k) => (cells[k] !== undefined ? cells[k] : '—')))
				j += 1
			}
			// 流式期间最后一行可能还没写完
			const trimmedRows = opts.streaming && j >= lines.length && rows.length ? rows.slice(0, -1) : rows
			blocks.push({
				kind: 'table',
				columns: columns.map((c) => c.replace(/\*\*/g, '')),
				rows: trimmedRows.map((r) => r.map((c) => c.replace(/\*\*/g, ''))),
				totalIndex: trimmedRows.findIndex((r) => TOTAL_ROW.test((r[0] || '').replace(/\*\*/g, '').trim()))
			})
			i = j
			continue
		}

		if (!line) {
			flushAll()
			i += 1
			continue
		}

		const heading = /^(#{1,6})\s+(.*)$/.exec(line)
		if (heading) {
			flushAll()
			blocks.push({ kind: 'heading', level: heading[1].length, runs: parseInline(heading[2]) })
			i += 1
			continue
		}

		if (/^(-{3,}|\*{3,}|_{3,})$/.test(line)) {
			flushAll()
			blocks.push({ kind: 'hr' })
			i += 1
			continue
		}

		if (line.startsWith('>')) {
			flushAll()
			const quote = [line.replace(/^>\s?/, '')]
			let j = i + 1
			while (j < lines.length && lines[j].trim().startsWith('>')) {
				quote.push(lines[j].trim().replace(/^>\s?/, ''))
				j += 1
			}
			blocks.push({ kind: 'quote', runs: parseInline(quote.join(' ')) })
			i = j
			continue
		}

		const li = /^([-*+]|\d+[.)])\s+(.*)$/.exec(line)
		if (li) {
			flushPara()
			const ordered = /^\d/.test(li[1])
			if (!list || list.ordered !== ordered) {
				flushList()
				list = { kind: 'list', ordered, items: [] }
			}
			list.items.push(parseInline(li[2]))
			i += 1
			continue
		}

		// 列表项的续行（缩进）
		if (list && /^\s{2,}/.test(raw) && list.items.length) {
			const lastItem = list.items[list.items.length - 1]
			lastItem.push({ t: 'text', s: ' ' })
			parseInline(line).forEach((r) => lastItem.push(r))
			i += 1
			continue
		}

		flushList()
		para.push(line)
		i += 1
	}
	flushAll()
	return blocks
}

// ---------- 结构化块的取数 ----------

const toNumber = (v) => {
	if (typeof v === 'number') return Number.isFinite(v) ? v : null
	const s = String(v == null ? '' : v).replace(/[,，%\s]/g, '').replace(/万$/, '')
	if (!s || !/^-?\d+(\.\d+)?$/.test(s)) return null
	return Number(s)
}

/** 数字显示：千分位，最多两位小数 */
export function formatNumber(v) {
	if (v === null || v === undefined || v === '') return '—'
	const n = typeof v === 'number' ? v : toNumber(v)
	if (n === null) return String(v)
	const abs = Math.abs(n)
	const fixed = abs >= 100 ? Math.round(n).toString() : (Math.round(n * 100) / 100).toString()
	const [int, dec] = fixed.split('.')
	return int.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (dec ? `.${dec}` : '')
}

/** 按 formats 把单元格格式化成字符串 */
export function formatCell(v, format) {
	if (v === null || v === undefined || v === '') return '—'
	if (format === 'text') return String(v)
	// 服务端 formats 用 'pct'（值已是百分数，如 12.3），与 PC 端口径一致：带正负号、一位小数
	if (format === 'pct' || format === 'percent') {
		const n = toNumber(v)
		if (n === null) return String(v)
		const r = Math.round(n * 10) / 10
		return `${r > 0 ? '+' : ''}${formatNumber(r)}%`
	}
	if (format === 'currency' || format === 'number' || format === 'integer') return formatNumber(v)
	return typeof v === 'number' ? formatNumber(v) : String(v)
}

/**
 * jdy:chart / 手写表格 → 简易柱图数据：{ title, type, categories, series:[{name, data, max}] }
 * 只取第一列为类目、其余数值列为系列；没有数值列返回 null。
 */
export function prepareChart(block) {
	if (!block) return null
	const data = block.data && block.data.data ? block.data.data : block.data
	const columns = (data && data.columns) || block.columns || []
	const rows = (data && data.rows) || block.rows || []
	if (!columns.length || !rows.length) return null
	const formats = (data && data.formats) || []
	const idxs = columns
		.map((_, i) => i)
		.filter((i) => i > 0 && formats[i] !== 'text' && rows.every((r) => toNumber(r[i]) !== null))
	if (!idxs.length) return null
	const categories = rows.map((r) => String(r[0] == null ? '' : r[0]).replace(/\*\*/g, ''))
	const series = idxs.slice(0, 2).map((i) => {
		const values = rows.map((r) => toNumber(r[i]) || 0)
		return { name: String(columns[i]), data: values, format: formats[i] || 'number', max: Math.max(...values.map((v) => Math.abs(v)), 0) }
	})
	return {
		title: (block.data && block.data.title) || block.title || '',
		type: (block.data && block.data.type) || block.type || (categories.length > 8 ? 'line' : 'bar'),
		categories,
		series
	}
}
