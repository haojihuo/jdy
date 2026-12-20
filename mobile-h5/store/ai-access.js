/**
 * 当前这个人能不能用 AI、能用到哪一步。所有 AI 入口（首页卡片、底部中间按钮、工作台、我的、权限页）都读这里。
 *
 *   read  能看、能问数；write 能搭建系统、生成报告
 *   R1（2026-12-17）起分开看「管理员权限配置 → AI 应用权限」各项（/acl/me 的 apps）：
 *   canUse 有任何一项 AI 功能；canBuild AI 生成系统可编辑；canInsight 能问数；canInsightReport 能生成报告；canSurvey 能管问卷。
 *   旧服务没有 apps 时按原来的 read / write 算。
 *
 * 取不到就当没有权限：入口先不显示，等取到再出来，不让人点进去撞墙。
 */
import { reactive } from 'vue'
import { fetchAiAccess, fetchAiQuota } from '@/api/ai.js'
import { getStorageJSON, setStorageJSON, removeStorage } from '@/utils/core/storage.js'
import { onSessionReset, useUserStore } from '@/store/user.js'
import { useUiModeStore } from '@/store/ui-mode.js'

/**
 * 上次的结果按人记着，冷启动时入口不闪（主人对不上就不用）。
 * R1 复测 F5：缓存只在 5 分钟内有效；过期或没有时间戳的老缓存不用，入口等 /acl/me 回来再显示，
 * 免得权限收回后冷启动还先露出入口。
 */
const CACHE_KEY = 'app_ai_access'
const FRESH_MS = 60 * 1000
const CACHE_TTL_MS = 5 * 60 * 1000

const state = reactive({ owner: '', known: false, read: false, write: false, insight: false, report: false, survey: false, checkedAt: 0 })
let inflight = null

function apply(owner, can, checkedAt, apps) {
	state.owner = owner
	state.known = true
	if (apps && typeof apps === 'object') {
		state.write = apps.studio === 'edit'
		state.insight = apps.insight === 'view' || apps.insight === 'edit'
		state.report = apps.insight === 'edit'
		state.survey = apps.survey === true
		state.read = apps.studio === 'view' || state.write || state.insight || apps.tools === true
	} else if (can && typeof can === 'object') {
		state.read = can.read === true
		state.write = can.write === true
		state.insight = can.insight ?? state.read
		state.report = can.report ?? state.write
		state.survey = can.survey ?? true
	} else {
		// 明确没有权限（403）：全部收起
		Object.assign(state, { read: false, write: false, insight: false, report: false, survey: false })
	}
	state.checkedAt = checkedAt
}

function reset() {
	Object.assign(state, { owner: '', known: false, read: false, write: false, insight: false, report: false, survey: false, checkedAt: 0 })
	inflight = null
}

onSessionReset(reset)

function restore(owner) {
	const saved = getStorageJSON(CACHE_KEY, null)
	if (saved && saved.owner === owner && typeof saved.savedAt === 'number' && Date.now() - saved.savedAt < CACHE_TTL_MS) {
		apply(owner, saved, 0)
	}
}

/** 查一次权限（一分钟内查过就不再查），能用 AI 的顺带刷新点数。永不 reject */
export function ensureAiAccess({ force = false } = {}) {
	const userStore = useUserStore()
	const owner = userStore.sessionOwner
	if (!userStore.token || !owner) return Promise.resolve(false)
	if (state.owner !== owner) {
		reset()
		restore(owner)
	}
	if (!force && state.checkedAt && Date.now() - state.checkedAt < FRESH_MS) return Promise.resolve(state.read)
	if (inflight) return inflight
	const job = fetchAiAccess()
		.then((data) => {
			if (useUserStore().sessionOwner !== owner) return false
			apply(owner, data?.can, Date.now(), data?.apps)
			setStorageJSON(CACHE_KEY, { owner, savedAt: Date.now(), read: state.read, write: state.write, insight: state.insight, report: state.report, survey: state.survey })
			if (state.read) {
				fetchAiQuota()
					.then((q) => {
						if (useUserStore().sessionOwner === owner) useUiModeStore().applyAiQuota(q)
					})
					.catch(() => undefined)
			}
			return state.read
		})
		.catch((e) => {
			// 明确说没权限就收起入口；网络不好时沿用上次查到的
			if (e?.statusCode === 403 && useUserStore().sessionOwner === owner) {
				apply(owner, null, Date.now())
				removeStorage(CACHE_KEY)
			}
			return state.read
		})
		.finally(() => {
			if (inflight === job) inflight = null
		})
	inflight = job
	return job
}

export function useAiAccessStore() {
	return {
		/** 权限已经查清楚了（true 之后 canUse=false 才表示真的没有） */
		get known() {
			return state.known
		},
		get canUse() {
			return state.read
		},
		get canBuild() {
			return state.write
		},
		/** R1：AI 问数（提问） */
		get canInsight() {
			return state.insight
		},
		/** R1：AI 问数生成报告 */
		get canInsightReport() {
			return state.report
		},
		/** R1：问卷管理 */
		get canSurvey() {
			return state.survey
		}
	}
}
