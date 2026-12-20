import request from '@/utils/core/request.js'
import { getCloudApiUrl } from '@/utils/core/config.js'

/**
 * 获取栏目树数据
 * @param {{ company_id: string, user_id: string, system_id: string, enables: string }} data
 */
export function getProjectList(data) {
	return request({
		url: `${getCloudApiUrl()}/web/flowdata.ProjectList`,
		method: 'POST',
		data
	})
}
