import request from '@/utils/core/request.js'
import { getCloudApiUrl } from '@/utils/core/config.js'

/**
 * 获取菜单列表
 * @param {{ company_id: string, user_id: string }} data
 */
export function getMenuList(data) {
	return request({
		url: `${getCloudApiUrl()}/web/flowdata.MenuList`,
		method: 'POST',
		data
	})
}
