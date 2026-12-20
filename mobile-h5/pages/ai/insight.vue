<template>
	<view class="ins" :class="{ 'ins--large': largeFontMode, 'ins--pre': introPhase === 'rise', 'ins--reveal': introPhase === 'recede' }">
		<ai-gate name="用 AI 问数" />
		<!-- 入场：海浪自底向上漫过整屏，再退潮依次露出内容 -->
		<view v-if="introPhase !== 'done'" class="intro" :class="{ 'intro--recede': introPhase === 'recede' }">
			<view class="intro-liquid">
				<view class="intro-wave intro-wave--back" />
				<view class="intro-wave intro-wave--front" />
				<view class="intro-wave intro-wave--bottom" />
				<view class="intro-body" />
			</view>
			<view class="intro-center">
				<view class="intro-orb">
					<view class="intro-orb-ring" />
					<app-icon name="chart-bar" :size="72" color="#fff" :stroke-width="2.2" />
				</view>
				<text class="intro-title">AI 问数</text>
				<text class="intro-sub">{{ systemName ? `正在连接「${systemName}」的数据…` : '正在连接企业数据…' }}</text>
			</view>
		</view>

		<app-nav-bar title="AI 问数" :subtitle="systemName || '选择一个系统'" background="#f4f6fb" :fallback-url="'/pages/home/index'">
			<template #right>
				<view class="nav-btns">
					<view v-if="turns.length" class="nav-btn" @click="newChat">
						<app-icon name="plus" :size="22" color="#2b6eff" :stroke-width="2.6" />
						<text class="nav-btn-text">新对话</text>
					</view>
					<view class="nav-btn" @click="pickSystem">
						<text class="nav-btn-text">切换 ▾</text>
					</view>
				</view>
			</template>
		</app-nav-bar>

		<scroll-view scroll-y class="ins-scroll" :scroll-into-view="scrollTarget" scroll-with-animation>
			<view class="ins-body">
				<!-- 没加载出来 / 没有可问的系统 -->
				<view v-if="systemsError" class="welcome">
					<view class="welcome-card welcome-card--empty">
						<text class="welcome-title">没有加载出来</text>
						<text class="welcome-desc">{{ systemsError }}</text>
						<view class="welcome-btn" @click="loadSystems"><text class="welcome-btn-text">重试</text></view>
					</view>
				</view>
				<view v-else-if="systemsLoaded && !systems.length" class="welcome">
					<view class="welcome-card welcome-card--empty">
						<view class="welcome-orb" />
						<text class="welcome-title">还没有可以问数的系统</text>
						<text class="welcome-desc">{{ aiAccess.canBuild ? '用「AI 搭建系统」搭好并发布的系统，才能在这里问数。先搭一套，发布后回来就能问。' : '用 AI 搭建并发布的系统才能在这里问数。请联系企业管理员。' }}</text>
						<view v-if="aiAccess.canBuild" class="welcome-btn" @click="goBuild">
							<app-icon name="sparkles" :size="26" color="#0f766e" />
							<text class="welcome-btn-text">去 AI 搭建系统</text>
						</view>
					</view>
				</view>

				<!-- 欢迎 + 推荐问题 + 最近会话 -->
				<view v-else-if="!turns.length" class="welcome">
					<view class="welcome-card">
						<view class="welcome-orb" />
						<text class="welcome-title">你好，我是津点云数据分析师</text>
						<text class="welcome-desc">想知道「{{ systemName || '…' }}」里的什么数，直接打字问就行。{{ aiAccess.canBuild ? '问完还能生成报告。' : '' }}</text>
						<view class="welcome-tags">
							<text class="welcome-tag">{{ system ? `${system.forms} 张表单` : '载入中' }}</text>
							<text class="welcome-tag">能看到数是怎么来的</text>
						</view>
					</view>
					<text class="sug-title">猜你想问</text>
					<view
						v-for="(q, qi) in suggestions"
						:key="q"
						class="sug"
						:style="{ 'animation-delay': (0.42 + qi * 0.08) + 's' }"
						@click="ask(q)"
					>
						<app-icon class="sug-icon" name="sparkles" :size="26" color="#00b894" />
						<text class="sug-text">{{ q }}</text>
					</view>

					<view v-if="recentSessions.length" class="recent">
						<view class="recent-head">
							<text class="sug-title sug-title--tight">最近的对话</text>
						</view>
						<view v-for="s in recentSessions" :key="s.id" class="recent-item" @click="openSession(s.id)" @longpress="removeSession(s)">
							<app-icon name="message-square" :size="26" color="#64748b" />
							<view class="recent-body">
								<text class="recent-title">{{ s.title }}</text>
								<text class="recent-meta">{{ s.turn_count }} 轮 · {{ formatRelativeTime(s.last_active_at || s.created_at) }}</text>
							</view>
							<app-icon name="chevron-right" :size="26" color="#cbd5e1" />
						</view>
					</view>
				</view>

				<!-- 会话 -->
				<template v-for="t in turns" :key="t.key">
					<view :id="`q-${t.key}`" class="msg msg--user">
						<view class="msg-bubble">
							<text class="msg-text">{{ t.question }}</text>
						</view>
					</view>

					<view class="msg">
						<view class="msg-avatar" :class="{ 'msg-avatar--live': t.status === 'running' }"><text class="msg-avatar-text">AI</text></view>
						<view class="msg-bubble">
							<!-- 模式 / 范围 -->
							<view v-if="t.intent || t.scopeLabel" class="meta-row">
								<text v-if="t.intent" class="meta-chip">{{ t.intent.label || t.intent.kind }}</text>
								<text v-if="t.scopeLabel" class="meta-chip meta-chip--muted">{{ t.scopeLabel }}</text>
								<text v-if="t.durationMs" class="meta-chip meta-chip--muted">{{ (t.durationMs / 1000).toFixed(1) }}s</text>
							</view>

							<!-- 取数步骤 -->
							<view v-if="t.steps.length || t.status === 'running'" class="think" @click="t.stepsOpen = !t.stepsOpen">
								<view class="think-head">
									<text class="think-title">{{ stepsTitle(t) }}</text>
									<text class="think-toggle">{{ t.stepsOpen ? '收起' : '展开' }}</text>
								</view>
								<view v-if="t.stepsOpen || t.status === 'running'" class="think-list">
									<view v-for="(st, i) in t.steps" :key="i" class="think-step" :class="`think-step--${st.status}`">
										<view class="think-dot" />
										<view class="think-body">
											<text class="think-step-title">{{ st.title }}</text>
											<text v-if="st.summary || st.error" class="think-step-detail">{{ st.error || st.summary }}</text>
										</view>
									</view>
									<view v-if="t.status === 'running' && !t.steps.length" class="think-step think-step--running">
										<view class="think-dot" />
										<view class="think-body"><text class="think-step-title">正在理解问题…</text></view>
									</view>
								</view>
							</view>

							<!-- 深度思考 -->
							<view v-if="t.reasoning" class="reason" @click="t.thinkOpen = !t.thinkOpen">
								<view class="reason-head">
									<app-icon name="lightbulb" :size="22" color="#7c3aed" />
									<text class="reason-title">深度思考</text>
									<app-icon :name="t.thinkOpen ? 'chevron-up' : 'chevron-down'" :size="22" color="#94a3b8" />
								</view>
								<text class="reason-text" :class="{ 'reason-text--clamp': !t.thinkOpen }">{{ t.reasoning }}</text>
							</view>

							<!-- 回答 -->
							<view v-if="t.answerBody || (t.status === 'running' && t.answer)" class="answer">
								<ai-answer :markdown="t.answerBody" :streaming="t.status === 'running'" :large="largeFontMode" />
							</view>
							<view v-else-if="t.status === 'running'" class="answer-wait">
								<view class="answer-wait-dot" /><view class="answer-wait-dot" /><view class="answer-wait-dot" />
							</view>

							<!-- 口径 -->
							<view v-if="t.caliber" class="caliber">
								<view class="caliber-head">
									<app-icon name="info" :size="22" color="#0e7490" />
									<text class="caliber-title">口径</text>
								</view>
								<text class="caliber-text">{{ t.caliber }}</text>
							</view>

							<!-- 失败 / 取消 -->
							<view v-if="t.status === 'failed'" class="fail">
								<app-icon name="alert-circle" :size="24" color="#b91c1c" />
								<text class="fail-text">{{ t.error || '查询失败，请换个问法再试' }}</text>
							</view>
							<text v-else-if="t.status === 'cancelled'" class="cancel-text">已停止，以上是停止前查到的内容。</text>

							<!-- 操作 -->
							<view v-if="t.status === 'running'" class="res-actions">
								<view class="res-act res-act--ghost" @click="stop">
									<app-icon name="stop-circle" :size="26" color="#334155" />
									<text class="res-act-ghost-text">停止</text>
								</view>
							</view>
							<view v-else-if="t.status === 'done' && t.id" class="res-actions">
								<view v-if="aiAccess.canBuild" class="res-act" :class="{ 'res-act--disabled': t.report && t.report.status !== 'failed' }" @click="genReport(t)">
									<app-icon name="file-text" :size="26" color="#fff" />
									<text class="res-act-text">{{ t.report && t.report.status !== 'failed' ? '报告已在生成' : '生成报告' }}</text>
								</view>
								<view class="res-act res-act--ghost" @click="copyAnswer(t)">
									<text class="res-act-ghost-text">复制结论</text>
								</view>
							</view>

							<!-- 追问 -->
							<view v-if="t.status === 'done' && t.followUps.length" class="follow">
								<view v-for="f in t.followUps" :key="f" class="follow-item" @click="ask(f)">
									<text class="follow-text">{{ f }}</text>
								</view>
							</view>

							<!-- 报告生成进度 -->
							<view v-if="t.report" class="rep">
								<view v-if="t.report.status !== 'done' && t.report.status !== 'failed'" class="rep-bar"><view class="rep-bar-fill rep-bar-fill--indeterminate" /></view>
								<text class="rep-text" :class="{ 'rep-text--fail': t.report.status === 'failed' }">{{ reportStatusText(t.report) }}</text>
								<view v-if="t.report.status === 'done'" class="rep-done" @click="openReport(t.report.id)">
									<text class="rep-done-title">{{ t.report.title }}</text>
									<text class="rep-done-sub">点击在线预览 {{ '>' }}</text>
								</view>
							</view>
						</view>
					</view>
				</template>
				<view id="ins-bottom" class="ins-bottom" />
			</view>
		</scroll-view>

		<search-picker v-model:visible="pickerOpen" title="要问哪个系统" placeholder="输入系统名称" :items="pickerItems" :value="systemId" @select="useSystem" />

		<view class="composer">
			<input
				v-model="input"
				class="composer-input"
				type="text"
				:placeholder="busy ? 'AI 正在查数…' : system ? `问「${systemName}」点什么，例如：本月异常单按车间分布` : '请先选择系统'"
				:disabled="busy || !system"
				confirm-type="send"
				@confirm="send"
			/>
			<view class="composer-send" :class="{ 'composer-send--disabled': !input.trim() || busy || !system }" @click="send">
				<app-icon name="arrow-up" :size="34" color="#fff" :stroke-width="2.6" />
			</view>
		</view>
	</view>
</template>

<script setup>
import { ref, computed, nextTick, onUnmounted } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import SearchPicker from '@/components/search-picker/search-picker.vue'
import { useAiAccessStore } from '@/store/ai-access.js'
import AiGate from '@/components/ai-gate/ai-gate.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { getStorage, setStorage } from '@/utils/core/storage.js'
import {
	fetchInsightSystems,
	fetchInsightSemantics,
	fetchInsightSessions,
	createInsightSession,
	fetchInsightSession,
	deleteInsightSession,
	fetchInsightTurn,
	fetchInsightTurns,
	askInsight,
	cancelInsightTurn,
	streamInsight,
	createInsightReport,
	fetchInsightReport
} from '@/api/insight.js'
import { isQuotaError, showQuotaModal } from '@/api/ai.js'
import { formatRelativeTime, sleep } from '@/utils/ai/studio.js'
import { splitTrailingCaliber } from '@/utils/ai/markdown.js'

const uiStore = useUiModeStore()
const aiAccess = useAiAccessStore()
const largeFontMode = computed(() => uiStore.largeFontMode)

const SYSTEM_KEY = 'ai_insight_system_id'

// ---------- 系统 ----------

const systems = ref([])
const systemsLoaded = ref(false)
const systemId = ref(Number(getStorage(SYSTEM_KEY, 0)) || 0)
const system = computed(() => systems.value.find((s) => s.system_app_id === systemId.value) || null)
const systemName = computed(() => (system.value ? system.value.name : ''))
const systemsError = ref('')
const semantics = ref([])
const pickerOpen = ref(false)
const pickerItems = computed(() => systems.value.map((s) => ({ label: s.name, value: s.system_app_id })))

/** 推荐问题只用中文名；服务端没给中文名就不拿内部编码凑数 */
const hasChinese = (text) => /[\u4e00-\u9fa5]/.test(String(text || ''))
const suggestions = computed(() => {
	const out = ['最近 7 天有什么异常需要我关注？']
	semantics.value
		.filter((f) => f.node_type !== 'group' && f.name)
		.slice(0, 3)
		.forEach((f, i) => {
			const dimension = (f.dimension_labels || []).find(hasChinese)
			const metric = (f.metric_labels || []).find(hasChinese)
			if (i === 0) out.push(`本月「${f.name}」一共多少条，和上月比有什么变化？`)
			else if (dimension) out.push(`最近 30 天「${f.name}」按${dimension}分别有多少？`)
			else if (metric) out.push(`本月「${f.name}」的${metric}合计是多少？`)
			else out.push(`最近 30 天「${f.name}」每天有多少条？`)
		})
	return out.slice(0, 4)
})

// ---------- 会话 / 轮次 ----------

const sessionId = ref(0)
const recentSessions = ref([])
const turns = ref([])
const input = ref('')
const busy = ref(false)
const scrollTarget = ref('')
let turnSeq = 0
let streamCtl = null
let aborted = false
let destroyed = false
const reportTimers = new Set()

const toast = (title) => uni.showToast({ title, icon: 'none', duration: 2200 })
const goBuild = () => uni.navigateTo({ url: '/pages/ai/build' })
const openReport = (id) => uni.navigateTo({ url: `/pages/ai/report-detail?id=${id}` })

let scrollTick = 0
const scrollBottom = (force = false) => {
	const now = Date.now()
	if (!force && now - scrollTick < 350) return
	scrollTick = now
	nextTick(() => {
		scrollTarget.value = ''
		nextTick(() => {
			scrollTarget.value = 'ins-bottom'
		})
	})
}

/** 服务端 turn → 页面视图 */
function toView(t, prev = {}) {
	const answer = String(t.answer_md || '')
	const split = t.status === 'done' ? splitTrailingCaliber(answer) : { body: answer, caliber: null }
	return {
		key: prev.key || `t${++turnSeq}`,
		id: t.id || prev.id || null,
		question: t.question || prev.question || '',
		status: t.status || 'done',
		intent: t.intent ? (typeof t.intent === 'string' ? { kind: t.intent, label: INTENT_LABEL[t.intent] || t.intent } : t.intent) : prev.intent || null,
		reasoning: String(t.reasoning || ''),
		steps: Array.isArray(t.steps) ? t.steps : [],
		answer,
		answerBody: split.body,
		caliber: split.caliber,
		followUps: Array.isArray(t.follow_ups) ? t.follow_ups : [],
		scopeLabel: t.scope_label || null,
		durationMs: t.duration_ms || null,
		error: t.error || null,
		stepsOpen: prev.stepsOpen || false,
		thinkOpen: prev.thinkOpen || false,
		report: prev.report || null
	}
}

const INTENT_LABEL = { chat: '闲聊', lookup: '快速查数', detail: '查明细', compare: '对比', analysis: '分析', report: '报告' }

const stepsTitle = (t) => {
	const done = t.steps.filter((s) => s.status === 'done').length
	const failed = t.steps.filter((s) => s.status === 'failed').length
	if (t.status === 'running') return t.steps.length ? `正在取数 · 已完成 ${done} 步` : '正在分析…'
	return `已完成 ${done} 步取数${failed ? `，${failed} 步失败` : ''}`
}

const reportStatusText = (r) => ({
	queued: '报告已排队，马上开始撰写…',
	running: 'AI 正在撰写报告，通常需要 1~3 分钟…',
	done: '报告已生成',
	failed: `报告生成失败：${r.error || '请稍后重试'}`
})[r.status] || ''

/** 把流式片段里的 step 合并进去（有 index 按 index，否则按「最后一条同标题的进行中」） */
function upsertStep(view, step) {
	if (!step) return
	const steps = view.steps
	if (step.index !== undefined && step.index !== null) {
		const i = steps.findIndex((s) => s.index === step.index)
		if (i >= 0) steps.splice(i, 1, { ...steps[i], ...step })
		else steps.push({ ...step })
		return
	}
	for (let i = steps.length - 1; i >= 0; i -= 1) {
		if (steps[i].title === step.title && steps[i].status === 'running') {
			steps.splice(i, 1, { ...steps[i], ...step })
			return
		}
	}
	steps.push({ ...step })
}

async function loadSystems() {
	systemsError.value = ''
	try {
		const list = await fetchInsightSystems()
		systems.value = Array.isArray(list) ? list : []
	} catch (error) {
		systems.value = []
		systemsError.value = (error && error.message) || '网络不太好，请重试'
	} finally {
		systemsLoaded.value = true
	}
	if (!systems.value.length) {
		systemId.value = 0
		return
	}
	if (!systems.value.some((s) => s.system_app_id === systemId.value)) systemId.value = systems.value[0].system_app_id
	setStorage(SYSTEM_KEY, String(systemId.value))
	await Promise.all([loadSemantics(), loadRecent()])
}

async function loadSemantics() {
	semantics.value = await fetchInsightSemantics(systemId.value).catch(() => [])
}

async function loadRecent() {
	const list = await fetchInsightSessions(systemId.value).catch(() => [])
	recentSessions.value = (Array.isArray(list) ? list : []).filter((s) => s.turn_count > 0).slice(0, 5)
}

const pickSystem = () => {
	if (!systems.value.length) {
		toast('还没有可以问数的系统')
		return
	}
	if (busy.value) {
		toast('等这一轮回答完再切换')
		return
	}
	pickerOpen.value = true
}

async function useSystem(id) {
	const target = systems.value.find((s) => s.system_app_id === id)
	if (!target) return
	systemId.value = id
	setStorage(SYSTEM_KEY, String(id))
	newChat()
	await Promise.all([loadSemantics(), loadRecent()])
	toast(`已切换到 ${target.name}`)
}

const newChat = () => {
	if (busy.value) return
	sessionId.value = 0
	turns.value = []
	loadRecent()
}

async function openSession(id) {
	if (busy.value) return
	try {
		const s = await fetchInsightSession(id)
		sessionId.value = s.id
		turns.value = (s.turns || []).map((t) => toView(t))
		scrollBottom(true)
	} catch (error) {
		toast((error && error.message) || '载入对话失败')
	}
}

const removeSession = (s) => {
	uni.showModal({
		title: '删除这段对话？',
		content: s.title,
		confirmColor: '#dc2626',
		success: async (res) => {
			if (!res.confirm) return
			try {
				await deleteInsightSession(s.id)
				if (sessionId.value === s.id) newChat()
				await loadRecent()
			} catch (error) {
				toast((error && error.message) || '删除失败')
			}
		}
	})
}

async function ensureSession(firstQuestion) {
	if (sessionId.value) return sessionId.value
	const s = await createInsightSession(systemId.value, firstQuestion.slice(0, 40))
	sessionId.value = s.id
	return s.id
}

const fail = (view, error, fallback) => {
	const message = (error && error.message) || fallback
	view.status = 'failed'
	view.error = message
	if (isQuotaError(error)) {
		showQuotaModal(error, '去看套餐') // G2：点数模式说清差几点
	}
}

/** 流式断了但知道 turn id：轮询单轮状态直到结束 */
/** 流还没吐出 turn 事件就断了：到会话里找这一问对应的最新轮次（服务端通常已经在跑） */
async function findRunningTurn(question) {
	if (!sessionId.value) return null
	for (let i = 0; i < 3; i++) {
		try {
			const list = await fetchInsightTurns(sessionId.value)
			const hit = (Array.isArray(list) ? list : []).slice().reverse().find((t) => t && String(t.question || '').trim() === question)
			if (hit) return hit
		} catch (e) {
			// 忽略，重试
		}
		await sleep(1500)
	}
	return null
}

async function pollTurn(view) {
	const deadline = Date.now() + 5 * 60 * 1000
	while (Date.now() < deadline && !aborted) {
		await sleep(2000)
		const t = await fetchInsightTurn(sessionId.value, view.id).catch(() => null)
		if (!t) continue
		Object.assign(view, toView(t, view))
		scrollBottom()
		if (t.status !== 'running') return
	}
}

async function ask(q) {
	const question = String(q || '').trim()
	if (!question || busy.value || !system.value) return
	busy.value = true
	aborted = false

	const view = toView({ question, status: 'running' })
	turns.value.push(view)
	const live = turns.value[turns.value.length - 1]
	scrollBottom(true)

	try {
		await ensureSession(question)
	} catch (error) {
		fail(live, error, '创建对话失败')
		busy.value = false
		return
	}

	let streamed = false
	try {
		streamCtl = streamInsight(sessionId.value, question, {
			onTurn: (p) => {
				live.id = p && p.turn_id ? p.turn_id : live.id
			},
			onIntent: (p) => {
				live.intent = p
			},
			onThinking: (delta) => {
				live.reasoning += delta
			},
			onStep: (step) => {
				upsertStep(live, step)
				scrollBottom()
			},
			onAnswer: (delta) => {
				live.answer += delta
				live.answerBody = live.answer
				scrollBottom()
			},
			onAnswerReset: () => {
				live.answer = ''
				live.answerBody = ''
			},
			onEvidence: (steps) => {
				if (Array.isArray(steps) && steps.length) live.steps = steps
			},
			onFollowUps: (items) => {
				live.followUps = items
			},
			onDone: (t) => {
				if (t) Object.assign(live, toView(t, live))
				else live.status = 'done'
			},
			onCancelled: (t) => {
				if (t) Object.assign(live, toView(t, live))
				live.status = 'cancelled'
			},
			onError: (message) => {
				live.status = 'failed'
				live.error = message
			}
		})
		streamed = await streamCtl.promise
	} catch (error) {
		if (!aborted && !live.id) {
			// 连 turn 事件都没收到就断了（域名前的 CDN 会攒着小块响应、攒久了掐断）：
			// 服务端多半已经在跑，去会话里找这一问的轮次接着轮询；找不到才算失败
			const recovered = error && error.statusCode >= 400 ? null : await findRunningTurn(question)
			if (recovered) {
				live.id = recovered.id
			} else {
				fail(live, error, '查询失败')
				busy.value = false
				streamCtl = null
				return
			}
		}
	} finally {
		streamCtl = null
	}

	// 流没走通（代理攒住 / 基础库不支持）：退化为非流式一次拿整轮
	if (!streamed && live.status === 'running' && !aborted && !live.id) {
		try {
			const t = await askInsight(sessionId.value, question)
			Object.assign(live, toView(t, live))
		} catch (error) {
			fail(live, error, '查询失败')
		}
	} else if (live.status === 'running' && !aborted) {
		// 流中途断了：按 turn id 轮询补齐
		await pollTurn(live)
		if (live.status === 'running') {
			live.status = 'failed'
			live.error = '等待超时，请稍后在「最近的对话」里查看'
		}
	}

	busy.value = false
	scrollBottom(true)
	loadRecent()
}

const send = () => {
	const q = input.value.trim()
	if (!q) return
	input.value = ''
	ask(q)
}

const stop = () => {
	const live = turns.value[turns.value.length - 1]
	if (!live || live.status !== 'running') return
	aborted = true
	if (streamCtl) streamCtl.abort()
	const finish = (t) => {
		if (t) Object.assign(live, toView(t, live))
		live.status = 'cancelled'
		busy.value = false
	}
	if (live.id) {
		cancelInsightTurn(sessionId.value, live.id).then(finish).catch(() => finish(null))
	} else {
		finish(null)
	}
}

const copyAnswer = (t) => {
	const text = String(t.answerBody || '')
		.replace(/```jdy:[a-z]+[\s\S]*?```/g, '')
		.replace(/[#*`>]/g, '')
		.replace(/\n{3,}/g, '\n\n')
		.trim()
	uni.setClipboardData({ data: text || t.question, success: () => toast('已复制') })
}

// ---------- 报告 ----------

async function genReport(t) {
	if (t.report && t.report.status !== 'failed') return
	if (!system.value) return
	try {
		const r = await createInsightReport({
			system_app_id: systemId.value,
			prompt: `围绕「${t.question}」出一份正式报告：给出关键数字、趋势与对比、原因分析和建议。`,
			session_id: sessionId.value || undefined
		})
		t.report = { id: r.id, title: r.title, status: r.status || 'queued', error: null }
		scrollBottom(true)
		pollReport(t)
	} catch (error) {
		if (isQuotaError(error)) {
			showQuotaModal(error, '去看套餐') // G2：点数模式说清差几点
			return
		}
		toast((error && error.message) || '创建报告失败')
	}
}

async function pollReport(t) {
	const deadline = Date.now() + 15 * 60 * 1000
	while (Date.now() < deadline && t.report && !destroyed) {
		const timer = {}
		await new Promise((resolve) => {
			timer.id = setTimeout(resolve, 3000)
			reportTimers.add(timer.id)
		})
		reportTimers.delete(timer.id)
		const r = await fetchInsightReport(t.report.id).catch(() => null)
		if (!r) continue
		t.report = { id: r.id, title: r.title, status: r.status, error: r.error }
		if (r.status === 'done') {
			toast('报告已生成')
			scrollBottom(true)
			return
		}
		if (r.status === 'failed') return
	}
}

// ---------- 入场动画 ----------

const introPhase = ref('rise')
const introTimers = []
const INTRO_RISE_MS = 1050
const INTRO_RECEDE_MS = 900

const runIntro = (afterDone) => {
	introTimers.push(
		setTimeout(() => {
			introPhase.value = 'recede'
		}, INTRO_RISE_MS)
	)
	introTimers.push(
		setTimeout(() => {
			introPhase.value = 'done'
			if (typeof afterDone === 'function') afterDone()
		}, INTRO_RISE_MS + INTRO_RECEDE_MS)
	)
}

onUnmounted(() => {
	introTimers.forEach((t) => clearTimeout(t))
	reportTimers.forEach((t) => clearTimeout(t))
	destroyed = true
	aborted = true
	if (streamCtl) streamCtl.abort()
})

onLoad(async (query) => {
	const q = query && query.q ? decodeURIComponent(query.q) : ''
	const wantSession = Number(query && query.session) || 0
	const loading = loadSystems()
	runIntro(async () => {
		await loading
		if (wantSession) await openSession(wantSession)
		if (q && system.value) ask(q)
	})
})
</script>

<style scoped>
.ins {
	height: 100vh;
	background: #f4f6fb;
	display: flex;
	flex-direction: column;
}

/* ===== 入场海浪 ===== */
.intro {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 960;
	overflow: hidden;
}

.intro-liquid {
	position: absolute;
	left: 0;
	right: 0;
	top: -320rpx;
	height: calc(100% + 640rpx);
	transform: translateY(100%);
	animation: intro-rise 0.72s cubic-bezier(0.65, 0, 0.3, 1) forwards;
}

.intro--recede .intro-liquid {
	animation: intro-recede 0.9s cubic-bezier(0.7, 0, 0.6, 1) forwards;
}

.intro-body {
	position: absolute;
	left: 0;
	right: 0;
	top: 120rpx;
	bottom: 120rpx;
	background: linear-gradient(180deg, #0f766e 0%, #00b894 48%, #2bd4bd 100%);
}

.intro-wave {
	position: absolute;
	left: 50%;
	width: 1700rpx;
	height: 1700rpx;
	margin-left: -850rpx;
	border-radius: 42%;
}

.intro-wave--front {
	top: 90rpx;
	background: #0f766e;
	animation: intro-slosh 3.2s linear infinite;
}

.intro-wave--back {
	top: 50rpx;
	background: rgba(15, 118, 110, 0.5);
	animation: intro-slosh 4.6s linear infinite reverse;
}

.intro-wave--bottom {
	bottom: 90rpx;
	background: #2bd4bd;
	animation: intro-slosh 3.6s linear infinite reverse;
}

.intro-center {
	position: absolute;
	left: 0;
	right: 0;
	top: 36%;
	display: flex;
	flex-direction: column;
	align-items: center;
	opacity: 0;
	animation: intro-center-in 0.5s ease-out 0.42s forwards;
}

.intro--recede .intro-center {
	animation: intro-center-out 0.32s ease-in forwards;
}

.intro-orb {
	position: relative;
	width: 144rpx;
	height: 144rpx;
	border-radius: 50%;
	background: rgba(255, 255, 255, 0.16);
	border: 2rpx solid rgba(255, 255, 255, 0.45);
	display: flex;
	align-items: center;
	justify-content: center;
	box-shadow: 0 16rpx 40rpx rgba(4, 60, 55, 0.3);
}

.intro-orb-ring {
	position: absolute;
	left: 50%;
	top: 50%;
	width: 144rpx;
	height: 144rpx;
	margin: -72rpx 0 0 -72rpx;
	border-radius: 50%;
	border: 3rpx solid rgba(255, 255, 255, 0.7);
	animation: intro-ring 1.4s ease-out infinite;
}

.intro-title {
	margin-top: 28rpx;
	font-size: 44rpx;
	font-weight: 800;
	color: #fff;
	letter-spacing: 4rpx;
}

.intro-sub {
	margin-top: 12rpx;
	font-size: 24rpx;
	color: rgba(255, 255, 255, 0.85);
}

@keyframes intro-rise {
	from { transform: translateY(100%); }
	to { transform: translateY(0); }
}

@keyframes intro-recede {
	from { transform: translateY(0); }
	to { transform: translateY(100%); }
}

@keyframes intro-slosh {
	from { transform: rotate(0deg); }
	to { transform: rotate(360deg); }
}

@keyframes intro-center-in {
	from { opacity: 0; transform: translateY(40rpx) scale(0.92); }
	to { opacity: 1; transform: translateY(0) scale(1); }
}

@keyframes intro-center-out {
	from { opacity: 1; transform: translateY(0) scale(1); }
	to { opacity: 0; transform: translateY(-30rpx) scale(0.96); }
}

@keyframes intro-ring {
	0% { transform: scale(1); opacity: 0.8; }
	100% { transform: scale(1.7); opacity: 0; }
}

.ins--pre .welcome,
.ins--pre .composer {
	opacity: 0;
}

.ins--reveal .welcome-card {
	animation: ins-reveal 0.55s cubic-bezier(0.22, 1, 0.36, 1) 0.18s both;
}

.ins--reveal .sug-title {
	animation: ins-reveal 0.55s cubic-bezier(0.22, 1, 0.36, 1) 0.34s both;
}

.ins--reveal .sug {
	animation: ins-reveal 0.55s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.ins--reveal .recent,
.ins--reveal .composer {
	animation: ins-reveal 0.55s cubic-bezier(0.22, 1, 0.36, 1) 0.7s both;
}

@keyframes ins-reveal {
	from { opacity: 0; transform: translateY(36rpx); }
	to { opacity: 1; transform: translateY(0); }
}

/* ===== 导航 ===== */
.nav-btns {
	display: flex;
	flex-direction: row;
	gap: 10rpx;
}

.nav-btn {
	padding: 6rpx 16rpx;
	border-radius: 999rpx;
	background: #eff6ff;
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 4rpx;
}

.nav-btn-text {
	font-size: 22rpx;
	color: #2b6eff;
	font-weight: 600;
}

.ins-scroll {
	flex: 1;
	min-height: 0;
}

.ins-body {
	padding: 10rpx 28rpx 30rpx;
}

/* ===== 欢迎 ===== */
.welcome-card {
	position: relative;
	overflow: hidden;
	border-radius: 32rpx;
	padding: 40rpx 32rpx;
	background: linear-gradient(135deg, #0f766e 0%, #00b894 50%, #38d9c6 100%);
	box-shadow: 0 16rpx 36rpx rgba(0, 184, 148, 0.3);
}

.welcome-orb {
	position: absolute;
	right: -70rpx;
	bottom: -90rpx;
	width: 260rpx;
	height: 260rpx;
	border-radius: 50%;
	background: radial-gradient(circle, rgba(255, 255, 255, 0.4), rgba(255, 255, 255, 0) 70%);
}

.welcome-title {
	display: block;
	font-size: 36rpx;
	font-weight: 800;
	color: #fff;
}

.welcome-desc {
	display: block;
	margin-top: 12rpx;
	font-size: 24rpx;
	color: rgba(255, 255, 255, 0.88);
	line-height: 1.6;
}

.welcome-tags {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 10rpx;
	margin-top: 18rpx;
}

.welcome-tag {
	padding: 6rpx 14rpx;
	border-radius: 999rpx;
	background: rgba(255, 255, 255, 0.2);
	font-size: 20rpx;
	color: #fff;
}

.welcome-btn {
	margin-top: 24rpx;
	align-self: flex-start;
	display: inline-flex;
	flex-direction: row;
	align-items: center;
	gap: 8rpx;
	padding: 16rpx 28rpx;
	border-radius: 999rpx;
	background: #fff;
}

.welcome-btn-text {
	font-size: 25rpx;
	color: #0f766e;
	font-weight: 700;
}

.sug-title {
	display: block;
	margin: 28rpx 0 12rpx;
	font-size: 26rpx;
	font-weight: 700;
	color: #0f172a;
}

.sug-title--tight {
	margin: 0;
}

.sug {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 20rpx 22rpx;
	border-radius: 20rpx;
	background: #fff;
	margin-bottom: 12rpx;
	border: 1rpx solid #eef2f7;
}

.sug-icon {
	margin-right: 14rpx;
}

.sug-text {
	font-size: 26rpx;
	color: #334155;
	flex: 1;
}

.recent {
	margin-top: 28rpx;
	background: #fff;
	border-radius: 24rpx;
	padding: 22rpx 24rpx 8rpx;
	border: 1rpx solid #eef2f7;
}

.recent-head {
	margin-bottom: 8rpx;
}

.recent-item {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 14rpx;
	padding: 18rpx 0;
	border-top: 1rpx solid #f1f5f9;
}

.recent-body {
	flex: 1;
	min-width: 0;
}

.recent-title {
	display: block;
	font-size: 25rpx;
	color: #0f172a;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.recent-meta {
	display: block;
	margin-top: 2rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

/* ===== 对话 ===== */
.msg {
	display: flex;
	flex-direction: row;
	margin-bottom: 24rpx;
}

.msg--user {
	justify-content: flex-end;
}

.msg-avatar {
	width: 60rpx;
	height: 60rpx;
	border-radius: 20rpx;
	background: linear-gradient(135deg, #00b894, #38d9c6);
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 14rpx;
	flex-shrink: 0;
}

.msg-avatar--live {
	animation: avatar-glow 1.4s ease-in-out infinite;
}

@keyframes avatar-glow {
	0%, 100% { box-shadow: 0 0 0 0 rgba(0, 184, 148, 0.4); }
	50% { box-shadow: 0 0 0 10rpx rgba(0, 184, 148, 0); }
}

.msg-avatar-text {
	font-size: 22rpx;
	color: #fff;
	font-weight: 800;
}

.msg-bubble {
	flex: 1;
	min-width: 0;
	background: #fff;
	border-radius: 8rpx 26rpx 26rpx 26rpx;
	padding: 20rpx 22rpx;
	box-shadow: 0 4rpx 14rpx rgba(15, 23, 42, 0.04);
}

.msg--user .msg-bubble {
	flex: none;
	max-width: 80%;
	background: linear-gradient(135deg, #00b894, #0ea5a0);
	border-radius: 26rpx 8rpx 26rpx 26rpx;
}

.msg-text {
	display: block;
	font-size: 27rpx;
	color: #0f172a;
	line-height: 1.6;
}

.msg--user .msg-text {
	color: #fff;
}

.meta-row {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 8rpx;
	margin-bottom: 10rpx;
}

.meta-chip {
	padding: 4rpx 14rpx;
	border-radius: 999rpx;
	background: #ecfeff;
	font-size: 20rpx;
	color: #0e7490;
	font-weight: 600;
}

.meta-chip--muted {
	background: #f1f5f9;
	color: #64748b;
	font-weight: 500;
}

.think {
	border-radius: 16rpx;
	background: #f8fafc;
	padding: 14rpx 18rpx;
	margin-bottom: 12rpx;
}

.think-head {
	display: flex;
	flex-direction: row;
	justify-content: space-between;
}

.think-title {
	font-size: 22rpx;
	color: #64748b;
	font-weight: 600;
}

.think-toggle {
	font-size: 20rpx;
	color: #2b6eff;
}

.think-list {
	margin-top: 12rpx;
	display: flex;
	flex-direction: column;
	gap: 12rpx;
}

.think-step {
	display: flex;
	flex-direction: row;
}

.think-dot {
	width: 14rpx;
	height: 14rpx;
	border-radius: 50%;
	background: #e2e8f0;
	margin-right: 12rpx;
	margin-top: 8rpx;
	flex-shrink: 0;
}

.think-step--done .think-dot { background: #22c55e; }
.think-step--failed .think-dot { background: #f87171; }
.think-step--running .think-dot { background: #00b894; animation: pulse 1s ease-in-out infinite; }

@keyframes pulse {
	0%, 100% { transform: scale(1); }
	50% { transform: scale(1.5); opacity: 0.6; }
}

.think-body { flex: 1; min-width: 0; }

.think-step-title {
	display: block;
	font-size: 23rpx;
	color: #94a3b8;
}

.think-step--done .think-step-title { color: #334155; }
.think-step--failed .think-step-title { color: #b91c1c; }
.think-step--running .think-step-title { color: #00b894; }

.think-step-detail {
	display: block;
	font-size: 20rpx;
	color: #94a3b8;
	margin-top: 2rpx;
}

.reason {
	margin-bottom: 12rpx;
}

.reason-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 6rpx;
}

.reason-title {
	flex: 1;
	font-size: 21rpx;
	color: #7c3aed;
	font-weight: 700;
}

.reason-text {
	display: block;
	margin-top: 8rpx;
	font-size: 22rpx;
	color: #64748b;
	line-height: 1.6;
	white-space: pre-wrap;
}

.reason-text--clamp {
	display: -webkit-box;
	-webkit-box-orient: vertical;
	-webkit-line-clamp: 2;
	overflow: hidden;
	white-space: normal;
}

.answer {
	margin-top: 4rpx;
}

.answer-wait {
	display: flex;
	flex-direction: row;
	gap: 8rpx;
	padding: 10rpx 4rpx;
}

.answer-wait-dot {
	width: 14rpx;
	height: 14rpx;
	border-radius: 50%;
	background: #94a3b8;
	animation: wait-bounce 1.2s ease-in-out infinite;
}

.answer-wait-dot:nth-child(2) { animation-delay: 0.15s; }
.answer-wait-dot:nth-child(3) { animation-delay: 0.3s; }

@keyframes wait-bounce {
	0%, 80%, 100% { transform: translateY(0); opacity: 0.5; }
	40% { transform: translateY(-8rpx); opacity: 1; }
}

.caliber {
	margin-top: 14rpx;
	border-radius: 16rpx;
	background: #ecfeff;
	padding: 14rpx 18rpx;
	border: 1rpx solid #a5f3fc;
}

.caliber-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 6rpx;
}

.caliber-title {
	font-size: 21rpx;
	color: #0e7490;
	font-weight: 700;
}

.caliber-text {
	display: block;
	margin-top: 6rpx;
	font-size: 21rpx;
	color: #155e75;
	line-height: 1.6;
}

.fail {
	margin-top: 12rpx;
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 8rpx;
	padding: 14rpx 18rpx;
	border-radius: 14rpx;
	background: #fef2f2;
}

.fail-text {
	flex: 1;
	font-size: 23rpx;
	color: #991b1b;
	line-height: 1.5;
}

.cancel-text {
	display: block;
	margin-top: 12rpx;
	font-size: 22rpx;
	color: #94a3b8;
}

.res-actions {
	display: flex;
	flex-direction: row;
	gap: 12rpx;
	margin-top: 16rpx;
}

.res-act {
	flex: 1;
	height: 68rpx;
	border-radius: 34rpx;
	background: linear-gradient(135deg, #7c4dff, #a78bfa);
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
	gap: 8rpx;
}

.res-act--ghost {
	background: #f1f5f9;
}

.res-act--disabled {
	opacity: 0.5;
}

.res-act-text {
	font-size: 24rpx;
	color: #fff;
	font-weight: 700;
}

.res-act-ghost-text {
	font-size: 24rpx;
	color: #334155;
	font-weight: 600;
}

.follow {
	margin-top: 14rpx;
	display: flex;
	flex-direction: column;
	gap: 8rpx;
}

.follow-item {
	padding: 12rpx 18rpx;
	border-radius: 14rpx;
	background: #ecfeff;
	border: 1rpx solid #a5f3fc;
}

.follow-text {
	font-size: 22rpx;
	color: #0e7490;
}

.rep {
	margin-top: 16rpx;
}

.rep-bar {
	height: 12rpx;
	border-radius: 6rpx;
	background: #e2e8f0;
	overflow: hidden;
	position: relative;
}

.rep-bar-fill {
	height: 100%;
	background: linear-gradient(90deg, #7c4dff, #a78bfa);
}

.rep-bar-fill--indeterminate {
	position: absolute;
	left: 0;
	width: 40%;
	animation: rep-slide 1.4s ease-in-out infinite;
}

@keyframes rep-slide {
	from { transform: translateX(-100%); }
	to { transform: translateX(260%); }
}

.rep-text {
	display: block;
	margin-top: 8rpx;
	font-size: 21rpx;
	color: #7c4dff;
	font-weight: 600;
}

.rep-text--fail {
	color: #b91c1c;
}

.rep-done {
	margin-top: 12rpx;
	border-radius: 16rpx;
	background: #f5f3ff;
	padding: 16rpx 18rpx;
	border: 1rpx solid #ddd6fe;
}

.rep-done-title {
	display: block;
	font-size: 24rpx;
	color: #4c1d95;
	font-weight: 700;
}

.rep-done-sub {
	display: block;
	margin-top: 4rpx;
	font-size: 20rpx;
	color: #7c4dff;
}

.ins-bottom {
	height: 20rpx;
}

/* ===== 输入 ===== */
.composer {
	flex-shrink: 0;
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 16rpx 24rpx;
	padding-bottom: calc(16rpx + env(safe-area-inset-bottom));
	background: #fff;
	border-top: 1rpx solid #eef2f7;
}

.composer-input {
	flex: 1;
	height: 76rpx;
	border-radius: 38rpx;
	background: #f1f5f9;
	padding: 0 26rpx;
	font-size: 26rpx;
	color: #0f172a;
}

.composer-send {
	margin-left: 12rpx;
	width: 76rpx;
	height: 76rpx;
	border-radius: 50%;
	background: linear-gradient(135deg, #00b894, #0ea5a0);
	display: flex;
	align-items: center;
	justify-content: center;
}

.composer-send--disabled { opacity: 0.4; }

.ins--large .welcome-title { font-size: 42rpx; }
.ins--large .sug-text { font-size: 30rpx; }
.ins--large .msg-text { font-size: 31rpx; }
.ins--large .think-step-title { font-size: 27rpx; }
.ins--large .caliber-text { font-size: 25rpx; }
.ins--large .composer-input { font-size: 30rpx; }
</style>
