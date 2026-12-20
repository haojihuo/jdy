<template>
	<view class="sdp-page">
		<OrgPickerNavBar title="选择数据" @back="onCancel" @confirm="onConfirm" />

		<view class="sdp-page__main">
			<view class="sdp-page__search">
				<input
					v-model="searchKeyword"
					class="sdp-page__search-input"
					placeholder="搜索数据"
					confirm-type="search"
				/>
			</view>
			<text v-if="filterHint" class="sdp-page__hint">{{ filterHint }}</text>

			<view v-if="loadError" class="sdp-page__state">{{ loadError }}</view>
			<view v-else-if="!flatColumns.length" class="sdp-page__state">请先在设计器中配置显示字段</view>
			<scroll-view v-else scroll-y class="sdp-page__list" :style="listStyle">
				<scroll-view scroll-x class="sdp-page__table-scroll">
					<view class="sdp-page__table">
						<view v-if="hasGroupedHeader" class="sdp-page__head-group">
							<view class="sdp-page__tr">
								<text class="sdp-page__th sdp-page__th--select">选择</text>
								<template v-for="(group, gi) in pickerTableGroups" :key="`g-${gi}`">
									<text
										v-if="group.kind === 'root'"
										class="sdp-page__th sdp-page__th--root"
									>{{ group.column.label }}</text>
									<text
										v-else
										class="sdp-page__th sdp-page__th--group"
										:style="{ minWidth: `${group.columns.length * 120}rpx` }"
									>{{ group.label }}</text>
								</template>
							</view>
							<view class="sdp-page__tr">
								<text class="sdp-page__th sdp-page__th--select sdp-page__th--ghost"></text>
								<template v-for="(group, gi) in pickerTableGroups" :key="`sg-${gi}`">
									<text
										v-for="col in (group.kind === 'subform' ? group.columns : [])"
										:key="col.key"
										class="sdp-page__th sdp-page__th--sub"
									>{{ col.label }}</text>
								</template>
							</view>
						</view>
						<view v-else class="sdp-page__tr sdp-page__tr--head">
							<text class="sdp-page__th sdp-page__th--select">选择</text>
							<text v-for="col in flatColumns" :key="col.key" class="sdp-page__th">{{ col.label }}</text>
						</view>

						<view
							v-for="(line, idx) in displayLines"
							:key="`${line.mongoInstanceId}-${idx}`"
							class="sdp-page__tr sdp-page__body-row"
							:class="{
								'sdp-page__body-row--selected': selectedSingleId === line.mongoInstanceId,
								'sdp-page__body-row--sub': hasSubformBodyRows && !line.isFirstLine
							}"
							@click="selectRecord(line.mongoInstanceId)"
						>
							<view class="sdp-page__td sdp-page__td--select">
								<text
									v-if="!hasSubformBodyRows || line.isFirstLine"
									class="sdp-page__radio"
									:class="{ 'sdp-page__radio--checked': selectedSingleId === line.mongoInstanceId }"
								></text>
							</view>
							<template v-if="hasSubformBodyRows">
								<template v-for="(group, gi) in pickerTableGroups" :key="`bg-${gi}`">
									<text
										v-if="group.kind === 'root' && line.isFirstLine"
										class="sdp-page__td"
									>{{ line.rootCells[group.column.key] || '' }}</text>
									<template v-else-if="group.kind === 'subform'">
										<text
											v-for="col in group.columns"
											:key="col.key"
											class="sdp-page__td"
										>{{ line.subformCells[col.key] || '' }}</text>
									</template>
								</template>
							</template>
							<template v-else>
								<text
									v-for="col in flatColumns"
									:key="col.key"
									class="sdp-page__td"
								>{{ line.flatCells[col.key] || '' }}</text>
							</template>
						</view>

						<view v-if="!displayLines.length && !loading" class="sdp-page__empty">没有可选择的数据</view>
					</view>
				</scroll-view>
			</scroll-view>

			<view v-if="flatColumns.length && total > pageSize" class="sdp-page__pager">
				<text class="sdp-page__pager-btn" :class="{ 'sdp-page__pager-btn--disabled': page <= 1 }" @click="prevPage">上一页</text>
				<text class="sdp-page__pager-info">{{ page }} / {{ totalPages }}</text>
				<text class="sdp-page__pager-btn" :class="{ 'sdp-page__pager-btn--disabled': page >= totalPages }" @click="nextPage">下一页</text>
			</view>

			<OrgPickerLoadingMask v-if="loading || tableLoading" />
		</view>
	</view>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { getNavLayout } from '@/utils/ui/nav.js'
import {
	fetchFormDesignerDisplayFields,
	fetchFormInstanceDetail,
	queryFormInstances
} from '@/api/form.js'
import {
	applySelectDataFillRulesFromDetails,
	buildDialogFieldBySchemaId,
	buildPickerTableGroups,
	buildSelectDataStoredValue,
	expandPickerRecordsToDisplayLines,
	flattenPickerTableColumns,
	indexDisplayFieldItems,
	pickerTableHasSubformRows,
	readSelectDataSpecialSettings
} from '@/utils/form-runtime/select-data/select-data-runtime-utils.js'
import { buildSelectDataServerQuery } from '@/utils/form-runtime/generated/pc-select-data-query.js'
import OrgPickerNavBar from '@/components/org-picker/OrgPickerNavBar.vue'
import OrgPickerLoadingMask from '@/components/org-picker/OrgPickerLoadingMask.vue'

const SEARCH_DEBOUNCE_MS = 300
const SOURCE_UNAVAILABLE_MESSAGE = '数据源已失效，请联系管理员重新配置'
const PAGER_HEIGHT = 48

const props = defineProps({
	specialSettings: { type: Object, default: () => ({}) },
	formModel: { type: Object, default: () => ({}) },
	fields: { type: Array, default: () => [] },
	systemId: { type: [String, Number], default: '' },
	columnId: { type: [String, Number], default: '' },
	ownerSubformKey: { type: String, default: '' }
})

const emit = defineEmits(['confirm', 'cancel'])

const loading = ref(true)
const tableLoading = ref(false)
const loadError = ref('')
const displayFieldItems = ref([])
const sourceDefinitionId = ref(null)
const sourceScope = ref({ systemId: null, columnId: null })
const searchKeyword = ref('')
const page = ref(1)
const pageSize = ref(20)
/** 当前页。过滤、搜索、排序、分页都由服务端做，所以能选到全部数据 */
const pageRecords = ref([])
const total = ref(0)
const selectedSingleId = ref('')

const { statusBarHeight, navBarHeight } = getNavLayout()
const listStyle = computed(() => {
	const sys = uni.getSystemInfoSync()
	const windowHeight = Number(sys.windowHeight || sys.screenHeight || 667)
	const searchBlock = 56
	const pagerBlock = total.value > pageSize.value ? PAGER_HEIGHT : 0
	const height = windowHeight - statusBarHeight - navBarHeight - searchBlock - pagerBlock
	return { height: `${Math.max(height, 200)}px` }
})

const settings = computed(() => readSelectDataSpecialSettings(props.specialSettings))

const pickerTableGroups = computed(() =>
	buildPickerTableGroups(displayFieldItems.value, settings.value.selectedDisplayFields)
)

const flatColumns = computed(() => flattenPickerTableColumns(pickerTableGroups.value))
const hasGroupedHeader = computed(() => pickerTableGroups.value.some((g) => g.kind === 'subform'))
const hasSubformBodyRows = computed(() => pickerTableHasSubformRows(pickerTableGroups.value))
const fieldIndexes = computed(() => indexDisplayFieldItems(displayFieldItems.value))

const dialogFieldBySchemaId = computed(() => buildDialogFieldBySchemaId(props.fields))

const totalPages = computed(() => Math.max(1, Math.ceil(total.value / pageSize.value)))

const displayLines = computed(() =>
	expandPickerRecordsToDisplayLines(pageRecords.value, pickerTableGroups.value)
)

const filterHint = computed(() => {
	const count = settings.value.filters.length
	if (!count) return ''
	return `已应用 ${count} 条过滤条件（${settings.value.filterMatchMode === 'any' ? '满足任一' : '满足全部'}）`
})

let searchTimer = null
watch(searchKeyword, () => {
	if (searchTimer) clearTimeout(searchTimer)
	searchTimer = setTimeout(() => {
		searchTimer = null
		page.value = 1
		loadRecords()
	}, SEARCH_DEBOUNCE_MS)
})

onBeforeUnmount(() => {
	if (searchTimer) clearTimeout(searchTimer)
})

function parseScopeId(raw) {
	const n = Number(raw)
	return Number.isFinite(n) && n > 0 ? n : null
}

/** 不退回当前栏目：权限会按当前表单判断，查到的也不是源表 */
function resolveScope() {
	const systemId = settings.value.sourceSystemId ?? sourceScope.value.systemId ?? parseScopeId(props.systemId)
	const columnId = settings.value.sourceColumnId ?? sourceScope.value.columnId
	if (!systemId || !columnId) {
		throw new Error('数据源配置不完整，请在设计器中重新选择数据源')
	}
	return { systemId, columnId }
}

function describeLoadError(e, fallback) {
	return e?.statusCode === 404 ? SOURCE_UNAVAILABLE_MESSAGE : e?.message || fallback
}

async function loadDisplayFields() {
	const { sourceSystemId, sourceColumnId, sourceDefinitionId: defFromSettings } = settings.value
	let query = null
	if (sourceSystemId && sourceColumnId) {
		query = { systemId: sourceSystemId, columnId: sourceColumnId }
	} else if (defFromSettings) {
		query = { definitionId: defFromSettings, systemId: parseScopeId(props.systemId) || undefined }
	}
	if (!query) throw new Error('请先在设计器中配置数据源表单')

	const res = await fetchFormDesignerDisplayFields(query)
	displayFieldItems.value = res.items || []
	sourceDefinitionId.value = res.definition_id ?? defFromSettings ?? null
	sourceScope.value = { systemId: parseScopeId(res.system_id), columnId: parseScopeId(res.column_id) }
}

let loadSeq = 0
let confirming = false

function showPage(records, count) {
	pageRecords.value = records
	total.value = count
	// 换页或搜索后，选中的那条不在眼前就取消选中
	if (!records.some((row) => row.mongoInstanceId === selectedSingleId.value)) selectedSingleId.value = ''
}

async function loadRecords() {
	const seq = ++loadSeq
	loadError.value = ''
	const definitionId = sourceDefinitionId.value
	if (!definitionId || !flatColumns.value.length) {
		showPage([], 0)
		return
	}

	const { byId, byPath } = fieldIndexes.value
	const plan = buildSelectDataServerQuery({
		groups: pickerTableGroups.value,
		filters: settings.value.filters,
		filterMatchMode: settings.value.filterMatchMode,
		sortField: settings.value.sortField,
		sortOrder: settings.value.sortOrder,
		fieldById: byId,
		fieldByPath: byPath,
		currentFormModel: props.formModel,
		dialogFieldBySchemaId: dialogFieldBySchemaId.value
	})
	// 过滤条件注定没有结果（例如引用的字段还没填），不用发请求
	if (plan.kind === 'empty') {
		tableLoading.value = false
		showPage([], 0)
		return
	}

	tableLoading.value = true
	try {
		const res = await queryFormInstances({
			...resolveScope(),
			definitionId,
			page: page.value,
			per_page: pageSize.value,
			keyword: searchKeyword.value.trim(),
			conditions: plan.query
		})
		// 慢的旧请求晚到时不能盖掉新结果
		if (seq !== loadSeq) return
		const items = res.items || []
		showPage(
			items.map((item) => ({ mongoInstanceId: item.mongo_instance_id, detail: item })),
			res.pagination?.total ?? items.length
		)
	} catch (e) {
		if (seq !== loadSeq) return
		showPage([], 0)
		loadError.value = describeLoadError(e, '加载可选数据失败')
	} finally {
		if (seq === loadSeq) tableLoading.value = false
	}
}

async function bootstrapPicker() {
	loading.value = true
	loadError.value = ''
	searchKeyword.value = ''
	page.value = 1
	selectedSingleId.value = ''
	try {
		if (!settings.value.selectedDisplayFields.length) {
			displayFieldItems.value = []
			showPage([], 0)
			loadError.value = '请先在设计器中配置「数据选择过程」的显示字段'
			return
		}
		await loadDisplayFields()
		await loadRecords()
	} catch (e) {
		loadError.value = describeLoadError(e, '初始化选择数据失败')
	} finally {
		loading.value = false
	}
}

function selectRecord(mongoInstanceId) {
	selectedSingleId.value = mongoInstanceId
}

function prevPage() {
	if (page.value <= 1) return
	page.value -= 1
	loadRecords()
}

function nextPage() {
	if (page.value >= totalPages.value) return
	page.value += 1
	loadRecords()
}

function onCancel() {
	emit('cancel')
}

/** 列表只带显示列；表单显示或填充规则还用到别的字段时，补取这一条的完整数据 */
async function completeDetail(detail, formDisplayPaths) {
	const loadedPaths = new Set(settings.value.selectedDisplayFields)
	const neededPaths = [
		...formDisplayPaths,
		...settings.value.mappingRules.map((rule) => rule.sourceDisplayPath)
	].filter(Boolean)
	if (neededPaths.every((path) => loadedPaths.has(path))) return detail
	return fetchFormInstanceDetail({
		...resolveScope(),
		definitionId: sourceDefinitionId.value,
		mongoInstanceId: detail.mongo_instance_id
	})
}

async function onConfirm() {
	if (confirming) return
	const selected = pageRecords.value.find((row) => row.mongoInstanceId === selectedSingleId.value)
	if (!selected) {
		uni.showToast({ title: '请选择一条数据', icon: 'none' })
		return
	}

	const { byPath } = fieldIndexes.value
	const formDisplayPaths =
		settings.value.formDisplayFields.length > 0
			? settings.value.formDisplayFields
			: settings.value.selectedDisplayFields

	let detail
	confirming = true
	tableLoading.value = true
	try {
		detail = await completeDetail(selected.detail, formDisplayPaths)
	} catch (e) {
		uni.showToast({ title: describeLoadError(e, '读取所选数据失败'), icon: 'none' })
		return
	} finally {
		confirming = false
		tableLoading.value = false
	}

	const fillUpdates = applySelectDataFillRulesFromDetails({
		details: [detail],
		mappingRulesRaw: settings.value.mappingRules,
		fieldById: fieldIndexes.value.byId,
		fieldByPath: byPath,
		dialogFields: props.fields,
		ownerSubformKey: props.ownerSubformKey || null
	})

	emit('confirm', {
		storedValue: buildSelectDataStoredValue(detail, formDisplayPaths, byPath),
		fillUpdates
	})
}

onMounted(() => {
	bootstrapPicker()
})
</script>

<style scoped lang="scss">
.sdp-page {
	height: 100%;
	display: flex;
	flex-direction: column;
	background: #f7f8fa;
	box-sizing: border-box;
}

.sdp-page__main {
	flex: 1;
	min-height: 0;
	display: flex;
	flex-direction: column;
	box-sizing: border-box;
}

.sdp-page__search {
	flex-shrink: 0;
	padding: 16rpx 24rpx;
	background: #fff;
	box-sizing: border-box;
}

.sdp-page__search-input {
	width: 100%;
	height: 72rpx;
	padding: 0 24rpx;
	font-size: 28rpx;
	background: #f7f8fa;
	border-radius: 36rpx;
	box-sizing: border-box;
}

.sdp-page__hint {
	flex-shrink: 0;
	padding: 8rpx 24rpx 0;
	font-size: 24rpx;
	color: #969799;
}


.sdp-page__state {
	padding: 48rpx 24rpx;
	text-align: center;
	font-size: 28rpx;
	color: #969799;
}

.sdp-page__list {
	flex: 1;
	min-height: 0;
	padding: 16rpx 24rpx;
	box-sizing: border-box;
}

.sdp-page__table-scroll {
	width: 100%;
}

.sdp-page__table {
	min-width: 100%;
	border: 1rpx solid #ebedf0;
	border-radius: 8rpx;
	overflow: hidden;
	background: #fff;
}

.sdp-page__tr {
	display: flex;
	flex-direction: row;
	border-bottom: 1rpx solid #ebedf0;
}

.sdp-page__tr--head,
.sdp-page__head-group .sdp-page__tr:first-child {
	background: #f7f8fa;
}

.sdp-page__body-row {
	background: #fff;
}

.sdp-page__body-row--selected {
	background: #f0f7ff;
}

.sdp-page__body-row--sub {
	border-top-style: dashed;
}

.sdp-page__th,
.sdp-page__td {
	min-width: 140rpx;
	padding: 12rpx 16rpx;
	font-size: 24rpx;
	line-height: 1.4;
	border-right: 1rpx solid #ebedf0;
	box-sizing: border-box;
	word-break: break-word;
}

.sdp-page__th {
	color: #646566;
	font-weight: 600;
}

.sdp-page__th--select,
.sdp-page__td--select {
	min-width: 72rpx;
	max-width: 72rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.sdp-page__th--ghost {
	opacity: 0;
}

.sdp-page__th--group {
	text-align: center;
}

.sdp-page__td {
	color: #323233;
}

.sdp-page__radio {
	width: 32rpx;
	height: 32rpx;
	border: 2rpx solid #c8c9cc;
	border-radius: 50%;
	box-sizing: border-box;
}

.sdp-page__radio--checked {
	border-color: #1989fa;
	background: radial-gradient(circle, #1989fa 0, #1989fa 45%, transparent 50%);
}

.sdp-page__empty {
	padding: 48rpx 16rpx;
	text-align: center;
	color: #969799;
	font-size: 26rpx;
}

.sdp-page__pager {
	flex-shrink: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 24rpx;
	padding: 16rpx 24rpx 24rpx;
	background: #fff;
	border-top: 1rpx solid #ebedf0;
}

.sdp-page__pager-btn {
	font-size: 28rpx;
	color: #1989fa;
}

.sdp-page__pager-btn--disabled {
	color: #c8c9cc;
}

.sdp-page__pager-info {
	font-size: 26rpx;
	color: #646566;
}
</style>
