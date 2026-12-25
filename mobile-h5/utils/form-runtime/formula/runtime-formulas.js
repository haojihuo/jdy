/** 表单公式：用电脑端同一份引擎（generated/pc-form-engine.js），这里只做字段树转换和模式取舍 */
import {
	applyDefaultFormulasToRuntimeModel,
	applyDefaultFormulasToSubformRows,
	computeFormulaUpdatesForFlatModel,
	listDefaultFormulaInputIssues
} from '../generated/pc-form-engine.js'
import { runtimeTreeToSchemaFields } from '../schema/runtime-field-schema-adapter.js'
import { isNewSubformRow } from '../schema/subform-row-identity.js'
import { walkRootAndTabsFields } from '../schema/runtime-field-walk.js'

/** 新增时实时公式（formulaText）该更新的值，只含有变化的字段；编辑走 edit-formulas.js */
export function computeFormulaUpdates(tree, model) {
	const fields = []
	walkRootAndTabsFields(tree, (field) => {
		fields.push({
			key: field.id,
			label: String(field.label || field.title || '').trim(),
			type: field.type,
			specialSettings: field.specialSettings
		})
	})
	if (!fields.some((field) => String(field.specialSettings?.formulaText ?? '').trim())) return {}
	return computeFormulaUpdatesForFlatModel(model, fields)
}

/** 默认值公式（defaultFormulaText）：默认只补空值，recalculate 时按依赖字段重算 */
export function applyDefaultFormulasToRuntimeTree(tree, model, options = {}) {
	applyDefaultFormulasToRuntimeModel(runtimeTreeToSchemaFields(tree), model, options)
}

/** 日期或月数不对、推算不出来的字段，每条一句话 */
export function listFormulaInputIssues(tree, model) {
	return listDefaultFormulaInputIssues(runtimeTreeToSchemaFields(tree), model)
}

/** 编辑已有数据时只算本次新增的子表行 */
export function applyDefaultFormulasToNewSubformRows(tree, model, options = {}) {
	applyDefaultFormulasToSubformRows(runtimeTreeToSchemaFields(tree), model, { ...options, includeRow: isNewSubformRow })
}
