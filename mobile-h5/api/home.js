import request from '@/utils/core/request.js'
import { getCloudApiUrl } from '@/utils/core/config.js'

/**
 * 获取审批入口角标数量
 * @param {{ company_id: string, user_id: string }} data
 */
export function getInfoNum(data) {
	return request({
		url: `${getCloudApiUrl()}/web/flowdata.InfoNum`,
		method: 'POST',
		data
	})
}
