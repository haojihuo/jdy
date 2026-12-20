<template>
	<view class="pts" :class="{ 'pts--large': largeFontMode }">
		<ai-gate name="看 AI 点数" />
		<app-nav-bar title="AI 点数" dark transparent>
			<template #right>
				<view class="nav-btn" @click="showRules">
					<text class="nav-btn-text">规则</text>
				</view>
			</template>
		</app-nav-bar>

		<scroll-view scroll-y class="pts-scroll" refresher-enabled :refresher-triggered="refreshing" @refresherrefresh="onRefresh" @scrolltolower="loadMoreLedger">
			<!-- 深色头部 -->
			<view class="hero" :style="{ paddingTop: heroTop + 'px' }">
				<view class="hero-glow hero-glow--a" />
				<view class="hero-glow hero-glow--b" />
				<view class="hero-head">
					<view class="hero-avatar">
						<app-image class="hero-avatar-img" :src="avatarUrl" mode="aspectFill" :preview="false" />
					</view>
					<view class="hero-id">
						<text class="hero-name">{{ displayName }}</text>
						<text class="hero-plan">{{ planLine }}</text>
					</view>
					<view v-if="planBadge" class="hero-vip" :class="{ 'hero-vip--muted': !quota || !quota.in_plan }">
						<text class="hero-vip-text">{{ planBadge }}</text>
					</view>
				</view>

				<view class="balance">
					<text class="balance-label">{{ quota && quota.unlimited ? '本月已用 AI 点数' : pointsMode ? '现在可用 AI 点数' : '本月剩余 AI 点数' }}</text>
					<view class="balance-row">
						<text class="balance-num">{{ balanceText }}</text>
						<text class="balance-unit">点</text>
					</view>
					<view class="balance-sub">
						<text class="balance-sub-text">{{ balanceSub }}</text>
						<template v-if="quota && quota.resets_at_label">
							<text class="balance-sub-dot">·</text>
							<text class="balance-sub-text">{{ quota.resets_at_label }}重置</text>
						</template>
					</view>
				</view>

				<!-- 月度额度环 -->
				<view class="quota">
					<view class="quota-ring">
						<view class="quota-ring-track" />
						<view class="quota-ring-fill" :style="ringStyle" />
						<view class="quota-ring-inner">
							<text class="quota-ring-pct">{{ quota && quota.unlimited ? fmt(quota.used) : usedPercent + '%' }}</text>
							<text class="quota-ring-label">{{ quota && quota.unlimited ? '本月已用' : pointsMode ? '本月已用比例' : '已用比例' }}</text>
						</view>
					</view>
					<view class="quota-body">
						<template v-if="pointsMode">
							<view class="quota-line">
								<text class="quota-k">本月套餐赠送</text>
								<text class="quota-v">{{ quota.unlimited ? '不限' : fmt(quota.plan_left) + ' / ' + fmt(quota.plan_limit) + ' 点' }}</text>
							</view>
							<view class="quota-line">
								<text class="quota-k">买的点</text>
								<text class="quota-v">{{ fmt(quota.pack_left) }} 点</text>
							</view>
							<view class="quota-line">
								<text class="quota-k">本月已用</text>
								<text class="quota-v quota-v--hl">{{ fmt(quota.used) }} 点</text>
							</view>
						</template>
						<template v-else>
						<view class="quota-line">
							<text class="quota-k">月度额度</text>
							<text class="quota-v">{{ quota ? (quota.unlimited ? '不限' : fmt(quota.limit) + ' 点') : '—' }}</text>
						</view>
						<view class="quota-line">
							<text class="quota-k">已消耗</text>
							<text class="quota-v">{{ quota ? fmt(quota.used) + ' 点' : '—' }}</text>
						</view>
						<view class="quota-line">
							<text class="quota-k">本月调用</text>
							<text class="quota-v quota-v--hl">{{ monthCalls }} 次</text>
						</view>
						</template>
						<view class="quota-tip" :class="{ 'quota-tip--warn': quota && (quota.warn || quota.exhausted) }">
							<text class="quota-tip-text">{{ quotaTip }}</text>
						</view>
					</view>
				</view>
			</view>

			<!-- 套餐与升级（充值档位待定，先放套餐信息与联系入口） -->
			<view class="panel">
				<view class="panel-head">
					<text class="panel-title">套餐与升级</text>
					<text class="panel-sub">{{ plan ? (plan.subscription && plan.subscription.remaining_days > 36000 ? '长期有效' : expiresLine) : '' }}</text>
				</view>
				<view v-if="plan && plan.bridge && plan.bridge.bound" class="plan-note">
					<app-icon name="info" :size="26" color="#7dd3fc" />
					<text class="plan-note-text">本企业套餐由「{{ plan.bridge.partner_name || plan.bridge.managed_by }}」统一管理，升级请联系对方客服。</text>
				</view>
				<template v-else>
					<view v-if="pointsMode && pointEditions.length" class="packs">
						<view v-for="p in pointEditions" :key="p.code" class="pack" :class="{ 'pack--on': p.is_current }">
							<view v-if="p.is_current" class="pack-hot"><text class="pack-hot-text">当前</text></view>
							<text class="pack-points">{{ p.monthly_points < 0 ? '不限' : fmt(p.monthly_points) }}</text>
							<text class="pack-points-unit">每月送 AI 点</text>
							<text class="pack-bonus">{{ p.name }}</text>
							<view class="pack-price">
								<text class="pack-price-text">{{ editionPriceText(p) }}</text>
							</view>
						</view>
					</view>
					<view v-else-if="!pointsMode && catalog.length" class="packs">
						<view v-for="p in catalog" :key="p.id" class="pack" :class="{ 'pack--on': p.is_current }">
							<view v-if="p.is_current" class="pack-hot"><text class="pack-hot-text">当前</text></view>
							<text class="pack-points">{{ planAiText(p) }}</text>
							<text class="pack-points-unit">AI 点 / 月</text>
							<text class="pack-bonus">{{ p.name }}</text>
							<view class="pack-price">
								<text class="pack-price-text">{{ planPriceText(p) }}</text>
							</view>
						</view>
					</view>
					<view class="pay">
						<view class="pay-left">
							<text class="pay-total">{{ plan && plan.current_plan ? plan.current_plan.name : (quota && !quota.in_plan ? '当前套餐不含 AI' : '—') }}</text>
							<text class="pay-desc">{{ pointsMode ? '要买点数或换套餐，请企业管理员在电脑上打开「费用中心 → 点数」办理' : '要加点数或换套餐，请企业管理员在电脑上打开「套餐中心」办理' }}</text>
						</view>
						<view v-if="pointsMode" class="pay-btn" @click="howToBuy">
							<text class="pay-btn-text">怎么买点数</text>
						</view>
						<view v-else class="pay-btn" @click="contactSales">
							<text class="pay-btn-text">联系升级</text>
						</view>
					</view>
				</template>
			</view>

			<!-- 消耗分布 -->
			<view class="panel">
				<view class="panel-head">
					<text class="panel-title">本月消耗分布</text>
					<text class="panel-sub">{{ quota ? fmt(quota.used) + ' 点' : '' }}</text>
				</view>
				<template v-if="scenes.length">
					<view class="dist-bar">
						<view v-for="s in scenes" :key="s.key" class="dist-seg" :style="{ width: s.percent + '%', background: s.color }" />
					</view>
					<view v-for="s in scenes" :key="s.key" class="scene" @click="filterScene(s.key)">
						<view class="scene-dot" :style="{ background: s.color }" />
						<text class="scene-label">{{ s.label }}</text>
						<text class="scene-calls">{{ s.percent }}%</text>
						<text class="scene-points">{{ fmt(s.points) }} 点</text>
					</view>
				</template>
				<text v-else class="empty-text">{{ loaded ? '本月还没有 AI 消耗' : '载入中…' }}</text>
			</view>

			<!-- 近几个月 -->
			<view v-if="!pointsMode && months.length > 1" class="panel">
				<view class="panel-head">
					<text class="panel-title">近 {{ months.length }} 个月用量</text>
					<text class="panel-sub">点 / 调用次数</text>
				</view>
				<view class="months">
					<view v-for="m in months" :key="m.period" class="month">
						<text class="month-points">{{ fmt(m.points) }}</text>
						<view class="month-bar-wrap">
							<view class="month-bar" :class="{ 'month-bar--now': m.period === (quota && quota.period) }" :style="{ height: m.height + '%' }" />
						</view>
						<text class="month-label">{{ m.label }}</text>
						<text class="month-calls">{{ m.calls }} 次</text>
					</view>
				</view>
			</view>

			<!-- 计费说明 -->
			<view class="panel">
				<view class="panel-head">
					<text class="panel-title">计费说明</text>
				</view>
				<view v-for="r in rules" :key="r.k" class="rule">
					<text class="rule-k">{{ r.k }}</text>
					<text class="rule-v">{{ r.v }}</text>
				</view>
			</view>

			<!-- 账单 -->
			<view class="panel">
				<view class="panel-head">
					<text class="panel-title">点数账单</text>
					<text class="panel-sub">{{ ledgerMeta.total ? `共 ${ledgerMeta.total} 条` : '' }}</text>
				</view>
				<view class="chips">
					<view class="chip" :class="{ 'chip--on': !ledgerScene }" @click="filterScene('')"><text class="chip-text">全部</text></view>
					<view v-for="s in scenes" :key="s.key" class="chip" :class="{ 'chip--on': ledgerScene === s.key }" @click="filterScene(s.key)">
						<text class="chip-text">{{ s.label }}</text>
					</view>
				</view>
				<template v-if="pointsMode">
					<view v-for="l in ledger" :key="l.id" class="ledger">
						<view class="ledger-icon">
							<text class="ledger-icon-text">{{ Number(l.points) < 0 ? '−' : '+' }}</text>
						</view>
						<view class="ledger-body">
							<text class="ledger-title">{{ l.description || l.kind_label }}</text>
							<text class="ledger-meta">{{ l.kind_label }} · {{ formatTime(l.created_at) }}{{ l.balance_after != null ? ' · 之后可用 ' + fmt(l.balance_after) : '' }}</text>
						</view>
						<text class="ledger-delta">{{ Number(l.points) > 0 ? '+' : '' }}{{ fmt(l.points) }}</text>
					</view>
				</template>
				<template v-else>
				<view v-for="l in ledger" :key="l.id" class="ledger">
					<view class="ledger-icon">
						<text class="ledger-icon-text">−</text>
					</view>
					<view class="ledger-body">
						<text class="ledger-title">{{ l.title || l.scene_label }}</text>
						<text class="ledger-meta">{{ l.scene_label }} · {{ modelLabel(l) }} · {{ formatTime(l.created_at) }}</text>
					</view>
					<text class="ledger-delta">-{{ fmt(l.points) }}</text>
				</view>
				</template>
				<text v-if="loaded && !ledger.length" class="empty-text">{{ ledgerError || '暂无记录' }}</text>
				<view v-if="ledgerMeta.current_page < ledgerMeta.last_page" class="more" @click="loadMoreLedger">
					<text class="more-text">{{ ledgerLoading ? '加载中…' : '加载更多' }}</text>
				</view>
			</view>
			<view class="pts-bottom" />
		</scroll-view>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import AiGate from '@/components/ai-gate/ai-gate.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { useUserStore } from '@/store/user.js'
import { getCachedAvatarUrl } from '@/utils/ui/avatar.js'
import { getNavLayout } from '@/utils/ui/nav.js'
import { fetchAiQuota, fetchAiLedger, fetchPlanOverview, fetchPointsEvents, fetchBillingCatalog, fetchPointsPrices } from '@/api/ai.js'

const uiStore = useUiModeStore()
const userStore = useUserStore()
const largeFontMode = computed(() => uiStore.largeFontMode)

const heroTop = getNavLayout().totalHeight + 8

const avatarUrl = computed(() => getCachedAvatarUrl(userStore.avatarUrl))
const displayName = computed(() => {
	const info = userStore.userInfo || {}
	return info.name || info.realname || info.username || '津点云用户'
})

const SCENE_COLORS = {
	generate: '#2b6eff',
	modify: '#60a5fa',
	chat: '#818cf8',
	demo: '#ff9f43',
	expert: '#f472b6',
	insight: '#00b894',
	report: '#7c4dff',
	other: '#94a3b8'
}
const EXTRA_COLORS = ['#f59e0b', '#14b8a6', '#e879f9', '#fb7185', '#a3e635', '#38bdf8']

const quota = ref(null)
const plan = ref(null)
const loaded = ref(false)
const refreshing = ref(false)
const ledger = ref([])
const ledgerMeta = ref({ current_page: 0, last_page: 0, total: 0 })
const ledgerScene = ref('')
const ledgerLoading = ref(false)
const ledgerError = ref('')

// G2：统一点数模式（额度来自 billing points/overview，和电脑端费用中心「点数」页同一个数）
const pointsMode = computed(() => !!(quota.value && quota.value.points_mode))
const billingCatalog = ref(null)
const priceTable = ref([])

const fmt = (v) => {
	const n = Math.abs(Number(v || 0))
	const s = n >= 1000 ? Math.round(n).toLocaleString('zh-CN') : (Math.round(n * 10) / 10).toString()
	return Number(v) < 0 ? `-${s}` : s
}

// ---------- 头部 ----------

const planName = computed(() => {
	const p = plan.value
	if (!p) return ''
	if (p.bridge && p.bridge.plan && p.bridge.plan.plan_name) return p.bridge.plan.plan_name
	if (p.current_plan && p.current_plan.name) return p.current_plan.name
	return (p.subscription && p.subscription.plan_name) || ''
})
const planLine = computed(() => {
	const name = planName.value
	if (!quota.value && !name) return '载入中…'
	if (!name) return quota.value && quota.value.in_plan ? 'AI 套餐' : '当前套餐不含 AI'
	return quota.value && quota.value.unlimited ? `${name} · AI 不限额` : name
})
const planBadge = computed(() => {
	if (!quota.value) return ''
	if (!quota.value.in_plan) return '未开通'
	if (quota.value.unlimited) return '尊享'
	return quota.value.enforced ? '套餐' : '试用'
})
const expiresLine = computed(() => {
	const s = plan.value && plan.value.subscription
	if (!s || !s.expires_at) return ''
	const d = new Date(String(s.expires_at).replace(' ', 'T'))
	if (Number.isNaN(d.getTime())) return ''
	return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')} 到期`
})

const balanceText = computed(() => {
	const q = quota.value
	if (!q) return '—'
	if (q.unlimited) return fmt(q.used)
	return fmt(Math.max(0, q.remaining >= 0 ? q.remaining : q.limit - q.used))
})
const balanceSub = computed(() => {
	const q = quota.value
	if (!q) return ''
	if (q.unlimited) return '套餐不限额，放心使用'
	if (q.points_mode) return `套餐赠送还剩 ${fmt(q.plan_left)} 点，买的点 ${fmt(q.pack_left)} 点${q.held > 0 ? `，冻结中 ${fmt(q.held)} 点` : ''}`
	if (!q.in_plan) return '当前套餐不含 AI，升级后可用'
	return `本月额度 ${fmt(q.limit)} 点，已用 ${fmt(q.used)} 点`
})

const usedPercent = computed(() => {
	const q = quota.value
	if (!q || q.unlimited || !q.limit) return 0
	return Math.min(100, Math.max(0, Math.round(Number(q.percent || (q.used / q.limit) * 100))))
})
const ringStyle = computed(() => {
	const deg = quota.value && quota.value.unlimited ? 360 : Math.round((usedPercent.value / 100) * 360)
	const warn = quota.value && (quota.value.warn || quota.value.exhausted)
	const c1 = warn ? '#f97316' : '#38bdf8'
	const c2 = warn ? '#ef4444' : '#7c4dff'
	return { background: `conic-gradient(${c1} 0deg, ${c2} ${deg}deg, rgba(255,255,255,0.08) ${deg}deg 360deg)` }
})
const monthCalls = computed(() => {
	const q = quota.value
	if (!q || !Array.isArray(q.months)) return 0
	const m = q.months.find((x) => x.period === q.period)
	return m ? Number(m.calls || 0) : 0
})
const quotaTip = computed(() => {
	const q = quota.value
	if (!q) return '正在读取套餐额度…'
	if (q.unlimited && q.points_mode) return '套餐不限点数：照常按动作记用量（价目见下方「计费说明」），不扣点'
	if (q.unlimited) return `1 点 ≈ ${Number(q.tokens_per_point || 1000).toLocaleString('zh-CN')} token，推理模型按倍率计`
	if (!q.in_plan) return '套餐不含 AI 能力，AI 智造 / 问数 / 报告暂不可用'
	if (q.points_mode) {
		if (q.exhausted) return `点数用完了：买点数包后马上能用；套餐赠送${q.resets_at_label ? ` ${q.resets_at_label}` : '下月'}重新送满`
		if (q.warn) return '点数快用完了，搭系统开工前会先告诉你要多少点'
		return '按动作扣点（价目见下方「计费说明」），没做成的退回；套餐赠送每月重新送满、不结转，买的点 12 个月有效'
	}
	if (q.exhausted) return `本月额度已用完，${q.resets_at_label || '下月 1 日'}重置；已生成的系统不受影响`
	if (q.warn) return '额度即将用完，长任务（生成系统）需要至少 20 点余量'
	return `额度按自然月重置，不结转；1 点 ≈ ${Number(q.tokens_per_point || 1000).toLocaleString('zh-CN')} token`
})

// ---------- 套餐 ----------

const catalog = computed(() => {
	const p = plan.value
	const list = p && Array.isArray(p.catalog) ? p.catalog : []
	return list.filter((x) => x && (x.is_current || Number(x.price) > 0 || Number(x.quotas && x.quotas.ai_traffic_quota) > 0)).slice(0, 6)
})
const planAiText = (p) => {
	const v = Number(p && p.quotas && p.quotas.ai_traffic_quota)
	if (!Number.isFinite(v) || v <= 0) return '0'
	return v >= 1e9 ? '不限' : fmt(v)
}
/** 点数模式：billing 目录里的对外版本（带每月送多少点） */
const pointEditions = computed(() => {
	const c = billingCatalog.value
	const list = c && Array.isArray(c.editions) ? c.editions : []
	return list.filter((e) => e && typeof e.monthly_points === 'number' && (e.sellable || e.is_current || e.code === 'FREE')).slice(0, 6)
})
const editionPriceText = (e) => {
	if (e.code === 'FREE') return '免费'
	const p = e.prices || {}
	if (p.MONTH) return `¥${fmt(p.MONTH / 100)}/月`
	if (p.YEAR) return `¥${fmt(p.YEAR / 100)}/年`
	return e.is_current ? '当前' : '电脑上办理'
}
const howToBuy = () => {
	uni.showModal({
		title: '怎么买点数',
		content: '手机上还不能付款。请企业管理员在电脑上登录，打开「费用中心 → 点数」买点数包（12 个月有效，套餐到期也能用），或开启「自动续点」。',
		showCancel: false
	})
}

const planPriceText = (p) => {
	if (!p) return ''
	const price = Number(p.discount_price > 0 ? p.discount_price : p.price)
	if (!price) return p.price_type || '免费'
	const cycle = p.billing_cycle === 'monthly' || p.billing_cycle === 'month' ? '/月' : p.billing_cycle === 'yearly' || p.billing_cycle === 'year' ? '/年' : ''
	return `¥${fmt(price)}${cycle}`
}

const contactSales = () => {
	const contact = (plan.value && plan.value.contact) || ''
	if (/^[\d\-+ ]{7,}$/.test(contact)) {
		uni.makePhoneCall({ phoneNumber: contact.replace(/[^\d+]/g, '') })
		return
	}
	if (contact) {
		uni.setClipboardData({ data: contact, success: () => uni.showToast({ title: '已复制客服联系方式', icon: 'none' }) })
		return
	}
	uni.showModal({
		title: '升级 AI 套餐',
		content: '手机上还不能买点数。请企业管理员在电脑上登录后，打开「套餐中心」办理。',
		showCancel: false
	})
}

// ---------- 分布 / 月份 ----------

const scenes = computed(() => {
	const q = quota.value
	if (q && q.points_mode) {
		const rows = (q.by_action || []).filter((r) => Number(r.points) > 0)
		const total = rows.reduce((a, r) => a + Number(r.points || 0), 0) || 1
		return rows
			.map((r, i) => ({
				key: r.action || 'other',
				label: r.name || r.action || '其他',
				points: Number(r.points || 0),
				percent: Math.round((Number(r.points || 0) / total) * 100),
				color: EXTRA_COLORS[i % EXTRA_COLORS.length]
			}))
			.sort((a, b) => b.points - a.points)
	}
	if (!q || !q.scenes) return []
	const labels = q.scene_labels || {}
	const total = Object.values(q.scenes).reduce((a, v) => a + Number(v || 0), 0) || 1
	let extra = 0
	return Object.keys(q.scenes)
		.map((key) => ({
			key,
			label: labels[key] || key,
			points: Number(q.scenes[key] || 0),
			percent: Math.round((Number(q.scenes[key] || 0) / total) * 100),
			color: SCENE_COLORS[key] || EXTRA_COLORS[extra++ % EXTRA_COLORS.length]
		}))
		.filter((s) => s.points > 0)
		.sort((a, b) => b.points - a.points)
})

const months = computed(() => {
	const q = quota.value
	const list = q && Array.isArray(q.months) ? q.months : []
	const max = Math.max(1, ...list.map((m) => Number(m.points || 0)))
	return list.map((m) => ({
		...m,
		label: `${Number(String(m.period).slice(5))} 月`,
		height: Math.max(4, Math.round((Number(m.points || 0) / max) * 100))
	}))
})

const rules = computed(() => {
	if (pointsMode.value) {
		const list = (priceTable.value || []).filter((r) => r && r.billable !== false && r.active !== false)
		const rows = list.map((r) => ({ k: r.name, v: r.label || `${r.points} 点/${r.unit}` }))
		rows.push({ k: '怎么扣', v: '按动作扣点，开工前先冻结、做成了才扣，没做成全部退回；先用本月套餐赠送，再用买的点（先到期的先用）' })
		return rows
	}
	const tpp = Number((quota.value && quota.value.tokens_per_point) || 1000).toLocaleString('zh-CN')
	return [
		{ k: '计点方式', v: `按模型实际消耗的 token 计：1 点 ≈ ${tpp} token；推理 / 思考模型按倍率加权，命中缓存的 token 折扣` },
		{ k: 'AI 问数', v: '一次提问通常 2～10 点，取数步骤越多消耗越多' },
		{ k: 'AI 搭建系统', v: '从理解需求到生成蓝图约 30～80 点；起步需要至少 20 点余量，进行中不会半途中断' },
		{ k: '问数报告', v: '一份报告约 15～40 点，重新生成同价' },
		{ k: '额度周期', v: '套餐额度按自然月重置，不结转；用完后只读功能不受影响' }
	]
})

// ---------- 账单 ----------

const modelLabel = (l) => {
	const m = String(l.model || '').replace(/^deepseek-/i, 'DeepSeek ')
	const hit = Number(l.cache_hit_tokens || 0)
	const total = Number(l.total_tokens || 0)
	if (hit > 0 && total > 0) return `${m}（缓存 ${Math.round((hit / total) * 100)}%）`
	return m || '模型'
}

const formatTime = (iso) => {
	if (!iso) return ''
	const d = new Date(String(iso).replace(' ', 'T'))
	if (Number.isNaN(d.getTime())) return String(iso)
	const pad = (n) => String(n).padStart(2, '0')
	const now = new Date()
	const sameDay = d.toDateString() === now.toDateString()
	const hm = `${pad(d.getHours())}:${pad(d.getMinutes())}`
	if (sameDay) return `今天 ${hm}`
	const y = new Date(now.getTime() - 86400000)
	if (d.toDateString() === y.toDateString()) return `昨天 ${hm}`
	return `${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${hm}`
}

async function loadLedger(reset) {
	if (ledgerLoading.value) return
	const page = reset ? 1 : Number(ledgerMeta.value.current_page || 0) + 1
	if (!reset && ledgerMeta.value.last_page && page > ledgerMeta.value.last_page) return
	ledgerLoading.value = true
	try {
		if (pointsMode.value) {
			const r = await fetchPointsEvents({ page, limit: 20, action: ledgerScene.value || undefined })
			const items = Array.isArray(r && r.items) ? r.items : []
			ledger.value = reset ? items : ledger.value.concat(items)
			const total = Number((r && r.total) || 0)
			ledgerMeta.value = { current_page: page, last_page: Math.max(1, Math.ceil(total / 20)), total }
		} else {
			const { data, meta } = await fetchAiLedger({ page, per_page: 20, scene: ledgerScene.value || undefined })
			ledger.value = reset ? data : ledger.value.concat(data)
			ledgerMeta.value = meta
		}
		ledgerError.value = ''
	} catch (e) {
		ledgerError.value = (e && e.message) || '账单载入失败'
	} finally {
		ledgerLoading.value = false
	}
}

const loadMoreLedger = () => loadLedger(false)

const filterScene = (key) => {
	if (ledgerScene.value === key) return
	ledgerScene.value = key
	ledger.value = []
	ledgerMeta.value = { current_page: 0, last_page: 0, total: 0 }
	loadLedger(true)
}

// ---------- 载入 ----------

async function load() {
	const [q, p] = await Promise.all([
		fetchAiQuota().catch((e) => {
			uni.showToast({ title: (e && e.message) || '额度载入失败', icon: 'none' })
			return null
		}),
		fetchPlanOverview().catch(() => null)
	])
	if (q) quota.value = q
	if (p) plan.value = p
	if (q && q.points_mode) {
		const [c, pr] = await Promise.all([fetchBillingCatalog().catch(() => null), fetchPointsPrices().catch(() => null)])
		if (c) billingCatalog.value = c
		if (pr && Array.isArray(pr.prices)) priceTable.value = pr.prices
	}
	if (q) uiStore.applyAiQuota(q, planName.value)
	loaded.value = true
	await loadLedger(true)
}

async function onRefresh() {
	refreshing.value = true
	await load()
	refreshing.value = false
}

const showRules = () => {
	if (pointsMode.value) {
		uni.showModal({
			title: 'AI 点数规则',
			content: '按动作扣点（问一个问题、搭一套系统、生成报告……各有价目，见「计费说明」）。开工前先冻结，做成了才扣，没做成全部退回。先用本月套餐赠送（每月重新送满、不结转），再用买的点（12 个月有效）。',
			showCancel: false
		})
		return
	}
	const tpp = Number((quota.value && quota.value.tokens_per_point) || 1000).toLocaleString('zh-CN')
	uni.showModal({
		title: 'AI 点数规则',
		content: `1 点 ≈ ${tpp} token 的模型用量，推理模型按倍率加权。套餐额度按自然月重置、不结转；额度用完后 AI 智造 / 问数 / 报告暂停，已生成的系统照常使用。`,
		showCancel: false
	})
}

onShow(() => {
	load()
})
</script>

<style scoped>
.pts {
	height: 100vh;
	background: #0b1220;
	display: flex;
	flex-direction: column;
}

.nav-btn {
	padding: 6rpx 18rpx;
	border-radius: 999rpx;
	background: rgba(255, 255, 255, 0.12);
}

.nav-btn-text {
	font-size: 22rpx;
	color: #fff;
}

.pts-scroll {
	flex: 1;
	min-height: 0;
}

.hero {
	position: relative;
	overflow: hidden;
	padding: 0 28rpx 30rpx;
	background: linear-gradient(180deg, #0b1220 0%, #111a2e 100%);
}

.hero-glow {
	position: absolute;
	border-radius: 50%;
	filter: blur(40rpx);
	pointer-events: none;
}

.hero-glow--a {
	width: 420rpx;
	height: 420rpx;
	right: -140rpx;
	top: -120rpx;
	background: radial-gradient(circle, rgba(124, 77, 255, 0.55), rgba(124, 77, 255, 0) 70%);
}

.hero-glow--b {
	width: 360rpx;
	height: 360rpx;
	left: -120rpx;
	top: 260rpx;
	background: radial-gradient(circle, rgba(56, 189, 248, 0.4), rgba(56, 189, 248, 0) 70%);
}

.hero-head {
	position: relative;
	display: flex;
	flex-direction: row;
	align-items: center;
}

.hero-avatar {
	width: 88rpx;
	height: 88rpx;
	border-radius: 50%;
	padding: 4rpx;
	background: linear-gradient(135deg, #fbbf24, #f59e0b);
	box-sizing: border-box;
	margin-right: 18rpx;
}

.hero-avatar-img {
	width: 100%;
	height: 100%;
	border-radius: 50%;
	background: #1e293b;
}

.hero-id { flex: 1; min-width: 0; }

.hero-name {
	display: block;
	font-size: 30rpx;
	font-weight: 700;
	color: #fff;
}

.hero-plan {
	display: block;
	font-size: 21rpx;
	color: rgba(255, 255, 255, 0.6);
	margin-top: 4rpx;
}

.hero-vip {
	padding: 6rpx 18rpx;
	border-radius: 999rpx;
	background: linear-gradient(135deg, #fbbf24, #f59e0b);
}

.hero-vip--muted {
	background: rgba(255, 255, 255, 0.14);
}

.hero-vip-text {
	font-size: 20rpx;
	color: #451a03;
	font-weight: 800;
}

.hero-vip--muted .hero-vip-text {
	color: #fff;
}

.balance {
	position: relative;
	margin-top: 34rpx;
}

.balance-label {
	font-size: 22rpx;
	color: rgba(255, 255, 255, 0.6);
}

.balance-row {
	display: flex;
	flex-direction: row;
	align-items: baseline;
	margin-top: 6rpx;
}

.balance-num {
	font-size: 80rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1;
	letter-spacing: 2rpx;
}

.balance-unit {
	font-size: 26rpx;
	color: rgba(255, 255, 255, 0.75);
	margin-left: 10rpx;
}

.balance-sub {
	display: flex;
	flex-direction: row;
	align-items: center;
	margin-top: 12rpx;
}

.balance-sub-text {
	font-size: 21rpx;
	color: rgba(255, 255, 255, 0.55);
}

.balance-sub-dot {
	font-size: 21rpx;
	color: rgba(255, 255, 255, 0.35);
	margin: 0 10rpx;
}

.quota {
	position: relative;
	margin-top: 30rpx;
	border-radius: 28rpx;
	background: rgba(255, 255, 255, 0.06);
	border: 1rpx solid rgba(255, 255, 255, 0.08);
	padding: 24rpx;
	display: flex;
	flex-direction: row;
	align-items: center;
}

.quota-ring {
	width: 180rpx;
	height: 180rpx;
	position: relative;
	margin-right: 24rpx;
	flex-shrink: 0;
}

.quota-ring-track,
.quota-ring-fill {
	position: absolute;
	left: 0;
	top: 0;
	width: 100%;
	height: 100%;
	border-radius: 50%;
}

.quota-ring-track {
	background: rgba(255, 255, 255, 0.08);
}

.quota-ring-inner {
	position: absolute;
	left: 18rpx;
	top: 18rpx;
	right: 18rpx;
	bottom: 18rpx;
	border-radius: 50%;
	background: #141d33;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
}

.quota-ring-pct {
	font-size: 32rpx;
	font-weight: 800;
	color: #fff;
}

.quota-ring-label {
	font-size: 18rpx;
	color: rgba(255, 255, 255, 0.55);
}

.quota-body { flex: 1; min-width: 0; }

.quota-line {
	display: flex;
	flex-direction: row;
	justify-content: space-between;
	margin-bottom: 10rpx;
}

.quota-k {
	font-size: 22rpx;
	color: rgba(255, 255, 255, 0.6);
}

.quota-v {
	font-size: 22rpx;
	color: #fff;
	font-weight: 600;
}

.quota-v--hl { color: #38bdf8; }

.quota-tip {
	margin-top: 4rpx;
	padding: 8rpx 12rpx;
	border-radius: 10rpx;
	background: rgba(56, 189, 248, 0.12);
}

.quota-tip--warn {
	background: rgba(249, 115, 22, 0.16);
}

.quota-tip-text {
	font-size: 19rpx;
	color: #7dd3fc;
	line-height: 1.5;
}

.quota-tip--warn .quota-tip-text {
	color: #fdba74;
}

.panel {
	margin: 20rpx 28rpx 0;
	border-radius: 28rpx;
	background: #141d33;
	border: 1rpx solid rgba(255, 255, 255, 0.06);
	padding: 24rpx;
}

.panel-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 18rpx;
}

.panel-title {
	font-size: 29rpx;
	font-weight: 700;
	color: #fff;
}

.panel-sub {
	font-size: 21rpx;
	color: #fbbf24;
}

.plan-note {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 10rpx;
	padding: 14rpx 16rpx;
	border-radius: 14rpx;
	background: rgba(56, 189, 248, 0.1);
}

.plan-note-text {
	flex: 1;
	font-size: 22rpx;
	color: #bae6fd;
	line-height: 1.5;
}

.packs {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 14rpx;
}

.pack {
	width: calc(33.333% - 10rpx);
	box-sizing: border-box;
	border-radius: 20rpx;
	background: rgba(255, 255, 255, 0.05);
	border: 2rpx solid rgba(255, 255, 255, 0.08);
	padding: 24rpx 10rpx 16rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
	position: relative;
	overflow: hidden;
}

.pack--on {
	border-color: #fbbf24;
	background: rgba(251, 191, 36, 0.1);
}

.pack-hot {
	position: absolute;
	left: 0;
	top: 0;
	padding: 2rpx 12rpx;
	border-radius: 0 0 12rpx 0;
	background: linear-gradient(135deg, #f59e0b, #fbbf24);
}

.pack-hot-text {
	font-size: 17rpx;
	color: #451a03;
	font-weight: 700;
}

.pack-points {
	font-size: 34rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1;
}

.pack-points-unit {
	font-size: 18rpx;
	color: rgba(255, 255, 255, 0.6);
	margin-top: 4rpx;
}

.pack-bonus {
	margin-top: 8rpx;
	font-size: 19rpx;
	color: #fbbf24;
	max-width: 100%;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.pack-price {
	margin-top: 12rpx;
	width: 100%;
	height: 48rpx;
	border-radius: 24rpx;
	background: rgba(255, 255, 255, 0.08);
	display: flex;
	align-items: center;
	justify-content: center;
}

.pack--on .pack-price {
	background: #fbbf24;
}

.pack-price-text {
	font-size: 22rpx;
	color: #fff;
	font-weight: 700;
}

.pack--on .pack-price-text {
	color: #451a03;
}

.pay {
	margin-top: 22rpx;
	display: flex;
	flex-direction: row;
	align-items: center;
}

.pay-left { flex: 1; min-width: 0; }

.pay-total {
	display: block;
	font-size: 32rpx;
	font-weight: 800;
	color: #fbbf24;
	line-height: 1.2;
}

.pay-desc {
	display: block;
	margin-top: 6rpx;
	font-size: 20rpx;
	color: rgba(255, 255, 255, 0.55);
	line-height: 1.4;
}

.pay-btn {
	padding: 0 36rpx;
	height: 76rpx;
	border-radius: 38rpx;
	background: linear-gradient(135deg, #fbbf24, #f59e0b);
	display: flex;
	align-items: center;
	justify-content: center;
	box-shadow: 0 10rpx 24rpx rgba(245, 158, 11, 0.35);
	margin-left: 16rpx;
	flex-shrink: 0;
}

.pay-btn-text {
	font-size: 26rpx;
	color: #451a03;
	font-weight: 800;
}

.dist-bar {
	height: 16rpx;
	border-radius: 8rpx;
	overflow: hidden;
	display: flex;
	flex-direction: row;
	background: rgba(255, 255, 255, 0.06);
	margin-bottom: 18rpx;
}

.dist-seg { height: 100%; }

.scene {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 12rpx 0;
}

.scene-dot {
	width: 16rpx;
	height: 16rpx;
	border-radius: 50%;
	margin-right: 14rpx;
}

.scene-label {
	flex: 1;
	font-size: 24rpx;
	color: rgba(255, 255, 255, 0.85);
}

.scene-calls {
	font-size: 21rpx;
	color: rgba(255, 255, 255, 0.5);
	margin-right: 18rpx;
}

.scene-points {
	font-size: 24rpx;
	color: #fff;
	font-weight: 600;
}

.months {
	display: flex;
	flex-direction: row;
	align-items: flex-end;
	gap: 10rpx;
	height: 260rpx;
}

.month {
	flex: 1;
	min-width: 0;
	height: 100%;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.month-points {
	font-size: 19rpx;
	color: rgba(255, 255, 255, 0.7);
}

.month-bar-wrap {
	flex: 1;
	width: 100%;
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
	align-items: center;
	margin: 6rpx 0;
}

.month-bar {
	width: 60%;
	max-width: 44rpx;
	border-radius: 8rpx 8rpx 4rpx 4rpx;
	background: rgba(124, 77, 255, 0.45);
}

.month-bar--now {
	background: linear-gradient(180deg, #38bdf8, #7c4dff);
}

.month-label {
	font-size: 20rpx;
	color: rgba(255, 255, 255, 0.8);
}

.month-calls {
	font-size: 17rpx;
	color: rgba(255, 255, 255, 0.4);
}

.rule {
	display: flex;
	flex-direction: row;
	padding: 12rpx 0;
	border-top: 1rpx solid rgba(255, 255, 255, 0.06);
}

.rule-k {
	width: 180rpx;
	font-size: 23rpx;
	color: rgba(255, 255, 255, 0.6);
	flex-shrink: 0;
}

.rule-v {
	flex: 1;
	font-size: 23rpx;
	color: rgba(255, 255, 255, 0.9);
	line-height: 1.5;
}

.chips {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 10rpx;
	margin-bottom: 8rpx;
}

.chip {
	padding: 8rpx 18rpx;
	border-radius: 999rpx;
	background: rgba(255, 255, 255, 0.06);
	border: 1rpx solid rgba(255, 255, 255, 0.08);
}

.chip--on {
	background: rgba(251, 191, 36, 0.16);
	border-color: #fbbf24;
}

.chip-text {
	font-size: 20rpx;
	color: rgba(255, 255, 255, 0.75);
}

.chip--on .chip-text {
	color: #fde68a;
	font-weight: 700;
}

.ledger {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 16rpx 0;
	border-top: 1rpx solid rgba(255, 255, 255, 0.06);
}

.ledger-icon {
	width: 56rpx;
	height: 56rpx;
	border-radius: 50%;
	background: rgba(239, 68, 68, 0.15);
	display: flex;
	align-items: center;
	justify-content: center;
	margin-right: 16rpx;
	flex-shrink: 0;
}

.ledger-icon-text {
	font-size: 26rpx;
	color: #f87171;
	font-weight: 800;
}

.ledger-body { flex: 1; min-width: 0; }

.ledger-title {
	display: block;
	font-size: 24rpx;
	color: #fff;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.ledger-meta {
	display: block;
	margin-top: 4rpx;
	font-size: 19rpx;
	color: rgba(255, 255, 255, 0.45);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.ledger-delta {
	font-size: 26rpx;
	color: #f87171;
	font-weight: 700;
	margin-left: 12rpx;
}

.more {
	margin-top: 12rpx;
	padding: 16rpx 0 4rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.more-text {
	font-size: 22rpx;
	color: #7dd3fc;
}

.empty-text {
	display: block;
	padding: 20rpx 0;
	text-align: center;
	font-size: 22rpx;
	color: rgba(255, 255, 255, 0.4);
}

.pts-bottom {
	height: calc(40rpx + env(safe-area-inset-bottom));
}

.pts--large .balance-num { font-size: 88rpx; }
.pts--large .panel-title { font-size: 33rpx; }
.pts--large .pack-points { font-size: 38rpx; }
.pts--large .scene-label,
.pts--large .rule-k,
.pts--large .rule-v,
.pts--large .ledger-title { font-size: 28rpx; }
</style>
