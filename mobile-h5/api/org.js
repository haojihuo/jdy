import request from '@/utils/core/request.js'

function buildQuery(params = {}) {
	return Object.keys(params)
		.filter((key) => params[key] !== undefined && params[key] !== null && params[key] !== '')
		.map((key) => `${encodeURIComponent(key)}=${encodeURIComponent(params[key])}`)
		.join('&')
}

/**
 * GET /api/v1/org/depts/tree
 * @returns {Promise<{ items: OrgDeptNodeDto[] }>}
 */
export function getOrgDeptTree(params = {}) {
	const query = buildQuery(params)
	const suffix = query ? `?${query}` : ''
	return request({
		url: `/api/v1/org/depts/tree${suffix}`,
		method: 'GET'
	})
}

/**
 * GET /api/v1/org/members
 * @returns {Promise<{ items: OrgMemberDto[], total: number, page: number, page_size: number }>}
 */
export function getOrgMembers(params = {}) {
	const query = buildQuery(params)
	const suffix = query ? `?${query}` : ''
	return request({
		url: `/api/v1/org/members${suffix}`,
		method: 'GET'
	})
}
