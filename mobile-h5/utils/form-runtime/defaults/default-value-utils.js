import { parseSelectDataFilterConditions } from '../select-data/select-data-runtime-utils.js'

/** @typedef {import('./select-data-runtime-utils.js').SelectDataFilterCondition} SelectDataFilterCondition */

/**
 * @typedef {Object} DefaultLinkageConfig
 * @property {string} sourceFormName
 * @property {number} sourceSystemId
 * @property {number} sourceColumnId
 * @property {number|null} sourceDefinitionId
 * @property {'all'|'any'} filterMatchMode
 * @property {SelectDataFilterCondition[]} filters
 * @property {string} sourceFieldId
 * @property {string} sourceDisplayPath
 */

export function parseDefaultLinkageConfig(raw) {
	if (!raw || typeof raw !== 'object') return null
	const sourceSystemId = Number(raw.sourceSystemId ?? raw.source_system_id ?? 0)
	const sourceColumnId = Number(raw.sourceColumnId ?? raw.source_column_id ?? 0)
	const sourceDefinitionIdRaw = raw.sourceDefinitionId ?? raw.source_definition_id
	const sourceDefinitionId = sourceDefinitionIdRaw == null || sourceDefinitionIdRaw === ''
		? null
		: Number(sourceDefinitionIdRaw)
	return {
		sourceFormName: String(raw.sourceFormName ?? raw.source_form_name ?? ''),
		sourceSystemId: Number.isFinite(sourceSystemId) ? sourceSystemId : 0,
		sourceColumnId: Number.isFinite(sourceColumnId) ? sourceColumnId : 0,
		sourceDefinitionId: Number.isFinite(sourceDefinitionId) ? sourceDefinitionId : null,
		filterMatchMode: String(raw.filterMatchMode ?? raw.filter_match_mode ?? 'all') === 'any' ? 'any' : 'all',
		filters: parseSelectDataFilterConditions(raw.filters),
		sourceFieldId: String(raw.sourceFieldId ?? raw.source_field_id ?? ''),
		sourceDisplayPath: String(raw.sourceDisplayPath ?? raw.source_display_path ?? '')
	}
}
