<template>
	<view class="org-page">
		<OrgPickerNavBar title="选择成员" @back="onCancel" @confirm="onConfirm" />

		<view class="org-page__main">
			<view class="org-page__search">
				<input
					v-model="keyword"
					class="org-page__search-input"
					placeholder="搜索成员姓名/工号"
					confirm-type="search"
				/>
			</view>

			<view v-if="loadError" class="org-page__state org-page__state--fill">{{ loadError }}</view>
			<view v-else class="org-member-layout">
				<scroll-view scroll-y class="org-member-layout__tree" :show-scrollbar="false">
					<view class="org-member-layout__tree-inner">
						<view
							v-if="showAllDeptChip"
							class="org-dept-chip"
							:class="{ 'org-dept-chip--active': !activeDeptId }"
							@click="selectDept('')"
						>
							<text>全部</text>
						</view>
						<view
							v-for="node in flatDeptNodes"
							:key="node.id"
							class="org-dept-chip"
							:class="{ 'org-dept-chip--active': String(activeDeptId) === String(node.id) }"
							:style="{ paddingLeft: (16 + node.depth * 20) + 'rpx' }"
							@click="selectDept(node.id)"
						>
							<text class="org-dept-chip__name">{{ node.name }}</text>
						</view>
					</view>
				</scroll-view>

				<view class="org-member-layout__list-wrap">
					<view class="org-member-layout__count">成员（共 {{ viewMembers.length }} 人）</view>
					<scroll-view scroll-y class="org-member-layout__list" :show-scrollbar="false">
						<view class="org-member-layout__list-inner">
							<view
								v-for="member in displayMembers"
								:key="member.id"
								class="org-member-row"
								:class="{ 'org-member-row--selected': isSelected(member) }"
								@click="onTapMember(member)"
							>
								<view
									class="org-member-row__avatar"
									:style="{ background: avatarColorFromName(member.display_name || member.name) }"
								>
									<text>{{ avatarInitial(member.display_name || member.name) }}</text>
								</view>
								<view class="org-member-row__main">
									<text class="org-member-row__name">{{ member.display_name || member.name }}</text>
									<text v-if="formatMemberSubtitle(member)" class="org-member-row__sub">{{ formatMemberSubtitle(member) }}</text>
								</view>
								<OrgSelectMark :checked="isSelected(member)" :multiple="props.multiple" />
							</view>
							<view v-if="!loading && !displayMembers.length" class="org-member-layout__empty">{{ emptyListText }}</view>
						</view>
					</scroll-view>
				</view>
			</view>

			<OrgPickerLoadingMask v-if="loading" />
		</view>

		<OrgPickerFooter
			:count="selectedList.length"
			unit="人"
			:items="selectedList"
			empty-text="暂未选择成员"
			:show-select-all="props.multiple && canSelectAll"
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
	avatarColorFromName,
	avatarInitial,
	filterMembersByDeptId,
	filterMembersByKeyword,
	buildCustomScopeDeptNavTree,
	buildLinkedDeptNavTree,
	buildMemberScopePool,
	flattenDeptTree,
	formatMemberSubtitle,
	getMemberSpecialSettings,
	memberDtoToValue,
	parseMemberValue,
	resolveLinkedDepartmentValue
} from '@/utils/field/org-field.js'
import {
	fetchAllMembersCached,
	fetchCurrentMemberCached,
	fetchDeptTreeCached,
	getCurrentMemberIdentityIds
} from '@/utils/org/org-service.js'
import OrgPickerNavBar from './OrgPickerNavBar.vue'
import OrgPickerFooter from './OrgPickerFooter.vue'
import OrgPickerLoadingMask from './OrgPickerLoadingMask.vue'
import OrgSelectMark from './OrgSelectMark.vue'

const props = defineProps({
	multiple: { type: Boolean, default: false },
	settings: { type: Object, default: () => ({}) },
	formModel: { type: Object, default: () => ({}) },
	fields: { type: Array, default: () => [] },
	initial: { type: [Object, Array, null], default: null }
})

const emit = defineEmits(['confirm', 'cancel'])

const loading = ref(true)
const loadError = ref('')
const keyword = ref('')
const tree = ref([])
const activeDeptId = ref('')
/** 本页一次性加载后、经 scope 过滤的成员池（切换部门/搜索不再请求接口） */
const scopedMembersPool = ref([])
const selectedList = ref([])
const settings = computed(() => ({ ...getMemberSpecialSettings({}), ...(props.settings || {}) }))
const currentMemberIdentity = ref(new Set())

const linkedDeptValue = computed(() => {
	if (settings.value.scope !== 'by_department_field') return null
	return resolveLinkedDepartmentValue(
		props.formModel,
		settings.value.relatedDepartmentFieldId
	)
})

/** 左侧部门导航：custom / 部门联动时裁剪，仅展示与可选成员相关的部门 */
const sidebarTree = computed(() => {
	if (settings.value.scope === 'by_department_field') {
		return buildLinkedDeptNavTree(tree.value, linkedDeptValue.value)
	}
	if (settings.value.scope === 'custom') {
		return buildCustomScopeDeptNavTree(tree.value, scopedMembersPool.value)
	}
	return tree.value
})

const showAllDeptChip = computed(() => settings.value.scope !== 'by_department_field')

const flatDeptNodes = computed(() => flattenDeptTree(sidebarTree.value))

/** 当前视图成员：部门 + 关键词本地过滤 */
const viewMembers = computed(() => {
	let list = scopedMembersPool.value
	list = filterMembersByDeptId(list, activeDeptId.value, tree.value)
	list = filterMembersByKeyword(list, keyword.value)
	return list
})

const displayMembers = computed(() => viewMembers.value)

const canSelectAll = computed(() => props.multiple && viewMembers.value.length > 0)

const emptyListText = computed(() => {
	if (settings.value.scope === 'custom') {
		const custom = settings.value.customScopeMembers || []
		if (!custom.length) return '请先在设计器中设置自定义可选成员'
		return '暂无可选成员'
	}
	return '暂无成员'
})

const isAllSelected = computed(() => {
	if (!props.multiple || !viewMembers.value.length) return false
	const selectedIds = new Set(selectedList.value.map((item) => String(item.id)))
	return viewMembers.value.every((member) => selectedIds.has(String(member.id)))
})

function isSelected(member) {
	return selectedList.value.some((item) => String(item.id) === String(member.id))
}

function selectDept(deptId) {
	activeDeptId.value = deptId ? String(deptId) : ''
}

function onTapMember(member) {
	const val = memberDtoToValue(member)
	if (!props.multiple) {
		selectedList.value = [val]
		return
	}
	const idx = selectedList.value.findIndex((item) => String(item.id) === String(member.id))
	if (idx >= 0) {
		selectedList.value = selectedList.value.filter((item) => String(item.id) !== String(member.id))
		return
	}
	const maxCount = settings.value.maxCount
	if (maxCount && selectedList.value.length >= maxCount) {
		uni.showToast({ title: `最多选择 ${maxCount} 人`, icon: 'none' })
		return
	}
	selectedList.value = [...selectedList.value, val]
}

function toggleSelectAll() {
	if (!props.multiple || !viewMembers.value.length) return

	if (isAllSelected.value) {
		const viewIds = new Set(viewMembers.value.map((m) => String(m.id)))
		selectedList.value = selectedList.value.filter((item) => !viewIds.has(String(item.id)))
		return
	}

	const maxCount = settings.value.maxCount
	const existingIds = new Set(selectedList.value.map((item) => String(item.id)))
	const next = [...selectedList.value]
	for (const member of viewMembers.value) {
		const id = String(member.id)
		if (existingIds.has(id)) continue
		if (maxCount && next.length >= maxCount) {
			uni.showToast({ title: `最多选择 ${maxCount} 人`, icon: 'none' })
			break
		}
		next.push(memberDtoToValue(member))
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

async function loadPageDataOnce(allMembers) {
	const all = allMembers || await fetchAllMembersCached()
	scopedMembersPool.value = buildMemberScopePool(
		all,
		settings.value,
		props.formModel,
		props.fields,
		currentMemberIdentity.value,
		tree.value
	)
}

async function initPanel() {
	loading.value = true
	loadError.value = ''
	selectedList.value = []
	try {
		const initial = parseMemberValue(props.initial, props.multiple)
		if (props.multiple) selectedList.value = [...initial]
		else if (initial) selectedList.value = [initial]

		const allMembers = await fetchAllMembersCached()
		await fetchCurrentMemberCached({ members: allMembers })
		currentMemberIdentity.value = getCurrentMemberIdentityIds()

		tree.value = await fetchDeptTreeCached({ includeMemberCount: true })

		if (settings.value.scope === 'custom') {
			const custom = settings.value.customScopeMembers || []
			if (!custom.length) {
				loadError.value = '请先在设计器中设置自定义可选成员'
				return
			}
		}

		if (settings.value.scope === 'by_department_field') {
			const linked = resolveLinkedDepartmentValue(
				props.formModel,
				settings.value.relatedDepartmentFieldId
			)
			if (!linked) {
				loadError.value = '请先选择关联部门'
				return
			}
			const linkedList = Array.isArray(linked) ? linked : [linked]
			activeDeptId.value = linkedList[0]?.id ? String(linkedList[0].id) : ''
		}

		await loadPageDataOnce(allMembers)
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

.org-member-layout {
	flex: 1;
	min-height: 0;
	display: flex;
	background: #fff;
	overflow: hidden;
}

.org-member-layout__tree {
	flex-shrink: 0;
	width: 240rpx;
	height: 100%;
	border-right: 1rpx solid #ebedf0;
	background: #fafafa;
	box-sizing: border-box;
}

.org-member-layout__tree-inner,
.org-member-layout__list-inner {
	display: block;
	width: 100%;
}

.org-member-layout__list-wrap {
	flex: 1;
	min-width: 0;
	min-height: 0;
	height: 100%;
	display: flex;
	flex-direction: column;
	overflow: hidden;
	box-sizing: border-box;
}

.org-member-layout__count {
	flex-shrink: 0;
	padding: 16rpx 24rpx 8rpx;
	font-size: 26rpx;
	color: #64748b;
	background: #fff;
	box-sizing: border-box;
}

.org-member-layout__list {
	flex: 1;
	min-height: 0;
	height: 0;
	min-width: 0;
}

.org-member-layout__empty {
	padding: 48rpx 24rpx;
	font-size: 28rpx;
	color: #969799;
	text-align: center;
}

.org-dept-chip {
	padding: 20rpx 16rpx;
	border-bottom: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.org-dept-chip--active {
	background: #f0f7ff;
}

.org-dept-chip__name {
	font-size: 26rpx;
	color: #374151;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.org-member-row {
	display: flex;
	flex-shrink: 0;
	align-items: center;
	padding: 20rpx 24rpx;
	border-bottom: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.org-member-row--selected {
	background: #f0f7ff;
}

.org-member-row__avatar {
	flex-shrink: 0;
	width: 64rpx;
	height: 64rpx;
	border-radius: 50%;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 26rpx;
	color: #fff;
}

.org-member-row__main {
	flex: 1;
	min-width: 0;
	margin-left: 16rpx;
	margin-right: 16rpx;
}

.org-member-row__name {
	display: block;
	font-size: 28rpx;
	color: #1f2937;
}

.org-member-row__sub {
	display: block;
	margin-top: 4rpx;
	font-size: 24rpx;
	color: #94a3b8;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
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
.org-member-layout__tree :deep(.uni-scroll-view-content),
.org-member-layout__list :deep(.uni-scroll-view-content) {
	height: auto !important;
}

.org-member-layout__tree,
.org-member-layout__list {
	scrollbar-width: none;
	-ms-overflow-style: none;
}

.org-member-layout__tree::-webkit-scrollbar,
.org-member-layout__list::-webkit-scrollbar {
	display: none;
	width: 0;
	height: 0;
}
/* #endif */
</style>
