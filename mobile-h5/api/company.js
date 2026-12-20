import request from '@/utils/core/request.js'

/**
 * 获取企业订阅信息
 */
export function getSubscription() {
	return request({
		url: '/api/v1/companies/me/subscription',
		method: 'GET'
	})
}
