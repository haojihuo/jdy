/**
 * 由「自动加减」管着的数：填单时只读、不带默认值，保存时也就不会交上去。和电脑端 counter-fields.ts 同一个口径。
 * 后端在表单定义旁边给 counter_fields，没有就原样返回。
 */
import { normalizeSpecialSettingsObject } from '../field/upload-field.js'

const NOTE = '由系统计算'
const DEFAULT_KEYS = ['defaultMode', 'defaultValue', 'defaultFormulaText', 'defaultLinkage']

export function lockCounterFields(fieldSchema, ids) {
	if (!Array.isArray(fieldSchema) || !Array.isArray(ids) || !ids.length) return fieldSchema
	const locked = new Set(ids.map(String))
	return fieldSchema.map((field) => {
		if (!locked.has(String(field?.id))) return field
		const settings = normalizeSpecialSettingsObject(field.specialSettings ?? field.special_settings) || {}
		const specialSettings = Object.fromEntries(Object.entries(settings).filter(([key]) => !DEFAULT_KEYS.includes(key)))
		const description = [String(field.description || '').trim(), NOTE].filter(Boolean).join('；')
		return { ...field, readonly: true, required: false, isRequired: false, description, specialSettings }
	})
}
