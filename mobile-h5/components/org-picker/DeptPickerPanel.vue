<template>
	<view class="org-page">
		<OrgPickerNavBar title="选择部门" @back="onCancel" @confirm="onConfirm" />

		<view class="org-page__main">
			<view class="org-page__search">
				<input
					v-model="keyword"
					class="org-page__search-input"
					placeholder="搜索部门"
					confirm-type="search"
				/>
			</view>

			<view v-if="loadError" class="org-page__state org-page__state--fill">{{ loadError }}</view>
			<scroll-view v-else scroll-y class="org-page__scroll" :show-scrollbar="false">
				<view class="org-page__scroll-inner">
					<view
						v-for="node in visibleNodes"
						:key="node.id"
						class="org-dept-row"
						:class="{
							'org-dept-row--disabled': !isSelectable(node),
							'org-dept-row--selected': isSelected(node)
						}"
						:style="{ paddingLeft: (24 + node.depth * 32) + 'rpx' }"
						@click="onTapNode(node)"
					>
						<text
							v-if="node.children?.length"
							class="org-dept-row__expand"
							@click.stop="toggleExpand(node.id)"
						>{{ expandedIds.has(String(node.id)) ? '▼' : '▶' }}</text>
						<text v-else class="org-dept-row__expand org-dept-row__expand--placeholder"></text>
						<text class="org-dept-row__name">{{ node.name }}</text>
						<OrgSelectMark v-if="isSelectable(node)" :checked="isSelected(node)" :multiple="props.multiple" />
					</view>
					<view v-if="!loading && !visibleNodes.length" class="org-page__scroll-empty">暂无可选部门</view>
				</view>
			</scroll-view>

			<OrgPickerLoadingMask v-if="loading" />
		</view>

		<OrgPickerFooter
			:count="selectedList.length"
			unit="个"
			:items="selectedList"
			empty-text="暂未选择部门"
			:show-select-all="props.multiple && scopeNodes.length > 0"
			:select-all-label="isAllSelected ? '取消全选' : '全选'"
			@select-all="toggleSelectAll"
			@clear="clearSelected"
			@remove="removeSelected"
		/>
	</view>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import {
	deptDtoToValue,
	filterDeptTreeByScope,
	flattenDeptTree,
	isDeptNodeSelectable,
	parseDeptValue
} from '@/utils/field/org-field.js'
import { fetchCurrentMemberCached, fetchDeptTreeCached, getPrimaryDeptFromCurrentMember } from '@/utils/org/org-service.js'
import OrgPickerNavBar from './OrgPickerNavBar.vue'
import OrgPickerFooter from './OrgPickerFooter.vue'
import OrgPickerLoadingMask from './OrgPickerLoadingMask.vue'
import OrgSelectMark from './OrgSelectMark.vue'

const props = defineProps({
	multiple: { type: Boolean, default: false },
	settings: { type: Object, default: () => ({}) },
	initial: { type: [Object, Array, null], default: null }
})

const emit = defineEmits(['confirm', 'cancel'])

const loading = ref(true)
const loadError = ref('')
const keyword = ref('')
const tree = ref([])
const expandedIds = ref(new Set())
const selectedList = ref([])
const settings = computed(() => ({
	allowSelectParent: true,
	maxCount: 50,
	scope: 'all',
	...(props.settings || {})
}))

const flatNodes = computed(() => flattenDeptTree(tree.value))

const filteredFlatNodes = computed(() => {
	const kw = keyword.value.trim().toLowerCase()
	if (!kw) return flatNodes.value
	return flatNodes.value.filter((node) => {
		return String(node.name || '').toLowerCase().includes(kw)
			|| String(node.path || '').toLowerCase().includes(kw)
	})
})

const visibleNodes = computed(() => {
	if (keyword.value.trim()) return filteredFlatNodes.value
	const result = []
	const walk = (nodes, depth = 0) => {
		;(nodes || []).forEach((node) => {
			result.push({ ...node, depth })
			if (node.children?.length && expandedIds.value.has(String(node.id))) {
				walk(node.children, depth + 1)
			}
		})
	}
	walk(tree.value, 0)
	return result
})

const scopeNodes = computed(() => {
	const kw = keyword.value.trim()
	const nodes = kw ? filteredFlatNodes.value : flatNodes.value
	return nodes.filter((node) => isSelectable(node))
})

const isAllSelected = computed(() => {
	if (!props.multiple || !scopeNodes.value.length) return false
	return scopeNodes.value.every((node) => isSelected(node))
})

function isSelectable(node) {
	return isDeptNodeSelectable(node, settings.value.allowSelectParent)
}

function isSelected(node) {
	return selectedList.value.some((item) => String(item.id) === String(node.id))
}

function toggleExpand(id) {
	const key = String(id)
	const next = new Set(expandedIds.value)
	if (next.has(key)) next.delete(key)
	else next.add(key)
	expandedIds.value = next
}

function onTapNode(node) {
	if (!isSelectable(node)) return
	const val = deptDtoToValue(node)
	if (!props.multiple) {
		selectedList.value = [val]
		return
	}
	const idx = selectedList.value.findIndex((item) => String(item.id) === String(node.id))
	if (idx >= 0) {
		selectedList.value = selectedList.value.filter((item) => String(item.id) !== String(node.id))
		return
	}
	if (selectedList.value.length >= settings.value.maxCount) {
		uni.showToast({ title: `最多选择 ${settings.value.maxCount} 个部门`, icon: 'none' })
		return
	}
	selectedList.value = [...selectedList.value, val]
}

function toggleSelectAll() {
	if (!props.multiple || !scopeNodes.value.length) return
	if (isAllSelected.value) {
		const scopeIds = new Set(scopeNodes.value.map((n) => String(n.id)))
		selectedList.value = selectedList.value.filter((item) => !scopeIds.has(String(item.id)))
		return
	}
	const existingIds = new Set(selectedList.value.map((item) => String(item.id)))
	const next = [...selectedList.value]
	for (const node of scopeNodes.value) {
		const id = String(node.id)
		if (existingIds.has(id)) continue
		if (next.length >= settings.value.maxCount) {
			uni.showToast({ title: `最多选择 ${settings.value.maxCount} 个部门`, icon: 'none' })
			break
		}
		next.push(deptDtoToValue(node))
		existingIds.add(id)
	}
	selectedList.value = next
}

function removeSelected(id) {
	selectedList.value = selectedList.value.filter((item) => String(item.id) !== String(id))
}

function clearSelected() {
	selectedList.value = []
}

function onCancel() {
	emit('cancel')
}

function onConfirm() {
	const result = props.multiple
		? selectedList.value
		: (selectedList.value[0] || null)
	emit('confirm', result)
}

async function initPanel() {
	loading.value = true
	loadError.value = ''
	selectedList.value = []
	try {
		const initial = parseDeptValue(props.initial, props.multiple)
		if (props.multiple) selectedList.value = [...initial]
		else if (initial) selectedList.value = [initial]

		await fetchCurrentMemberCached()
		const primaryDeptId = getPrimaryDeptFromCurrentMember()?.id || ''
		const rawTree = await fetchDeptTreeCached()
		tree.value = filterDeptTreeByScope(rawTree, settings.value.scope, primaryDeptId)
		;(tree.value || []).forEach((node) => expandedIds.value.add(String(node.id)))
	} catch (e) {
		loadError.value = e?.message || '加载失败'
	} finally {
		loading.value = false
	}
}

onMounted(() => {
	initPanel()
})
</script>

<style scoped lang="scss">
.org-page {
	width: 100%;
	flex: 1;
	min-height: 0;
	max-height: 100%;
	height: 100%;
	display: flex;
	flex-direction: column;
	overflow: hidden;
	background: #f5f7fa;
	box-sizing: border-box;
}

.org-page__main {
	position: relative;
	flex: 1;
	min-height: 0;
	display: flex;
	flex-direction: column;
	overflow: hidden;
}

.org-page__search {
	flex-shrink: 0;
	padding: 16rpx 24rpx;
	background: #fff;
	border-bottom: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.org-page__search-input {
	height: 72rpx;
	padding: 0 24rpx;
	background: #f3f4f6;
	border-radius: 12rpx;
	font-size: 28rpx;
}

.org-page__scroll {
	flex: 1;
	min-height: 0;
	height: 0;
	width: 100%;
	background: #fff;
	box-sizing: border-box;
}

.org-page__scroll-inner {
	display: block;
	width: 100%;
}

.org-page__scroll-empty {
	padding: 48rpx 24rpx;
	font-size: 28rpx;
	color: #969799;
	text-align: center;
}

.org-dept-row {
	display: flex;
	flex-shrink: 0;
	align-items: center;
	min-height: 88rpx;
	padding-right: 24rpx;
	border-bottom: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.org-dept-row--disabled {
	opacity: 0.45;
}

.org-dept-row--selected {
	background: #f0f7ff;
}

.org-dept-row__expand {
	width: 40rpx;
	font-size: 22rpx;
	color: #94a3b8;
}

.org-dept-row__expand--placeholder {
	opacity: 0;
}

.org-dept-row__name {
	flex: 1;
	min-width: 0;
	margin-right: 16rpx;
	font-size: 28rpx;
	color: #1f2937;
}

.org-page__state {
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 28rpx;
	color: #969799;
	background: #fff;
}

.org-page__state--fill {
	flex: 1;
	min-height: 0;
}

/* #ifdef H5 */
.org-page__scroll :deep(.uni-scroll-view-content) {
	height: auto !important;
}
/* #endif */
</style>
