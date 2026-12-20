/**
 * 编辑已有数据（含草稿续填、退回重交、审批中修改）时的公式重算。
 *
 * 打开单据不改任何东西时，公式字段保持库里的值：旧值可能和现在的公式对不上（导入的、后来改过公式的），不能悄悄改掉。
 * 本人改了某个值，直接或间接用到它的公式才重算；改回原样，公式也回到库里的值。
 * 计算用电脑端同一份公式程序；本次新增的子表行由 applyDefaultFormulasToNewSubformRows 计算。
 */
import { toRaw } from 'vue'
import {
	applyDefaultFormulasToSubformRows,
	computeFormulaUpdatesForFlatModel,
	formulaSyntaxError,
	orderFieldDependencies,
	readDefaultFormulaText,
	readDefaultMode,
	resolveDefaultFormulaValue,
	scanFormulaReferences
} from '../generated/pc-form-engine.js'
import { getPreviewRelationRuleVisible, isFieldVisible, shouldSkipRootPayloadField } from '../field-visibility.js'
import { runtimeTreeToSchemaFields } from '../schema/runtime-field-schema-adapter.js'
import { flattenRuntimeFields } from '../schema/runtime-field-tree.js'
import { isNewSubformRow } from '../schema/subform-row-identity.js'

const MAX_PASSES = 8
const hasOwn = (target, key) => Object.prototype.hasOwnProperty.call(target, key)
const labelOf = (field) => String(field.label || field.title || '').trim()
const rowsOf = (model, subformId) => (Array.isArray(model[subformId]) ? model[subformId] : [])

function isEmptyValue(value) {
	if (value === undefined || value === null) return true
	if (Array.isArray(value)) return value.length === 0
	return typeof value === 'string' && value.trim() === ''
}

/** 比较用：5、'5'、'5.00' 算同一个数，各种空值算同一个空；超过 15 位的数按原文比 */
function comparable(field, value) {
	if (isEmptyValue(value)) return ''
	if (field.type === 'number') {
		const text = String(value).trim()
		const num = Number(text)
		if (text.length <= 15 && Number.isFinite(num)) return String(num)
		return text
	}
	return typeof value === 'object' ? JSON.stringify(value) : String(value)
}

/** 主表字段（含标签页里的）和子表各自展开，ancestors 为外层标签页 */
function collectFields(tree) {
	const roots = []
	const subforms = []
	const walk = (nodes, ancestors) => {
		for (const field of nodes || []) {
			if (field.type === 'tabs') {
				for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) walk(pane, [...ancestors, field])
			} else if (field.type === 'subform') {
				subforms.push({ field, ancestors, columns: field.subformColumnFields || [] })
			} else if (field.type !== 'divider' && field.type !== 'query') {
				roots.push({ field, ancestors })
			}
		}
	}
	walk(tree, [])
	return { roots, subforms }
}

/** kind：default 为默认值公式（设计器「公式编辑」），live 为只存了 formulaText、又配了别的默认值的旧配置 */
function readFormula(field, inSubform) {
	const settings = field.specialSettings
	if (readDefaultMode(settings) === 'formula') return { kind: 'default', text: readDefaultFormulaText(settings) }
	const text = String(settings?.formulaText ?? '').trim()
	return text && !inSubform ? { kind: 'live', text } : null
}

function columnRefNames(subform, column) {
	const label = labelOf(column)
	const prefix = labelOf(subform)
	return label ? [column.id, label, `${prefix}-${label}`, `${prefix}.${label}`] : [column.id]
}

/** 公式里一个引用指向谁，优先级和公式程序一致：同一行的列 → 主表字段 → 子表整列 */
function resolveReference(ref, target, { roots, subforms }) {
	if (target.subform) {
		const columns = target.subform.columns.filter((column) =>
			column.id !== target.field.id && columnRefNames(target.subform.field, column).includes(ref))
		if (columns.length) return { row: columns }
	}
	const matched = roots.filter(({ field }) => field.id !== target.field.id && (field.id === ref || labelOf(field) === ref))
	if (matched.length) return { root: matched.map(({ field }) => field) }
	if (target.subform) return {}
	for (const subform of subforms) {
		const column = subform.columns.find((item) => columnRefNames(subform.field, item).includes(ref))
		if (column) return { column, subform }
	}
	return {}
}

function readDependencies(text, target, fields) {
	const deps = { root: new Map(), row: new Map(), columns: new Map() }
	for (const { label } of scanFormulaReferences(text)) {
		const found = resolveReference(label, target, fields)
		for (const field of found.root || []) deps.root.set(field.id, field)
		for (const column of found.row || []) deps.row.set(column.id, column)
		if (found.column) {
			const subformId = found.subform.field.id
			if (!deps.columns.has(subformId)) deps.columns.set(subformId, new Map())
			deps.columns.get(subformId).set(found.column.id, found.column)
		}
	}
	return deps
}

/** 只留一个字段的公式，其余字段当普通值：算这一个时用别的字段现在的值，不顺带改别人 */
function schemaWithSingleFormula(schema, targetId) {
	return schema.map((field) => ({
		...field,
		specialSettings: field.id === targetId ? field.specialSettings : {},
		children: schemaWithSingleFormula(field.children, targetId)
	}))
}

/** 公式要按依赖先后算；循环引用的不算（和电脑端一样暂停） */
function buildFormulaPlan(tree, payloadMode) {
	const fields = collectFields(tree)
	const schema = runtimeTreeToSchemaFields(tree)
	const targets = [
		...fields.subforms.flatMap((subform) => subform.columns.map((field) => ({ field, subform, ancestors: subform.ancestors }))),
		...fields.roots.map(({ field, ancestors }) => ({ field, subform: null, ancestors }))
	]
	const byId = new Map()
	const graph = new Map()
	for (const target of targets) {
		const formula = readFormula(target.field, Boolean(target.subform))
		if (!formula) continue
		const deps = readDependencies(formula.text, target, fields)
		graph.set(target.field.id, [...deps.root.keys(), ...deps.row.keys(), ...[...deps.columns.values()].flatMap((columns) => [...columns.keys()])])
		byId.set(target.field.id, { ...target, ...formula, deps })
	}
	const { ordered } = orderFieldDependencies(graph)
	const formulas = ordered.flatMap((id) => {
		const formula = byId.get(id)
		if (!formula) return []
		const { field, subform, ancestors } = formula
		const shown = [field, ...ancestors, ...(subform ? [subform.field] : [])].every(isFieldVisible)
		// formulaFrozen：公式用到了对本人隐藏的字段，算不准
		if (field.formulaFrozen || !graph.get(id).length) return []
		if (formula.kind === 'default' && formulaSyntaxError(formula.text)) return []
		if (subform && ![subform.field, ...ancestors].every(isFieldVisible)) return []
		// 设计器设为只读的默认值公式：编辑时也重算并提交（服务端按公式生效的只读字段放行，G1 2026-12-19）
		if (!subform && shown && payloadMode === 'edit'
			&& shouldSkipRootPayloadField(field, { mode: 'edit', containerReadonly: ancestors.some((item) => item.readonly === true) })) return []
		return [{ ...formula, schema: schemaWithSingleFormula(schema, id) }]
	})
	return { ...fields, schema, formulas, lookup: flattenRuntimeFields(tree) }
}

/**
 * 用法：数据放进表单后先 remember()，清掉隐藏字段后 start()，之后每次有改动就 run()。
 * payloadMode：edit 本人编辑 / approval 审批人按授权修改（没授权的公式照样算给他看，提交时不带上）。
 */
export function createEditFormulas(tree, formData, { payloadMode = 'edit' } = {}) {
	const plan = buildFormulaPlan(tree, payloadMode)
	const loaded = {}
	const loadedCells = new WeakMap()
	const rootStates = new Map()
	const rowStates = new WeakMap()

	const raw = () => toRaw(formData)
	const ruleVisible = (field, row) => getPreviewRelationRuleVisible(field, plan.lookup, raw(), row)

	function isHidden({ field, subform, ancestors }, row) {
		// 设计器设为不可见的子表列仍随整行保存，照常写
		return (!subform && !isFieldVisible(field))
			|| ancestors.some((item) => !isFieldVisible(item) || !ruleVisible(item, null))
			|| Boolean(subform && !ruleVisible(subform.field, null))
			|| !ruleVisible(field, row)
	}

	/** 隐藏的公式值已从表单里清掉，但别的公式还要用到它，从 state 里取 */
	function rowWithHiddenValues(subform, row) {
		const states = rowStates.get(toRaw(row))
		if (!states) return toRaw(row)
		const extra = {}
		for (const formula of plan.formulas) {
			if (formula.subform !== subform) continue
			const state = states.get(formula.field.id)
			if (state && !hasOwn(toRaw(row), formula.field.id)) extra[formula.field.id] = state.value
		}
		return Object.keys(extra).length ? { ...toRaw(row), ...extra } : toRaw(row)
	}

	/** 计算用的数据：表单现在的值，加上不在表单里的值（设计器设为不可见的字段、隐藏的公式） */
	function currentModel() {
		const model = { ...raw() }
		const addMissing = ({ field, ancestors }) => {
			const invisible = [field, ...ancestors].some((item) => !isFieldVisible(item))
			if (invisible && !hasOwn(model, field.id) && hasOwn(loaded, field.id)) model[field.id] = loaded[field.id]
		}
		plan.roots.forEach(addMissing)
		plan.subforms.forEach(addMissing)
		rootStates.forEach((state, id) => {
			if (!hasOwn(raw(), id)) model[id] = state.value
		})
		for (const subform of plan.subforms) {
			const id = subform.field.id
			if (Array.isArray(model[id])) model[id] = toRaw(model[id]).map((row) => rowWithHiddenValues(subform, row || {}))
		}
		return model
	}

	/** 依赖字段现在的值。子表里全空的行不算，加一行空行不影响合计 */
	function signature({ deps }, model, row) {
		const parts = []
		deps.root.forEach((field) => parts.push(comparable(field, model[field.id])))
		deps.row.forEach((field) => parts.push(comparable(field, row[field.id])))
		deps.columns.forEach((columns, subformId) => {
			const rows = rowsOf(model, subformId)
				.map((item) => [...columns.values()].map((column) => comparable(column, item?.[column.id])))
			parts.push(rows.filter((cells) => cells.some((cell) => cell !== '')))
		})
		return JSON.stringify(parts)
	}

	function computeRoot({ field, kind, text, schema }, model) {
		if (kind === 'live') {
			const updates = computeFormulaUpdatesForFlatModel(model, plan.roots.map(({ field: item }) => ({
				key: item.id,
				label: labelOf(item),
				type: item.type,
				specialSettings: item.id === field.id ? { formulaText: text } : undefined
			})))
			return hasOwn(updates, field.id) ? updates[field.id] : model[field.id]
		}
		const value = resolveDefaultFormulaValue({
			formulaText: text,
			targetFieldType: field.type,
			model,
			dialogFields: [],
			schemaFields: schema,
			excludeFieldId: field.id
		})
		return value === undefined ? model[field.id] : value
	}

	function computeRows({ field, subform, schema }, model, rows) {
		const copies = rows.map((row) => ({ ...row }))
		applyDefaultFormulasToSubformRows(schema, { ...model, [subform.field.id]: copies }, { recalculate: true })
		return copies.map((row) => row[field.id])
	}

	/** record：公式所在的那份数据（主表或某一行）。返回这次要算出新值的单元格，不用算的返回 null */
	function checkCell(formula, state, record, hidden, sig) {
		const missing = !hidden && !hasOwn(toRaw(record), formula.field.id)
		if (sig === state.sig && !missing) {
			if (!hidden) state.value = toRaw(record)[formula.field.id]
			return null
		}
		state.sig = sig
		const backToSaved = sig === state.savedSig && (!missing || !isEmptyValue(state.saved))
		return { state, record, hidden, backToSaved }
	}

	function writeCell({ field }, { state, record, hidden }, value) {
		const changed = comparable(field, state.value) !== comparable(field, value)
		state.value = value
		if (hidden) return changed
		const current = toRaw(record)
		if (hasOwn(current, field.id) && comparable(field, current[field.id]) === comparable(field, value)) return changed
		record[field.id] = value
		return true
	}

	const savedRows = (model, subform) => rowsOf(model, subform.field.id)
		.map((row, index) => ({ row, record: rowsOf(formData, subform.field.id)[index] }))
		.filter(({ record }) => record && !isNewSubformRow(record))

	function startRow(formula, row, record, model) {
		const key = toRaw(record)
		if (!rowStates.has(key)) rowStates.set(key, new Map())
		const id = formula.field.id
		const saved = hasOwn(key, id) ? key[id] : loadedCells.get(key)?.[id]
		const sig = signature(formula, model, row)
		rowStates.get(key).set(id, { saved, value: saved, savedSig: sig, sig })
	}

	function runFormula(formula, model) {
		const { subform } = formula
		if (!subform) {
			const cell = checkCell(formula, rootStates.get(formula.field.id), formData, isHidden(formula, null), signature(formula, model, null))
			if (!cell) return false
			return writeCell(formula, cell, cell.backToSaved ? cell.state.saved : computeRoot(formula, model))
		}
		const cells = []
		for (const { row, record } of savedRows(model, subform)) {
			const states = rowStates.get(toRaw(record))
			if (!states?.has(formula.field.id)) {
				startRow(formula, row, record, model)
				continue
			}
			const cell = checkCell(formula, states.get(formula.field.id), record, isHidden(formula, toRaw(record)), signature(formula, model, row))
			if (cell) cells.push({ ...cell, row })
		}
		const recompute = cells.filter((cell) => !cell.backToSaved)
		const values = recompute.length ? computeRows(formula, model, recompute.map((cell) => cell.row)) : []
		let changed = false
		for (const cell of cells) {
			const value = cell.backToSaved ? cell.state.saved : values[recompute.indexOf(cell)]
			if (writeCell(formula, cell, value)) changed = true
		}
		return changed
	}

	return {
		/** 清掉隐藏字段之前调用，记下库里的值 */
		remember() {
			Object.assign(loaded, raw())
			for (const subform of plan.subforms) {
				for (const row of rowsOf(raw(), subform.field.id)) {
					if (row && typeof row === 'object') loadedCells.set(toRaw(row), { ...toRaw(row) })
				}
			}
		},
		/** 以现在的数据为准：之后依赖和这时不一样的公式才重算 */
		start() {
			for (const formula of plan.formulas) {
				if (formula.subform) continue
				const id = formula.field.id
				const saved = hasOwn(raw(), id) ? raw()[id] : loaded[id]
				rootStates.set(id, { saved, value: saved, savedSig: '', sig: '' })
			}
			for (const formula of plan.formulas) {
				const model = currentModel()
				if (formula.subform) {
					for (const { row, record } of savedRows(model, formula.subform)) startRow(formula, row, record, model)
					continue
				}
				const state = rootStates.get(formula.field.id)
				state.sig = signature(formula, model, null)
				state.savedSig = state.sig
				// 隐藏着又没有存值的公式先算好，别的公式会用到；不写进表单
				if (isHidden(formula, null) && isEmptyValue(state.value)) state.value = computeRoot(formula, model)
			}
		},
		/** 有改动后调用，返回有没有写入新值 */
		run() {
			let written = false
			for (let pass = 0; pass < MAX_PASSES; pass += 1) {
				let changed = false
				for (const formula of plan.formulas) {
					if (runFormula(formula, currentModel())) changed = true
				}
				if (!changed) break
				written = true
			}
			return written
		}
	}
}
