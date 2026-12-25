<template>
	<view class="fl-page" :class="{ 'fl-page--large': largeFont }" :style="pageStyle">
		<column-state v-if="loadError" :system-id="route.systemId" :column-id="route.columnId" :kind="errorKind" :message="loadError" @retry="reload">
			<view class="fl-state">
				<text class="fl-state__text">{{ loadError }}</text>
				<view v-if="canRetry" class="fl-state__btn" @click="reload"><text class="fl-state__btn-text">重试</text></view>
			</view>
		</column-state>
		<template v-else>
			<view class="fl-tools">
				<view class="fl-search">
					<text class="fl-search__icon">⌕</text>
					<input
						v-model="searchInput"
						class="fl-search__input"
						type="text"
						confirm-type="search"
						:maxlength="60"
						placeholder="搜编号、名称、人名等"
						@input="onSearchInput"
						@confirm="applySearch"
					/>
					<text v-if="searchInput" class="fl-search__clear" @click="clearSearch">清除</text>
				</view>
				<view class="fl-tabs">
					<view
						v-for="tab in tabs"
						:key="tab.key"
						class="fl-tab"
						:class="{ 'fl-tab--on': status === tab.key }"
						@click="switchTab(tab.key)"
					>
						<text class="fl-tab__text">{{ tab.label }}{{ tab.count ? ` ${tab.count}` : '' }}</text>
					</view>
				</view>
			</view>

			<scroll-view
				scroll-y
				class="fl-scroll"
				refresher-enabled
				:refresher-triggered="refreshing"
				:lower-threshold="120"
				@refresherrefresh="onRefresh"
				@scrolltolower="loadMore"
			>
				<column-state
					v-if="ready && !loading && !items.length && !keyword && !status"
					:system-id="route.systemId"
					:column-id="route.columnId"
					:kind="emptyInfo.kind"
					:info="emptyInfo"
					@create="createRecord"
				>
					<view class="fl-state fl-state--inline"><text class="fl-state__text">{{ emptyText }}</text></view>
				</column-state>
				<view v-else-if="ready && !loading && !items.length" class="fl-state fl-state--inline">
					<text class="fl-state__text">{{ emptyText }}</text>
					<view v-if="keyword" class="fl-state__btn fl-state__btn--ghost" @click="clearSearch">
						<text class="fl-state__btn-text">看全部</text>
					</view>
				</view>

				<view
					v-for="row in rows"
					:key="row.id"
					class="fl-card"
					hover-class="fl-card--hover"
					@click="openRecord(row)"
				>
					<view class="fl-card__top">
						<text class="fl-card__title">{{ row.title }}</text>
						<text v-if="row.state" class="fl-card__status" :class="`fl-card__status--${row.state.tone}`">{{ row.state.text }}</text>
					</view>
					<view v-for="line in row.lines" :key="line.label" class="fl-card__line">
						<text class="fl-card__label">{{ line.label }}</text>
						<text class="fl-card__value">{{ line.value }}</text>
					</view>
					<text v-if="row.waiting" class="fl-card__wait">{{ row.waiting }}</text>
					<view class="fl-card__foot">
						<text class="fl-card__time">{{ row.time }}</text>
						<view v-if="row.actions.removeDraft" class="fl-card__btn fl-card__btn--plain" @click.stop="removeDraft(row)">
							<text class="fl-card__btn-text fl-card__btn-text--plain">删除</text>
						</view>
						<view v-if="row.actions.edit" class="fl-card__btn" @click.stop="editRecord(row)">
							<text class="fl-card__btn-text">{{ row.isDraft ? '继续填写' : '编辑' }}</text>
						</view>
						<view v-else-if="row.actions.resubmit" class="fl-card__btn" @click.stop="resubmitRecord(row)">
							<text class="fl-card__btn-text">修改后重交</text>
						</view>
					</view>
				</view>

				<view class="fl-foot">
					<text class="fl-foot__text">{{ footText }}</text>
				</view>
			</scroll-view>

			<view v-if="ready && access.canCreate && !madeByRule" class="fl-fab" @click="createRecord">
				<text class="fl-fab__text">＋ 新增</text>
			</view>
		</template>
	</view>
</template>

<script setup>
/**
 * 表单数据列表：栏目点进来先到这里（也是二维码 purpose=view_list 的落点）。
 * 能看就能进；新增、编辑按 effective-access 显示。从表单页回来会自动刷新。
 */
import { computed, reactive, ref } from 'vue'
import { onLoad, onShow, onUnload } from '@dcloudio/uni-app'
import {
	fetchFormDefinition,
	fetchColumnEffectiveAccess,
	parseDefinitionPayload,
	buildRuntimeFormUrl,
	deleteFormInstance
} from '@/api/form.js'
import { queryFormInstances, fetchApprovalStatesByForms } from '@/api/form-list.js'
import { fetchMyInstances } from '@/api/approval.js'
import { fetchSystemColumnList } from '@/api/system-column.js'
import { fetchAllMembersCached } from '@/utils/org/org-service.js'
import { buildUniappPageUrl, mergeLaunchOptionsFromHash, normalizeQueryValue } from '@/utils/core/entry-url.js'
import ColumnState from '@/components/column-state/column-state.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { kindOfError } from '@/utils/app/page-state.js'
import { findHomeColumn, isProductHomeOn } from '@/utils/app/product-home.js'
import { cardFields, keywordFields, formatCardValue, formatRowTime, readAccess, rowActions, rowStatus } from '@/utils/app/form-list.js'

const PER_PAGE = 20
const uiMode = useUiModeStore()

const route = reactive({ systemId: '', columnId: '', title: '', formType: '' })
const formTitle = ref('')
const definitionId = ref('')
const fields = ref([])
const access = reactive({ canCreate: false, canRead: false, canMutate: false, scope: '' })
/** 开了新首页才有：这张表是不是程序自动生成的、从哪来 */
const homeColumn = ref(null)
const largeFont = ref(false)
const errorKind = ref('')
const items = ref([])
const page = ref(0)
const lastPage = ref(1)
const total = ref(0)
const counts = ref({})
const status = ref('')
const searchInput = ref('')
const keyword = ref('')
const loading = ref(false)
const refreshing = ref(false)
const ready = ref(false)
const loadError = ref('')
const canRetry = ref(true)
/** 审批状态：form_instance_id → { instance_id, status, current_node_name, pending_assignee_ids } */
const flows = ref({})
/** 我发起的、还能改的审批实例 id */
const mineIds = ref(new Set())
const memberNames = ref({})

let seq = 0
let searchTimer = null
let shownOnce = false

const pageStyle = computed(() => {
	const h = uni.getSystemInfoSync().windowHeight || 667
	return { height: `${h}px` }
})

const isFlow = computed(() => route.formType === 'flow')

const tabs = computed(() => [
	{ key: '', label: '全部', count: 0 },
	{ key: 'submitted', label: '已提交', count: 0 },
	{ key: 'draft', label: '草稿', count: Number(counts.value?.draft) || 0 }
])

const emptyText = computed(() => {
	if (keyword.value) return `没有找到含「${keyword.value}」的数据`
	if (status.value === 'draft') return '没有草稿'
	return access.canCreate ? '还没有数据，点右下角「新增」填第一条' : '还没有数据'
})

const madeByRule = computed(() => homeColumn.value?.kind === 'auto')

/** 空列表：自动生成的说从哪来；只能看自己的说清楚；能填的给「开始填」 */
const emptyInfo = computed(() => {
	const c = homeColumn.value
	const own = !!access.scope && access.scope !== 'manage_all'
	const auto = c?.kind === 'auto' || (c?.made_by_rule && !access.canCreate)
	return {
		kind: auto ? 'auto' : own && !access.canCreate ? 'scoped' : access.canCreate ? (own ? 'scoped' : 'first') : 'view',
		scope: access.scope,
		canCreate: access.canCreate,
		sources: c?.sources || [],
		sourceHidden: c?.source_hidden === true
	}
})

const footText = computed(() => {
	if (loading.value) return '加载中…'
	if (!items.value.length) return ''
	return page.value >= lastPage.value ? `共 ${total.value} 条，没有更多了` : '往上拉，看更多'
})

const shownFields = computed(() => cardFields(fields.value))

function waitingText(flow) {
	if (flow?.status !== 'running') return ''
	const names = (flow.pending_assignee_ids || []).map((id) => memberNames.value[String(id)]).filter(Boolean)
	const who = names.length > 3 ? `${names.slice(0, 3).join('、')} 等 ${names.length} 人` : names.join('、')
	if (who) return `等 ${who} 处理`
	return flow.current_node_name ? `当前环节：${flow.current_node_name}` : ''
}

const rows = computed(() =>
	items.value.map((item) => {
		const values = item.root_values || {}
		const cells = shownFields.value
			.map((f) => ({ label: f.label || f.code, value: formatCardValue(f, values[f.code]) }))
			.filter((c) => c.value)
		const id = String(item.mongo_instance_id || item.index_id || '')
		const flow = flows.value[id]
		return {
			id,
			title: cells[0]?.value || (item.index_id ? `第 ${item.index_id} 号记录` : '未填写内容'),
			lines: cells.slice(1),
			state: rowStatus(item, flow),
			waiting: waitingText(flow),
			time: formatRowTime(item.created_at),
			isDraft: item.status === 'draft',
			flow,
			actions: rowActions(item, {
				access,
				isFlow: isFlow.value || !!flow,
				flow,
				mine: flow ? mineIds.value.has(Number(flow.instance_id)) : false
			})
		}
	})
)

function fail(message, retry = true, kind = '') {
	errorKind.value = kind
	loadError.value = message
	canRetry.value = retry
}

function explain(e, fallback) {
	if (e?.statusCode === 403) return '你没有看这个栏目的权限，需要的话请联系管理员'
	if (e?.statusCode === 404) return '这个栏目不存在或已经删除'
	const message = String(e?.message || '')
	if (!e?.statusCode || /timeout|fail|network/i.test(message)) return '网络不太好，没加载出来，请重试'
	// 服务器自己出错时的原话多半是英文，员工看不懂
	if (e.statusCode >= 500) return fallback
	return message || fallback
}

/** 二维码 / 旧链接没带表单类型：从栏目清单里查。查不到就看有没有审批状态 */
async function ensureFormType() {
	if (route.formType) return
	try {
		const res = await fetchSystemColumnList(route.systemId)
		const list = Array.isArray(res) ? res : res?.items || res?.data || []
		const hit = list.find((c) => String(c.id) === route.columnId)
		if (hit) route.formType = hit.node_type === 'flow_form' ? 'flow' : 'normal'
	} catch {
		// 查不到不影响看数据
	}
}

async function loadHomeInfo() {
	if (!(await isProductHomeOn(route.systemId))) return
	largeFont.value = uiMode.largeFontMode
	homeColumn.value = await findHomeColumn(route.systemId, route.columnId).catch(() => null)
}

async function prepare() {
	Object.assign(access, readAccess(await fetchColumnEffectiveAccess(route.systemId, route.columnId)))
	if (!access.canRead && !access.canCreate) {
		const err = new Error('no access')
		err.statusCode = 403
		throw err
	}
	const [payload] = await Promise.all([fetchFormDefinition(route.systemId, route.columnId), ensureFormType(), loadHomeInfo()])
	const parsed = parseDefinitionPayload(payload)
	definitionId.value = parsed.definitionId ? String(parsed.definitionId) : ''
	fields.value = Array.isArray(parsed.fieldSchema) ? parsed.fieldSchema : []
	formTitle.value = route.title || parsed.title || '数据列表'
	uni.setNavigationBarTitle({ title: formTitle.value })
	if (!definitionId.value) {
		fail('这个栏目还没有做好表单，请联系管理员', false, 'unready')
		return false
	}
	return true
}

async function loadFlows(list, mySeq) {
	const ids = list.filter((r) => r.status !== 'draft').map((r) => String(r.mongo_instance_id || '')).filter(Boolean)
	if (!ids.length || route.formType === 'normal') return
	try {
		// 一次最多问 100 条
		const chunks = []
		for (let i = 0; i < ids.length; i += 100) chunks.push(ids.slice(i, i + 100))
		const parts = await Promise.all(chunks.map((c) => fetchApprovalStatesByForms(route.systemId, c)))
		if (mySeq !== seq) return
		const got = parts.flatMap((p) => (Array.isArray(p?.items) ? p.items : []))
		if (!got.length) return
		const next = { ...flows.value }
		got.forEach((f) => { next[String(f.form_instance_id)] = f })
		flows.value = next
		if (got.some((f) => ['returned', 'revoked'].includes(f.status))) loadMine()
		if (got.some((f) => f.status === 'running' && f.pending_assignee_ids?.length)) loadMemberNames()
	} catch {
		// 审批状态拿不到时照样能看数据
	}
}

async function loadMine() {
	const parts = await Promise.all(
		['returned', 'revoked'].map((s) => fetchMyInstances({ system_id: route.systemId, status: s }).catch(() => null))
	)
	mineIds.value = new Set(parts.flatMap((p) => (Array.isArray(p?.items) ? p.items : [])).map((r) => Number(r.instance_id ?? r.id)))
}

async function loadMemberNames() {
	if (Object.keys(memberNames.value).length) return
	try {
		const map = {}
		;(await fetchAllMembersCached()).forEach((m) => {
			const name = String(m.display_name || m.name || '').trim()
			if (m.user_id && name) map[String(m.user_id)] = name
		})
		memberNames.value = map
	} catch {
		// 没有名字就显示环节名
	}
}

async function loadPage(next, perPage = PER_PAGE) {
	seq += 1
	const mySeq = seq
	loading.value = true
	const kw = keywordFields(fields.value)
	try {
		const body = await queryFormInstances({
			systemId: route.systemId,
			columnId: route.columnId,
			definitionId: definitionId.value,
			page: next,
			perPage,
			status: status.value,
			keyword: keyword.value,
			keywordFieldIds: kw.ids,
			fieldTypes: kw.types,
			withStatusCounts: next === 1
		})
		if (mySeq !== seq) return
		const list = Array.isArray(body?.items) ? body.items : []
		const pg = body?.pagination || {}
		items.value = next === 1 ? list : items.value.concat(list)
		total.value = Number(pg.total) || 0
		// 刷新时一次拿了好几页的量，折算回 20 条一页
		page.value = next === 1 ? Math.max(1, Math.ceil(perPage / PER_PAGE)) : next
		lastPage.value = Math.max(1, Math.ceil(total.value / PER_PAGE))
		if (next === 1 && body?.status_counts) counts.value = body.status_counts
		ready.value = true
		loadFlows(list, mySeq)
	} catch (e) {
		if (mySeq !== seq) return
		if (next === 1 && !items.value.length) fail(explain(e, '没加载出来，请重试'), true, kindOfError(e))
		else uni.showToast({ title: explain(e, '没加载出来，请重试'), icon: 'none' })
	} finally {
		if (mySeq === seq) loading.value = false
	}
}

async function reload() {
	loadError.value = ''
	loading.value = true
	try {
		if (!definitionId.value && !(await prepare())) return
		await loadPage(1)
	} catch (e) {
		fail(explain(e, '没加载出来，请重试'), e?.statusCode !== 403 && e?.statusCode !== 404, kindOfError(e))
	} finally {
		if (loadError.value) loading.value = false
	}
}

/** 从表单页回来：悄悄重新拿一遍已经看到的这几页，不跳回顶部 */
function refreshShown() {
	const size = Math.min(200, Math.max(1, page.value) * PER_PAGE)
	return loadPage(1, size)
}

async function onRefresh() {
	refreshing.value = true
	await loadPage(1)
	refreshing.value = false
}

function loadMore() {
	if (loading.value || page.value >= lastPage.value) return
	loadPage(page.value + 1)
}

function switchTab(key) {
	if (status.value === key) return
	status.value = key
	items.value = []
	loadPage(1)
}

function applySearch() {
	clearTimeout(searchTimer)
	const next = String(searchInput.value || '').trim()
	if (next === keyword.value) return
	keyword.value = next
	items.value = []
	loadPage(1)
}

function onSearchInput() {
	clearTimeout(searchTimer)
	searchTimer = setTimeout(applySearch, 500)
}

function clearSearch() {
	searchInput.value = ''
	applySearch()
}

function openForm(mode, recordId = '') {
	const url = buildRuntimeFormUrl({
		systemId: route.systemId,
		columnId: route.columnId,
		mode,
		recordId,
		title: formTitle.value,
		kind: 'form',
		formType: route.formType,
		source: 'list'
	})
	if (url) uni.navigateTo({ url })
}

function openRecord(row) {
	if (row.isDraft && row.actions.edit) {
		openForm('edit', row.id)
		return
	}
	openForm('view', row.id)
}

function editRecord(row) {
	openForm('edit', row.id)
}

function resubmitRecord(row) {
	uni.navigateTo({
		url: buildUniappPageUrl('/pages/approval/detail', {
			approvalType: 2,
			mode: 'initiated',
			instanceId: row.flow.instance_id,
			systemId: route.systemId
		})
	})
}

function createRecord() {
	openForm('create')
}

function removeDraft(row) {
	uni.showModal({
		title: '删除这份草稿？',
		content: '删除后找不回来。',
		confirmText: '删除',
		confirmColor: '#dc2626',
		success: async (res) => {
			if (!res.confirm) return
			try {
				await deleteFormInstance({
					systemId: route.systemId,
					columnId: route.columnId,
					definitionId: definitionId.value,
					mongoInstanceId: row.id
				})
				uni.showToast({ title: '已删除', icon: 'none' })
				refreshShown()
			} catch (e) {
				uni.showToast({ title: e?.statusCode === 403 ? '你没有删除权限' : e?.message || '没删掉，请重试', icon: 'none' })
			}
		}
	})
}

onLoad((options) => {
	const opts = mergeLaunchOptionsFromHash(options || {})
	route.systemId = normalizeQueryValue(opts.systemId ?? opts.system_id ?? '')
	route.columnId = normalizeQueryValue(opts.columnId ?? opts.column_id ?? '')
	route.title = normalizeQueryValue(opts.title ?? '')
	route.formType = normalizeQueryValue(opts.formType ?? opts.form_type ?? '')
	const wanted = normalizeQueryValue(opts.status ?? '')
	if (['draft', 'submitted'].includes(wanted)) status.value = wanted
	if (route.title) uni.setNavigationBarTitle({ title: route.title })
	if (!route.systemId || !route.columnId) {
		fail('这个链接不完整，请从「工作」里重新进入', false)
		return
	}
	reload()
})

onShow(() => {
	if (!shownOnce) {
		shownOnce = true
		return
	}
	if (ready.value && !loadError.value) refreshShown()
})

onUnload(() => {
	clearTimeout(searchTimer)
	seq += 1
})
</script>

<style scoped>
.fl-page {
	display: flex;
	flex-direction: column;
	background: #f5f7fb;
	position: relative;
}
/* 大字版（开了新首页的系统才有）：卡片和按钮的字放大 */
.fl-page--large .fl-card__title,
.fl-page--large .fl-fab__text,
.fl-page--large .fl-search__input,
.fl-page--large .fl-tab__text { font-size: 36rpx; }
.fl-page--large .fl-card__line,
.fl-page--large .fl-card__btn-text,
.fl-page--large .fl-card__wait,
.fl-page--large .fl-card__time,
.fl-page--large .fl-foot__text { font-size: 32rpx; }
.fl-page--large .fl-card__status { font-size: 28rpx; }
.fl-page--large .fl-card__label { width: 220rpx; }
.fl-scroll {
	flex: 1;
	min-height: 0;
	height: 0;
}
.fl-tools {
	flex-shrink: 0;
	padding: 20rpx 24rpx 0;
	background: #fff;
	border-bottom: 1px solid #eef1f5;
}
.fl-search {
	display: flex;
	align-items: center;
	height: 76rpx;
	padding: 0 24rpx;
	border-radius: 38rpx;
	background: #f3f5f9;
}
.fl-search__icon {
	margin-right: 12rpx;
	font-size: 32rpx;
	color: #94a3b8;
}
.fl-search__input {
	flex: 1;
	min-width: 0;
	height: 76rpx;
	font-size: 28rpx;
	color: #111827;
}
.fl-search__clear {
	padding: 16rpx 0 16rpx 20rpx;
	font-size: 26rpx;
	color: #377fff;
}
.fl-tabs {
	display: flex;
}
.fl-tab {
	margin-right: 48rpx;
	padding: 22rpx 0 18rpx;
	border-bottom: 4rpx solid transparent;
}
.fl-tab--on {
	border-bottom-color: #377fff;
}
.fl-tab__text {
	font-size: 28rpx;
	color: #64748b;
}
.fl-tab--on .fl-tab__text {
	color: #377fff;
	font-weight: 600;
}
.fl-card {
	margin: 16rpx 24rpx;
	padding: 24rpx 28rpx;
	background: #fff;
	border-radius: 16rpx;
	box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.04);
}
.fl-card__top {
	display: flex;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 8rpx;
}
.fl-card__title {
	flex: 1;
	min-width: 0;
	font-size: 30rpx;
	font-weight: 600;
	color: #111827;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.fl-card__status {
	margin-left: 16rpx;
	padding: 2rpx 12rpx;
	font-size: 22rpx;
	border-radius: 8rpx;
	color: #2563eb;
	background: #eff6ff;
}
.fl-card__status--gray {
	color: #64748b;
	background: #f1f5f9;
}
.fl-card__status--green {
	color: #15803d;
	background: #ecfdf3;
}
.fl-card__status--orange {
	color: #c2410c;
	background: #fff7ed;
}
.fl-card__status--red {
	color: #dc2626;
	background: #fef2f2;
}
.fl-card__line {
	display: flex;
	font-size: 26rpx;
	line-height: 1.7;
}
.fl-card__label {
	flex-shrink: 0;
	width: 180rpx;
	color: #94a3b8;
}
.fl-card__value {
	flex: 1;
	min-width: 0;
	color: #374151;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.fl-card__wait {
	display: block;
	margin-top: 8rpx;
	font-size: 24rpx;
	color: #2563eb;
}
.fl-card__foot {
	display: flex;
	align-items: center;
	min-height: 56rpx;
	margin-top: 12rpx;
}
.fl-card__time {
	flex: 1;
	font-size: 24rpx;
	color: #94a3b8;
}
.fl-card__btn {
	margin-left: 16rpx;
	padding: 12rpx 28rpx;
	border-radius: 999rpx;
	background: #eaf1ff;
}
.fl-card__btn--plain {
	background: transparent;
}
.fl-card__btn-text {
	font-size: 26rpx;
	color: #2563eb;
}
.fl-card__btn-text--plain {
	color: #64748b;
}
.fl-card--hover {
	background: #f8fafc;
}
.fl-foot {
	padding: 24rpx 0 160rpx;
	text-align: center;
}
.fl-foot__text {
	font-size: 24rpx;
	color: #94a3b8;
}
.fl-state {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	height: 100%;
	padding: 48rpx;
}
.fl-state--inline {
	height: auto;
	padding: 120rpx 48rpx;
}
.fl-state__text {
	font-size: 28rpx;
	color: #94a3b8;
	text-align: center;
}
.fl-state__btn {
	margin-top: 24rpx;
	padding: 12rpx 40rpx;
	border-radius: 999rpx;
	background: #377fff;
}
.fl-state__btn-text {
	color: #fff;
	font-size: 26rpx;
}
.fl-state__btn--ghost {
	background: #94a3b8;
}
.fl-fab {
	position: absolute;
	right: 32rpx;
	bottom: calc(48rpx + env(safe-area-inset-bottom));
	padding: 20rpx 36rpx;
	border-radius: 999rpx;
	background: #377fff;
	box-shadow: 0 8rpx 24rpx rgba(55, 127, 255, 0.35);
}
.fl-fab__text {
	color: #fff;
	font-size: 28rpx;
	font-weight: 600;
}
</style>
