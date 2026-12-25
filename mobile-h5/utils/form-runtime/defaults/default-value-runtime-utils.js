/**
 * 联动默认值 + custom 默认（对齐 PC default-value-runtime-utils.ts）
 */

import {
	fetchFormDesignerDisplayFields,
	fetchFormInstanceDetail,
	fetchFormInstanceList,
	queryFormInstances
} from '../../../api/form.js'
import {
	extractFieldValueFromDetail,
	indexDisplayFieldItems,
	instanceMatchesSelectDataFilters,
	itemToDetailShape
} from '../select-data/select-data-runtime-utils.js'
import { parseDefaultLinkageConfig } from './default-value-utils.js'
import {
	coerceDefaultValueByFieldType,
	hasEffectiveModelValueForCustomDefault
} from './default-value-model-utils.js'
import { walkRootAndTabsFields, walkRuntimeTree } from '../schema/runtime-field-walk.js'
import { getSubformRowId } from '../schema/subform-row-identity.js'
import { applyStaticDefaultToRecord } from '../generated/pc-form-engine.js'
import { buildLinkageServerQuery } from '../generated/pc-select-data-query.js'

export { coerceDefaultValueByFieldType, hasEffectiveModelValueForCustomDefault }
export { walkRootAndTabsFields, walkRuntimeTree } from '../schema/runtime-field-walk.js'

export const RUNTIME_LINKAGE_DEBOUNCE_MS = 200

export function applyCustomDefaultsToRuntimeModel(tree, model) {
	walkRootAndTabsFields(tree, (field) => {
		applyStaticDefaultToRecord(field, model)
	})
}

function buildRuntimeLinkageDialogFields(tree) {
	const out = []
	walkRuntimeTree(tree, (field) => {
		if (field.type === 'subform' || field.type === 'divider' || field.type === 'query' || field.type === 'tabs') {
			return
		}
		out.push({
			schemaFieldId: field.id,
			key: field.id,
			type: field.type,
			specialSettings: field.specialSettings
		})
	})
	return out
}

function collectRuntimeLinkageTargetFields(tree, out = []) {
	walkRootAndTabsFields(tree, (field) => {
		if (String(field.specialSettings?.defaultMode ?? '') === 'linkage') {
			out.push(field)
		}
	})
	return out
}

function collectRuntimeSubformLinkageTargets(tree, out = []) {
	for (const field of tree || []) {
		if (field.type === 'subform') {
			const columns = (field.subformColumnFields || []).filter(
				(child) => String(child.specialSettings?.defaultMode ?? '') === 'linkage'
			)
			if (columns.length) out.push({ subform: field, columns })
		} else if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				collectRuntimeSubformLinkageTargets(pane, out)
			}
		}
	}
	return out
}

function buildDialogFieldBySchemaId(dialogFields) {
	const map = new Map()
	for (const field of dialogFields || []) {
		const schemaId = String(field.schemaFieldId ?? '').trim()
		if (schemaId) map.set(schemaId, field)
	}
	return map
}

function isDefaultLinkageConfiguredSafe(config) {
	if (!config) return false
	if (config.sourceSystemId <= 0 || config.sourceColumnId <= 0) return false
	if (!config.sourceFieldId && !config.sourceDisplayPath) return false
	return true
}

export function createLinkageFetchCache() {
	return {
		displayFields: new Map(),
		instances: new Map(),
		details: new Map()
	}
}

function linkageSourceKey(linkage, definitionId) {
	return `${linkage.sourceSystemId}:${linkage.sourceColumnId}:${definitionId ?? ''}`
}

async function loadLinkageDisplayFields(linkage, cache) {
	if (linkage.sourceSystemId <= 0 || linkage.sourceColumnId <= 0) {
		return { items: [], definitionId: null }
	}
	const key = linkageSourceKey(linkage)
	const cached = cache?.displayFields.get(key)
	if (cached) return cached
	const task = fetchFormDesignerDisplayFields({
		systemId: linkage.sourceSystemId,
		columnId: linkage.sourceColumnId
	}).then((res) => ({
		items: res?.items ?? res?.data?.items ?? [],
		definitionId: Number(res?.definition_id ?? res?.data?.definition_id ?? 0) || null
	}))
	cache?.displayFields.set(key, task)
	return task
}

async function loadLinkageInstanceItems(linkage, definitionId, cache) {
	const key = linkageSourceKey(linkage, definitionId)
	const cached = cache?.instances.get(key)
	if (cached) return cached
	const task = fetchFormInstanceList({
		systemId: linkage.sourceSystemId,
		columnId: linkage.sourceColumnId,
		definitionId,
		page: 1,
		per_page: 100
	}).then((res) => {
		const items = res?.items ?? res?.data?.items ?? []
		const total = Number((res?.pagination ?? res?.data?.pagination)?.total ?? items.length)
		return { items, complete: items.length < 100 || total <= items.length }
	})
	cache?.instances.set(key, task)
	return task
}

function linkageNeedsSubformValues(input) {
	if (input.sourceItem.subform_field_id) return true
	return input.linkage.filters.some((filter) => {
		const item =
			(filter.sourceFieldId ? input.byId.get(filter.sourceFieldId) : undefined) ||
			(filter.sourceDisplayPath ? input.byPath.get(filter.sourceDisplayPath) : undefined)
		return Boolean(item?.subform_field_id)
	})
}

async function fetchLinkageCandidateDetails(input) {
	const resolvedDefId = input.definitionId ?? input.linkage.sourceDefinitionId
	if (!resolvedDefId || resolvedDefId <= 0) return { details: [], complete: true }
	const { items, complete } = await loadLinkageInstanceItems(input.linkage, resolvedDefId, input.cache)
	if (!input.needsSubformValues) return { details: items.map((item) => itemToDetailShape(item)), complete }
	const key = linkageSourceKey(input.linkage, resolvedDefId)
	const cached = input.cache?.details.get(key)
	const allLoaded = complete && items.length <= 30
	if (cached) return { details: await cached, complete: allLoaded }
	const task = Promise.all(
		items.slice(0, 30).map(async (item) => {
			try {
				return await fetchFormInstanceDetail({
					systemId: input.linkage.sourceSystemId,
					columnId: input.linkage.sourceColumnId,
					definitionId: resolvedDefId,
					mongoInstanceId: item.mongo_instance_id
				})
			} catch {
				return itemToDetailShape(item)
			}
		})
	)
	input.cache?.details.set(key, task)
	return { details: await task, complete: allLoaded }
}

function findMatchingLinkageDetail(details, ctxBase) {
	return details.find((detail) =>
		instanceMatchesSelectDataFilters({
			...ctxBase,
			detail
		})
	)
}

/** 最近一页里没有匹配、源表又不止一页时，让服务端在全部数据里按条件找最近创建的一条 */
async function queryMatchingLinkageDetail(linkage, definitionId, sourceItem, ctxBase) {
	const { matchMode, ...ctx } = ctxBase
	const plan = buildLinkageServerQuery({ ...ctx, sourceItem, filterMatchMode: matchMode })
	if (plan.kind === 'empty') return undefined
	const res = await queryFormInstances({
		systemId: linkage.sourceSystemId,
		columnId: linkage.sourceColumnId,
		definitionId,
		page: 1,
		per_page: 1,
		conditions: plan.query
	})
	const item = (res?.items ?? res?.data?.items ?? [])[0]
	return item && { root_values: item.root_values ?? {}, subform_values: item.subform_values ?? {} }
}

export async function resolveDefaultLinkageValue(input) {
	const linkage = input.linkage ? parseDefaultLinkageConfig(input.linkage) : null
	if (!isDefaultLinkageConfiguredSafe(linkage)) return undefined
	// 取数期间过滤条件引用的值变了，这次的结果就作废，由下一轮来写
	const filterSnapshot = () =>
		linkage.filters
			.filter((filter) => filter.valueType === 'form_field' && filter.targetFieldId)
			.map((filter) => serializeLinkageDependencyValue(input.currentFormModel[filter.targetFieldId]))
			.join('|')
	const startedWith = filterSnapshot()
	const { items: displayFields, definitionId } = await loadLinkageDisplayFields(
		linkage,
		input.cache
	)
	const { byId, byPath } = indexDisplayFieldItems(displayFields)
	const dialogFieldBySchemaId = buildDialogFieldBySchemaId(input.dialogFields)
	const sourceItem =
		(linkage.sourceFieldId ? byId.get(linkage.sourceFieldId) : undefined) ||
		(linkage.sourceDisplayPath ? byPath.get(linkage.sourceDisplayPath) : undefined)
	if (!sourceItem) return undefined
	const { details, complete } = await fetchLinkageCandidateDetails({
		linkage,
		definitionId,
		needsSubformValues: linkageNeedsSubformValues({ linkage, sourceItem, byId, byPath }),
		cache: input.cache
	})
	const ctxBase = {
		filters: linkage.filters,
		matchMode: linkage.filterMatchMode,
		fieldById: byId,
		fieldByPath: byPath,
		currentFormModel: input.currentFormModel,
		dialogFieldBySchemaId
	}
	if (filterSnapshot() !== startedWith) return undefined
	let matched = findMatchingLinkageDetail(details, ctxBase)
	if (!matched && !complete) {
		matched = await queryMatchingLinkageDetail(
			linkage,
			definitionId ?? linkage.sourceDefinitionId,
			sourceItem,
			ctxBase
		)
		if (filterSnapshot() !== startedWith) return undefined
	}
	if (!matched) return undefined
	const raw = extractFieldValueFromDetail(matched, sourceItem)
	return coerceDefaultValueByFieldType(raw, input.targetFieldType)
}

function buildSubformRowLinkageModel(model, row) {
	return { ...model, ...row }
}

async function applyDefaultLinkagesToSubformRows(input) {
	const targets = collectRuntimeSubformLinkageTargets(input.fields)
	if (!targets.length) return
	const tasks = []
	const pushRowTasks = (row, target) => {
		if (!row || typeof row !== 'object') return
		const rowRecord = row
		const rowModel = buildSubformRowLinkageModel(input.model, rowRecord)
		const scopeKey = subformLinkageScope(target.subform.id, rowRecord)
		for (const column of target.columns) {
			if (!input.shouldRefresh(scopeKey, column.id)) continue
			tasks.push(
				resolveDefaultLinkageValue({
					linkage: parseDefaultLinkageConfig(column.specialSettings?.defaultLinkage),
					targetFieldType: column.type,
					currentFormModel: rowModel,
					dialogFields: input.dialogFields,
					cache: input.cache
				}).then((value) => {
					if (value !== undefined) rowRecord[column.id] = value
				})
			)
		}
	}
	for (const target of targets) {
		const rows = input.model[target.subform.id]
		if (Array.isArray(rows)) {
			for (const row of rows) pushRowTasks(row, target)
		}
	}
	await Promise.all(tasks)
}

function serializeLinkageDependencyValue(value) {
	if (value === null || value === undefined) return ''
	if (typeof value === 'object') {
		try {
			return JSON.stringify(value)
		} catch {
			return ''
		}
	}
	return String(value)
}

function subformLinkageScope(subformId, row) {
	return `${subformId}#${getSubformRowId(row)}`
}

function linkageTargetKey(scopeKey, fieldId) {
	return JSON.stringify([scopeKey, fieldId])
}

/** 每个联动字段一份签名（过滤条件引用的值 + 自己是否为空）：只有签名变了的字段才重新取数 */
export function buildRuntimeLinkageDependencySignatures(tree, model) {
	const parts = new Map()
	const appendPart = ({ field, scopeKey, valueModel }) => {
		const linkage = parseDefaultLinkageConfig(field.specialSettings?.defaultLinkage)
		if (!isDefaultLinkageConfiguredSafe(linkage)) return
		const filterParts = linkage.filters.map((filter) => {
			const target =
				filter.valueType === 'form_field' && filter.targetFieldId
					? serializeLinkageDependencyValue(valueModel[filter.targetFieldId])
					: filter.staticValue
			return [filter.sourceFieldId, filter.sourceDisplayPath, filter.operator, target].join('~')
		})
		parts.set(
			linkageTargetKey(scopeKey, field.id),
			[
				linkage.sourceSystemId,
				linkage.sourceColumnId,
				linkage.sourceDefinitionId,
				linkage.sourceFieldId,
				linkage.sourceDisplayPath,
				linkage.filterMatchMode,
				hasEffectiveModelValueForCustomDefault(valueModel[field.id]) ? 'filled' : 'empty',
				filterParts.join('|')
			].join('#')
		)
	}
	for (const field of collectRuntimeLinkageTargetFields(tree)) {
		appendPart({ field, scopeKey: 'root', valueModel: model })
	}
	for (const target of collectRuntimeSubformLinkageTargets(tree)) {
		const rows = model[target.subform.id]
		for (const row of Array.isArray(rows) ? rows : []) {
			if (!row || typeof row !== 'object') continue
			const rowModel = buildSubformRowLinkageModel(model, row)
			for (const column of target.columns) {
				appendPart({ field: column, scopeKey: subformLinkageScope(target.subform.id, row), valueModel: rowModel })
			}
		}
	}
	return parts
}

/** changedTargets：只刷新这些字段；不传则全部刷新 */
export async function applyDefaultLinkagesToRuntimeModel(tree, model, { changedTargets } = {}) {
	const linkageFields = collectRuntimeLinkageTargetFields(tree)
	const subformTargets = collectRuntimeSubformLinkageTargets(tree)
	if (!linkageFields.length && !subformTargets.length) return
	const dialogFields = buildRuntimeLinkageDialogFields(tree)
	const cache = createLinkageFetchCache()
	const shouldRefresh = (scopeKey, fieldId) => !changedTargets || changedTargets.has(linkageTargetKey(scopeKey, fieldId))
	await Promise.all([
		...linkageFields.map(async (field) => {
			if (!shouldRefresh('root', field.id)) return
			try {
				const linkage = parseDefaultLinkageConfig(field.specialSettings?.defaultLinkage)
				const value = await resolveDefaultLinkageValue({
					linkage,
					targetFieldType: field.type,
					currentFormModel: model,
					dialogFields,
					cache
				})
				if (value !== undefined) {
					model[field.id] = value
				}
			} catch (error) {
				console.warn('[runtime-form] linkage default failed', field.id, error)
			}
		}),
		applyDefaultLinkagesToSubformRows({ fields: tree, model, dialogFields, cache, shouldRefresh }).catch((error) => {
			console.warn('[runtime-form] subform linkage default failed', error)
		})
	])
}
