/**
 * uni.storage 同步读写封装
 */

export function getStorage(key, defaultValue = '') {
	try {
		const value = uni.getStorageSync(key)
		if (value === '' || value === undefined || value === null) {
			return defaultValue
		}
		return value
	} catch (e) {
		return defaultValue
	}
}

export function setStorage(key, value) {
	try {
		uni.setStorageSync(key, value)
	} catch (e) {
		console.error('[storage] setStorage failed:', key, e)
	}
}

export function removeStorage(key) {
	try {
		uni.removeStorageSync(key)
	} catch (e) {
		console.error('[storage] removeStorage failed:', key, e)
	}
}

export function getStorageJSON(key, defaultValue = null) {
	const raw = getStorage(key, '')
	if (raw === '' || raw === undefined || raw === null) {
		return defaultValue
	}
	if (typeof raw === 'object') {
		return raw
	}
	try {
		return JSON.parse(raw)
	} catch (e) {
		return defaultValue
	}
}

export function setStorageJSON(key, value) {
	setStorage(key, JSON.stringify(value))
}

export const STORAGE_KEYS = {
	TOKEN: 'auth_token',
	USER_INFO: 'auth_user_info',
	COMPANY_INFO: 'auth_company_info',
	COMPANY_ID: 'auth_company_id',
	WECHAT_BIND_TICKET: 'wechat_bind_ticket',
	MENUS: 'app_menus',
	SUBSCRIPTION: 'app_subscription',
	ACCESSIBLE_SYSTEMS: 'app_accessible_systems',
	LOGIN_REMEMBER: 'login_remember',
	AVATAR_URL: 'auth_avatar_url'
}
