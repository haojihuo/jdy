import request from '@/utils/core/request.js'
import { getCloudApiUrl } from '@/utils/core/config.js'

/**
 * 获取系统下栏目列表
 * @param {{ company_id: string, user_id: string, m_id: string }} data
 */
export function getSystemList(data) {
	return request({
		url: `${getCloudApiUrl()}/web/flowdata.SystemList`,
		method: 'POST',
		data
	})
}

/**
 * 获取当前用户可访问的 Cube 系统
 */
export function getAccessibleSystems() {
	return request({
		url: '/api/v1/system-apps/accessible',
		method: 'GET'
	})
}
