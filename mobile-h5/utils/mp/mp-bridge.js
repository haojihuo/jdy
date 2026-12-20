/**
 * 小程序侧对「微信能力桥」的封装：openid 绑定 + 订阅消息授权。
 * 全部静默：网关没配 AppSecret / 模板、用户拒绝、非微信小程序环境 → 什么都不做、不弹错。
 *
 * H5（手机浏览器）：没有 wx.login / 订阅消息。这里的函数在 H5 下都是空操作、不发请求：
 *   getMpConfigCached → null，syncMpSession → false，requestSubscribe → { asked:false }，hasSubscribeTemplate → false。
 *   「订阅消息」在 H5 的替代是站内消息（消息中心 pages/message，首页铃铛角标），不需要用户授权；
 *   页面可用 isSubscribeSupported() 决定要不要显示「开启微信提醒」之类的入口。
 *
 *   syncMpSession()                     登录成功 / 恢复会话后调一次：没绑 openid 就 wx.login → /mp/session
 *   requestSubscribe(keys, opts)        在用户点击（发布问卷、进入消息页等）里调：按用途 key 弹 requestSubscribeMessage，
 *                                       把「允许」的模板上报网关（一次授权 = 一次推送机会）
 *   getMpConfigCached()                 /mp/config 的进程内缓存（10 分钟）
 */
import { fetchMpConfig, bindMpSession, reportSubscribe, isMpNotConfigured } from '@/api/mp.js'
import { useUserStore } from '@/store/user.js'

/** 订阅消息用途 key（与网关 MP_SUBSCRIBE_TEMPLATES 的 key 一致） */
export const SUBSCRIBE_KEYS = {
	/** 问卷有新回收 / 回收完成 */
	SURVEY_RESULT: 'survey_result',
	/** 站内新消息（消息中心 crontab 推送） */
	MESSAGE: 'message',
	/** AI 搭建系统 / 报告生成完成 */
	AI_DONE: 'ai_done'
}

const CONFIG_TTL = 10 * 60 * 1000
const ASK_COOLDOWN_KEY = 'mp_subscribe_asked_at'
/** 同一用途 24h 内最多主动弹一次，避免烦人 */
const ASK_COOLDOWN = 24 * 60 * 60 * 1000

let configCache = null
let configAt = 0
let configPromise = null
let sessionPromise = null

function isMpWeixin() {
	// #ifdef MP-WEIXIN
	return typeof wx !== 'undefined' && !!wx.login
	// #endif
	// eslint-disable-next-line no-unreachable
	return false
}

export function resetMpBridgeCache() {
	configCache = null
	configAt = 0
	configPromise = null
	sessionPromise = null
}

/** 当前端是否支持微信订阅消息（只有微信小程序支持；H5 用站内消息） */
export function isSubscribeSupported() {
	return isMpWeixin()
}

export async function getMpConfigCached(force = false) {
	if (!isMpWeixin()) return null
	const userStore = useUserStore()
	if (!userStore.token) return null
	if (!force && configCache && Date.now() - configAt < CONFIG_TTL) return configCache
	if (configPromise) return configPromise
	configPromise = fetchMpConfig()
		.then((data) => {
			configCache = data || null
			configAt = Date.now()
			return configCache
		})
		.catch(() => configCache)
		.finally(() => {
			configPromise = null
		})
	return configPromise
}

function wxLogin() {
	return new Promise((resolve, reject) => {
		wx.login({
			success: (res) => (res && res.code ? resolve(res.code) : reject(new Error('wx.login 没有返回 code'))),
			fail: (e) => reject(new Error((e && e.errMsg) || 'wx.login 失败'))
		})
	})
}

/** 把 openid 绑到当前登录用户；已绑 / 未配置 / 非小程序 → 直接返回 false */
export async function syncMpSession() {
	if (!isMpWeixin()) return false
	const userStore = useUserStore()
	if (!userStore.token) return false
	if (sessionPromise) return sessionPromise
	sessionPromise = (async () => {
		try {
			const cfg = await getMpConfigCached()
			if (!cfg || !cfg.configured || cfg.bound) return !!(cfg && cfg.bound)
			const code = await wxLogin()
			await bindMpSession(code)
			if (configCache) configCache.bound = true
			return true
		} catch (e) {
			if (!isMpNotConfigured(e)) console.warn('[mp] syncMpSession skipped:', e && e.message)
			return false
		} finally {
			sessionPromise = null
		}
	})()
	return sessionPromise
}

function readAskedMap() {
	try {
		const v = uni.getStorageSync(ASK_COOLDOWN_KEY)
		return v && typeof v === 'object' ? v : {}
	} catch (e) {
		return {}
	}
}

function writeAskedMap(map) {
	try {
		uni.setStorageSync(ASK_COOLDOWN_KEY, map)
	} catch (e) {
		// 忽略
	}
}

function wxRequestSubscribe(tmplIds) {
	return new Promise((resolve) => {
		wx.requestSubscribeMessage({
			tmplIds,
			success: (res) => resolve(res || {}),
			fail: () => resolve({})
		})
	})
}

/**
 * 按用途 key 请求订阅授权。必须在用户点击事件的同步调用链里触发（微信限制），
 * 所以调用方不要在它前面 await 别的网络请求 —— 本函数内部只用缓存的 config。
 * @param {string[]} keys  SUBSCRIBE_KEYS 里的值
 * @param {{ force?: boolean }} [opts] force=true 跳过 24h 冷却（比如用户主动点「开启提醒」）
 * @returns {Promise<{ asked: boolean, accepted: string[] }>}
 */
export async function requestSubscribe(keys = [], { force = false } = {}) {
	const none = { asked: false, accepted: [] }
	if (!isMpWeixin() || !keys.length) return none
	const cfg = configCache
	if (!cfg || !cfg.configured) return none
	const templates = cfg.templates || {}
	const asked = readAskedMap()
	const now = Date.now()
	const wanted = []
	keys.forEach((k) => {
		const id = templates[k]
		if (!id) return
		if (!force && asked[k] && now - asked[k] < ASK_COOLDOWN) return
		wanted.push({ key: k, id })
	})
	if (!wanted.length) return none
	// 微信一次最多 3 个模板
	const batch = wanted.slice(0, 3)
	const res = await wxRequestSubscribe(batch.map((w) => w.id))
	batch.forEach((w) => {
		asked[w.key] = now
	})
	writeAskedMap(asked)
	const accepted = batch.filter((w) => res[w.id] === 'accept').map((w) => w.id)
	if (accepted.length) {
		reportSubscribe(accepted).catch(() => undefined)
		if (configCache) {
			configCache.grants = configCache.grants || {}
			batch.forEach((w) => {
				if (res[w.id] === 'accept') configCache.grants[w.key] = (configCache.grants[w.key] || 0) + 1
			})
		}
	}
	return { asked: true, accepted }
}

/** 某用途是否有模板可用（用来决定要不要显示「开启提醒」入口） */
export function hasSubscribeTemplate(key) {
	return !!(configCache && configCache.configured && configCache.templates && configCache.templates[key])
}
