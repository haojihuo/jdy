import request from '@/utils/core/request.js'

/**
 * 获取用户菜单
 */
export function getUserMenu() {
	return request({
		url: '/api/v1/users/menu',
		method: 'GET'
	})
}
