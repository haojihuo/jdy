import request from '@/utils/core/request.js'
import { useUserStore } from '@/store/user.js'
import { getH5DeployPath } from '@/utils/core/h5-url.js'
import {
	buildQueryPath,
	buildUniappH5Url,
	buildUniappPageUrl,
	normalizeQueryValue,
	isFieldCodeLaunchParams,
	pickFieldCodeRouteParams,
	pickEntryFormRouteParams
} from '@/utils/core/entry-url.js'
import {
	parseDefinitionSchema,
	parseDefinitionId as parseRuntimeDefinitionId
} from '@/utils/form-runtime/schema/definition-schema.js'

/** 对外表单入口（Cube / 分享 / 消息） */
export const SINGLE_FORM_PATH = '/pages/single/form/page'

/** 对外列表入口（二期） */
export const SINGLE_FORM_LIST_PATH = '/pages/single/form/list'

/** @deprecated 请使用 SINGLE_FORM_PATH */
export const RUNTIME_FORM_PATH = SINGLE_FORM_PATH

const RUNTIME_IMPL_PATHS = {
	form: '/pages/runtime/form/index',
	dashboard: '/pages/runtime/dashboard/index',
	aggregate: '/pages/runtime/aggregate/index'
}

function buildQueryString(params = {}) {
	const path = '/'
	const full = buildQueryPath(path, params)
	const qIndex = full.indexOf('?')
	return qIndex >= 0 ? full.slice(qIndex + 1) : ''
}

function pickRuntimeImplParams(options = {}) {
	const params = isFieldCodeLaunchParams(options)
		? pickFieldCodeRouteParams(options)
		: pickEntryFormRouteParams(options)
	delete params.fixture
	return params
}

/** single 薄入口 redirect 到 runtime 实现页 */
export function buildRuntimeImplRedirectUrl(kind = 'form', options = {}) {
	const base = RUNTIME_IMPL_PATHS[kind]
	if (!base) return ''
	return buildUniappPageUrl(base, pickRuntimeImplParams(options))
}

/** 拼装 App 内跳转用的表单 URL（uni 路由，query 不预 encode） */
export function buildRuntimeFormUrl(params = {}) {
	const picked = pickEntryFormRouteParams(params)
	if (!picked.systemId || !picked.columnId) return ''
	if (!picked.mode) picked.mode = 'create'
	return buildUniappPageUrl(SINGLE_FORM_PATH, picked)
}

/** 拼装对外 hash 路径（分享 / 二维码，query 仅 encode 一次） */
export function buildRuntimeFormSharePath(params = {}) {
	const picked = pickEntryFormRouteParams({
		...params,
		source: params.source || 'share'
	})
	if (!picked.systemId || !picked.columnId) return ''
	if (!picked.mode) picked.mode = 'create'
	return buildQueryPath(SINGLE_FORM_PATH, picked)
}

/** 拼装 H5 完整分享 URL（对外地址为 single/form/page） */
export function buildRuntimeFormShareUrl(params = {}, companyId = '') {
	const path = buildRuntimeFormSharePath(params)
	if (!path) return ''

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		let cid = companyId ? String(companyId) : ''
		if (!cid) {
			cid = new URLSearchParams(window.location.search || '').get('cid') || ''
		}
		return buildUniappH5Url({
			origin: window.location.origin,
			deployPath: getH5DeployPath(),
			cid,
			hashPath: path
		})
	}
	// #endif

	return path
}

export {
	UNIAPP_ENTRY_PURPOSE,
	buildQueryPath,
	buildUniappH5Url,
	buildUniappPageUrl,
	buildUniappEntryHashPath,
	buildUniappQrUrl,
	normalizeQueryValue
} from '@/utils/core/entry-url.js'

function formsHeaders(systemId = '') {
	const headers = {
		'content-type': 'application/json'
	}
	if (systemId !== '' && systemId !== undefined && systemId !== null) {
		headers['X-System-Id'] = String(systemId)
	}
	return headers
}

/**
 * GET /api/v1/forms/designer/definitions
 * @param {string} systemId
 * @param {string} columnId
 * @param {string} [definitionId] 审批详情优先用实例上的 form_definition_id
 */
export function fetchFormDefinition(systemId, columnId, definitionId = '') {
	const sid = systemId ? String(systemId) : ''
	const cid = columnId ? String(columnId) : ''
	const defId = definitionId ? String(definitionId) : ''
	let url = '/api/v1/forms/designer/definitions?'
	if (defId) {
		url += `definition_id=${encodeURIComponent(defId)}`
	} else {
		url += `system_id=${encodeURIComponent(sid)}&column_id=${encodeURIComponent(cid)}`
	}
	return request({
		url,
		method: 'GET',
		header: formsHeaders(sid)
	})
}

/**
 * GET /api/v1/system-apps/{systemId}/columns/{columnId}/publish/effective-access
 */
export function fetchColumnEffectiveAccess(systemId, columnId) {
	return request({
		url: `/api/v1/system-apps/${systemId}/columns/${columnId}/publish/effective-access`,
		method: 'GET',
		header: formsHeaders(systemId)
	})
}

/**
 * GET /api/v1/forms/designer/data-sources/display-fields
 * 选择数据/查询：源表字段元数据
 */
export function fetchFormDesignerDisplayFields({
	systemId,
	columnId,
	definitionId
}) {
	const params = {}
	if (systemId && columnId) {
		params.system_id = systemId
		params.column_id = columnId
	} else if (definitionId) {
		params.definition_id = definitionId
		if (systemId) params.system_id = systemId
	} else {
		return Promise.reject(new Error('缺少 definition_id 或 (system_id + column_id)'))
	}
	const query = buildQueryString(params)
	return request({
		url: `/api/v1/forms/designer/data-sources/display-fields?${query}`,
		method: 'GET',
		header: formsHeaders(systemId)
	})
}

/**
 * GET /api/v1/forms/instances（列表，二期）
 */
export function fetchFormInstanceList({
	systemId,
	columnId,
	definitionId,
	page = 1,
	per_page = 15
}) {
	const query = buildQueryString({
		system_id: systemId,
		column_id: columnId,
		definition_id: definitionId,
		page,
		per_page
	})
	return request({
		url: `/api/v1/forms/instances?${query}`,
		method: 'GET',
		header: formsHeaders(systemId)
	})
}

/**
 * POST /api/v1/forms/instances/query
 * 按表单字段过滤、搜索、排序、分页（选择数据 / 查询控件用），结果已带子表行。conditions 来自 buildSelectDataServerQuery
 */
export function queryFormInstances({
	systemId,
	columnId,
	definitionId,
	page = 1,
	per_page = 20,
	keyword = '',
	conditions = {}
}) {
	return request({
		url: '/api/v1/forms/instances/query',
		method: 'POST',
		data: {
			system_id: systemId,
			column_id: columnId,
			definition_id: definitionId,
			page,
			per_page,
			keyword,
			...conditions
		},
		header: formsHeaders(systemId)
	})
}

/**
 * GET /api/v1/forms/instances/detail（查看/编辑拉数，二期）
 */
export function fetchFormInstanceDetail({
	systemId,
	columnId,
	definitionId,
	mongoInstanceId
}) {
	const query = buildQueryString({
		system_id: systemId,
		column_id: columnId,
		definition_id: definitionId,
		mongo_instance_id: mongoInstanceId
	})
	return request({
		url: `/api/v1/forms/instances/detail?${query}`,
		method: 'GET',
		header: formsHeaders(systemId)
	})
}

/** 最近一次还没成功的新增：内容没变就沿用同一个防重复键，超时后再点一次不会多建一条（和电脑端一致） */
let pendingCreate = null
const CREATE_KEY_TTL_MS = 10 * 60 * 1000

function createKeyFor(data) {
	const owner = useUserStore().sessionOwner || ''
	const text = `${owner}|${JSON.stringify(data)}`
	const now = Date.now()
	if (pendingCreate && pendingCreate.text === text && now - pendingCreate.at < CREATE_KEY_TTL_MS) return pendingCreate.key
	const rand = () => Math.random().toString(36).slice(2, 12)
	pendingCreate = { text, key: `m-${now.toString(36)}-${rand()}${rand()}`, at: now }
	return pendingCreate.key
}

/**
 * POST /api/v1/forms/instances（新增）
 */
export function createFormInstance({
	systemId,
	columnId,
	definitionId,
	root_values = {},
	subform_values = {},
	submit_mode = 'submit'
}) {
	const data = {
		system_id: Number(systemId) || systemId,
		column_id: Number(columnId) || columnId,
		definition_id: Number(definitionId) || definitionId,
		submit_mode,
		root_values,
		subform_values
	}
	return request({
		url: '/api/v1/forms/instances',
		method: 'POST',
		header: { ...formsHeaders(systemId), 'Idempotency-Key': createKeyFor(data) },
		data
	}).then((res) => {
		pendingCreate = null
		return res
	})
}

/**
 * PATCH /api/v1/forms/instances（编辑保存，二期）
 */
export function patchFormInstance({
	systemId,
	columnId,
	definitionId,
	mongoInstanceId,
	root_values = {},
	subform_values = {},
	submit_mode,
	expected_updated_at,
	base_values,
	base_subform_values
}) {
	const data = {
		system_id: Number(systemId) || systemId,
		column_id: Number(columnId) || columnId,
		definition_id: Number(definitionId) || definitionId,
		mongo_instance_id: mongoInstanceId,
		root_values,
		subform_values
	}
	if (submit_mode !== undefined && submit_mode !== null && submit_mode !== '') {
		data.submit_mode = submit_mode
	}
	// 打开时读到的修改时间：打开以后别人改过，服务端回 409，不会盖掉别人的
	if (expected_updated_at) data.expected_updated_at = expected_updated_at
	// 改过的字段在打开时的值：别人先改过同一个字段，服务端回 409
	if (base_values) data.base_values = base_values
	if (base_subform_values) data.base_subform_values = base_subform_values
	return request({
		url: '/api/v1/forms/instances',
		method: 'PATCH',
		header: formsHeaders(systemId),
		data
	})
}

/**
 * DELETE /api/v1/forms/instances（删除，二期）
 */
export function deleteFormInstance({
	systemId,
	columnId,
	definitionId,
	mongoInstanceId
}) {
	const query = buildQueryString({
		system_id: systemId,
		column_id: columnId,
		definition_id: definitionId,
		mongo_instance_id: mongoInstanceId
	})
	return request({
		url: `/api/v1/forms/instances?${query}`,
		method: 'DELETE',
		header: formsHeaders(systemId)
	})
}

/** @deprecated 请使用 fetchFormInstanceDetail */
export function fetchFormInstance(recordId) {
	return request({
		url: `/api/v1/forms/instances?id=${encodeURIComponent(recordId)}`,
		method: 'GET',
		header: {
			'content-type': 'application/json'
		}
	})
}

/** @deprecated 请使用 patchFormInstance */
export function updateFormInstance(payload) {
	const { recordId, systemId, columnId, values, action = 'submit' } = payload
	return request({
		url: `/api/v1/forms/instances?id=${encodeURIComponent(recordId)}`,
		method: 'PATCH',
		header: formsHeaders(systemId),
		data: {
			system_id: Number(systemId) || systemId,
			column_id: Number(columnId) || columnId,
			values,
			action
		}
	})
}

export function parseDefinitionId(payload) {
	return parseRuntimeDefinitionId(payload)
}

export function parseCanCreate(payload) {
	const data = payload?.data || payload?.access || payload?.permissions || payload || {}
	if (data.can_create === false || data.canCreate === false) return false
	return data.can_create === true || data.canCreate === true
}

const SKIP_VALUE_FIELD_TYPES = ['divider', 'text', 'uploadfile', 'quilleditor', 'selectData']

function normalizeFieldType(type) {
	const value = String(type || '').toLowerCase()
	const map = {
		input_text: 'input',
		text: 'input',
		input: 'input',
		string: 'input',
		textarea: 'textarea',
		multiline: 'textarea',
		number: 'number',
		integer: 'number',
		decimal: 'number',
		radio: 'radio',
		checkbox: 'checkbox',
		select: 'select',
		dropdown: 'select',
		date: 'date',
		datetime: 'date',
		date_time: 'date',
		switch: 'switch',
		boolean: 'switch',
		sub: 'sub-form',
		subform: 'sub-form',
		'sub-form': 'sub-form',
		divider: 'divider',
		upload: 'uploadfile',
		file: 'uploadfile',
		uploadfile: 'uploadfile',
		quill: 'quilleditor',
		richtext: 'quilleditor',
		quilleditor: 'quilleditor',
		selectdata: 'selectData',
		statictext: 'text'
	}
	return map[value] || 'input'
}

function normalizeOptionItems(field) {
	const raw = field.options?.optionItems
		|| field.optionItems
		|| field.options?.options
		|| field.enumOptions
		|| field.options?.enum
		|| []
	if (!Array.isArray(raw)) return []
	return raw.map((item, index) => {
		if (typeof item === 'string') {
			return { label: item, value: item }
		}
		const label = item.label ?? item.name ?? item.text ?? String(item.value ?? index)
		const value = item.value ?? item.label ?? index
		return { label: String(label), value }
	})
}

function mapFieldSchemaItem(field, childMap) {
	const id = field.code || String(field.id || '')
	if (!id) return null

	const widgetType = normalizeFieldType(field.type)
	const label = field.label || field.name || ''
	const isneed = !!(field.required ?? field.isRequired ?? field.options?.required)

	if (widgetType === 'sub-form') {
		const parentKey = field.id ?? field.code
		const children = (childMap.get(parentKey) || [])
			.sort((a, b) => (a.order ?? 0) - (b.order ?? 0))
			.map((child) => mapFieldSchemaItem(child, childMap))
			.filter(Boolean)
			.filter((child) => child.type !== 'sub-form')

		return {
			id,
			type: 'sub-form',
			options: { label },
			widgetList: children
		}
	}

	if (widgetType === 'divider') {
		return {
			id,
			type: 'divider',
			options: { label, contentPosition: 'left' }
		}
	}

	if (widgetType === 'text') {
		return {
			id,
			type: 'text',
			options: {
				textContent: field.options?.textContent || label,
				textAlign: 'left',
				fontSize: '28rpx'
			}
		}
	}

	const widget = {
		id,
		type: widgetType,
		options: {
			label,
			isneed
		}
	}

	if (['radio', 'checkbox', 'select'].includes(widgetType)) {
		widget.options.optionItems = normalizeOptionItems(field)
	}
	if (widgetType === 'textarea') {
		widget.options.rows = field.specialSettings?.rows || field.options?.rows || 3
	}
	if (widgetType === 'date') {
		widget.options.format = field.specialSettings?.format || field.options?.format || 'YYYY-MM-DD'
	}
	if (widgetType === 'number') {
		widget.options.specialSettings = field.specialSettings || {}
	}
	if (field.specialSettings) {
		widget.options.specialSettings = field.specialSettings
	}
	if (field.description) {
		widget.options.description = field.description
	}
	if (field.readonly === true) {
		widget.options.readonly = true
	}
	if (field.visible === false) {
		widget.options.visible = false
	}
	const placeholder = field.specialSettings?.placeholder ?? field.placeholder
	if (placeholder) {
		widget.options.placeholder = placeholder
	}
	if (field.defaultValue !== undefined && field.defaultValue !== null) {
		widget.defaultValue = field.defaultValue
	}

	return widget
}

export function mapFieldSchemaToWidgetList(fieldSchema) {
	const list = Array.isArray(fieldSchema) ? [...fieldSchema] : []
	list.sort((a, b) => (a.order ?? 0) - (b.order ?? 0))

	const childMap = new Map()
	const roots = []

	list.forEach((field) => {
		const parentId = field.parentId ?? field.parent_id
		if (parentId !== undefined && parentId !== null && parentId !== '') {
			if (!childMap.has(parentId)) {
				childMap.set(parentId, [])
			}
			childMap.get(parentId).push(field)
		} else {
			roots.push(field)
		}
	})

	return roots
		.map((field) => mapFieldSchemaItem(field, childMap))
		.filter(Boolean)
}

export function parseDefinitionPayload(payload) {
	const parsed = parseDefinitionSchema(payload)
	return {
		definitionId: parsed.definitionId,
		title: parsed.title,
		fieldSchema: parsed.fieldSchema,
		buttonConfig: parsed.buttonConfig
	}
}

export function mapDefinitionToWidgets(payload) {
	const { title, fieldSchema, buttonConfig, definitionId } = parseDefinitionPayload(payload)
	return {
		definitionId,
		title,
		widgets: mapFieldSchemaToWidgetList(fieldSchema),
		buttonConfig
	}
}

export function parseRecordPayload(payload) {
	const data = payload?.instance || payload?.record || payload?.data || payload
	if (data?.root_values || data?.subform_values) {
		const merged = { ...(data.root_values || {}) }
		const subformValues = data.subform_values || {}
		Object.keys(subformValues).forEach((key) => {
			merged[key] = subformValues[key]
		})
		return merged
	}
	return data?.values || data?.field_values || data?.fields || data
}

function createSubRow(subWidgets) {
	const row = {}
	;(subWidgets || []).forEach((widget) => {
		row[widget.id] = widget.type === 'number' ? { value: 1 } : ''
	})
	return row
}

function applyRecordValue(widget, raw) {
	if (raw === undefined || raw === null) return undefined
	if (widget.type === 'number') {
		if (typeof raw === 'object' && raw !== null && Object.prototype.hasOwnProperty.call(raw, 'value')) {
			return raw
		}
		return { value: Number(raw) || 0 }
	}
	if (widget.type === 'checkbox') {
		return Array.isArray(raw) ? [...raw] : (raw ? [raw] : [])
	}
	if (widget.type === 'switch') {
		return !!raw
	}
	return raw
}

function normalizeSubmitFieldValue(widget, raw) {
	if (widget.type === 'number') {
		return raw?.value ?? raw ?? null
	}
	if (widget.type === 'switch') {
		return !!raw
	}
	if (widget.type === 'checkbox') {
		return Array.isArray(raw) ? raw : []
	}
	return raw ?? ''
}

export function resetFormStateFromWidgets(widgets, state) {
	const { formData, subtable, activeIndexes, activeIsshow } = state
	Object.keys(formData).forEach((key) => delete formData[key])
	Object.keys(subtable).forEach((key) => delete subtable[key])
	Object.keys(activeIndexes).forEach((key) => delete activeIndexes[key])
	Object.keys(activeIsshow).forEach((key) => delete activeIsshow[key])

	;(widgets || []).forEach((field) => {
		if (field.type === 'sub-form') {
			subtable[field.id] = [createSubRow(field.widgetList)]
			activeIndexes[field.id] = [0]
			activeIsshow[field.id] = true
		} else if (field.type === 'checkbox') {
			formData[field.id] = field.defaultValue ? [...field.defaultValue] : []
		} else if (field.type === 'number') {
			formData[field.id] = { value: field.defaultValue?.value ?? 1 }
		} else if (field.type === 'switch') {
			formData[field.id] = !!field.defaultValue
		} else if (!SKIP_VALUE_FIELD_TYPES.includes(field.type)) {
			formData[field.id] = field.defaultValue ?? ''
		}
	})
}

export function applyRecordValuesToFormState(widgets, recordValues, state) {
	if (!recordValues || typeof recordValues !== 'object') return

	const { formData, subtable, activeIndexes, activeIsshow } = state
	;(widgets || []).forEach((field) => {
		if (field.type === 'sub-form') {
			const rows = recordValues[field.id]
			if (Array.isArray(rows) && rows.length) {
				subtable[field.id] = rows.map((row) => {
					const mapped = {}
					;(field.widgetList || []).forEach((subField) => {
						const applied = applyRecordValue(subField, row?.[subField.id])
						mapped[subField.id] = applied !== undefined
							? applied
							: (subField.type === 'number' ? { value: 1 } : subField.type === 'checkbox' ? [] : '')
					})
					return mapped
				})
				activeIndexes[field.id] = rows.map((_, index) => index)
				activeIsshow[field.id] = true
			}
			return
		}

		if (SKIP_VALUE_FIELD_TYPES.includes(field.type)) {
			return
		}

		const applied = applyRecordValue(field, recordValues[field.id])
		if (applied !== undefined) {
			formData[field.id] = applied
		}
	})
}

/** 按 PC 结构拆分 root_values / subform_values */
export function buildInstanceSubmitPayload(widgets, state) {
	const root_values = {}
	const subform_values = {}
	const { formData, subtable } = state

	;(widgets || []).forEach((field) => {
		if (field.type === 'sub-form') {
			const rows = subtable[field.id] || []
			subform_values[field.id] = rows.map((row) => {
				const rowValues = {}
				;(field.widgetList || []).forEach((subField) => {
					rowValues[subField.id] = normalizeSubmitFieldValue(subField, row?.[subField.id])
				})
				return rowValues
			})
			return
		}

		if (SKIP_VALUE_FIELD_TYPES.includes(field.type)) {
			return
		}

		root_values[field.id] = normalizeSubmitFieldValue(field, formData[field.id])
	})

	return { root_values, subform_values }
}

/** @deprecated 请使用 buildInstanceSubmitPayload */
export function buildSubmitValuesFromState(widgets, state) {
	const { root_values, subform_values } = buildInstanceSubmitPayload(widgets, state)
	return { ...root_values, ...subform_values }
}
