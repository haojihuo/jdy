/** 识别结果 → 对照卡上的一行行 → 写进表单。换算规则全部来自电脑端 binding.ts，这里只管摆出来和挑出来 */
import { convertOutputForField, displayValue, filledSubformRows, findField, isEmptyValue, mergeByMode, ownerSubformId } from './generated/pc-binding.js'
import { createNewSubformRow } from '@/utils/form-runtime/runtime-model.js'
import { notWritable } from './fields.js'

const clone = (v) => (v === undefined ? v : JSON.parse(JSON.stringify(v)))
const blank = (v) => v === null || v === undefined

/** 判断类：定级、定性、是否合格。以服务端标的为准，没标按类型兜底（和电脑端 isJudgementParam 一致） */
function judged(spec, result) {
	if (result.judgement && spec.key in result.judgement) return Boolean(result.judgement[spec.key])
	return spec.judgement === true || ['enum', 'multi_enum', 'boolean'].includes(spec.type)
}

/** 一次运行的现场：挂在哪个字段、哪条记录（主表或子表的一行）、整张表单、字段定义（电脑端形状） */
export function makeScene({ field, record, root, fields }) {
	const mine = ownerSubformId(fields, field.id)
	return {
		field,
		record,
		root,
		fields,
		/** 目标字段的值放在哪：同一张明细写本行，主表写主表，别的明细放不了 */
		place(id) {
			const theirs = ownerSubformId(fields, id)
			if (!theirs) return root
			return theirs === mine ? record : null
		}
	}
}

/** 一个结果换成目标字段能存的值；明细表设了「每一行带上本字段」的，给每行补上（比如这张照片） */
function convert(scene, output, raw, { spec, target }) {
	const conv = convertOutputForField(raw, spec, target)
	if (target.type !== 'subform' || !Array.isArray(conv.value)) return conv
	const own = scene.record[scene.field.id]
	const column = output.carrySelfTo && !isEmptyValue(own) ? (target.children || []).find((c) => c.id === output.carrySelfTo && c.type === scene.field.type) : null
	return {
		...conv,
		value: conv.value.map((row) => {
			// 用手机端自己的新行打底，提交、默认值、「本次新增」的标记才都对
			const next = Object.assign(createNewSubformRow(target), row)
			// 每行各拿一份，在一行里删了照片别的行不受影响
			if (column) next[column.id] = clone(own)
			return next
		})
	}
}

/**
 * 有多大把握：ok 校验通过 / clear 清楚 / unknown 请核对 / review 有疑点 / missing 没认出。前三种替人先勾上。
 * 后台给了 checks 就用它的（契约 76 第 5 节），没给按把握度，门槛和电脑端一样。
 */
function levelOf(result, key, conv) {
	const check = result.checks?.[key]
	if (conv.blocked) return { level: 'review', text: conv.blocked }
	if (blank(conv.value)) return { level: 'missing', text: '' }
	if (check?.level) return { level: check.level, text: check.level === 'review' ? check.text || '拿不准，请和原件对一下' : '' }
	const c = Number(result.confidence?.[key] ?? 0)
	if (c >= 0.85) return { level: 'clear', text: '' }
	return c >= 0.6 ? { level: 'unknown', text: '' } : { level: 'review', text: '拿不准，请和原件对一下' }
}

const namesOnly = (v) => {
	const name = (x) => (x && typeof x === 'object' ? x.name || x.label || x : x)
	return Array.isArray(v) ? v.map(name) : name(v)
}

/** 对照卡的每一行 */
export function buildRows(scene, binding, specs, result) {
	const rows = []
	for (const output of binding.outputs) {
		const spec = specs.find((s) => s.key === output.paramKey)
		const target = findField(scene.fields, output.targetFieldId)
		if (!spec || !target) continue
		const raw = result.outputs?.[output.paramKey]
		const conv = convert(scene, output, raw, { spec, target })
		const at = scene.place(target.id)
		const isTable = target.type === 'subform'
		const current = isTable ? filledSubformRows(target, at?.[target.id]) : at?.[target.id]
		const { level, text } = levelOf(result, output.paramKey, conv)
		const locked = at ? notWritable(target) : '在另一张明细里，请手工填写'
		const taken = output.mode === 'fill_empty' && !isEmptyValue(current) && !blank(conv.value)
		const judgement = judged(spec, result)
		rows.push({
			key: output.paramKey,
			label: target.label || target.id,
			raw,
			display: conv.display,
			table: conv.table,
			mode: output.mode,
			currentText: isEmptyValue(current) ? '' : isTable ? `已有 ${current.length} 行` : displayValue(namesOnly(current)),
			level,
			judgement,
			why: locked || (taken ? '已经有内容，不会覆盖' : text) || (level !== 'missing' && judgement ? '这一项要您来定' : ''),
			/** 怎么都不能写：只读、已有内容、没认出来 */
			fixed: Boolean(locked) || taken || level === 'missing',
			usable: !blank(conv.value) && !conv.blocked && !locked && !taken,
			type: spec.type,
			options: spec.enum || [],
			evidence: result.evidence?.[output.paramKey] || '',
			byRule: result.origins?.[output.paramKey]?.kind === 'rule'
		})
	}
	return rows
}

/** 先替人勾上的。判断类永远不先勾 */
export const tickedByDefault = (row) => row.usable && !row.judgement && ['ok', 'clear', 'unknown'].includes(row.level)

/**
 * 设了「直接写入」的怎么分：write 直接写，ask 弹对照卡给人看。
 * 有判断类的一项都不直接写（和电脑端一致）；只读、已有内容的跳过不提。
 */
export function splitDirect(rows, result) {
	if (result.must_confirm === true || rows.some((r) => r.judgement)) return { write: [], ask: rows }
	return {
		write: rows.filter(tickedByDefault).map((r) => r.key),
		ask: rows.filter((r) => !tickedByDefault(r) && (r.level === 'missing' || !r.fixed))
	}
}

/** 只提示不改值的那种：每条结论 */
export function buildChecks(specs, result) {
	return specs
		.filter((s) => !isEmptyValue(result.outputs?.[s.key]))
		.map((s) => {
			const raw = result.outputs[s.key]
			const pass = s.type === 'boolean' ? raw === true || raw === 'true' : null
			const text = pass === null ? (typeof raw === 'string' ? raw : displayValue(raw)) : pass ? '是' : '否'
			return { key: s.key, label: s.label, text, pass, evidence: result.evidence?.[s.key] || '' }
		})
}

/**
 * 把挑中的写进表单，就是给表单数据赋值，和人手填走同一条路（公式、联动、显隐照常）。
 * @param keys  要写的出参
 * @param edits 人改过的原始值，按改后的重新换算；明细表是留下的那几行
 */
export function applyRows(scene, binding, specs, result, { keys, edits = {} }) {
	const out = { applied: [], edited: [], rejected: [], filled: [], tables: [] }
	for (const output of binding.outputs) {
		const key = output.paramKey
		const spec = specs.find((s) => s.key === key)
		const target = findField(scene.fields, output.targetFieldId)
		if (!keys.includes(key) || !spec || !target) continue
		const label = target.label || target.id
		const changed = key in edits
		const conv = convert(scene, output, changed ? edits[key] : result.outputs?.[key], { spec, target })
		const at = scene.place(target.id)
		const problem = at ? notWritable(target) || conv.blocked : '在另一张明细里'
		if (problem) {
			out.rejected.push(`${label}（${problem}）`)
			continue
		}
		if (blank(conv.value)) continue
		// 以此刻表单里的为准：等结果的时候人可能已经自己填了
		const current = target.type === 'subform' ? filledSubformRows(target, at[target.id]) : at[target.id]
		const merged = mergeByMode(current, conv.value, output.mode)
		if (merged.skipped) {
			out.rejected.push(`${label}（已经有内容）`)
			continue
		}
		at[target.id] = merged.value
		out.applied.push(key)
		if (changed) out.edited.push(key)
		if (conv.table) out.tables.push(`「${label}」${output.mode === 'overwrite' ? '换成' : '加了'} ${conv.value.length} 行`)
		else out.filled.push({ record: at, fieldId: target.id })
	}
	return out
}
