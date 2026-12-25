import { hasFormulaText } from '@/utils/form-runtime/field-visibility.js'
import { readAiBindings } from './generated/pc-binding.js'

const pcCache = new WeakMap()

/** 手机端的字段树 → 电脑端规则认的样子（子表的列、标签页里的字段都在 children 里） */
export function toPcFields(tree) {
	if (!Array.isArray(tree)) return []
	let out = pcCache.get(tree)
	if (!out) {
		out = tree.map((f) => {
			if (f.type === 'subform') return { ...f, children: toPcFields(f.subformColumnFields) }
			if (f.type === 'tabs') return { ...f, children: Object.values(f.tabsPaneFieldsByTabId || {}).flatMap((pane) => toPcFields(pane)) }
			return f
		})
		pcCache.set(tree, out)
	}
	return out
}

const NONE = []
const bindingCache = new WeakMap()

/** 字段上挂了哪些。结果记住：没写 id 的老配置每次读会给一个新的随机 id */
export function bindingsOf(field) {
	const raw = field?.specialSettings?.aiBindings
	if (!Array.isArray(raw) || !raw.length) return NONE
	let out = bindingCache.get(raw)
	if (!out) {
		out = readAiBindings(field)
		bindingCache.set(raw, out)
	}
	return out
}

/** 填了也存不下来的字段：只读的不随表单提交，公式的会被重新算掉 */
export function notWritable(field) {
	if (hasFormulaText(field)) return '由公式算出，不能填'
	return field?.readonly === true ? '只读字段，不能填' : ''
}
