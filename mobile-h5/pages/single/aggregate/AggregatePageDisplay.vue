<template>
	<view class="aggregate-page" :style="pageShellStyle">
		<AggregatePageSkeleton v-if="loading" />
		<column-state v-else-if="loadError" :system-id="systemAppId" :column-id="columnId" :message="loadError" @retry="reloadPage()">
			<view class="state-wrap">
				<text class="state-text">{{ loadError }}</text>
			</view>
		</column-state>
		<column-state v-else-if="emptyMessage" :system-id="systemAppId" :column-id="columnId" kind="unready">
			<view class="state-wrap">
				<text class="state-text">{{ emptyMessage }}</text>
			</view>
		</column-state>
		<view v-else-if="detailRow" class="detail-page">
			<view
				class="detail-list"
				:class="{ 'detail-list--row-colored': hasRowBackground(detailRow) }"
				:style="getDetailListStyle(detailRow)"
			>
				<view
					v-for="col in displayColumns"
					:key="col.name"
					class="detail-row"
					:style="getDetailRowStyle(detailRow, col.name)"
				>
					<text class="detail-row__label">{{ col.name }}</text>
					<view class="detail-row__value">
						<view
							v-if="getColumnValueTagStyle(detailRow, col.name)"
							class="detail-tag"
							:style="getColumnValueTagStyle(detailRow, col.name)"
						>
							<text class="detail-tag__text">{{ formatFieldValue(detailRow, col) }}</text>
						</view>
						<text v-else class="detail-row__text">{{ formatFieldValue(detailRow, col) }}</text>
						<view
							v-if="canCopyField(col.name)"
							class="detail-copy"
							@click.stop="copyFieldValue(detailRow[col.name])"
						>
							<text class="detail-copy__icon">⎘</text>
						</view>
					</view>
				</view>
			</view>
		</view>
		<view v-else class="list-page">
				<view class="page-header">
					<view class="toolbar">
						<view class="search-row">
							<view class="search-box">
								<text class="search-box__icon">⌕</text>
								<input
									v-model="searchKeyword"
									class="search-box__input"
									type="text"
									placeholder="搜索数据名称/关键字"
									confirm-type="search"
								/>
							</view>
							<view
								class="filter-btn"
								:class="{ 'filter-btn--active': hasActiveClientFilters }"
								@click="openFilterSheet"
							>
								<text class="filter-btn__icon">▾</text>
								<text class="filter-btn__text">筛选</text>
							</view>
						</view>
					</view>

					<view class="meta-bar">
						<view class="meta-bar__count-wrap">
							<text class="meta-bar__count">{{ resultCountText }}</text>
							<text v-if="clientMetaHint" class="meta-bar__hint">{{ clientMetaHint }}</text>
						</view>
						<view class="meta-bar__actions">
							<view
								class="sort-trigger"
								:class="{ 'sort-trigger--active': hasNonDefaultSort }"
								@click="openSortSheet"
							>
								<text class="sort-trigger__text">{{ currentSortLabel }}</text>
								<text class="sort-trigger__arrow">▼</text>
							</view>
							<view class="view-switch" :class="{ 'view-switch--disabled': viewSwitching }">
								<view
									class="view-switch__btn"
									:class="{ 'view-switch__btn--active': viewMode === 'card' }"
									@click="switchViewMode('card')"
								>
									<text class="view-switch__icon">▦</text>
								</view>
								<view
									class="view-switch__btn"
									:class="{ 'view-switch__btn--active': viewMode === 'table' }"
									@click="switchViewMode('table')"
								>
									<text class="view-switch__icon">☰</text>
								</view>
							</view>
						</view>
					</view>
				</view>

				<view class="list-shell">
					<view v-if="viewSwitching" class="list-shell__mask">
						<AggregatePageSkeleton
							body-only
							:variant="viewMode"
						/>
					</view>
					<view v-else-if="viewMode === 'card'" class="list-body">
						<scroll-view
							scroll-y
							enable-flex
							class="list-scroll"
							:style="listScrollStyle"
							@scrolltolower="onLoadMore"
						>
					<view
						v-for="(row, index) in filteredRows"
						:key="getRowKey(row, index)"
						class="data-card"
						:class="{ 'data-card--row-colored': hasRowBackground(row) }"
						:style="getRowCardStyle(row)"
						@click="openDetail(row)"
					>
						<view class="data-card__header">
							<view class="data-card__meta">
								<text class="data-card__serial" :style="getRowSerialStyle(row)">{{ getRowSerial(index) }}</text>
								<view v-if="displayColumns[0]" class="data-card__id-wrap">
									<view
										v-if="getColumnValueTagStyle(row, displayColumns[0].name)"
										class="data-card__tag"
										:style="getColumnValueTagStyle(row, displayColumns[0].name)"
									>
										<text class="data-card__tag-text data-card__id">{{ formatFieldValue(row, displayColumns[0]) }}</text>
									</view>
									<text v-else class="data-card__id">{{ formatFieldValue(row, displayColumns[0]) }}</text>
								</view>
							</view>
							<text class="data-card__arrow">›</text>
						</view>
						<view v-if="displayColumns[1]" class="data-card__title-wrap">
							<view
								v-if="getColumnValueTagStyle(row, displayColumns[1].name)"
								class="data-card__tag"
								:style="getColumnValueTagStyle(row, displayColumns[1].name)"
							>
								<text class="data-card__tag-text data-card__title">{{ formatFieldValue(row, displayColumns[1]) }}</text>
							</view>
							<text v-else class="data-card__title">{{ formatFieldValue(row, displayColumns[1]) }}</text>
						</view>
						<view v-if="cardGridPrimary.length" class="data-card__grid">
							<view
								v-for="col in cardGridPrimary"
								:key="col.name"
								class="data-card__grid-item"
							>
								<text class="data-card__grid-label">{{ col.name }}</text>
								<view
									v-if="getColumnValueTagStyle(row, col.name)"
									class="data-card__tag"
									:style="getColumnValueTagStyle(row, col.name)"
								>
									<text class="data-card__tag-text">{{ formatFieldValue(row, col) }}</text>
								</view>
								<text v-else class="data-card__grid-value">{{ formatFieldValue(row, col) }}</text>
							</view>
						</view>
						<view v-if="cardGridEmphasis.length" class="data-card__section">
							<view class="data-card__divider" />
							<view class="data-card__grid data-card__grid--emphasis">
								<view
									v-for="col in cardGridEmphasis"
									:key="col.name"
									class="data-card__grid-item"
								>
									<text class="data-card__grid-label">{{ col.name }}</text>
									<view
										v-if="getColumnValueTagStyle(row, col.name)"
										class="data-card__tag"
										:style="getColumnValueTagStyle(row, col.name)"
									>
										<text class="data-card__tag-text data-card__grid-value data-card__grid-value--emphasis">
											{{ formatFieldValue(row, col) }}
										</text>
									</view>
									<text v-else class="data-card__grid-value data-card__grid-value--emphasis">
										{{ formatFieldValue(row, col) }}
									</text>
								</view>
							</view>
						</view>
						<view v-if="cardGridTail.length" class="data-card__grid data-card__grid--tail">
							<view
								v-for="col in cardGridTail"
								:key="col.name"
								class="data-card__grid-item"
							>
								<text class="data-card__grid-label">{{ col.name }}</text>
								<view
									v-if="getColumnValueTagStyle(row, col.name)"
									class="data-card__tag"
									:style="getColumnValueTagStyle(row, col.name)"
								>
									<text class="data-card__tag-text">{{ formatFieldValue(row, col) }}</text>
								</view>
								<text v-else class="data-card__grid-value">{{ formatFieldValue(row, col) }}</text>
							</view>
						</view>
					</view>
					<column-state v-if="!filteredRows.length" :system-id="nothingAtAll ? systemAppId : ''" :column-id="columnId" kind="stat">
						<view class="list-empty">
							<text class="list-empty__text">{{ emptyListText }}</text>
						</view>
					</column-state>
					<view v-else-if="loadingMore" class="list-loading-more">
						<text class="list-loading-more__text">加载中…</text>
					</view>
					<view v-else-if="cardAllLoaded" class="list-loading-more">
						<text class="list-loading-more__text">没有更多了</text>
					</view>
						</scroll-view>
					</view>

					<view v-else class="table-body">
					<view class="table-head-wrap">
						<scroll-view
							scroll-x
							class="table-scroll-x table-scroll-x--head"
							:scroll-left="tableScrollLeft"
							:show-scrollbar="false"
							@scroll="onTableHeadScroll"
						>
							<view class="table-panel table-panel--head" :class="tablePanelClass">
								<view class="table-row table-row--head">
									<view class="table-cell table-cell--head table-cell--index">
										<text class="table-cell__text table-cell__text--head">序号</text>
									</view>
									<view
										v-for="col in displayColumns"
										:key="col.name"
										class="table-cell table-cell--head"
									>
										<text class="table-cell__text table-cell__text--head">{{ col.name }}</text>
									</view>
								</view>
							</view>
						</scroll-view>
					</view>
					<view class="table-content">
						<scroll-view scroll-y enable-flex class="table-scroll-y" :style="tableScrollStyle">
							<scroll-view
								scroll-x
								class="table-scroll-x"
								:class="{ 'table-scroll-x--loading': tableLoading }"
								:scroll-left="tableScrollLeft"
								:show-scrollbar="false"
								@scroll="onTableBodyScroll"
							>
								<view class="table-panel table-panel--body" :class="tablePanelClass">
									<view
										v-for="(row, index) in filteredRows"
										:key="getRowKey(row, index)"
										class="table-row"
										:class="{ 'table-row--active': activeRowIndex === index }"
										@click="onTableRowClick(row, index)"
									>
										<view class="table-cell table-cell--index" :style="getRowBackgroundStyle(row)">
											<text
												class="table-cell__text table-cell__text--index"
												:class="{ 'table-cell__text--index-badge': hasRowBackground(row) }"
												:style="getRowSerialStyle(row)"
											>{{ getRowSerial(index) }}</text>
										</view>
										<view
											v-for="col in displayColumns"
											:key="col.name"
											class="table-cell"
											:style="getRowBackgroundStyle(row)"
										>
											<view
												v-if="getColumnValueTagStyle(row, col.name)"
												class="table-tag"
												:style="getColumnValueTagStyle(row, col.name)"
											>
												<text class="table-tag__text">{{ formatFieldValue(row, col) }}</text>
											</view>
											<text v-else class="table-cell__text">{{ formatFieldValue(row, col) }}</text>
										</view>
									</view>
								</view>
							</scroll-view>
							<column-state v-if="!filteredRows.length" :system-id="nothingAtAll ? systemAppId : ''" :column-id="columnId" kind="stat">
								<view class="list-empty list-empty--table">
									<text class="list-empty__text">{{ emptyListText }}</text>
								</view>
							</column-state>
						</scroll-view>
						<view v-if="tableLoading" class="table-loading">
							<view class="table-loading__spinner" />
							<text class="table-loading__text">加载中…</text>
						</view>
					</view>
					</view>
				</view>

				<view
					v-if="viewMode === 'table' && showTablePagination && !viewSwitching"
					class="table-footer"
				>
					<view class="pagination">
						<view
							class="pagination__btn"
							:class="{ 'pagination__btn--disabled': pagination.current_page <= 1 }"
							@click="goPage(pagination.current_page - 1)"
						>
							<text class="pagination__btn-text">‹</text>
						</view>
						<view
							v-for="page in visiblePages"
							:key="page"
							class="pagination__page"
							:class="{ 'pagination__page--active': page === pagination.current_page }"
							@click="goPage(page)"
						>
							<text class="pagination__page-text">{{ page }}</text>
						</view>
						<view
							class="pagination__btn"
							:class="{ 'pagination__btn--disabled': pagination.current_page >= totalPages }"
							@click="goPage(pagination.current_page + 1)"
						>
							<text class="pagination__btn-text">›</text>
						</view>
					</view>
				</view>
		</view>

		<MobileChoiceSheet
			v-if="filterSheetVisible"
				mode="filter"
				title="筛选条件"
				:hide-footer="filterDatePicker.visible"
				@cancel="closeFilterSheet"
				@reset="resetFilterDraft"
				@confirm="confirmFilterSheet"
			>
					<scroll-view scroll-y class="filter-sheet__body" :style="filterSheetBodyStyle">
						<view v-if="!filterGroups.length" class="filter-sheet__empty">
							<text class="filter-sheet__empty-text">暂无可筛选字段</text>
						</view>
						<view
							v-for="group in filterGroups"
							:key="`${group.type}-${group.field}`"
							class="filter-sheet__section"
						>
							<text class="filter-sheet__label">{{ group.label }}</text>
							<view v-if="group.type === 'tags'" class="filter-sheet__tags">
								<view
									v-for="option in group.options"
									:key="option"
									class="filter-sheet__tag"
									:class="{ 'filter-sheet__tag--active': filterDraft.tags[group.field] === option }"
									@click="filterDraft.tags[group.field] = option"
								>
									<text class="filter-sheet__tag-text">{{ option }}</text>
								</view>
							</view>
							<view v-else-if="group.type === 'dateRange'" class="filter-sheet__range">
								<view
									class="filter-sheet__input"
									@click="openFilterDatePicker(group.field, 'start')"
								>
									<text
										class="filter-sheet__input-text"
										:class="{ 'filter-sheet__input-text--placeholder': !getFilterDateRange(group.field).start }"
									>{{ getFilterDateRange(group.field).start || '开始日期' }}</text>
								</view>
								<text class="filter-sheet__range-sep">~</text>
								<view
									class="filter-sheet__input"
									@click="openFilterDatePicker(group.field, 'end')"
								>
									<text
										class="filter-sheet__input-text"
										:class="{ 'filter-sheet__input-text--placeholder': !getFilterDateRange(group.field).end }"
									>{{ getFilterDateRange(group.field).end || '结束日期' }}</text>
								</view>
							</view>
							<view v-else-if="group.type === 'numberRange'" class="filter-sheet__range">
								<input
									v-model="filterDraft.numberRanges[group.field].min"
									class="filter-sheet__input filter-sheet__input--field"
									type="digit"
									placeholder="最小值"
									placeholder-class="filter-sheet__placeholder"
								/>
								<text class="filter-sheet__range-sep">~</text>
								<input
									v-model="filterDraft.numberRanges[group.field].max"
									class="filter-sheet__input filter-sheet__input--field"
									type="digit"
									placeholder="最大值"
									placeholder-class="filter-sheet__placeholder"
								/>
							</view>
						</view>
					</scroll-view>
		</MobileChoiceSheet>

		<view
			v-if="filterSheetVisible && filterDatePicker.visible"
			class="filter-date-sheet"
			@click.stop
		>
				<view class="filter-date-sheet__mask" @click="closeFilterDatePicker" />
				<view class="filter-date-sheet__panel">
					<view class="filter-date-sheet__header">
						<text class="filter-date-sheet__title">{{ filterDatePickerTitle }}</text>
						<text class="filter-date-sheet__close" @click="closeFilterDatePicker">×</text>
					</view>
					<picker-view
						class="filter-date-sheet__picker"
						:value="filterDatePicker.indices"
						indicator-style="height: 44px;"
						@change="onFilterDatePickerViewChange"
					>
						<picker-view-column>
							<view
								v-for="year in filterDatePickerColumns.years"
								:key="`y-${year}`"
								class="filter-date-sheet__picker-item"
							>
								<text class="filter-date-sheet__picker-text">{{ year }}年</text>
							</view>
						</picker-view-column>
						<picker-view-column>
							<view
								v-for="month in filterDatePickerColumns.months"
								:key="`m-${month}`"
								class="filter-date-sheet__picker-item"
							>
								<text class="filter-date-sheet__picker-text">{{ month }}月</text>
							</view>
						</picker-view-column>
						<picker-view-column>
							<view
								v-for="day in filterDatePickerColumns.days"
								:key="`d-${day}`"
								class="filter-date-sheet__picker-item"
							>
								<text class="filter-date-sheet__picker-text">{{ day }}日</text>
							</view>
						</picker-view-column>
					</picker-view>
					<view class="filter-date-sheet__footer">
						<text class="filter-date-sheet__reset" @click="clearFilterDatePicker">清空</text>
						<view class="filter-date-sheet__confirm" @click="confirmFilterDatePicker">
							<text class="filter-date-sheet__confirm-text">确定</text>
						</view>
					</view>
				</view>
		</view>

		<MobileChoiceSheet
			v-if="sortSheetVisible"
				cancel-text="取消"
				confirm-text="确定"
				@cancel="closeSortSheet"
				@confirm="confirmSortSheet"
			>
				<scroll-view scroll-y class="choice-sheet__body" :style="sortSheetBodyStyle">
					<view
						v-for="option in sortOptions"
						:key="option.id"
						class="choice-sheet__row choice-sheet__row--center"
						:class="{ 'choice-sheet__row--active': pendingSortId === option.id }"
						@click="pendingSortId = option.id"
					>
						<text class="choice-sheet__center-text">{{ option.label }}</text>
					</view>
				</scroll-view>
		</MobileChoiceSheet>
	</view>
</template>

<script setup>
import { computed, getCurrentInstance, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { onReady } from '@dcloudio/uni-app'
import ColumnState from '@/components/column-state/column-state.vue'
import MobileChoiceSheet from '@/components/mobile-choice-sheet/MobileChoiceSheet.vue'
import AggregatePageSkeleton from './AggregatePageSkeleton.vue'
import {
	fetchAggregateDraftSchema,
	fetchAggregatePublishedSchema,
	fetchAggregateOutputData,
	fetchAggregatePublishedData,
	fetchColumnEffectiveAccess
} from '@/api/aggregate.js'
import {
	parseAggregateSchema,
	createEmptyAggregateSchema,
	resolveDisplayColumns,
	formatCellValue,
	formatDisplayValue,
	createCellColorResolver,
	filterRowsByKeyword,
	buildFilterGroups,
	createEmptySheetFilters,
	cloneSheetFilters,
	applySheetFilters,
	hasActiveSheetFilters,
	mergeSheetFilterStructure,
	buildSortOptions,
	sortAggregateRows,
	parseOutputDataPayload,
	resolveEmptyMessage,
	parseAggregateViewAccess,
	parseIsSuperAdmin,
	parseFilterDateParts,
	buildFilterDatePickerColumns,
	datePartsToPickerIndices,
	pickerIndicesToDateString,
	normalizeFilterDatePickerIndices
} from './aggregate-display.js'

const EMPTY_NO_DATA = '暂无数据'

const props = defineProps({
	systemAppId: {
		type: [String, Number],
		default: ''
	},
	columnId: {
		type: [String, Number],
		default: ''
	},
	nodeName: {
		type: String,
		default: ''
	},
	schemaView: {
		type: String,
		default: 'published'
	}
})

const loading = ref(true)
const loadingMore = ref(false)
const tableLoading = ref(false)
const tableScrollLeft = ref(0)

function getWindowHeight() {
	return uni.getSystemInfoSync().windowHeight || 667
}

function estimateHeaderHeight() {
	return uni.upx2px(196)
}

function estimateFooterHeight() {
	return uni.upx2px(112)
}

function estimateTableHeadHeight() {
	return uni.upx2px(72)
}

function estimateScrollHeight(mode = 'card', withFooter = false) {
	const windowHeight = getWindowHeight()
	const headerHeight = estimateHeaderHeight()
	const footerHeight = mode === 'table' && withFooter ? estimateFooterHeight() : 0
	const tableHeadHeight = mode === 'table' ? estimateTableHeadHeight() : 0
	return Math.max(80, Math.floor(windowHeight - headerHeight - footerHeight - tableHeadHeight))
}

const listScrollHeight = ref(estimateScrollHeight('card'))
const tableScrollHeight = ref(estimateScrollHeight('table'))
let tableScrollSyncLock = false
const pageInstance = getCurrentInstance()
const loadError = ref('')
const emptyMessage = ref('')
const schema = ref(null)
const rows = ref([])
const pagination = ref({
	total: 0,
	current_page: 1,
	per_page: 20
})
const viewMode = ref('card')
const viewSwitching = ref(false)
const searchKeyword = ref('')
const filterSheetVisible = ref(false)
const sortSheetVisible = ref(false)
const appliedSheetFilters = ref(createEmptySheetFilters())
const filterDraft = reactive(createEmptySheetFilters())
const filterDatePicker = reactive({
	visible: false,
	field: '',
	edge: 'start',
	indices: [0, 0, 0]
})
const filterDatePickerColumns = ref(buildFilterDatePickerColumns(new Date().getFullYear(), new Date().getMonth() + 1))
const appliedSortId = ref('')
const pendingSortId = ref('')
const detailRow = ref(null)
const listPageTitle = ref('')
const activeRowIndex = ref(-1)

const DETAIL_PAGE_TITLE = '数据详情'

const filterGroups = computed(() => {
	return buildFilterGroups(displayColumns.value, rows.value)
})

const filterSheetBodyStyle = computed(() => {
	const windowHeight = uni.getSystemInfoSync().windowHeight || 667
	const bodyHeight = Math.floor(windowHeight * 0.52)
	return { maxHeight: `${bodyHeight}px` }
})

const sortOptions = computed(() => buildSortOptions(displayColumns.value))

const sortSheetBodyStyle = computed(() => {
	const windowHeight = uni.getSystemInfoSync().windowHeight || 667
	const rowHeight = 44
	const bodyHeight = Math.min(
		Math.floor(windowHeight * 0.4),
		Math.max(rowHeight * 3, sortOptions.value.length * rowHeight)
	)
	return { height: `${bodyHeight}px` }
})

const activeSortOption = computed(() => {
	return sortOptions.value.find((option) => option.id === appliedSortId.value)
		|| sortOptions.value[0]
		|| null
})

const currentSortLabel = computed(() => activeSortOption.value?.label || '排序')

const defaultSortId = computed(() => sortOptions.value[0]?.id || '')

const hasNonDefaultSort = computed(() => {
	return !!(appliedSortId.value && defaultSortId.value && appliedSortId.value !== defaultSortId.value)
})

const displayColumns = computed(() => resolveDisplayColumns(schema.value))

const colorResolver = computed(() => {
	return createCellColorResolver(schema.value?.colorRules || [], displayColumns.value)
})

const tablePanelClass = computed(() => {
	const display = schema.value?.tableDisplay || {}
	return [
		`table-panel--${display.density || 'standard'}`,
		`table-panel--align-${display.align || 'left'}`
	]
})

function tintColor(color, alpha = 0.12) {
	if (!color) return ''
	const raw = String(color).trim()
	if (raw.startsWith('rgba(') || raw.startsWith('rgb(')) return raw
	let hex = raw.replace('#', '')
	if (hex.length === 3) {
		hex = hex.split('').map((part) => part + part).join('')
	}
	if (hex.length !== 6) return raw
	const r = parseInt(hex.slice(0, 2), 16)
	const g = parseInt(hex.slice(2, 4), 16)
	const b = parseInt(hex.slice(4, 6), 16)
	if ([r, g, b].some((value) => Number.isNaN(value))) return raw
	return `rgba(${r}, ${g}, ${b}, ${alpha})`
}

function hasRowBackground(row) {
	return !!colorResolver.value.resolveRowBackground(row)
}

function getRowBackgroundStyle(row) {
	const backgroundColor = colorResolver.value.resolveRowBackground(row)
	return backgroundColor ? { backgroundColor } : null
}

function getRowCardStyle(row) {
	const color = colorResolver.value.resolveRowBackground(row)
	if (!color) return null
	return {
		borderLeftColor: color,
		backgroundColor: tintColor(color, 0.14)
	}
}

function getDetailListStyle(row) {
	const color = colorResolver.value.resolveRowBackground(row)
	if (!color) return null
	return {
		borderLeftColor: color,
		backgroundColor: tintColor(color, 0.12)
	}
}

function getDetailRowStyle(row, fieldName) {
	const color = colorResolver.value.resolveRowBackground(row)
	if (isHighlightField(fieldName)) {
		if (color) {
			return { backgroundColor: tintColor(color, 0.22) }
		}
		return { backgroundColor: '#ecf5ff' }
	}
	if (color) {
		return { backgroundColor: 'transparent' }
	}
	return null
}

function getRowSerialStyle(row) {
	const color = colorResolver.value.resolveRowBackground(row)
	if (!color) return null
	return {
		backgroundColor: tintColor(color, 0.24)
	}
}

function syncTableScrollLeft(left) {
	if (tableScrollSyncLock) return
	tableScrollSyncLock = true
	tableScrollLeft.value = left
	nextTick(() => {
		tableScrollSyncLock = false
	})
}

function onTableHeadScroll(event) {
	syncTableScrollLeft(event?.detail?.scrollLeft || 0)
}

function onTableBodyScroll(event) {
	syncTableScrollLeft(event?.detail?.scrollLeft || 0)
}

function getColumnValueTagStyle(row, fieldName) {
	const backgroundColor = colorResolver.value.resolveColumnValueColor(row, fieldName)
	return backgroundColor ? { backgroundColor } : null
}

function formatFieldValue(row, col) {
	if (!col) return '-'
	return formatDisplayValue(row?.[col.name], col.type)
}

const filteredRows = computed(() => {
	let list = filterRowsByKeyword(rows.value, displayColumns.value, searchKeyword.value)
	list = applySheetFilters(list, appliedSheetFilters.value)
	list = sortAggregateRows(list, activeSortOption.value)
	return list
})

const hasActiveClientFilters = computed(() => {
	if (String(searchKeyword.value || '').trim()) return true
	return hasActiveSheetFilters(appliedSheetFilters.value, filterGroups.value)
})

const resultCountText = computed(() => {
	const total = pagination.value.total || 0
	const loaded = rows.value.length
	const shown = filteredRows.value.length
	if (!hasActiveClientFilters.value) {
		return `共 ${total} 条`
	}
	if (viewMode.value === 'card') {
		return `显示 ${shown} 条（已加载 ${loaded} 条）`
	}
	return `显示 ${shown} 条（本页 ${loaded} 条）`
})

const clientMetaHint = computed(() => {
	const hints = []
	if (hasActiveClientFilters.value) {
		hints.push(
			viewMode.value === 'card'
				? '筛选来自已加载数据，上拉可加载更多'
				: '筛选仅作用于当前页，翻页后需重新筛选'
		)
	}
	if (hasNonDefaultSort.value) {
		hints.push(
			viewMode.value === 'card'
				? '排序仅作用于已加载数据'
				: '排序仅作用于当前页'
		)
	}
	return hints.join('；')
})

/** 一条数都没有（不是筛没了）：开了新首页的系统说清数从哪来 */
const nothingAtAll = computed(() => !rows.value.length && !hasActiveClientFilters.value)

const emptyListText = computed(() => {
	if (rows.value.length && hasActiveClientFilters.value) {
		if (viewMode.value === 'card' && pagination.value.current_page < totalPages.value) {
			return '当前筛选无结果，上拉加载更多试试'
		}
		return '当前筛选无结果'
	}
	return EMPTY_NO_DATA
})

const cardAllLoaded = computed(() => {
	if (viewMode.value !== 'card') return false
	if (!filteredRows.value.length) return false
	if (loading.value || loadingMore.value) return false
	return pagination.value.current_page >= totalPages.value
})

const cardGridFields = computed(() => displayColumns.value.slice(2))

const cardGridEmphasis = computed(() => {
	return cardGridFields.value.filter((col) => isCardEmphasisField(col.name))
})

const cardGridPrimary = computed(() => {
	const emphasisStart = cardGridFields.value.findIndex((col) => isCardEmphasisField(col.name))
	if (emphasisStart <= 0) {
		return cardGridFields.value.filter((col) => !isCardEmphasisField(col.name) && !isCardTailField(col.name))
	}
	return cardGridFields.value.slice(0, emphasisStart)
})

const cardGridTail = computed(() => {
	const emphasisNames = new Set(cardGridEmphasis.value.map((col) => col.name))
	const primaryNames = new Set(cardGridPrimary.value.map((col) => col.name))
	return cardGridFields.value.filter((col) => !emphasisNames.has(col.name) && !primaryNames.has(col.name))
})

const totalPages = computed(() => {
	const perPage = pagination.value.per_page || 20
	const total = pagination.value.total || 0
	return Math.max(1, Math.ceil(total / perPage))
})

const visiblePages = computed(() => {
	const current = pagination.value.current_page
	const max = totalPages.value
	const pages = []
	const start = Math.max(1, current - 2)
	const end = Math.min(max, start + 4)
	for (let page = start; page <= end; page += 1) {
		pages.push(page)
	}
	return pages
})

const showTablePagination = computed(() => {
	return filteredRows.value.length > 0 && totalPages.value > 1
})

const pageShellStyle = computed(() => {
	const height = getWindowHeight()
	return {
		height: `${height}px`,
		minHeight: `${height}px`,
		maxHeight: `${height}px`,
		background: '#f5f6f8'
	}
})

const listScrollStyle = computed(() => ({
	height: `${listScrollHeight.value}px`
}))

const tableScrollStyle = computed(() => ({
	height: `${tableScrollHeight.value}px`
}))

function updatePageLayout() {
	nextTick(() => {
		setTimeout(() => {
			if (!pageInstance || loading.value || loadError.value || emptyMessage.value || detailRow.value) {
				return
			}
			const windowHeight = getWindowHeight()
			const query = uni.createSelectorQuery().in(pageInstance)
			query.select('.page-header').boundingClientRect()
			if (viewMode.value === 'table' && showTablePagination.value) {
				query.select('.table-footer').boundingClientRect()
			}
			if (viewMode.value === 'table') {
				query.select('.table-head-wrap').boundingClientRect()
			}
			query.exec((results) => {
				let index = 0
				const headerHeight = Math.ceil(results[index++]?.height || estimateHeaderHeight())
				let footerHeight = 0
				let tableHeadHeight = 0
				if (viewMode.value === 'table') {
					if (showTablePagination.value) {
						footerHeight = Math.ceil(results[index++]?.height || estimateFooterHeight())
					}
					tableHeadHeight = Math.ceil(results[index++]?.height || estimateTableHeadHeight())
				}
				const height = Math.floor(
					windowHeight - headerHeight - footerHeight - (viewMode.value === 'table' ? tableHeadHeight : 0)
				)
				if (height < 80) return
				if (viewMode.value === 'table') {
					tableScrollHeight.value = height
				} else {
					listScrollHeight.value = height
				}
			})
		}, 60)
	})
}

function getRowKey(row, index) {
	const first = displayColumns.value[0]
	if (first && row?.[first.name] !== undefined && row?.[first.name] !== null && row?.[first.name] !== '') {
		return `${first.name}-${row[first.name]}`
	}
	return `row-${index}`
}

function getRowSerial(index) {
	if (viewMode.value === 'table') {
		const perPage = pagination.value.per_page || 20
		const page = pagination.value.current_page || 1
		return (page - 1) * perPage + index + 1
	}
	return index + 1
}

function isCardEmphasisField(fieldName) {
	return /总分|平均|等级/.test(String(fieldName))
}

function isCardTailField(fieldName) {
	return /是否|考试|备注|日期/.test(String(fieldName))
}

function isHighlightField(fieldName) {
	return isCardEmphasisField(fieldName)
}

function canCopyField(fieldName) {
	return displayColumns.value[0]?.name === fieldName
}

function syncListPageTitle() {
	const title = schema.value?.pageName || props.nodeName || '聚合'
	listPageTitle.value = title
	if (!detailRow.value) {
		uni.setNavigationBarTitle({ title })
	}
}

function openDetail(row) {
	detailRow.value = row
	uni.setNavigationBarTitle({ title: DETAIL_PAGE_TITLE })
}

function closeDetail() {
	detailRow.value = null
	uni.setNavigationBarTitle({ title: listPageTitle.value || props.nodeName || '聚合' })
	nextTick(() => updatePageLayout())
}

function isDetailOpen() {
	return !!detailRow.value
}

function onTableRowClick(row, index) {
	activeRowIndex.value = index
	openDetail(row)
}

function copyFieldValue(value) {
	const text = formatCellValue(value)
	if (text === '-') return
	uni.setClipboardData({
		data: text,
		success() {
			uni.showToast({ title: '已复制', icon: 'none' })
		}
	})
}

function syncFilterDraft(source = appliedSheetFilters.value) {
	const next = cloneSheetFilters(source)
	Object.keys(filterDraft.tags).forEach((key) => delete filterDraft.tags[key])
	Object.keys(filterDraft.dateRanges).forEach((key) => delete filterDraft.dateRanges[key])
	Object.keys(filterDraft.numberRanges).forEach((key) => delete filterDraft.numberRanges[key])
	Object.assign(filterDraft.tags, next.tags)
	Object.assign(filterDraft.dateRanges, next.dateRanges)
	Object.assign(filterDraft.numberRanges, next.numberRanges)
}

function resetSheetFiltersState() {
	const empty = createEmptySheetFilters(filterGroups.value)
	appliedSheetFilters.value = cloneSheetFilters(empty)
	if (filterSheetVisible.value) {
		syncFilterDraft(empty)
	}
}

function mergeSheetFilters(template, source = {}) {
	const merged = cloneSheetFilters(template)
	Object.keys(merged.tags).forEach((field) => {
		if (source.tags?.[field]) merged.tags[field] = source.tags[field]
	})
	Object.keys(merged.dateRanges).forEach((field) => {
		const range = source.dateRanges?.[field]
		if (range) merged.dateRanges[field] = { ...merged.dateRanges[field], ...range }
	})
	Object.keys(merged.numberRanges).forEach((field) => {
		const range = source.numberRanges?.[field]
		if (range) merged.numberRanges[field] = { ...merged.numberRanges[field], ...range }
	})
	return merged
}

function openFilterSheet() {
	const template = createEmptySheetFilters(filterGroups.value)
	syncFilterDraft(mergeSheetFilters(template, appliedSheetFilters.value))
	filterSheetVisible.value = true
}

function closeFilterSheet() {
	closeFilterDatePicker()
	filterSheetVisible.value = false
}

function getFilterDateRange(field) {
	if (!filterDraft.dateRanges[field]) {
		filterDraft.dateRanges[field] = { start: '', end: '' }
	}
	return filterDraft.dateRanges[field]
}

const filterDatePickerTitle = computed(() => {
	return filterDatePicker.edge === 'end' ? '选择结束日期' : '选择开始日期'
})

function openFilterDatePicker(field, edge) {
	const range = getFilterDateRange(field)
	const current = range[edge] || ''
	const parts = parseFilterDateParts(current)
	const columns = buildFilterDatePickerColumns(parts.year, parts.month)
	filterDatePickerColumns.value = columns
	filterDatePicker.field = field
	filterDatePicker.edge = edge
	filterDatePicker.indices = datePartsToPickerIndices(parts, columns)
	filterDatePicker.visible = true
}

function closeFilterDatePicker() {
	filterDatePicker.visible = false
}

function onFilterDatePickerViewChange(event) {
	const normalized = normalizeFilterDatePickerIndices(
		event.detail.value || filterDatePicker.indices,
		filterDatePickerColumns.value
	)
	filterDatePicker.indices = normalized.indices
	filterDatePickerColumns.value = normalized.columns
}

function confirmFilterDatePicker() {
	const value = pickerIndicesToDateString(filterDatePicker.indices, filterDatePickerColumns.value)
	getFilterDateRange(filterDatePicker.field)[filterDatePicker.edge] = value
	closeFilterDatePicker()
}

function clearFilterDatePicker() {
	getFilterDateRange(filterDatePicker.field)[filterDatePicker.edge] = ''
	closeFilterDatePicker()
}

function resetFilterDraft() {
	const empty = createEmptySheetFilters(filterGroups.value)
	syncFilterDraft(empty)
}

function confirmFilterSheet() {
	appliedSheetFilters.value = cloneSheetFilters(filterDraft)
	filterSheetVisible.value = false
}

function ensureAppliedSortId() {
	if (!sortOptions.value.length) {
		appliedSortId.value = ''
		return
	}
	if (!sortOptions.value.some((option) => option.id === appliedSortId.value)) {
		appliedSortId.value = sortOptions.value[0].id
	}
}

function openSortSheet() {
	if (!sortOptions.value.length) {
		uni.showToast({ title: '暂无可排序字段', icon: 'none' })
		return
	}
	ensureAppliedSortId()
	pendingSortId.value = appliedSortId.value || sortOptions.value[0].id
	sortSheetVisible.value = true
}

function closeSortSheet() {
	sortSheetVisible.value = false
}

function confirmSortSheet() {
	appliedSortId.value = pendingSortId.value
	sortSheetVisible.value = false
}

// jdy2-g5: published runtime —— 运行态非超管读已发布版，数据走网关按查看人取数
let usePublishedData = false

async function loadSchema(accessPayload) {
	const useDraft = props.schemaView === 'draft' || parseIsSuperAdmin(accessPayload)
	usePublishedData = !useDraft
	if (useDraft) {
		const payload = await fetchAggregateDraftSchema(props.systemAppId, props.columnId)
		const parsed = parseAggregateSchema(payload, props.nodeName)
		if (parsed) return parsed
		if (payload && typeof payload === 'object') {
			return createEmptyAggregateSchema(props.nodeName)
		}
		return null
	}
	const published = await fetchAggregatePublishedSchema(props.systemAppId, props.columnId)
	return published ? parseAggregateSchema(published, props.nodeName) : null
}

function formatLoadError(error, fallback) {
	const message = String(error?.message || '').trim()
	if (/timeout/i.test(message)) {
		return '网络请求超时，请检查网络或稍后重试'
	}
	return message || fallback
}

async function loadRows(page = 1, append = false) {
	if (!schema.value?.source?.flowId) return
	const payload = usePublishedData
		? await fetchAggregatePublishedData(props.systemAppId, props.columnId, {
				page,
				per_page: pagination.value.per_page
			})
		: await fetchAggregateOutputData(
				schema.value.source.flowId,
				{
					page,
					per_page: pagination.value.per_page
				},
				props.systemAppId
			)
	const parsed = parseOutputDataPayload(payload)
	// 定义里 columns 为空（AI 生成的聚合页只存 selectedFields）：用数据流输出的列（code=c_0…，name=中文名）补上，
	// 否则按名字兜底的列取不到 c_0 这类 key
	if (schema.value && !(schema.value.columns || []).length && Array.isArray(parsed.columns) && parsed.columns.length) {
		schema.value = { ...schema.value, columns: parsed.columns }
	}
	rows.value = append ? rows.value.concat(parsed.rows) : parsed.rows
	pagination.value = parsed.pagination
}

async function resetToFirstPage({ silent = false } = {}) {
	if (!schema.value?.source?.flowId) return
	activeRowIndex.value = -1
	if (!silent) loading.value = true
	try {
		await loadRows(1, false)
	} catch (e) {
		const message = formatLoadError(e, '加载数据失败')
		if (silent) {
			uni.showToast({ title: message, icon: 'none' })
		} else {
			loadError.value = message
		}
	} finally {
		if (!silent) loading.value = false
		updatePageLayout()
	}
}

async function reloadPage(page = 1) {
	loading.value = true
	loadError.value = ''
	emptyMessage.value = ''
	rows.value = []
	detailRow.value = null
	activeRowIndex.value = -1
	searchKeyword.value = ''

	const hasScope = !!(props.systemAppId && props.columnId)
	if (!hasScope) {
		emptyMessage.value = resolveEmptyMessage({ hasScope: false })
		loading.value = false
		return
	}

	try {
		let accessPayload
		try {
			accessPayload = await fetchColumnEffectiveAccess(props.systemAppId, props.columnId)
		} catch (e) {
			if (e?.statusCode === 403) {
				loadError.value = '暂无权限访问该聚合页'
				return
			}
			loadError.value = formatLoadError(e, '加载权限信息失败')
			return
		}
		if (!parseAggregateViewAccess(accessPayload)) {
			loadError.value = '暂无权限访问该聚合页'
			return
		}

		const nextSchema = await loadSchema(accessPayload)
		schema.value = nextSchema
		const columns = resolveDisplayColumns(nextSchema)
		const empty = resolveEmptyMessage({
			hasScope: true,
			schema: nextSchema,
			displayColumns: columns
		})
		if (empty) {
			emptyMessage.value = empty
			return
		}

		syncListPageTitle()

		resetSheetFiltersState()
		ensureAppliedSortId()
		await loadRows(page)
	} catch (e) {
		loadError.value = formatLoadError(e, '加载聚合页失败')
	} finally {
		loading.value = false
		updatePageLayout()
	}
}

async function goPage(page) {
	if (page < 1 || page > totalPages.value || page === pagination.value.current_page) return
	if (tableLoading.value) return
	tableLoading.value = true
	activeRowIndex.value = -1
	try {
		await loadRows(page)
	} catch (e) {
		uni.showToast({ title: formatLoadError(e, '加载数据失败'), icon: 'none' })
	} finally {
		tableLoading.value = false
		updatePageLayout()
	}
}

async function onLoadMore() {
	if (viewMode.value !== 'card') return
	if (loadingMore.value || loading.value || viewSwitching.value) return
	if (pagination.value.current_page >= totalPages.value) return

	loadingMore.value = true
	try {
		await loadRows(pagination.value.current_page + 1, true)
	} catch (e) {
		uni.showToast({ title: e?.message || '加载失败', icon: 'none' })
	} finally {
		loadingMore.value = false
	}
}

async function switchViewMode(mode) {
	if (mode === viewMode.value || viewSwitching.value) return
	viewSwitching.value = true
	viewMode.value = mode
	listScrollHeight.value = estimateScrollHeight('card')
	tableScrollHeight.value = estimateScrollHeight('table', showTablePagination.value)
	try {
		await resetToFirstPage({ silent: true })
		await nextTick()
		updatePageLayout()
		await new Promise((resolve) => setTimeout(resolve, 80))
		updatePageLayout()
	} finally {
		viewSwitching.value = false
	}
}

watch(showTablePagination, (visible) => {
	tableScrollHeight.value = estimateScrollHeight('table', visible)
	updatePageLayout()
})

watch(
	[showTablePagination, clientMetaHint, filteredRows],
	() => updatePageLayout(),
	{ flush: 'post' }
)

onMounted(() => {
	updatePageLayout()
})

onReady(() => {
	updatePageLayout()
})

watch(filterGroups, (groups) => {
	appliedSheetFilters.value = mergeSheetFilterStructure(appliedSheetFilters.value, groups)
}, { deep: true })

watch(sortOptions, () => {
	ensureAppliedSortId()
}, { immediate: true })

watch(
	() => [props.systemAppId, props.columnId, props.nodeName, props.schemaView],
	() => {
		reloadPage(1)
	},
	{ immediate: true }
)

defineExpose({
	reloadPage,
	closeDetail,
	isDetailOpen,
	updatePageLayout
})
</script>

<style>
page {
	height: 100%;
	overflow: hidden;
	background: #f5f6f8;
	box-sizing: border-box;
}

/* #ifdef H5 */
html,
body {
	height: 100%;
	margin: 0;
	background: #f5f6f8;
}

uni-page-body {
	height: 100%;
	overflow: hidden;
	background: #f5f6f8;
}
/* #endif */
</style>

<style scoped>
.aggregate-page {
	flex: 1;
	width: 100%;
	overflow: hidden;
	background: #f5f6f8;
	display: flex;
	flex-direction: column;
	box-sizing: border-box;
}

.list-page {
	flex: 1;
	width: 100%;
	min-height: 0;
	height: 100%;
	display: flex;
	flex-direction: column;
	overflow: hidden;
}

.page-header {
	flex-shrink: 0;
	position: sticky;
	top: 0;
	z-index: 40;
	background: #fff;
	box-shadow: 0 2rpx 12rpx rgba(0, 0, 0, 0.04);
}

.list-shell {
	flex: 1;
	min-height: 0;
	height: 0;
	display: flex;
	flex-direction: column;
	overflow: hidden;
	position: relative;
}

.list-shell__mask {
	flex: 1;
	min-height: 0;
	height: 100%;
	overflow: hidden;
	background: #f5f6f8;
}

.state-wrap {
	flex: 1;
	min-height: 0;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 48rpx;
	gap: 24rpx;
}

.state-text {
	font-size: 28rpx;
	color: #969799;
	text-align: center;
	line-height: 1.6;
}

@keyframes aggregate-spin {
	to {
		transform: rotate(360deg);
	}
}

.toolbar {
	padding: 20rpx 24rpx 12rpx;
}

.search-row {
	display: flex;
	align-items: center;
	gap: 16rpx;
}

.search-box {
	flex: 1;
	display: flex;
	align-items: center;
	background: #f5f6f8;
	border-radius: 8rpx;
	padding: 0 20rpx;
	height: 72rpx;
}

.search-box__icon {
	font-size: 32rpx;
	color: #c8c9cc;
	margin-right: 12rpx;
}

.search-box__input {
	flex: 1;
	font-size: 28rpx;
	color: #323233;
}

.filter-btn {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	min-width: 72rpx;
	padding: 0 8rpx;
}

.filter-btn--active .filter-btn__icon,
.filter-btn--active .filter-btn__text {
	color: #007aff;
}

.filter-btn__icon {
	font-size: 28rpx;
	color: #646566;
	line-height: 1;
}

.filter-btn__text {
	font-size: 22rpx;
	color: #646566;
	margin-top: 4rpx;
}

.meta-bar {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 0 24rpx 16rpx;
}

.meta-bar__count-wrap {
	flex: 1;
	min-width: 0;
	padding-right: 16rpx;
}

.meta-bar__count {
	display: block;
	font-size: 24rpx;
	color: #969799;
	line-height: 1.4;
}

.meta-bar__hint {
	display: block;
	margin-top: 4rpx;
	font-size: 20rpx;
	color: #c8c9cc;
	line-height: 1.3;
}

.meta-bar__actions {
	display: flex;
	align-items: center;
	gap: 20rpx;
}

.sort-trigger {
	display: flex;
	align-items: center;
	gap: 6rpx;
}

.sort-trigger--active .sort-trigger__text,
.sort-trigger--active .sort-trigger__arrow {
	color: #007aff;
}

.sort-trigger__text {
	font-size: 24rpx;
	color: #646566;
}

.sort-trigger__arrow {
	font-size: 18rpx;
	color: #969799;
}

.view-switch {
	display: flex;
	align-items: center;
	gap: 8rpx;
	padding: 4rpx;
	background: #f5f6f8;
	border-radius: 8rpx;
}

.view-switch--disabled {
	opacity: 0.55;
	pointer-events: none;
}

.view-switch__btn {
	width: 56rpx;
	height: 48rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	border-radius: 6rpx;
}

.view-switch__btn--active {
	background: #007aff;
}

.view-switch__icon {
	font-size: 28rpx;
	color: #969799;
	line-height: 1;
}

.view-switch__btn--active .view-switch__icon {
	color: #fff;
}

.list-body {
	position: relative;
	flex: 1;
	min-height: 0;
	height: 0;
	display: flex;
	flex-direction: column;
	overflow: hidden;
	background: #f5f6f8;
}

.table-body {
	position: relative;
	flex: 1;
	min-height: 0;
	height: 0;
	display: flex;
	flex-direction: column;
	overflow: hidden;
	background: #fff;
	box-sizing: border-box;
}

.list-scroll {
	width: 100%;
	padding: 20rpx 24rpx 24rpx;
	box-sizing: border-box;
}

.table-head-wrap {
	flex-shrink: 0;
	z-index: 12;
	background: #fff;
	border-bottom: 1rpx solid #ebedf0;
}

.table-content {
	position: relative;
	flex: 1;
	min-height: 0;
	height: 0;
	display: flex;
	flex-direction: column;
	overflow: hidden;
	background: #fff;
}

.table-footer {
	flex-shrink: 0;
	background: #fff;
	border-top: 1rpx solid #ebedf0;
	padding-bottom: env(safe-area-inset-bottom);
}

.table-scroll-x--head,
.table-scroll-y .table-scroll-x {
	padding: 0 24rpx;
	box-sizing: border-box;
}

.table-panel--head {
	border-radius: 0;
	border: none;
	border-bottom: 1rpx solid #ebedf0;
}

.table-panel--body {
	border-radius: 0;
	border: none;
}

.table-scroll-y {
	width: 100%;
	box-sizing: border-box;
	background: #fff;
}

.data-card {
	position: relative;
	background: #fff;
	border-radius: 12rpx;
	padding: 24rpx;
	margin-bottom: 16rpx;
	border: 1rpx solid #ebedf0;
	border-left: 6rpx solid transparent;
	transition: opacity 0.15s ease;
}

.data-card:active {
	opacity: 0.92;
}

.data-card__header {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	gap: 12rpx;
	margin-bottom: 12rpx;
}

.data-card__meta {
	display: flex;
	align-items: center;
	gap: 12rpx;
	flex: 1;
	min-width: 0;
}

.data-card__serial {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-width: 44rpx;
	height: 40rpx;
	padding: 0 10rpx;
	border-radius: 8rpx;
	font-size: 22rpx;
	font-weight: 500;
	color: #323233;
	background: #f5f6f8;
	line-height: 1;
	flex-shrink: 0;
}

.data-card__id-wrap {
	flex: 1;
	min-width: 0;
}

.data-card__title-wrap {
	display: block;
	border-radius: 8rpx;
	margin-bottom: 20rpx;
}

.data-card__id {
	display: block;
	font-size: 24rpx;
	color: #007aff;
	font-weight: 500;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.data-card__tag,
.table-tag,
.detail-tag {
	display: inline-block;
	padding: 4rpx 16rpx;
	border-radius: 6rpx;
}

.data-card__tag-text,
.table-tag__text,
.detail-tag__text {
	font-size: 22rpx;
	line-height: 1.4;
}

.data-card__title {
	display: block;
	font-size: 34rpx;
	font-weight: 600;
	color: #323233;
	line-height: 1.3;
}

.data-card__section {
	position: relative;
}

.data-card__divider {
	height: 1rpx;
	background: #ebedf0;
	margin: 8rpx 0 20rpx;
}

.data-card--row-colored .data-card__divider {
	background: rgba(0, 0, 0, 0.06);
}

.data-card__grid {
	display: flex;
	flex-wrap: wrap;
	margin-bottom: 16rpx;
}

.data-card__grid--emphasis {
	margin-bottom: 12rpx;
}

.data-card__grid--tail {
	margin-bottom: 0;
}

.data-card__grid-item {
	width: 33.33%;
	padding-right: 12rpx;
	box-sizing: border-box;
	margin-bottom: 16rpx;
}

.data-card__grid--tail .data-card__grid-item {
	width: 50%;
}

.data-card__grid-label,
.data-card__footer-label {
	display: block;
	font-size: 22rpx;
	color: #969799;
	margin-bottom: 8rpx;
}

.data-card__grid-value {
	display: block;
	font-size: 28rpx;
	color: #323233;
	word-break: break-all;
}

.data-card__grid-value--emphasis {
	font-size: 30rpx;
	font-weight: 600;
}

.data-card__arrow {
	font-size: 28rpx;
	color: #c8c9cc;
	font-weight: 300;
	line-height: 40rpx;
	flex-shrink: 0;
}

.table-scroll-x {
	width: 100%;
}

.table-scroll-x--loading {
	opacity: 0.55;
	pointer-events: none;
}

.table-loading {
	position: absolute;
	left: 50%;
	top: 50%;
	transform: translate(-50%, -50%);
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16rpx;
	z-index: 2;
	pointer-events: none;
}

.table-loading__spinner {
	width: 44rpx;
	height: 44rpx;
	border: 4rpx solid #ebedf0;
	border-top-color: #007aff;
	border-radius: 50%;
	animation: aggregate-spin 0.8s linear infinite;
}

.table-loading__text {
	font-size: 24rpx;
	color: #969799;
}

.table-panel {
	display: inline-block;
	min-width: 100%;
	background: #fff;
	border-radius: 12rpx;
	border: 1rpx solid #ebedf0;
	overflow: hidden;
}

.table-panel--compact .table-cell {
	padding: 16rpx 20rpx;
}

.table-panel--compact .table-cell--head .table-cell__text {
	font-size: 22rpx;
}

.table-panel--compact .table-cell__text {
	font-size: 24rpx;
}

.table-panel--loose .table-cell {
	padding: 32rpx 24rpx;
}

.table-panel--align-center .table-cell {
	justify-content: center;
}

.table-panel--align-center .table-cell__text {
	text-align: center;
}

.table-panel--align-right .table-cell {
	justify-content: flex-end;
}

.table-panel--align-right .table-cell__text {
	text-align: right;
}

.table-row {
	display: flex;
	border-bottom: 1rpx solid #ebedf0;
	background: #fff;
}

.table-row:last-child {
	border-bottom: none;
}

.table-row--head {
	background: #f2f3f5;
}

.table-cell--head {
	background: #f2f3f5;
}

.table-cell__text--head {
	color: #323233;
	font-weight: 600;
	font-size: 26rpx;
}

.table-row--active {
	background: #ecf5ff;
}

.table-cell {
	min-width: 280rpx;
	padding: 24rpx 20rpx;
	flex-shrink: 0;
	display: flex;
	align-items: center;
}

.table-cell--index {
	min-width: 96rpx;
	max-width: 120rpx;
	justify-content: center;
}

.table-cell__text--index {
	color: #969799;
}

.table-cell__text--index-badge {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-width: 44rpx;
	height: 40rpx;
	padding: 0 10rpx;
	border-radius: 8rpx;
	font-weight: 500;
	color: #323233;
}

.table-cell--head .table-cell__text {
	color: #323233;
	font-weight: 600;
	font-size: 26rpx;
}

.table-cell__text {
	font-size: 26rpx;
	color: #323233;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	max-width: 100%;
}

.pagination {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 8rpx;
	padding: 16rpx 24rpx;
	background: #fff;
}

.pagination__btn,
.pagination__page {
	min-width: 64rpx;
	height: 64rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	border-radius: 8rpx;
	background: #fff;
	border: 1rpx solid #ebedf0;
}

.pagination__page--active {
	background: #007aff;
	border-color: #007aff;
}

.pagination__btn-text,
.pagination__page-text {
	font-size: 26rpx;
	color: #646566;
}

.pagination__page--active .pagination__page-text {
	color: #fff;
	font-weight: 500;
}

.pagination__btn--disabled {
	opacity: 0.35;
}

.list-empty {
	padding: 120rpx 24rpx;
	text-align: center;
}

.list-empty--table {
	background: #fff;
	margin: 0 24rpx 16rpx;
	border-radius: 12rpx;
	border: 1rpx solid #ebedf0;
}

.list-empty__text,
.list-loading-more__text {
	font-size: 26rpx;
	color: #969799;
}

.list-loading-more {
	padding: 24rpx;
	text-align: center;
}

.detail-page {
	flex: 1;
	width: 100%;
	height: 100%;
	min-height: 0;
	overflow-y: auto;
	background: #f5f6f8;
	padding: 20rpx 24rpx calc(24rpx + env(safe-area-inset-bottom));
	box-sizing: border-box;
}

.detail-list {
	display: block;
	width: 100%;
	background: #fff;
	border-radius: 12rpx;
	border: 1rpx solid #ebedf0;
	border-left: 6rpx solid transparent;
	overflow: hidden;
	box-sizing: border-box;
}

.detail-list--row-colored {
	border-color: rgba(0, 0, 0, 0.06);
}

.detail-list--row-colored .detail-row {
	border-bottom-color: rgba(0, 0, 0, 0.06);
}

.detail-row {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 28rpx 24rpx;
	border-bottom: 1rpx solid #ebedf0;
	gap: 24rpx;
	box-sizing: border-box;
	background: #fff;
}

.detail-row:last-child {
	border-bottom: none;
}

.detail-row__label {
	flex-shrink: 0;
	width: 180rpx;
	font-size: 28rpx;
	color: #969799;
	line-height: 1.4;
}

.detail-row__value {
	flex: 1;
	display: flex;
	align-items: center;
	justify-content: flex-end;
	gap: 12rpx;
	min-width: 0;
}

.detail-row__text {
	font-size: 28rpx;
	color: #323233;
	text-align: right;
	word-break: break-all;
	line-height: 1.4;
}

.detail-copy {
	flex-shrink: 0;
	width: 48rpx;
	height: 48rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.detail-copy__icon {
	font-size: 32rpx;
	color: #969799;
	line-height: 1;
}

.filter-sheet__body {
	padding: 0 32rpx 24rpx;
	box-sizing: border-box;
}

.filter-date-sheet {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 1001;
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
	pointer-events: auto;
}

.filter-date-sheet__mask {
	position: absolute;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	background: rgba(0, 0, 0, 0.45);
}

.filter-date-sheet__panel {
	position: relative;
	z-index: 1;
	width: 100%;
	background: #fff;
	border-radius: 24rpx 24rpx 0 0;
	padding-bottom: env(safe-area-inset-bottom);
}

.filter-date-sheet__header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	min-height: 88rpx;
	padding: 0 32rpx;
	box-sizing: border-box;
}

.filter-date-sheet__title {
	font-size: 32rpx;
	font-weight: 600;
	color: #323233;
}

.filter-date-sheet__close {
	width: 56rpx;
	height: 56rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 40rpx;
	color: #969799;
}

.filter-date-sheet__picker {
	width: 100%;
	height: 420rpx;
}

.filter-date-sheet__picker-item {
	display: flex;
	align-items: center;
	justify-content: center;
	height: 44px;
}

.filter-date-sheet__picker-text {
	font-size: 30rpx;
	color: #323233;
}

.filter-date-sheet__footer {
	display: flex;
	align-items: center;
	gap: 24rpx;
	padding: 20rpx 32rpx;
	border-top: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.filter-date-sheet__reset {
	flex-shrink: 0;
	min-width: 96rpx;
	font-size: 30rpx;
	line-height: 80rpx;
	color: #007aff;
	text-align: center;
}

.filter-date-sheet__confirm {
	flex: 1;
	height: 80rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	background: #007aff;
	border-radius: 12rpx;
}

.filter-date-sheet__confirm-text {
	font-size: 30rpx;
	color: #fff;
	font-weight: 500;
}

.filter-sheet__empty {
	padding: 48rpx 0;
	text-align: center;
}

.filter-sheet__empty-text {
	font-size: 28rpx;
	color: #969799;
}

.filter-sheet__section {
	margin-bottom: 32rpx;
}

.filter-sheet__label {
	display: block;
	font-size: 28rpx;
	color: #323233;
	font-weight: 500;
	margin-bottom: 16rpx;
}

.filter-sheet__tags {
	display: flex;
	flex-wrap: wrap;
	gap: 16rpx;
}

.filter-sheet__tag {
	min-width: 96rpx;
	height: 56rpx;
	padding: 0 24rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	border-radius: 8rpx;
	background: #f5f6f8;
}

.filter-sheet__tag--active {
	background: #007aff;
}

.filter-sheet__tag-text {
	font-size: 26rpx;
	color: #646566;
}

.filter-sheet__tag--active .filter-sheet__tag-text {
	color: #fff;
}

.filter-sheet__range {
	display: flex;
	align-items: center;
	gap: 12rpx;
}

.filter-sheet__range-sep {
	font-size: 28rpx;
	color: #969799;
	flex-shrink: 0;
}

.filter-sheet__input {
	flex: 1;
	min-height: 72rpx;
	padding: 0 20rpx;
	display: flex;
	align-items: center;
	background: #f5f6f8;
	border-radius: 8rpx;
	box-sizing: border-box;
}

.filter-sheet__input--field {
	font-size: 28rpx;
	color: #323233;
}

.filter-sheet__input-text {
	font-size: 28rpx;
	color: #323233;
}

.filter-sheet__input-text--placeholder,
.filter-sheet__placeholder {
	color: #c8c9cc;
}
</style>
