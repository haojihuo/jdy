/** 数据列表页用到的接口（表单页自己的接口在 api/form.js） */
import request from '@/utils/core/request.js'

function listHeaders(systemId) {
	return { 'content-type': 'application/json', 'X-System-Id': String(systemId) }
}

/**
 * POST /api/v1/forms/instances/query
 * 支持关键词、状态、分状态计数；返回 { items, pagination, status_counts }
 */
export function queryFormInstances({
	systemId,
	columnId,
	definitionId,
	page = 1,
	perPage = 20,
	status = '',
	keyword = '',
	keywordFieldIds = [],
	fieldTypes = {},
	withStatusCounts = false
}) {
	const data = {
		system_id: Number(systemId),
		column_id: Number(columnId),
		definition_id: Number(definitionId),
		page,
		per_page: perPage
	}
	if (status) data.status = status
	if (withStatusCounts) data.with_status_counts = true
	if (keyword && keywordFieldIds.length) {
		data.keyword = keyword
		data.keyword_field_ids = keywordFieldIds
		data.field_types = fieldTypes
	}
	return request({
		url: '/api/v1/forms/instances/query',
		method: 'POST',
		header: listHeaders(systemId),
		data
	})
}

/** GET /api/v1/approval-runtime/instances/by-forms 一页数据各自的审批状态（一次最多 100 条） */
export function fetchApprovalStatesByForms(systemId, formInstanceIds = []) {
	const ids = formInstanceIds.filter(Boolean).slice(0, 100)
	if (!ids.length) return Promise.resolve({ items: [] })
	return request({
		url: `/api/v1/approval-runtime/instances/by-forms?system_id=${encodeURIComponent(systemId)}&form_instance_ids=${encodeURIComponent(ids.join(','))}`,
		method: 'GET',
		header: listHeaders(systemId)
	})
}
