<template>
	<view class="sv" :class="{ 'sv--large': largeFontMode }">
		<app-nav-bar title="问卷与考试" :subtitle="loaded ? `${meta.total} 份` : '载入中…'" background="#f4f6fb">
			<template #right>
				<view class="nav-btn" @click="scan">
					<text class="nav-btn-text">扫码填</text>
				</view>
			</template>
		</app-nav-bar>

		<scroll-view scroll-y class="sv-scroll" refresher-enabled :refresher-triggered="refreshing" @refresherrefresh="onRefresh" @scrolltolower="loadMore">
			<!-- 概览 -->
			<view class="hero">
				<view class="hero-glow" />
				<view class="hero-stats">
					<view class="hero-stat">
						<text class="hero-stat-num">{{ activeCount }}</text>
						<text class="hero-stat-label">进行中</text>
					</view>
					<view class="hero-stat">
						<text class="hero-stat-num">{{ totalResponses }}</text>
						<text class="hero-stat-label">累计回收</text>
					</view>
					<view class="hero-stat">
						<text class="hero-stat-num">{{ examCount }}</text>
						<text class="hero-stat-label">考试</text>
					</view>
				</view>
				<view class="hero-actions">
					<view class="hero-act hero-act--primary" @click="openTemplates">
						<app-icon name="plus" :size="28" color="#065f46" :stroke-width="2.6" />
						<text class="hero-act-text">新建问卷</text>
					</view>
					<view class="hero-act" @click="scan">
						<app-icon name="scan" :size="28" color="#fff" />
						<text class="hero-act-text">扫码填写</text>
					</view>
					<view v-if="me && me.can_manage_all" class="hero-act" @click="toggleScope">
						<app-icon name="user" :size="28" color="#fff" />
						<text class="hero-act-text">{{ scope === 'mine' ? '只看我的' : '全部成员' }}</text>
					</view>
				</view>
			</view>

			<!-- 筛选 -->
			<view class="filters">
				<view v-for="f in FILTERS" :key="f.key" class="filter" :class="{ 'filter--on': filter === f.key }" @click="setFilter(f.key)">
					<text class="filter-text">{{ f.label }}</text>
				</view>
			</view>
			<view class="search">
				<app-icon name="search" :size="26" color="#94a3b8" />
				<input v-model="keyword" class="search-input" type="text" placeholder="搜索问卷标题" confirm-type="search" @confirm="reload" />
				<view v-if="keyword" class="search-clear" @click="clearKeyword"><app-icon name="x" :size="24" color="#94a3b8" /></view>
			</view>

			<!-- 列表 -->
			<view class="list">
				<view v-for="s in filtered" :key="s.id" class="card" @click="openStats(s)">
					<view class="card-top">
						<view class="card-type" :class="s.is_exam ? 'card-type--red' : 'card-type--blue'">
							<text class="card-type-text">{{ s.is_exam ? '在线考试' : '问卷' }}</text>
						</view>
						<view class="card-status" :class="`card-status--${s.status}`">
							<text class="card-status-text">{{ STATUS_LABEL[s.status] || s.status }}</text>
						</view>
						<text v-if="s.has_unpublished_changes && s.status !== 'draft'" class="card-dirty">有未发布修改</text>
						<text class="card-anon">{{ s.access === 'login' ? '需登录' : '访客可填' }}</text>
					</view>
					<text class="card-title">{{ s.title }}</text>
					<text class="card-meta">{{ s.owner_name || '—' }} · {{ s.question_count }} 题 · {{ s.published_at ? `发布于 ${formatRelativeTime(s.published_at)}` : `创建于 ${formatRelativeTime(s.created_at)}` }}</text>
					<view class="card-progress">
						<view class="card-progress-bar">
							<view class="card-progress-fill" :class="s.is_exam ? 'card-progress-fill--red' : 'card-progress-fill--green'" :style="{ width: (s.response_count ? 100 : 0) + '%' }" />
						</view>
						<text class="card-progress-text">{{ s.response_count }} 份{{ s.last_response_at ? ` · 最近 ${formatRelativeTime(s.last_response_at)}` : '' }}</text>
					</view>
					<view class="card-actions">
						<view class="card-act" :class="{ 'card-act--disabled': s.status === 'draft' }" @click.stop="showQr(s)">
							<app-icon name="qr-code" :size="24" color="#334155" />
							<text class="card-act-text">二维码</text>
						</view>
						<view class="card-act" :class="{ 'card-act--disabled': !s.open }" @click.stop="fill(s)">
							<app-icon name="edit" :size="24" color="#334155" />
							<text class="card-act-text">去填写</text>
						</view>
						<view class="card-act" @click.stop="openStats(s)">
							<app-icon name="chart-bar" :size="24" color="#334155" />
							<text class="card-act-text">统计</text>
						</view>
						<view class="card-act card-act--more" @click.stop="more(s)">
							<text class="card-act-text">···</text>
						</view>
					</view>
				</view>
				<view v-if="loaded && !filtered.length" class="empty">
					<text class="empty-text">{{ error || (list.length ? '没有符合条件的问卷' : '还没有问卷，从模板新建一份试试') }}</text>
					<view class="empty-btn" @click="openTemplates"><text class="empty-btn-text">从模板新建</text></view>
				</view>
				<view v-else-if="meta.page < meta.last_page" class="more" @click="loadMore">
					<text class="more-text">{{ loading ? '加载中…' : '加载更多' }}</text>
				</view>
			</view>
			<view class="sv-bottom" />
		</scroll-view>

		<!-- 模板选择 -->
		<view v-if="showTemplates" class="mask" @click="showTemplates = false">
			<view class="sheet" @click.stop>
				<view class="sheet-handle" />
				<text class="sheet-title">选择模板开始</text>
				<text class="sheet-sub">新建后会生成一份草稿；题目编辑与发布请在电脑端「问卷管理」完成。</text>
				<scroll-view scroll-y class="tpl-scroll">
					<view class="tpl-grid">
						<view class="tpl" @click="createBlank">
							<view class="tpl-icon"><app-icon name="plus" :size="40" color="#10b981" :stroke-width="2.4" /></view>
							<text class="tpl-title">空白问卷</text>
							<text class="tpl-desc">从零开始</text>
						</view>
						<view v-for="t in templates" :key="t.id" class="tpl" @click="createFromTemplate(t)">
							<view class="tpl-icon" :style="{ background: (t.color || '#10b981') + '22' }"><app-icon :name="templateIcon(t)" :size="40" :color="t.color || '#10b981'" /></view>
							<text class="tpl-title">{{ t.name }}</text>
							<text class="tpl-desc">{{ t.category }} · {{ t.question_count }} 题{{ t.builtin ? '' : ' · 企业模板' }}</text>
						</view>
					</view>
					<text v-if="templatesLoaded && !templates.length" class="empty-text">暂无模板</text>
				</scroll-view>
			</view>
		</view>

		<!-- 二维码弹层 -->
		<view v-if="qrItem" class="mask" @click="qrItem = null">
			<view class="qr" @click.stop>
				<text class="qr-title">{{ qrItem.title }}</text>
				<!-- #ifndef H5 -->
				<view class="qr-kinds">
					<view class="qr-kind" :class="{ 'qr-kind--on': qrKind === 'h5' }" @click="switchQrKind('h5')"><text class="qr-kind-text">网页二维码</text></view>
					<view class="qr-kind" :class="{ 'qr-kind--on': qrKind === 'mp' }" @click="switchQrKind('mp')"><text class="qr-kind-text">小程序码</text></view>
				</view>
				<!-- #endif -->
				<text class="qr-sub">{{ qrKind === 'mp' ? '微信扫码直接打开小程序填写' : '微信扫一扫打开网页填写' }}{{ qrItem.access === 'login' ? '（需登录）' : '（访客免登录）' }}</text>
				<view class="qr-box">
					<image v-if="qrPath" class="qr-img" :src="qrPath" mode="aspectFit" @longpress="saveQr" />
					<view v-else class="qr-loading"><text class="qr-loading-text">{{ qrError || '生成中…' }}</text></view>
				</view>
				<text class="qr-code">编码 {{ qrItem.code }}</text>
				<view class="qr-actions">
					<view class="qr-act" @click="copyLink(qrItem)"><text class="qr-act-text">复制链接</text></view>
					<view class="qr-act qr-act--primary" @click="saveQr"><text class="qr-act-primary-text">保存图片</text></view>
				</view>
			</view>
		</view>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { scanQrCode, resolveScanTarget, isScanCancelled } from '@/utils/mp/scan.js'
// #ifdef H5
import { shareLink } from '@/utils/mp/share.js'
// #endif
// #ifdef H5
import { triggerH5Download, showInAppDownloadHint } from '@/utils/ui/h5-download.js'
// #endif
import { onShow } from '@dcloudio/uni-app'
import { useUiModeStore } from '@/store/ui-mode.js'
import { fetchSurveyMe, fetchSurveys, fetchSurveyTemplates, useSurveyTemplate, fetchSurveyQrcode, transitionSurvey, copySurvey, deleteSurvey, createSurvey } from '@/api/survey.js'
import { formatRelativeTime } from '@/utils/ai/studio.js'
import { fetchWxacode } from '@/api/mp.js'
import { getMpConfigCached, requestSubscribe, SUBSCRIBE_KEYS } from '@/utils/mp/mp-bridge.js'

const uiStore = useUiModeStore()
const largeFontMode = computed(() => uiStore.largeFontMode)

const FILTERS = [
	{ key: 'all', label: '全部' },
	{ key: 'published', label: '进行中' },
	{ key: 'exam', label: '考试' },
	{ key: 'draft', label: '草稿' },
	{ key: 'paused', label: '已暂停' },
	{ key: 'ended', label: '已结束' }
]
const STATUS_LABEL = { draft: '草稿', published: '进行中', paused: '已暂停', ended: '已结束' }
const PAGE_SIZE = 20

const me = ref(null)
const list = ref([])
const meta = ref({ total: 0, page: 0, page_size: PAGE_SIZE, last_page: 1 })
const loaded = ref(false)
const loading = ref(false)
const refreshing = ref(false)
const error = ref('')
const filter = ref('all')
const keyword = ref('')
const scope = ref('')
const showTemplates = ref(false)
const templates = ref([])
const templatesLoaded = ref(false)
const qrItem = ref(null)
const qrPath = ref('')
const qrError = ref('')

const activeCount = computed(() => list.value.filter((s) => s.status === 'published').length)
const examCount = computed(() => list.value.filter((s) => s.is_exam).length)
const totalResponses = computed(() => list.value.reduce((a, s) => a + Number(s.response_count || 0), 0).toLocaleString('zh-CN'))
const filtered = computed(() => (filter.value === 'exam' ? list.value.filter((s) => s.is_exam) : list.value))

const toast = (title) => uni.showToast({ title, icon: 'none', duration: 2200 })

// ---------- 载入 ----------

async function load(page = 1) {
	if (loading.value) return
	loading.value = true
	try {
		const status = filter.value === 'all' || filter.value === 'exam' ? '' : filter.value
		const { data, meta: m } = await fetchSurveys({ status, keyword: keyword.value.trim(), scope: scope.value, page, page_size: PAGE_SIZE })
		list.value = page === 1 ? data : list.value.concat(data)
		meta.value = m
		error.value = ''
	} catch (e) {
		error.value = (e && e.message) || '载入失败'
		if (page > 1) toast(error.value)
	} finally {
		loading.value = false
		loaded.value = true
	}
}

const reload = () => load(1)
const loadMore = () => {
	if (meta.value.page < meta.value.last_page) load(meta.value.page + 1)
}

async function onRefresh() {
	refreshing.value = true
	await Promise.all([load(1), loadMe()])
	refreshing.value = false
}

async function loadMe() {
	try {
		me.value = await fetchSurveyMe()
	} catch (e) {
		// 不影响列表
	}
}

const setFilter = (key) => {
	if (filter.value === key) return
	const wasServer = filter.value !== 'all' && filter.value !== 'exam'
	const isServer = key !== 'all' && key !== 'exam'
	filter.value = key
	if (wasServer || isServer) load(1)
}
const clearKeyword = () => {
	keyword.value = ''
	load(1)
}
const toggleScope = () => {
	scope.value = scope.value === 'mine' ? '' : 'mine'
	load(1)
}

// ---------- 扫码 / 填写 / 统计 ----------

const scan = () => {
	// 小程序 uni.scanCode / H5 摄像头取景（jsQR）统一走 H1 的 utils/mp/scan.js
	scanQrCode()
		.then((text) => {
			const raw = String(text || '').trim()
			const target = resolveScanTarget(raw)
			if (target) {
				uni.navigateTo({ url: target })
				return
			}
			const m = raw.match(/\/s\/([A-Za-z0-9_-]+)/) || raw.match(/code=([A-Za-z0-9_-]+)/)
			const code = m ? m[1] : raw
			if (!code) return
			uni.navigateTo({ url: `/pages/survey/fill?code=${encodeURIComponent(code)}` })
		})
		.catch((e) => {
			if (isScanCancelled(e)) return
			// 扫不了（没摄像头权限等）：退回手输编码
			uni.showModal({
				title: '输入问卷编码',
				editable: true,
				placeholderText: '问卷编码或链接',
				success: (r) => {
					if (!r.confirm || !r.content) return
					const m = r.content.match(/\/s\/([A-Za-z0-9_-]+)/)
					uni.navigateTo({ url: `/pages/survey/fill?code=${encodeURIComponent(m ? m[1] : r.content.trim())}` })
				}
			})
		})
}

const fill = (s) => {
	if (!s.open) {
		toast(s.open_reason || '问卷当前不可填写')
		return
	}
	uni.navigateTo({ url: `/pages/survey/fill?code=${encodeURIComponent(s.code)}` })
}
const openStats = (s) => uni.navigateTo({ url: `/pages/survey/stats?id=${s.id}` })

// ---------- 二维码 ----------

/** 'h5' = survey-service 生成的网页二维码（/s/<code>）；'mp' = 微信小程序码（scene=s=<code> → pages/survey/fill） */
const qrKind = ref('h5')
const qrCache = { h5: {}, mp: {} }
let qrSeq = 0

async function loadQr(s, kind) {
	const seq = ++qrSeq
	qrPath.value = qrCache[kind][s.id] || ''
	qrError.value = ''
	if (qrPath.value) return
	try {
		const path =
			kind === 'mp'
				? await fetchWxacode({ page: 'pages/survey/fill', scene: `s=${s.code}`, width: 430 })
				: await fetchSurveyQrcode(s.id, 480)
		if (seq !== qrSeq) return
		qrCache[kind][s.id] = path
		qrPath.value = path
	} catch (e) {
		if (seq !== qrSeq) return
		qrError.value = (e && e.message) || '二维码获取失败'
	}
}

async function showQr(s) {
	if (s.status === 'draft') {
		toast('草稿还没有发布，先在电脑端发布后再分享')
		return
	}
	qrItem.value = s
	qrKind.value = 'h5'
	await loadQr(s, 'h5')
}

function switchQrKind(kind) {
	if (!qrItem.value || qrKind.value === kind) return
	qrKind.value = kind
	loadQr(qrItem.value, kind)
}
const copyLink = (s) => {
	const url = s.share_url || ''
	if (!url) return toast('没有可用链接')
	// #ifdef H5
	// 手机浏览器：有系统分享面板用系统分享，没有就复制（H1 的 utils/mp/share.js）
	shareLink({ title: s.title || '问卷', url })
	return
	// #endif
	uni.setClipboardData({ data: url, success: () => toast('填写链接已复制') })
}
const saveQr = () => {
	if (!qrPath.value) return
	// #ifdef H5
	// 手机浏览器没有相册 API：<a download>；微信等内置浏览器不支持下载，提示长按图片
	if (!triggerH5Download(qrPath.value, `问卷二维码-${(qrItem.value && qrItem.value.code) || ''}.png`)) {
		showInAppDownloadHint('图片')
	}
	return
	// #endif
	uni.saveImageToPhotosAlbum({
		filePath: qrPath.value,
		success: () => toast('二维码已保存到相册'),
		fail: (e) => {
			if (/auth|deny/i.test(String(e && e.errMsg))) {
				uni.showModal({ title: '需要相册权限', content: '请在设置中允许保存到相册', confirmText: '去设置', success: (r) => r.confirm && uni.openSetting() })
			} else toast('保存失败')
		}
	})
}

// ---------- 更多操作 ----------

function more(s) {
	const items = []
	if (s.can_manage) {
		if (s.status === 'draft') items.push({ label: s.question_count ? '发布' : '发布（需先在电脑端添加题目）', action: 'publish', disabled: !s.question_count })
		if (s.status === 'published') items.push({ label: '暂停回收', action: 'pause' }, { label: '结束问卷', action: 'end' })
		if (s.status === 'paused') items.push({ label: '恢复回收', action: 'resume' }, { label: '结束问卷', action: 'end' })
	}
	if (s.status !== 'draft') items.push({ label: '复制填写链接', action: 'link' })
	items.push({ label: '复制为新问卷', action: 'copy' })
	if (s.can_manage) items.push({ label: '删除', action: 'delete' })
	uni.showActionSheet({
		itemList: items.map((i) => i.label),
		success: async (res) => {
			const it = items[res.tapIndex]
			if (!it || it.disabled) return
			if (it.action === 'link') return copyLink(s)
			if (it.action === 'delete') {
				uni.showModal({
					title: '删除问卷',
					content: `确定删除《${s.title}》？${s.response_count ? `已回收的 ${s.response_count} 份答卷会一并删除，` : ''}此操作不可恢复。`,
					confirmColor: '#dc2626',
					success: async (r) => {
						if (!r.confirm) return
						try {
							await deleteSurvey(s.id)
							list.value = list.value.filter((x) => x.id !== s.id)
							meta.value.total = Math.max(0, meta.value.total - 1)
							toast('已删除')
						} catch (e) {
							toast((e && e.message) || '删除失败')
						}
					}
				})
				return
			}
			try {
				if (it.action === 'copy') {
					await copySurvey(s.id)
					toast('已复制为新草稿')
					load(1)
					return
				}
				// 发布 / 恢复回收时顺带请求「问卷回收提醒」订阅（微信要求在点击链路里同步发起，所以放在任何 await 之前；
				// 网关没配模板时 requestSubscribe 直接返回，不弹窗）
				if (it.action === 'publish' || it.action === 'resume') {
					await requestSubscribe([SUBSCRIBE_KEYS.SURVEY_RESULT])
				}
				const updated = await transitionSurvey(s.id, it.action)
				const i = list.value.findIndex((x) => x.id === s.id)
				if (i >= 0) list.value.splice(i, 1, { ...list.value[i], ...updated })
				toast({ publish: '已发布', pause: '已暂停回收', resume: '已恢复回收', end: '问卷已结束' }[it.action] || '操作成功')
			} catch (e) {
				toast((e && e.message) || '操作失败')
			}
		}
	})
}

// ---------- 模板 ----------

const templateIcon = (t) => {
	const n = `${t.name || ''}${t.category || ''}`
	if (/考试|测验|知识/.test(n)) return 'graduation-cap'
	if (/满意|评价|评分/.test(n)) return 'star'
	if (/访客|登记|报名/.test(n)) return 'id-card'
	if (/隐患|巡检|检查|安全/.test(n)) return 'flame'
	if (/培训/.test(n)) return 'graduation-cap'
	return 'file-text'
}

async function openTemplates() {
	showTemplates.value = true
	if (templatesLoaded.value) return
	try {
		templates.value = await fetchSurveyTemplates()
	} catch (e) {
		toast((e && e.message) || '模板载入失败')
	} finally {
		templatesLoaded.value = true
	}
}

async function afterCreated(created) {
	showTemplates.value = false
	await load(1)
	uni.showModal({
		title: '草稿已创建',
		content: `《${created.title}》已保存为草稿。题目编辑与发布请在电脑端「问卷管理」完成，发布后即可在这里分享二维码与查看统计。`,
		showCancel: false
	})
}

async function createFromTemplate(t) {
	try {
		const created = await useSurveyTemplate(t.id)
		await afterCreated(created)
	} catch (e) {
		toast((e && e.message) || '创建失败')
	}
}

async function createBlank() {
	try {
		const created = await createSurvey('未命名问卷')
		await afterCreated(created || { title: '未命名问卷' })
	} catch (e) {
		toast((e && e.message) || '创建失败')
	}
}

onShow(() => {
	load(1)
	if (!me.value) loadMe()
	// 预热 /mp/config（订阅模板 id），requestSubscribe 只读缓存
	getMpConfigCached().catch(() => undefined)
})
</script>

<style scoped>
.sv {
	height: 100vh;
	background: #f4f6fb;
	display: flex;
	flex-direction: column;
}

.nav-btn {
	padding: 6rpx 18rpx;
	border-radius: 999rpx;
	background: #10b981;
}

.nav-btn-text {
	font-size: 22rpx;
	color: #fff;
	font-weight: 700;
}

.sv-scroll {
	flex: 1;
	min-height: 0;
}

.hero {
	position: relative;
	overflow: hidden;
	margin: 10rpx 28rpx 0;
	border-radius: 30rpx;
	background: linear-gradient(135deg, #065f46 0%, #10b981 55%, #6ee7b7 100%);
	padding: 30rpx 26rpx 26rpx;
	box-shadow: 0 16rpx 36rpx rgba(16, 185, 129, 0.3);
}

.hero-glow {
	position: absolute;
	right: -80rpx;
	top: -80rpx;
	width: 260rpx;
	height: 260rpx;
	border-radius: 50%;
	background: radial-gradient(circle, rgba(255, 255, 255, 0.4), rgba(255, 255, 255, 0) 70%);
}

.hero-stats {
	position: relative;
	display: flex;
	flex-direction: row;
}

.hero-stat {
	flex: 1;
	display: flex;
	flex-direction: column;
}

.hero-stat-num {
	font-size: 48rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1;
}

.hero-stat-label {
	margin-top: 8rpx;
	font-size: 21rpx;
	color: rgba(255, 255, 255, 0.8);
}

.hero-actions {
	position: relative;
	display: flex;
	flex-direction: row;
	gap: 12rpx;
	margin-top: 26rpx;
}

.hero-act {
	flex: 1;
	height: 84rpx;
	border-radius: 20rpx;
	background: rgba(255, 255, 255, 0.18);
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
	gap: 8rpx;
}

.hero-act--primary {
	background: #fff;
}

.hero-act-text {
	font-size: 24rpx;
	color: #fff;
	font-weight: 600;
}

.hero-act--primary .hero-act-text {
	color: #065f46;
	font-weight: 700;
}

.filters {
	display: flex;
	flex-direction: row;
	gap: 10rpx;
	padding: 22rpx 28rpx 8rpx;
	flex-wrap: wrap;
}

.filter {
	padding: 10rpx 20rpx;
	border-radius: 999rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
}

.filter--on {
	background: #d1fae5;
	border-color: #10b981;
}

.filter-text {
	font-size: 22rpx;
	color: #334155;
}

.filter--on .filter-text {
	color: #065f46;
	font-weight: 700;
}

.search {
	margin: 8rpx 28rpx 0;
	height: 64rpx;
	border-radius: 999rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 0 20rpx;
	gap: 10rpx;
}

.search-input {
	flex: 1;
	font-size: 23rpx;
	color: #0f172a;
	height: 64rpx;
}

.search-clear { padding: 6rpx; }

.list {
	padding: 14rpx 28rpx 0;
}

.card {
	background: #fff;
	border-radius: 24rpx;
	padding: 22rpx;
	margin-bottom: 16rpx;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.04);
}

.card-top {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 10rpx;
}

.card-type {
	padding: 4rpx 14rpx;
	border-radius: 8rpx;
}

.card-type--red { background: #fee2e2; }
.card-type--blue { background: #dbeafe; }

.card-type-text {
	font-size: 19rpx;
	color: #0f172a;
	font-weight: 700;
}

.card-status {
	padding: 4rpx 12rpx;
	border-radius: 999rpx;
	background: #f1f5f9;
}

.card-status--published { background: #d1fae5; }
.card-status--paused { background: #fef3c7; }

.card-status-text {
	font-size: 19rpx;
	color: #64748b;
}

.card-status--published .card-status-text { color: #047857; font-weight: 600; }
.card-status--paused .card-status-text { color: #b45309; font-weight: 600; }

.card-dirty {
	font-size: 19rpx;
	color: #d97706;
}

.card-anon {
	font-size: 19rpx;
	color: #0ea5e9;
	margin-left: auto;
}

.card-title {
	display: block;
	margin-top: 14rpx;
	font-size: 29rpx;
	font-weight: 700;
	color: #0f172a;
	line-height: 1.4;
}

.card-meta {
	display: block;
	margin-top: 6rpx;
	font-size: 21rpx;
	color: #94a3b8;
}

.card-progress {
	display: flex;
	flex-direction: row;
	align-items: center;
	margin-top: 14rpx;
}

.card-progress-bar {
	flex: 1;
	height: 10rpx;
	border-radius: 5rpx;
	background: #f1f5f9;
	overflow: hidden;
	margin-right: 14rpx;
}

.card-progress-fill {
	height: 100%;
	border-radius: 5rpx;
}

.card-progress-fill--red { background: linear-gradient(90deg, #f87171, #ef4444); }
.card-progress-fill--green { background: linear-gradient(90deg, #34d399, #10b981); }

.card-progress-text {
	font-size: 21rpx;
	color: #334155;
	font-weight: 600;
}

.card-actions {
	display: flex;
	flex-direction: row;
	gap: 10rpx;
	margin-top: 16rpx;
	padding-top: 14rpx;
	border-top: 1rpx solid #f1f5f9;
}

.card-act {
	flex: 1;
	height: 60rpx;
	border-radius: 30rpx;
	background: #f8fafc;
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
	gap: 6rpx;
}

.card-act--disabled { opacity: 0.45; }

.card-act--more {
	flex: 0 0 72rpx;
}

.card-act-text {
	font-size: 22rpx;
	color: #334155;
}

.empty {
	padding: 80rpx 0;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.empty-text {
	display: block;
	font-size: 24rpx;
	color: #94a3b8;
	text-align: center;
}

.empty-btn {
	margin-top: 20rpx;
	padding: 14rpx 36rpx;
	border-radius: 999rpx;
	background: #10b981;
}

.empty-btn-text {
	font-size: 24rpx;
	color: #fff;
	font-weight: 700;
}

.more {
	padding: 16rpx 0;
	display: flex;
	align-items: center;
	justify-content: center;
}

.more-text {
	font-size: 22rpx;
	color: #10b981;
}

.sv-bottom {
	height: calc(30rpx + env(safe-area-inset-bottom));
}

.mask {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 1200;
	background: rgba(15, 23, 42, 0.55);
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
}

.sheet {
	background: #fff;
	border-radius: 32rpx 32rpx 0 0;
	padding: 20rpx 28rpx;
	padding-bottom: calc(30rpx + env(safe-area-inset-bottom));
	max-height: 80vh;
	display: flex;
	flex-direction: column;
}

.sheet-handle {
	width: 72rpx;
	height: 8rpx;
	border-radius: 4rpx;
	background: #e2e8f0;
	margin: 0 auto 18rpx;
}

.sheet-title {
	display: block;
	font-size: 30rpx;
	font-weight: 700;
	color: #0f172a;
}

.sheet-sub {
	display: block;
	margin: 6rpx 0 18rpx;
	font-size: 21rpx;
	color: #94a3b8;
	line-height: 1.5;
}

.tpl-scroll {
	flex: 1;
	min-height: 0;
	max-height: 60vh;
}

.tpl-grid {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 14rpx;
}

.tpl {
	width: calc(50% - 7rpx);
	box-sizing: border-box;
	border-radius: 20rpx;
	background: #f8fafc;
	border: 1rpx solid #eef2f7;
	padding: 22rpx;
	display: flex;
	flex-direction: column;
}

.tpl-icon {
	width: 64rpx;
	height: 64rpx;
	border-radius: 18rpx;
	background: #fff;
	display: flex;
	align-items: center;
	justify-content: center;
}

.tpl-title {
	margin-top: 10rpx;
	font-size: 26rpx;
	font-weight: 700;
	color: #0f172a;
}

.tpl-desc {
	margin-top: 4rpx;
	font-size: 20rpx;
	color: #94a3b8;
}

.qr {
	margin: auto 48rpx;
	margin-bottom: auto;
	align-self: center;
	background: #fff;
	border-radius: 32rpx;
	padding: 36rpx 32rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
	width: calc(100% - 96rpx);
	box-sizing: border-box;
}

.qr-title {
	font-size: 30rpx;
	font-weight: 700;
	color: #0f172a;
	text-align: center;
}

.qr-kinds {
	display: flex;
	margin-top: 18rpx;
	padding: 4rpx;
	border-radius: 999rpx;
	background: #f1f5f9;
}

.qr-kind {
	padding: 10rpx 26rpx;
	border-radius: 999rpx;
}

.qr-kind--on {
	background: #fff;
	box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.08);
}

.qr-kind-text {
	font-size: 23rpx;
	color: #64748b;
}

.qr-kind--on .qr-kind-text {
	color: #1866ff;
	font-weight: 600;
}

.qr-sub {
	margin-top: 12rpx;
	font-size: 21rpx;
	color: #64748b;
	text-align: center;
}

.qr-box {
	position: relative;
	margin-top: 26rpx;
	width: 420rpx;
	height: 420rpx;
	padding: 16rpx;
	box-sizing: border-box;
	border-radius: 20rpx;
	background: #fff;
	border: 1rpx solid #e2e8f0;
}

.qr-img {
	width: 100%;
	height: 100%;
}

.qr-loading {
	width: 100%;
	height: 100%;
	display: flex;
	align-items: center;
	justify-content: center;
}

.qr-loading-text {
	font-size: 22rpx;
	color: #94a3b8;
}

.qr-code {
	margin-top: 16rpx;
	font-size: 22rpx;
	color: #94a3b8;
	letter-spacing: 2rpx;
}

.qr-actions {
	display: flex;
	flex-direction: row;
	gap: 14rpx;
	margin-top: 26rpx;
	width: 100%;
}

.qr-act {
	flex: 1;
	height: 76rpx;
	border-radius: 38rpx;
	background: #f1f5f9;
	display: flex;
	align-items: center;
	justify-content: center;
}

.qr-act--primary {
	background: #10b981;
}

.qr-act-text {
	font-size: 24rpx;
	color: #334155;
	font-weight: 600;
}

.qr-act-primary-text {
	font-size: 24rpx;
	color: #fff;
	font-weight: 700;
}

.sv--large .card-title { font-size: 33rpx; }
.sv--large .card-meta { font-size: 24rpx; }
.sv--large .card-act-text { font-size: 26rpx; }
.sv--large .hero-act-text { font-size: 28rpx; }
</style>
