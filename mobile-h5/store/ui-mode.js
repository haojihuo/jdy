import { reactive } from 'vue'
import { getStorage, setStorage } from '@/utils/core/storage.js'
import { onSessionReset } from '@/store/user.js'

const LARGE_FONT_KEY = 'app_ui_large_font'

/**
 * AI 点数、搭建会话都只放内存，只来自服务端：
 *  - 取不到就是 null / 空，界面不显示数字（以前写死过 1,860 点和假套餐名）；
 *  - 不写本地存储，换人登录不会看到上一个人的。
 */
const state = reactive({
	/** 是否开启简易大字版（适老/一线巡检模式）：开启后 TabBar 切换为 4 栏（首页/工作/消息/我的），字号与触控区放大 */
	largeFontMode: getStorage(LARGE_FONT_KEY, '0') === '1',
	/** 中央 AI 动作抽屉是否展开 */
	aiSheetVisible: false,
	/** AI 点数；null = 还没取到 */
	aiPoints: null,
	/** 首页「AI 智造动态」的会话 */
	buildSessions: []
})

onSessionReset(() => {
	state.aiSheetVisible = false
	state.aiPoints = null
	state.buildSessions = []
})

function roundPoints(n) {
	return Math.round(Number(n) || 0).toLocaleString('zh-CN')
}

export function useUiModeStore() {
	return {
		state,

		get largeFontMode() {
			return state.largeFontMode
		},
		get aiSheetVisible() {
			return state.aiSheetVisible
		},
		get aiPoints() {
			return state.aiPoints
		},
		/** 「剩余 120 点」这类文案；没取到返回 '' */
		get aiPointsText() {
			if (!state.aiPoints) return ''
			return state.aiPoints.unlimited ? '点数不限' : `剩余 ${roundPoints(state.aiPoints.balance)} 点`
		},
		get buildSessions() {
			return state.buildSessions
		},

		setLargeFontMode(enabled) {
			state.largeFontMode = !!enabled
			setStorage(LARGE_FONT_KEY, state.largeFontMode ? '1' : '0')
		},

		toggleLargeFontMode() {
			this.setLargeFontMode(!state.largeFontMode)
			return state.largeFontMode
		},

		openAiSheet() {
			state.aiSheetVisible = true
		},

		closeAiSheet() {
			state.aiSheetVisible = false
		},

		/**
		 * 用 ai-service 的真实额度摘要（GET ai-generator/quota）刷新点数状态，
		 * 首页 / 我的 / 工作 / Tab 抽屉上的余额都读这里。unlimited 时 balance 为 null（显示「不限」）。
		 * @param {object} quota  { limit, used, remaining, unlimited, resets_at_label, percent, ... }
		 * @param {string} [planName]
		 */
		applyAiQuota(quota, planName) {
			if (!quota || typeof quota !== 'object') return
			const unlimited = !!quota.unlimited
			const used = Number(quota.used || 0)
			const limit = unlimited ? null : Number(quota.limit || 0)
			state.aiPoints = {
				unlimited,
				balance: unlimited ? null : Math.max(0, Number(quota.remaining >= 0 ? quota.remaining : limit - used)),
				monthlyLimit: limit,
				monthlyUsed: used,
				percent: Number(quota.percent || 0),
				resetsAt: quota.resets_at_label || '',
				planName: planName || state.aiPoints?.planName || '',
				inPlan: quota.in_plan !== false,
				enforced: !!quota.enforced,
				syncedAt: Date.now()
			}
		},

		prependBuildSession(session) {
			state.buildSessions = [session, ...state.buildSessions.filter((s) => s.id !== session.id)]
		},

		/** 用服务端真实会话列表整体替换（首页「AI 智造动态」读这里） */
		replaceBuildSessions(list) {
			state.buildSessions = Array.isArray(list) ? list : []
		}
	}
}
