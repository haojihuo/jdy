import request from '@/utils/core/request.js'

function buildQuery(params = {}) {
	return Object.entries(params)
		.filter(([, value]) => value !== undefined && value !== null && String(value).trim() !== '')
		.map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(String(value))}`)
		.join('&')
}

function approvalHeaders(systemId = '') {
	const headers = { 'content-type': 'application/json' }
	if (systemId) {
		headers['X-System-Id'] = String(systemId)
	}
	return headers
}

/** GET /api/v1/approval-runtime/tasks/mine */
export function fetchMyTasks(params = {}) {
	const query = buildQuery(params)
	return request({
		url: `/api/v1/approval-runtime/tasks/mine${query ? `?${query}` : ''}`,
		method: 'GET'
	})
}

/** GET /api/v1/approval-runtime/tasks/mine/count — 跨系统待审+退回重提汇总，不传 system_ids */
export function fetchMyTaskCount() {
	return request({
		url: '/api/v1/approval-runtime/tasks/mine/count',
		method: 'GET'
	})
}

/** GET /api/v1/approval-runtime/instances/mine */
export function fetchMyInstances(params = {}) {
	const query = buildQuery(params)
	return request({
		url: `/api/v1/approval-runtime/instances/mine${query ? `?${query}` : ''}`,
		method: 'GET'
	})
}

/** GET /api/v1/approval-runtime/instances/{instanceId} */
export function fetchInstanceDetail(instanceId, params = {}) {
	const query = buildQuery(params)
	return request({
		url: `/api/v1/approval-runtime/instances/${encodeURIComponent(instanceId)}${query ? `?${query}` : ''}`,
		method: 'GET',
		header: approvalHeaders(params.system_id || params.systemId || '')
	})
}

/** POST /api/v1/approval-runtime/tasks/{taskId}/actions */
export function postTaskAction(taskId, data = {}) {
	const systemId = data.system_id || data.systemId || ''
	return request({
		url: `/api/v1/approval-runtime/tasks/${encodeURIComponent(taskId)}/actions`,
		method: 'POST',
		header: approvalHeaders(systemId),
		data
	})
}

/** POST /api/v1/approval-runtime/instances/{instanceId}/revoke */
export function postInstanceRevoke(instanceId, data = {}) {
	const systemId = data.system_id || data.systemId || ''
	return request({
		url: `/api/v1/approval-runtime/instances/${encodeURIComponent(instanceId)}/revoke`,
		method: 'POST',
		header: approvalHeaders(systemId),
		data
	})
}

/** POST /api/v1/approval-runtime/tasks/{taskId}/read */
export function postTaskRead(taskId, data = {}) {
	const systemId = data.system_id || data.systemId || ''
	return request({
		url: `/api/v1/approval-runtime/tasks/${encodeURIComponent(taskId)}/read`,
		method: 'POST',
		header: approvalHeaders(systemId),
		data
	})
}
