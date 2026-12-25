<template>
	<product-home v-if="mode === 'new'" ref="homeRef" :system-id="paramSystemId" :system-name="paramSystemName" @off="useOldTree" />
	<column-state v-else-if="shut" :system-id="paramSystemId" :kind="shut" />
	<view v-else id="app">
		<scroll-view
			scroll-y
			class="container"
			@scrolltolower="onScrollToLower"
		>
			<view class="search-bar">
				<text class="search-icon">⌕</text>
				<input
					v-model="searchKeyword"
					class="search-input"
					type="text"
					placeholder="搜索栏目"
					confirm-type="search"
				/>
				<text
					v-if="searchKeyword"
					class="search-clear"
					@click="searchKeyword = ''"
				>清除</text>
			</view>
			<view class="tree-menu">
				<view v-if="loading || !mode" class="tree-menu-empty">
					<text class="tree-menu-empty-text">加载中…</text>
				</view>
				<template v-else-if="displayTree.length > 0">
					<tree-node
						v-for="(node, index) in displayTree"
						:key="node.id || index"
						:node="node"
						:depth="1"
						:system-id="paramSystemId"
						:system-name="paramSystemName"
						:search-active="isSearching"
					/>
				</template>
				<view v-else-if="isSearching" class="tree-menu-empty">
					<text class="tree-menu-empty-text">未找到相关栏目</text>
				</view>
				<view v-else class="tree-menu-empty">
					<text class="tree-menu-empty-text">{{ emptyHint }}</text>
				</view>
			</view>
		</scroll-view>
	</view>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue'
import { onLoad, onShow, onBackPress } from '@dcloudio/uni-app'
import TreeNode from './tree-node.vue'
import ProductHome from '@/components/product-home/product-home.vue'
import ColumnState from '@/components/column-state/column-state.vue'
import { kindOfError } from '@/utils/app/page-state.js'
import { isProductHomeOn } from '@/utils/app/product-home.js'
import { fetchVisibleSystemColumnTree } from '@/api/system-column.js'
import { mapSystemColumnTreeToUi } from '@/utils/app/system-column.js'
import { findAccessibleSystem, refreshAccessibleSystems, resolveSystemName } from '@/utils/app/session-gate.js'
import { normalizeRouteOptions, syncNormalizedHashToUrl } from '@/utils/core/entry-url.js'

/** ''还不知道 / new 产品首页 / old 原来的栏目树（没开新首页，契约 product/79） */
const mode = ref('')
const homeRef = ref(null)
/** closed 系统关了 / deleted 删了；开没开新首页都一样说清楚 */
const shut = ref('')
const paramSystemId = ref('')
const paramSystemName = ref('')

const rawTreeData = ref([])
const searchKeyword = ref('')
const loading = ref(false)
const emptyHint = ref('暂无栏目')

const isSearching = computed(() => searchKeyword.value.trim().length > 0)

/** 深度克隆（用于标题命中时保留整棵子树） */
const deepClone = (obj) => JSON.parse(JSON.stringify(obj))

const titleHit = (title, kw) => {
	return String(title || '')
		.toLowerCase()
		.includes(kw)
}

/**
 * 过滤单节点：
 * - 当前标题命中：返回该节点 + 完整子树（不再向下过滤）
 * - 否则：仅保留命中的子分支
 */
const filterNode = (node, kwLower) => {
	const selfHit = titleHit(node.name, kwLower)
	if (selfHit) {
		return {
			...node,
			children: node.children && node.children.length ? deepClone(node.children) : node.children
		}
	}
	if (!node.children || !node.children.length) {
		return null
	}
	const filteredChildren = node.children
		.map((child) => filterNode(child, kwLower))
		.filter(Boolean)
	if (!filteredChildren.length) {
		return null
	}
	return {
		...node,
		children: filteredChildren
	}
}

const filterTree = (nodes, kwLower) => {
	if (!kwLower) return nodes
	return nodes.map((n) => filterNode(n, kwLower)).filter(Boolean)
}

const displayTree = computed(() => {
	const kw = searchKeyword.value.trim().toLowerCase()
	if (!kw) return rawTreeData.value
	return filterTree(rawTreeData.value, kw)
})

const onScrollToLower = () => {}

const applyNavigationTitle = () => {
	const title = paramSystemName.value
	if (title) {
		uni.setNavigationBarTitle({ title })
	}
}

const getTreeData = async () => {
	if (!paramSystemId.value) {
		rawTreeData.value = []
		emptyHint.value = '缺少系统参数'
		return
	}

	loading.value = true
	emptyHint.value = '暂无栏目'
	try {
		const data = await fetchVisibleSystemColumnTree(paramSystemId.value)
		rawTreeData.value = mapSystemColumnTreeToUi(data)
		if (!rawTreeData.value.length) {
			emptyHint.value = '暂无栏目'
		}
	} catch (e) {
		rawTreeData.value = []
		const kind = kindOfError(e)
		if (kind === 'closed' || kind === 'deleted') {
			shut.value = kind
			return
		}
		if (e?.statusCode === 403) {
			emptyHint.value = '暂无权限访问该系统'
			uni.showToast({ title: '暂无权限访问该系统', icon: 'none' })
			return
		}
		emptyHint.value = '加载栏目失败'
		uni.showToast({
			title: e?.message || '加载栏目失败',
			icon: 'none'
		})
	} finally {
		loading.value = false
	}
}

const handleGetBack = () => {
	uni.reLaunch({ url: '/pages/home/index' })
}

onBackPress(() => {
	// 新首页前面有页面就正常退回去，扫码直接进来的才回平台首页
	if (mode.value === 'new' && getCurrentPages().length > 1) return false
	handleGetBack()
	return true
})

const useOldTree = () => {
	mode.value = 'old'
	getTreeData()
}

/** 从别的页面回来也重新取一遍，刚办完的事不再挂着 */
onShow(() => homeRef.value?.refresh())

onLoad(async (options) => {
	const normalized = normalizeRouteOptions(options)
	paramSystemId.value = normalized.systemId || normalized.menuId || normalized.mId || ''
	const fallbackName = normalized.systemName || normalized.menuTitle || ''
	paramSystemName.value = resolveSystemName(paramSystemId.value, fallbackName)
	syncNormalizedHashToUrl()

	applyNavigationTitle()
	if (!(await isProductHomeOn(paramSystemId.value))) {
		useOldTree()
		return
	}
	mode.value = 'new'
	await nextTick()
	homeRef.value?.refresh()
	// 从链接、二维码直接进来时还没有系统列表，标题先用链接里带的，取到真名再换。
	// 启动时也在取，可能这时刚好取到了，所以不管是谁取的，标题都重新定一遍
	if (!findAccessibleSystem(paramSystemId.value)) await refreshAccessibleSystems().catch(() => null)
	paramSystemName.value = resolveSystemName(paramSystemId.value, paramSystemName.value)
	applyNavigationTitle()
})
</script>

<style scoped>
#app {
	height: 100vh;
	/* #ifdef H5 */
	height: 100dvh; /* WXSS 不认 dvh 单位，整份样式会被丢弃 */
	/* #endif */
	overflow: hidden;
	box-sizing: border-box;
	display: flex;
	flex-direction: column;
	min-height: 0;
}

.container {
	width: 100%;
	flex: 1;
	min-height: 0;
	height: 0;
	box-sizing: border-box;
}

.search-bar {
	display: flex;
	align-items: center;
	margin: 12px 12px 0;
	padding: 0 20rpx;
	height: 72rpx;
	background: #fff;
	border-radius: 12rpx;
	box-sizing: border-box;
	border: 1px solid #ebedf0;
}

.search-icon {
	font-size: 32rpx;
	color: #969799;
	margin-right: 16rpx;
	flex-shrink: 0;
	line-height: 1;
}

.search-input {
	flex: 1;
	height: 72rpx;
	font-size: 28rpx;
	color: #323233;
}

.search-clear {
	font-size: 26rpx;
	color: #1989fa;
	padding-left: 16rpx;
	flex-shrink: 0;
}

.tree-menu {
	margin: 12px;
	color: #323233;
	background: #fff;
}

.tree-menu-empty {
	padding: 48rpx 24rpx 64rpx;
	text-align: center;
}

.tree-menu-empty-text {
	font-size: 28rpx;
	color: #969799;
	line-height: 1.5;
}
</style>
