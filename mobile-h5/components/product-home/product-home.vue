<template>
	<view class="ph" :class="{ 'ph--large': large }">
		<view v-if="problem" class="ph__scroll"><page-state :state="problem" @act="act" /></view>
		<view v-else-if="!home" class="ph__loading"><text class="ph__loading-text">加载中…</text></view>
		<scroll-view v-else scroll-y class="ph__scroll" refresher-enabled :refresher-triggered="refreshing" @refresherrefresh="pull">
			<view class="ph__body">
				<text v-if="home.intro" class="ph__intro">{{ home.intro }}</text>

				<template v-if="hero">
					<text v-if="isNew" class="ph__hint">从这里开始</text>
					<view class="ph__hero" hover-class="ph__press" @click="create(hero)">
						<view class="ph__hero-icon"><app-icon :name="homeIcon(hero.icon)" :size="60" color="#fff" /></view>
						<view class="ph__hero-main">
							<text class="ph__hero-title">{{ hero.title }}</text>
							<text class="ph__hero-desc">{{ hero.used ? '点这里再填一张' : '点这里开始填' }}</text>
						</view>
						<app-icon name="chevron-right" :size="40" color="#fff" />
					</view>
				</template>
				<view v-else class="ph__note"><text class="ph__note-text">您可以看数据，不用填表。</text></view>

				<view v-if="tiles.length" class="ph__tiles">
					<view v-for="t in tiles" :key="t.key" class="ph__tile" hover-class="ph__press" @click="t.go">
						<view class="ph__tile-icon" :style="{ background: t.color }"><app-icon :name="t.icon" :size="44" color="#fff" /></view>
						<text class="ph__tile-text">{{ t.title }}</text>
					</view>
				</view>

				<view class="ph__card">
					<view class="ph__head">
						<text class="ph__head-title">现在要做的</text>
						<text v-if="todos" class="ph__head-more">{{ todos.length }} 件</text>
					</view>
					<text v-if="todoFailed" class="ph__line" @click="loadTodos">没查出来，点这里再查一次</text>
					<text v-else-if="!todos" class="ph__line">正在查…</text>
					<text v-else-if="!todos.length" class="ph__line">没有要您处理的，轮到您时会出现在这里。</text>
					<template v-else>
						<home-row v-for="t in todoRows" :key="t.key" :title="t.title" :desc="t.desc" :tag="t.tag" @tap="go('/pages/approval/detail', t.params)" />
						<view v-if="todos.length > todoRows.length" class="ph__more" @click="go('/pages/approval/list', { approvalType: 1 })">
							<text class="ph__more-text">还有 {{ todos.length - todoRows.length }} 件，去「我的待办」看</text>
						</view>
					</template>
				</view>

				<view v-if="drafts.length" class="ph__card">
					<view class="ph__head"><text class="ph__head-title">没填完的</text></view>
					<home-row v-for="d in drafts" :key="d.id" :title="d.title" :desc="d.desc" :tag="{ text: '接着填', tone: 'blue' }" @tap="d.go" />
				</view>

				<view v-if="recent.length" class="ph__card">
					<view class="ph__head">
						<text class="ph__head-title">我最近填的</text>
						<text class="ph__head-more ph__head-more--link" @click="goMine">全部</text>
					</view>
					<my-records :system-id="systemId" :rows="recent" :columns="home.columns" />
				</view>

				<view v-if="reports.length" class="ph__card">
					<view class="ph__head"><text class="ph__head-title">看数据</text></view>
					<home-row v-for="c in reports" :key="c.id" :title="c.name" @tap="openColumn(toOpenNode(c), systemId)" />
				</view>
			</view>
		</scroll-view>
		<product-tab v-if="home" current="home" :system-id="systemId" :system-name="systemName" />
	</view>
</template>

<script setup>
/**
 * 一个系统在手机上的首页（契约 product/79）。所有系统共用，内容全按接口给的来，不认具体产品。
 * 进来先看到：该点什么（大按钮）、现在要做什么（待办）、我填的到哪一步了。
 */
import { computed, ref } from 'vue'
import AppIcon from '@/components/app-icon/app-icon.vue'
import HomeRow from '@/components/home-row/home-row.vue'
import MyRecords from '@/components/my-records/my-records.vue'
import PageState from '@/components/page-state/page-state.vue'
import ProductTab from '@/components/product-tab/product-tab.vue'
import { useUiModeStore } from '@/store/ui-mode.js'
import { buildRuntimeFormUrl } from '@/api/form.js'
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'
import { describeState, kindOfError } from '@/utils/app/page-state.js'
import { MINE_PATH, loadProductHome } from '@/utils/app/product-home.js'
import { homeIcon, recordTitle, todoRow, toOpenNode } from '@/utils/app/product-home-core.js'
import { pendingTasks } from '@/utils/app/product-todos.js'
import { formShape } from '@/utils/app/record-titles.js'
import { formatRowTime } from '@/utils/app/form-list.js'
import { formatApprovalDateTime, formatPlatformUserName, loadPlatformUserNameMap } from '@/utils/approval/list-display.js'
import { openColumn } from '@/utils/app/open-column.js'

const TODO_SHOWN = 5
const RECENT_SHOWN = 3
const COLORS = ['#16a34a', '#f59e0b', '#0891b2', '#7c3aed']

const props = defineProps({
	systemId: { type: String, required: true },
	systemName: { type: String, default: '' }
})
/** off：开着页面时开关被关掉了，外面换回老页面 */
const emit = defineEmits(['off'])

const ui = useUiModeStore()
const large = computed(() => ui.largeFontMode)
const home = ref(null)
const problem = ref(null)
const refreshing = ref(false)
const todos = ref(null)
const todoRows = ref([])
const todoFailed = ref(false)
let seq = 0

const go = (path, params) => uni.navigateTo({ url: buildUniappPageUrl(path, params) })
const goMine = () => go(MINE_PATH, { systemId: props.systemId, systemName: props.systemName })
const columnOf = (id) => home.value?.columns.find((c) => String(c.id) === String(id))

const hero = computed(() => home.value?.actions[0] || null)
const recent = computed(() => (home.value?.recent || []).slice(0, RECENT_SHOWN))
const isNew = computed(() => !home.value?.recent.length && !home.value?.drafts.length)
const dataPages = computed(() => (home.value?.columns || []).filter((c) => c.kind === 'view' && c.published && ['dashboard', 'aggregate'].includes(c.node_type)))
/** 只能看的人：数据页就是他的按钮，下面不再列一遍 */
const reports = computed(() => (hero.value ? dataPages.value.slice(0, 3) : []))

const tiles = computed(() => {
	if (!home.value) return []
	const list = hero.value
		? [
			{ key: 'mine', title: '我填过的', icon: 'clock', go: goMine },
			...home.value.actions.slice(1).map((a) => ({ key: `a${a.column_id}`, title: a.title, icon: homeIcon(a.icon), go: () => create(a) }))
		]
		: dataPages.value.concat(home.value.columns.filter((c) => c.kind === 'view' && c.published && !dataPages.value.includes(c))).slice(0, 4)
			.map((c) => ({ key: `c${c.id}`, title: c.name, icon: c.node_type === 'form' || c.node_type === 'flow_form' ? 'file-text' : 'chart-bar', go: () => openColumn(toOpenNode(c), props.systemId) }))
	return list.map((t, i) => ({ ...t, color: COLORS[i % COLORS.length] }))
})

const drafts = computed(() => (home.value?.drafts || []).slice(0, 2).map((d) => {
	const column = columnOf(d.column_id)
	return {
		id: d.record_id, title: column?.name || '草稿', desc: `${formatRowTime(d.created_at)} 存的草稿`,
		go: () => openForm(column, { mode: 'edit', recordId: d.record_id })
	}
}))

function openForm(column, extra) {
	const url = buildRuntimeFormUrl({
		systemId: props.systemId, columnId: column?.id, title: column?.name || '', kind: 'form',
		formType: column?.node_type === 'flow_form' ? 'flow' : 'normal', source: 'home', ...extra
	})
	if (url) uni.navigateTo({ url })
}

const create = (action) => openForm(columnOf(action.column_id), { mode: 'create' })

/** 待办的标题：单子上第一句有内容的话；取不到用表名 */
async function nameTodos(rows, mine) {
	const names = await loadPlatformUserNameMap().catch(() => ({}))
	const list = await Promise.all(rows.slice(0, TODO_SHOWN).map(async (raw) => {
		const t = todoRow(raw)
		const shape = await formShape(props.systemId, t.columnId)
		const form = columnOf(t.columnId)?.name || shape.title || ''
		const title = recordTitle(shape.fieldSchema, t.values)
		const who = names[String(t.initiatorId)] ? `${formatPlatformUserName(names, t.initiatorId)} 提交` : ''
		return { ...t, title: title || form || '一张单子', desc: [title && form, who, formatApprovalDateTime(t.time).slice(5, 16)].filter(Boolean).join(' · ') }
	}))
	if (mine === seq) todoRows.value = list
}

async function loadTodos() {
	const mine = seq
	todoFailed.value = false
	try {
		const rows = await pendingTasks({ system_id: props.systemId })
		if (mine !== seq) return
		await nameTodos(rows, mine)
		if (mine === seq) todos.value = rows
	} catch {
		if (mine === seq) todoFailed.value = true
	}
}

async function load(force) {
	const mine = ++seq
	try {
		const got = await loadProductHome(props.systemId, { force })
		if (mine !== seq) return
		if (got?.enabled !== true) {
			emit('off')
			return
		}
		home.value = got
		problem.value = got.columns.length ? null : describeState('nothing')
		if (got.columns.length) loadTodos()
	} catch (e) {
		if (mine !== seq) return
		// 已经有内容时，刷新失败不把页面盖掉；没权限、系统关了要说
		const kind = kindOfError(e)
		// 服务器自己出错：先用老页面顶着，不让人进不来；没网时老页面也打不开，留在这里给「重新加载」
		if (!home.value && e?.statusCode >= 500) {
			emit('off')
			return
		}
		if (!home.value || kind !== 'failed') {
			home.value = null
			problem.value = describeState(kind === 'missing' ? 'deleted' : kind === 'denied' ? 'nothing' : kind)
		} else uni.showToast({ title: '没刷新出来，请再试一次', icon: 'none' })
	}
}

async function pull() {
	refreshing.value = true
	await load(true)
	refreshing.value = false
}

function act(key) {
	if (key === 'retry') {
		problem.value = null
		load(true)
	} else uni.reLaunch({ url: key === 'desk' ? '/pages/work/index' : '/pages/home/index' })
}

defineExpose({ refresh: () => load(false) })
</script>

<style scoped>
.ph {
	--fs: 1;
	height: 100vh;
	/* #ifdef H5 */
	height: calc(100vh - var(--window-top, 0px));
	height: calc(100dvh - var(--window-top, 0px));
	/* #endif */
	display: flex;
	flex-direction: column;
	background: linear-gradient(165deg, #dbe8ff 0, #f4f6fb 420rpx);
	overflow: hidden;
}
.ph--large { --fs: 1.25; }
.ph__scroll { flex: 1; min-height: 0; height: 0; }
.ph__body { padding: 24rpx 28rpx 40rpx; }
.ph__loading { flex: 1; display: flex; align-items: center; justify-content: center; }
.ph__loading-text { font-size: calc(28rpx * var(--fs)); color: #64748b; }
.ph__intro { display: block; margin: 0 4rpx 20rpx; font-size: calc(27rpx * var(--fs)); line-height: 1.6; color: #475569; }
.ph__hint {
	display: inline-block;
	margin: 0 0 14rpx 24rpx;
	padding: 6rpx 20rpx;
	border-radius: 24rpx;
	background: #ff5a1f;
	color: #fff;
	font-size: calc(25rpx * var(--fs));
}
.ph__press { opacity: 0.85; }
.ph__hero {
	display: flex;
	align-items: center;
	padding: 38rpx 34rpx;
	margin-bottom: 24rpx;
	border-radius: 32rpx;
	background: #2b6eff;
}
.ph__hero-icon {
	flex-shrink: 0;
	width: 116rpx;
	height: 116rpx;
	margin-right: 30rpx;
	border-radius: 50%;
	background: rgba(255, 255, 255, 0.2);
	display: flex;
	align-items: center;
	justify-content: center;
}
.ph__hero-main { flex: 1; min-width: 0; }
.ph__hero-title { display: block; font-size: calc(40rpx * var(--fs)); line-height: 1.35; font-weight: 600; color: #fff; word-break: break-all; }
.ph__hero-desc { display: block; margin-top: 6rpx; font-size: calc(26rpx * var(--fs)); color: rgba(255, 255, 255, 0.9); }
.ph__note { padding: 28rpx; margin-bottom: 24rpx; border-radius: 24rpx; background: #fff; }
.ph__note-text { font-size: calc(29rpx * var(--fs)); color: #475569; }
.ph__tiles { display: flex; flex-wrap: wrap; justify-content: space-between; }
.ph__tile {
	width: calc(50% - 12rpx);
	min-height: 140rpx;
	margin-bottom: 24rpx;
	padding: 24rpx;
	box-sizing: border-box;
	display: flex;
	align-items: center;
	border-radius: 28rpx;
	background: #fff;
	box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.05);
}
.ph__tile-icon {
	flex-shrink: 0;
	width: 80rpx;
	height: 80rpx;
	margin-right: 20rpx;
	border-radius: 24rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}
.ph__tile-text { flex: 1; min-width: 0; font-size: calc(30rpx * var(--fs)); line-height: 1.35; font-weight: 600; color: #0f172a; word-break: break-all; }
.ph--large .ph__tile { width: 100%; min-height: 128rpx; }
.ph__card { margin-bottom: 24rpx; padding: 28rpx 28rpx 14rpx; border-radius: 24rpx; background: #fff; box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.05); }
.ph__head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 14rpx; }
.ph__head-title { font-size: calc(32rpx * var(--fs)); font-weight: 600; color: #0f172a; }
.ph__head-more { font-size: calc(26rpx * var(--fs)); color: #64748b; }
.ph__head-more--link { padding: 10rpx 0 10rpx 40rpx; color: #2b6eff; }
.ph__line { display: block; padding: 8rpx 0 18rpx; font-size: calc(27rpx * var(--fs)); line-height: 1.5; color: #64748b; }
.ph__more { padding: 22rpx 0; text-align: center; border-top: 1px solid #f1f5f9; }
.ph__more-text { font-size: calc(27rpx * var(--fs)); color: #2b6eff; }
</style>
