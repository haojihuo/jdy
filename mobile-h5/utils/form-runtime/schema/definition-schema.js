/**
 * 表单定义 schema 解析（api/form.js 与 runtime-form 共用，避免 pages 层被 api 反向依赖）
 */

export function parseDefinitionId(payload) {
	const definition = payload?.definition || payload?.data?.definition || {}
	return definition.id ?? definition.definition_id ?? payload?.definition_id ?? ''
}

export function parseDefinitionSchema(payload) {
	const schema = payload?.schema || payload?.definition?.schema || payload?.formSchema || payload
	return {
		definitionId: parseDefinitionId(payload),
		title: schema?.formSchema?.title || schema?.title || schema?.name || payload?.definition?.title || '',
		formSchema: schema?.formSchema || {},
		fieldSchema: schema?.fieldSchema || schema?.fields || schema?.widgetList || [],
		buttonConfig: schema?.formSchema?.buttonConfig || schema?.buttonConfig || payload?.buttonConfig || {}
	}
}
