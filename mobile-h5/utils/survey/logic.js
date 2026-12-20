/**
 * 问卷填写端的显示逻辑 / 跳题 / 分页 / 本地校验。
 * 与 survey-service `app/Survey/Visibility.php`、`AnswerValidator.php` 及 H5 `h5/src/logic.ts` 保持一致。
 */

export const ANSWERABLE = {
	radio: true,
	checkbox: true,
	select: true,
	text: true,
	textarea: true,
	date: true,
	rating: true,
	nps: true,
	slider: true,
	matrix_radio: true,
	matrix_checkbox: true,
	sort: true,
	file: true,
	contact: true,
	section: false,
	pagebreak: false,
	judge: true,
	scale: true,
	number: true,
	blank: true,
	signature: true
}

export const TYPE_LABEL = {
	radio: '单选',
	checkbox: '多选',
	select: '下拉',
	text: '填空',
	textarea: '多行',
	date: '日期',
	rating: '评分',
	nps: 'NPS',
	slider: '滑块',
	matrix_radio: '矩阵单选',
	matrix_checkbox: '矩阵多选',
	sort: '排序',
	file: '附件',
	contact: '联系方式',
	section: '说明',
	pagebreak: '分页',
	judge: '判断',
	scale: '量表',
	number: '数字',
	blank: '填空',
	signature: '签名'
}

export const CONTACT_LABEL = { name: '姓名', phone: '手机号', email: '邮箱', company: '单位', address: '地址', wechat: '微信号' }

export function answerMatches(answer, values) {
	if (!values || !values.length) return false
	if (typeof answer === 'string') return values.includes(answer)
	if (Array.isArray(answer)) return answer.some((a) => typeof a === 'string' && values.includes(a))
	return false
}

/** 可见题 id（顺序扫描；跳题命中后到目标题之前全部隐藏；显示逻辑依赖来源题可见且答案命中） */
export function visibleIds(questions, answers) {
	const visible = []
	const set = new Set()
	let skipTo = null
	for (const q of questions) {
		if (skipTo !== null) {
			if (skipTo === '__end') continue
			if (q.id === skipTo) skipTo = null
			else continue
		}
		if (q.type === 'pagebreak') {
			visible.push(q.id)
			set.add(q.id)
			continue
		}
		const show = q.logic && q.logic.show
		if (show && show.qid) {
			if (!set.has(show.qid) || !answerMatches(answers[show.qid], show.values || [])) continue
		}
		visible.push(q.id)
		set.add(q.id)
		const jumps = (q.logic && q.logic.jumps) || []
		if (jumps.length && Object.prototype.hasOwnProperty.call(answers, q.id)) {
			const ans = answers[q.id]
			if (typeof ans === 'string' && ans !== '') {
				const hit = jumps.find((j) => j.optionId === ans)
				if (hit) skipTo = hit.to
			}
		}
	}
	return visible
}

/** 可见题按分页符切页（分页符不进页；onePerPage 时说明段落与下一题同页） */
export function paginate(questions, visibleSet, onePerPage) {
	const pages = []
	let cur = []
	for (const q of questions) {
		if (!visibleSet.has(q.id)) continue
		if (q.type === 'pagebreak') {
			if (cur.length) pages.push(cur)
			cur = []
			continue
		}
		if (onePerPage) {
			cur.push(q)
			if (q.type === 'section') continue
			pages.push(cur)
			cur = []
			continue
		}
		cur.push(q)
	}
	if (cur.length) pages.push(cur)
	return pages.length ? pages : [[]]
}

export function hasValue(q, raw) {
	if (raw === null || raw === undefined) return false
	if (typeof raw === 'string') return raw.trim() !== ''
	if (typeof raw === 'number') return !Number.isNaN(raw)
	if (Array.isArray(raw)) return raw.length > 0
	if (typeof raw === 'object') {
		const vals = Object.values(raw)
		if (q.type === 'contact' || q.type === 'blank') return vals.some((v) => typeof v === 'string' && v.trim() !== '')
		return vals.some((v) => (typeof v === 'string' && v !== '') || (Array.isArray(v) && v.length > 0))
	}
	return false
}

const strLen = (s) => Array.from(String(s)).length

/** 本地校验，返回错误文案或 null（规则与 AnswerValidator 一致） */
export function validate(q, raw) {
	if (!hasValue(q, raw)) return q.required ? '此题为必答题' : null
	const p = q.props || {}
	switch (q.type) {
		case 'checkbox': {
			const n = raw.length
			if (p.min > 0 && n < p.min) return `至少选择 ${p.min} 项`
			if (p.max > 0 && n > p.max) return `最多选择 ${p.max} 项`
			return null
		}
		case 'text': {
			const s = String(raw).trim()
			if (p.maxLength > 0 && strLen(s) > p.maxLength) return `最多 ${p.maxLength} 个字`
			switch (p.format) {
				case 'number': {
					if (s === '' || Number.isNaN(Number(s))) return '请输入数字'
					const n = Number(s)
					if (p.min !== null && p.min !== undefined && n < Number(p.min)) return `不能小于 ${p.min}`
					if (p.max !== null && p.max !== undefined && n > Number(p.max)) return `不能大于 ${p.max}`
					return null
				}
				case 'phone':
					return /^1\d{10}$/.test(s) ? null : '手机号格式不正确'
				case 'email':
					return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s) ? null : '邮箱格式不正确'
				case 'idcard':
					return /^\d{17}[\dXx]$/.test(s) ? null : '身份证号格式不正确'
				default:
					return null
			}
		}
		case 'textarea': {
			const s = String(raw).trim()
			if (p.maxLength > 0 && strLen(s) > p.maxLength) return `最多 ${p.maxLength} 个字`
			return null
		}
		case 'matrix_radio':
		case 'matrix_checkbox': {
			const filled = Object.values(raw).filter((v) => (typeof v === 'string' && v) || (Array.isArray(v) && v.length)).length
			if (q.required && filled < ((q.rows && q.rows.length) || 0)) return '每一行都需要选择'
			return null
		}
		case 'number': {
			const s = String(raw).trim()
			if (s === '' || Number.isNaN(Number(s))) return '请输入数字'
			const n = Number(s)
			if (p.min !== null && p.min !== undefined && n < Number(p.min)) return `不能小于 ${p.min}`
			if (p.max !== null && p.max !== undefined && n > Number(p.max)) return `不能大于 ${p.max}`
			return null
		}
		case 'blank': {
			const rows = q.rows || []
			if (q.required && rows.some((r) => !String(raw[r.id] || '').trim())) return '请填写全部空格'
			if (rows.some((r) => strLen(String(raw[r.id] || '').trim()) > 200)) return '每空最多 200 个字'
			return null
		}
		case 'sort':
			return raw.length === ((q.rows && q.rows.length) || 0) ? null : '请对全部项目排序'
		case 'file':
			if (p.maxCount > 0 && raw.length > p.maxCount) return `最多上传 ${p.maxCount} 个文件`
			return null
		case 'contact': {
			const fields = p.fields || ['name', 'phone']
			for (const f of fields) {
				const s = String(raw[f] || '').trim()
				if (s === '') {
					if (q.required) return '请填写完整'
					continue
				}
				if (f === 'phone' && !/^1\d{10}$/.test(s)) return '手机号格式不正确'
				if (f === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s)) return '邮箱格式不正确'
			}
			return null
		}
		default:
			return null
	}
}

/** 题号（跳过说明 / 分页符；按全部题目编号，保证稳定） */
export function numbering(questions) {
	const m = {}
	let n = 0
	for (const q of questions) {
		if (q.type !== 'section' && q.type !== 'pagebreak') {
			n += 1
			m[q.id] = n
		}
	}
	return m
}

/** 把答案值格式化成一行文字（结果页 / 答卷回看） */
export function formatAnswer(q, v) {
	if (v === null || v === undefined || v === '') return '—'
	const label = (id) => {
		const o = (q.options || []).find((x) => x.id === id)
		return o ? o.label : String(id)
	}
	const rowLabel = (id) => {
		const r = (q.rows || []).find((x) => x.id === id)
		return r ? r.label : String(id)
	}
	switch (q.type) {
		case 'radio':
		case 'select':
		case 'judge':
		case 'scale':
			return label(v)
		case 'checkbox':
			return (Array.isArray(v) ? v : [v]).map(label).join('、')
		case 'rating':
			return `${v} 分`
		case 'nps':
			return `${v} 分`
		case 'slider':
			return `${v}${(q.props && q.props.unit) || ''}`
		case 'number':
			return `${v}${(q.props && q.props.unit) || ''}`
		case 'matrix_radio':
			return Object.keys(v).map((rid) => `${rowLabel(rid)}：${label(v[rid])}`).join('；')
		case 'matrix_checkbox':
			return Object.keys(v).map((rid) => `${rowLabel(rid)}：${(v[rid] || []).map(label).join('、')}`).join('；')
		case 'sort':
			return (Array.isArray(v) ? v : []).map((id, i) => `${i + 1}.${rowLabel(id)}`).join(' ')
		case 'blank':
			return Object.keys(v).map((rid) => `${rowLabel(rid)}：${v[rid]}`).join('；')
		case 'contact':
			return Object.keys(v).map((f) => `${CONTACT_LABEL[f] || f}：${v[f]}`).join('；')
		case 'file':
			return `${(Array.isArray(v) ? v : []).length} 个附件`
		case 'signature':
			return '已签名'
		default:
			return typeof v === 'object' ? JSON.stringify(v) : String(v)
	}
}
