import { reactive } from 'vue'
import {
	STORAGE_KEYS,
	getStorage,
	setStorage,
	removeStorage,
	getStorageJSON,
	setStorageJSON
} from '@/utils/core/storage.js'

function normalizeUserInfo(userInfo, companyInfo) {
	if (!userInfo || typeof userInfo !== 'object') return userInfo || null
	const company = companyInfo || {}
	return {
		...userInfo,
		// 与 PC 端 resolveDisplayUserName 同口径：先用 /auth/me 的 display_name（企业里的成员名），再退回账号名（E10 P2-10）
		name: String(userInfo.display_name || userInfo.displayName || '').trim()
			|| userInfo.name || userInfo.username || userInfo.realname || userInfo.nickname || '',
		companyName: userInfo.companyName || userInfo.company_name || userInfo.company
			|| company.name || company.company_name || ''
	}
}

/**
 * 换人 / 换企业 / 退出时，各处按人缓存的东西（系统清单、AI 点数、通讯录、角标…）都要清掉，
 * 不然下一个人会看到上一个人的数据。各模块自己登记怎么清，这里只管在对的时候叫一声。
 */
const sessionResetHandlers = []

export function onSessionReset(handler) {
	if (typeof handler === 'function') sessionResetHandlers.push(handler)
}

/** 没有专门模块管的本地缓存，直接按键名删 */
const PER_USER_STORAGE_KEYS = [
	STORAGE_KEYS.MENUS,
	STORAGE_KEYS.SUBSCRIPTION,
	STORAGE_KEYS.ACCESSIBLE_SYSTEMS,
	'approval_home_badge_seed',
	'home_report_count',
	'ai_insight_system_id',
	'app_ai_access',
	'app_mock_ai_points',
	'app_mock_ai_build_sessions',
	'app_mock_ai_reports'
]

function resetSessionCaches() {
	PER_USER_STORAGE_KEYS.forEach((key) => removeStorage(key))
	sessionResetHandlers.forEach((handler) => {
		try {
			handler()
		} catch (e) {
			console.warn('[user] session reset handler failed', e)
		}
	})
}

const storedCompanyInfo = getStorageJSON(STORAGE_KEYS.COMPANY_INFO, null)
const storedUserInfo = getStorageJSON(STORAGE_KEYS.USER_INFO, null)

const state = reactive({
	token: getStorage(STORAGE_KEYS.TOKEN, ''),
	userInfo: storedUserInfo ? normalizeUserInfo(storedUserInfo, storedCompanyInfo) : null,
	companyInfo: storedCompanyInfo,
	companyId: getStorage(STORAGE_KEYS.COMPANY_ID, ''),
	avatarUrl: getStorage(STORAGE_KEYS.AVATAR_URL, '')
})

/** 当前是谁在哪家企业；信息不全时返回 '' */
function sessionOwner() {
	const info = state.userInfo || {}
	const uid = info.user_id ?? info.userId ?? info.uid ?? info.id ?? ''
	return uid !== '' && state.companyId ? `${state.companyId}:${uid}` : ''
}

/** 人或企业变了就清缓存（before 为空表示之前没登录，退出时已经清过） */
function resetIfOwnerChanged(before) {
	if (before && before !== sessionOwner()) resetSessionCaches()
}

function persistAuth() {
	if (state.token) {
		setStorage(STORAGE_KEYS.TOKEN, state.token)
	} else {
		removeStorage(STORAGE_KEYS.TOKEN)
	}

	if (state.userInfo) {
		setStorageJSON(STORAGE_KEYS.USER_INFO, state.userInfo)
	} else {
		removeStorage(STORAGE_KEYS.USER_INFO)
	}

	if (state.companyInfo) {
		setStorageJSON(STORAGE_KEYS.COMPANY_INFO, state.companyInfo)
	} else {
		removeStorage(STORAGE_KEYS.COMPANY_INFO)
	}

	if (state.companyId) {
		setStorage(STORAGE_KEYS.COMPANY_ID, state.companyId)
	} else {
		removeStorage(STORAGE_KEYS.COMPANY_ID)
	}

	if (state.avatarUrl) {
		setStorage(STORAGE_KEYS.AVATAR_URL, state.avatarUrl)
	} else {
		removeStorage(STORAGE_KEYS.AVATAR_URL)
	}
}

export function useUserStore() {
	return {
		state,

		get token() {
			return state.token
		},
		get userInfo() {
			return state.userInfo
		},
		get companyInfo() {
			return state.companyInfo
		},
		get companyId() {
			return state.companyId
		},
		get avatarUrl() {
			return state.avatarUrl
		},
		/** 「企业:用户」标识，给按人缓存的数据做主人标记 */
		get sessionOwner() {
			return sessionOwner()
		},
		get isLoggedIn() {
			return !!state.token
		},

		setToken(token) {
			state.token = token || ''
			persistAuth()
		},

		setUserInfo(userInfo) {
			state.userInfo = userInfo ? normalizeUserInfo(userInfo, state.companyInfo) : null
			persistAuth()
		},

		setCompanyInfo(companyInfo) {
			state.companyInfo = companyInfo || null
			persistAuth()
		},

		setCompanyId(companyId) {
			const before = sessionOwner()
			state.companyId = companyId ? String(companyId) : ''
			resetIfOwnerChanged(before)
			persistAuth()
		},

		setAvatarUrl(avatarUrl) {
			state.avatarUrl = avatarUrl ? String(avatarUrl) : ''
			persistAuth()
		},

		setAuthSession({ token, userInfo, companyInfo, companyId } = {}) {
			const before = sessionOwner()
			if (token !== undefined) state.token = token || ''
			if (companyInfo !== undefined) state.companyInfo = companyInfo || null
			if (companyId !== undefined) state.companyId = companyId ? String(companyId) : ''
			if (userInfo !== undefined) {
				state.userInfo = userInfo ? normalizeUserInfo(userInfo, state.companyInfo) : null
			}
			resetIfOwnerChanged(before)
			persistAuth()
		},

		clearAuth() {
			state.token = ''
			state.userInfo = null
			state.avatarUrl = ''
			resetSessionCaches()
			removeStorage(STORAGE_KEYS.TOKEN)
			removeStorage(STORAGE_KEYS.USER_INFO)
			removeStorage(STORAGE_KEYS.AVATAR_URL)
		},

		clearAll() {
			state.token = ''
			state.userInfo = null
			state.companyInfo = null
			state.companyId = ''
			state.avatarUrl = ''
			resetSessionCaches()
			removeStorage(STORAGE_KEYS.TOKEN)
			removeStorage(STORAGE_KEYS.USER_INFO)
			removeStorage(STORAGE_KEYS.COMPANY_INFO)
			removeStorage(STORAGE_KEYS.COMPANY_ID)
			removeStorage(STORAGE_KEYS.AVATAR_URL)
		}
	}
}
