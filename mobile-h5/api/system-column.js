import request from '@/utils/core/request.js'

/**
 * GET /api/v1/system-apps/{systemAppId}/columns
 * 扁平栏目列表（审批列表补全栏目名，对齐 PC fetchSystemColumnList）
 * @param {number|string} systemAppId
 */
export function fetchSystemColumnList(systemAppId) {
	return request({
		url: `/api/v1/system-apps/${systemAppId}/columns`,
		method: 'GET',
		header: {
			'content-type': 'application/json'
		}
	}).catch((e) => {
		// 这个接口只给能搭建系统的人用；普通员工改从他看得见的栏目树里取，不然审批列表没有栏目名
		if (e?.statusCode !== 403) throw e
		return fetchVisibleSystemColumnTree(systemAppId).then((res) => flattenTree(Array.isArray(res) ? res : res?.items || res?.data || []))
	})
}

function flattenTree(nodes) {
	return (nodes || []).flatMap((node) => [node, ...flattenTree(node?.children)])
}

/**
 * GET /api/v1/system-apps/{systemAppId}/columns/visible-tree
 * CUBE 运行态：当前用户可见栏目树
 * @param {number|string} systemAppId
 */
export function fetchVisibleSystemColumnTree(systemAppId) {
	return request({
		url: `/api/v1/system-apps/${systemAppId}/columns/visible-tree`,
		method: 'GET',
		header: {
			'content-type': 'application/json'
		}
	})
}
