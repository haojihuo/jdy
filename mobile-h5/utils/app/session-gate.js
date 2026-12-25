import { getSubscription } from '@/api/company.js'
import { getAccessibleSystems } from '@/api/system.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useUserStore } from '@/store/user.js'
import { useSystemStore } from '@/store/system.js'

/** @returns {'invalid'|'frozen'|'expired'|null} */
export function getSubscriptionBlockReason(subscription) {
	if (!subscription || typeof subscription !== 'object') return 'invalid'
	if (subscription.status === 'frozen') return 'frozen'
	if (subscription.readonly === true || subscription.status === 'expired') return 'expired'
	return null
}

export function isSubscriptionGrace(subscription) {
	return subscription?.status === 'grace'
}

export function getSubscriptionBlockModal(subscription, reason) {
	if (reason === 'frozen') {
		return {
			title: '套餐已冻结',
			content: '企业套餐已冻结，请联系管理员处理。'
		}
	}
	if (reason === 'expired') {
		let content = '企业套餐已到期，请联系管理员续费。'
		if (subscription?.plan_name) {
			content += `\n套餐：${subscription.plan_name}`
		}
		if (subscription?.expires_at) {
			content += `\n到期时间：${subscription.expires_at}`
		}
		return { title: '套餐已到期', content }
	}
	return {
		title: '提示',
		content: '无法验证企业套餐状态，请稍后重试。'
	}
}

export function getSubscriptionGraceModal(subscription) {
	let content = '当前企业套餐已进入宽限期，请联系管理员尽快续费。'
	if (subscription?.grace_ends_at) {
		content += `\n宽限期截止：${subscription.grace_ends_at}`
	}
	return { title: '套餐提醒', content }
}

export async function refreshSubscription() {
	const { companyId } = useUserStore()
	const subscription = await getSubscription()
	useSubscriptionStore().setSubscription(subscription, companyId === useUserStore().companyId)
	return subscription
}

export async function refreshAccessibleSystems() {
	const systemsData = await getAccessibleSystems()
	const systems = Array.isArray(systemsData) ? systemsData : (systemsData?.systems || [])
	useSystemStore().setSystems(systems)
	return systems
}

export function findAccessibleSystem(systemId, systems) {
	const id = String(systemId || '')
	if (!id) return null
	const list = systems || useSystemStore().accessibleSystems || []
	return list.find((item) => String(item.id) === id) || null
}

export function resolveSystemName(systemId, fallbackName = '') {
	const matched = findAccessibleSystem(systemId)
	return matched?.name || fallbackName || ''
}
