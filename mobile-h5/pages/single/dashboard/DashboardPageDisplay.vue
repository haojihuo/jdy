<template>
	<view class="dashboard-page" :style="pageShellStyle">
		<DashboardPageSkeleton v-if="loading" />
		<view v-else-if="loadError" class="state-wrap">
			<text class="state-text">{{ loadError }}</text>
			<view class="state-btn" @click="reloadPage">
				<text class="state-btn__text">重新加载</text>
			</view>
		</view>
		<view v-else-if="emptyMessage" class="state-wrap">
			<text class="state-text">{{ emptyMessage }}</text>
		</view>
		<view v-else-if="detailWidget" class="detail-screen">
			<scroll-view scroll-y class="detail-scroll" :style="detailScrollStyle">
				<view class="detail-content">
					<view class="detail-card detail-card--chart" :style="detailCardStyle">
						<view v-if="detailLoading" class="detail-state">
							<view class="detail-state__spinner" />
							<text class="detail-state__text">加载中…</text>
						</view>
						<DashboardChart
							v-else-if="detailWidget.widgetType !== 'ranking'"
							:chart-id="`detail-${detailWidget.widgetId}`"
							:type="detailWidget.widgetType"
							:widget="detailWidget"
							:categories="detailChart.categories"
							:series="detailChart.series"
							:colors="detailChartColors"
							:height="260"
							:background="detailCardChartStyle.background"
							:font-color="detailChartOptions.fontColor"
							:show-center="detailPieCenter.show"
							:center-main="detailPieCenter.main"
							:center-sub="detailPieCenter.sub"
							:show-legend="detailChartOptions.showLegend"
							:show-data-label="detailChartOptions.showDataLabel"
							:bar-mode="detailChartOptions.barMode"
							:line-smooth="detailChartOptions.lineSmooth"
							:line-area="detailChartOptions.lineArea"
							:line-width="detailChartOptions.lineWidth"
							:line-point="detailChartOptions.linePoint"
							:pie-type="detailChartOptions.pieType"
							:y-axis-min="detailChartOptions.yAxisMin"
							:y-axis-max="detailChartOptions.yAxisMax"
							:split-number="detailChartOptions.splitNumber"
							:percent-axis="detailChartOptions.percentAxis"
						/>
						<DashboardRankView
							v-if="!detailLoading && detailWidget.widgetType === 'ranking'"
							:items="detailRanks"
							:widget="detailWidget"
							:theme="theme"
						/>
					</view>
					<view
						v-if="!detailLoading && detailWidget.widgetType !== 'ranking' && detailChart.categories.length"
						class="detail-section"
					>
						<text class="detail-section__title">数据明细</text>
						<view class="detail-card detail-card--table" :style="detailCardStyle">
							<scroll-view scroll-x class="detail-table-scroll" :show-scrollbar="false">
								<view class="detail-table" :style="detailTableStyle">
									<view class="detail-table__row detail-table__row--head">
										<text class="detail-table__cell detail-table__cell--name">名称</text>
										<text
											v-for="item in detailChart.series"
											:key="item.name"
											class="detail-table__cell"
										>{{ item.name }}</text>
									</view>
									<view
										v-for="(category, index) in detailChart.categories"
										:key="`${category}-${index}`"
										class="detail-table__row"
										:class="{ 'detail-table__row--zebra': index % 2 === 1 }"
									>
										<text class="detail-table__cell detail-table__cell--name">{{ category }}</text>
										<text
											v-for="item in detailChart.series"
											:key="`${item.name}-${index}`"
											class="detail-table__cell detail-table__cell--num"
										>{{ formatDetailCell(item, index) }}</text>
									</view>
								</view>
							</scroll-view>
							<text class="detail-table__hint">共 {{ detailChart.categories.length }} 项</text>
						</view>
					</view>
				</view>
			</scroll-view>
		</view>
		<scroll-view v-else scroll-y class="dashboard-scroll" :style="scrollStyle">
			<view class="dashboard-inner">
				<view class="hero" :style="heroStyle">
					<text class="hero__title">{{ pageTitle }}</text>
					<text v-if="pageDesc" class="hero__desc">{{ pageDesc }}</text>
					<text v-if="updatedText" class="hero__time">最近更新：{{ updatedText }}</text>
					<text v-if="scopeNote" class="hero__scope">{{ scopeNote }}</text>
				</view>
				<template v-for="(block, index) in blocks" :key="blockKey(block, index)">
					<view v-if="block.type === 'filter'" :id="`filter-${block.widget.widgetId}`">
						<DashboardFilterWidget
							:widget="block.widget"
							:theme="theme"
							:state="resolveFilterState(block.widget)"
							:options="filterOptions[block.widget.widgetId] || []"
							:summary="filterSummary(block.widget)"
							:active="isFilterStateActive(block.widget, appliedFilterState)"
							:show-overlap-hint="hasOverlappingFilterTargets(widgets, block.widget)"
							@change="applyFilterState(block.widget.widgetId, $event)"
							@pick-options="openOptionPicker(block.widget)"
						/>
					</view>
					<view v-else-if="block.type === 'metric-row'" class="metric-row">
						<DashboardWidget
							v-for="(widget, widgetIndex) in block.widgets"
							:key="widget.widgetId"
							class="metric-row__item"
							compact
							:accent-index="widgetIndex"
							:show-config-hints="runtimeUsesDraft"
							:widget="widget"
							:state="widgetState[widget.widgetId]"
							:theme="theme"
							@retry="queryWidget(widget)"
							@open="openDetail(widget)"
						/>
					</view>
					<DashboardWidget
						v-else
						:widget="block.widget"
						:show-config-hints="runtimeUsesDraft"
						:state="widgetState[block.widget.widgetId]"
						:theme="theme"
						@retry="queryWidget(block.widget)"
						@open="openDetail(block.widget)"
					/>
				</template>
			</view>
		</scroll-view>

		<MobileChoiceSheet
			v-if="optionPickerWidget"
			mode="filter"
			:title="optionPickerWidget.filterMeta.fieldName || optionPickerWidget.title || '筛选'"
			confirm-text="确定"
			hide-reset
			@cancel="closeOptionPicker"
			@confirm="confirmOptionPicker"
		>
			<view class="filter-picker" :style="filterPickerStyle">
				<view class="filter-picker__search">
					<text class="filter-picker__search-icon">⌕</text>
					<input
						v-model="optionSearch[optionPickerWidget.widgetId]"
						class="filter-picker__search-input"
						type="text"
						confirm-type="search"
						placeholder="搜索，多个关键词用空格隔开"
						placeholder-class="filter-picker__placeholder"
					/>
				</view>
				<scroll-view scroll-y class="filter-picker__list" :style="filterPickerListStyle">
					<view v-if="filterOptionLoading[optionPickerWidget.widgetId]" class="filter-picker__state">
						<text class="filter-picker__state-text">加载选项中…</text>
					</view>
					<template v-else>
						<view
							v-if="pickerValueMode === 'multi'"
							class="filter-picker__row filter-picker__row--select-all"
							@click="togglePickerSelectAll"
						>
							<view class="filter-picker__check" :class="{ 'filter-picker__check--on': isAllPickerChecked }">
								<text v-if="isAllPickerChecked">✓</text>
							</view>
							<text class="filter-picker__label">全选</text>
						</view>
						<view
							v-for="option in filteredPickerOptions"
							:key="`${optionPickerWidget.widgetId}-${option.value}`"
							class="filter-picker__row"
							:class="{ 'filter-picker__row--active': isPickerOptionChecked(option.value) }"
							@click="togglePickerOption(option.value)"
						>
							<view
								v-if="pickerValueMode === 'multi'"
								class="filter-picker__check"
								:class="{ 'filter-picker__check--on': isPickerOptionChecked(option.value) }"
							>
								<text v-if="isPickerOptionChecked(option.value)">✓</text>
							</view>
							<view
								v-else-if="pickerValueMode === 'single'"
								class="filter-picker__radio"
								:class="{ 'filter-picker__radio--on': isPickerOptionChecked(option.value) }"
							>
								<view v-if="isPickerOptionChecked(option.value)" class="filter-picker__radio-dot" />
							</view>
							<text class="filter-picker__label">{{ option.label }}</text>
						</view>
						<view v-if="!filteredPickerOptions.length" class="filter-picker__state">
							<text class="filter-picker__state-text">暂无选项</text>
						</view>
					</template>
				</scroll-view>
			</view>
		</MobileChoiceSheet>
	</view>
</template>

<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { onReady } from '@dcloudio/uni-app'
import MobileChoiceSheet from '@/components/mobile-choice-sheet/MobileChoiceSheet.vue'
import DashboardPageSkeleton from './DashboardPageSkeleton.vue'
import DashboardWidget from './DashboardWidget.vue'
import { aggregateNotice, dataScopeNote, isDashboardRefusal, refusalText } from '@/utils/dashboard/data-scope.js'
import DashboardFilterWidget from './DashboardFilterWidget.vue'
import DashboardChart from './DashboardChart.vue'
import DashboardRankView from './DashboardRankView.vue'
import { resolveChartPalette } from './chart-render.js'
import {
	fetchColumnEffectiveAccess,
	fetchDashboardDraftSchema,
	fetchDashboardPublishedSchema,
	fetchDashboardRuntimeAggregate,
	fetchDashboardRuntimeDataset,
	fetchDashboardRuntimeFieldDistinct,
	fetchDashboardRuntimeTable
} from '@/api/dashboard.js'
import {
	canOpenDetail,
	coerceTableRowLimit,
	collectCascadeFilters,
	collectPageFilters,
	collectRefreshWidgetIds,
	clearRuntimeQueryDatasets,
	ingestRuntimeQueryPayload,
	resolveDashboardPollIntervalMs,
	distinctDatasetsForFilter,
	emptyResult,
	filterValueMode,
	findMappedFilterField,
	hasOverlappingFilterTargets,
	readFilterTargets,
	parseFieldDistinctValues,
	readFilterRuntime,
	readFilterSourceField,
	formatDashboardValue,
	formatDateTime,
	interpretWidgetData,
	isFilterStateActive,
	listLinkedDescendantIds,
	parseDashboardSchema,
	parseDashboardViewAccess,
	parseIsSuperAdmin,
	pruneFilterValues,
	updateFilterRuntime,
	resolveEmptyMessage,
	resolveDatasetId,
	resolveAggregateLimit,
	resolveAggregateSort,
	resolveRankItems,
	resolveTableSort,
	resolveTheme,
	resolveChartRenderOptions,
	resolveChartCardStyle,
	resolvePieCenterDisplay,
	formatChartValue,
	toChartModel,
	widgetNeedsQuery,
	buildMobileBlocks
} from './dashboard-display.js'

const props = defineProps({
	systemAppId: { type: String, default: '' },
	columnId: { type: String, default: '' },
	nodeName: { type: String, default: '' },
	schemaView: { type: String, default: 'published' }
})

const loading = ref(true)
const loadError = ref('')
const emptyMessage = ref('')
const parsed = ref(null)
const updatedText = ref('')
const scrollHeight = ref(uni.getSystemInfoSync().windowHeight || 667)
const optionPickerWidget = ref(null)
const optionPickerDraft = reactive({ operator: 'in', values: [], noneSelected: false })
const detailWidget = ref(null)
const widgetState = reactive({})
const appliedFilterState = reactive({})
const filterOptions = reactive({})
const filterOptionLoading = reactive({})
const filterOptionsLoadOk = reactive({})
const filterOptionsSeq = reactive({})
const optionSearch = reactive({})
const widgetTokens = {}
let refreshTimer = null
let filterApplyTimer = null
let pendingFilterApplyId = ''
let disposed = false

const theme = computed(() => resolveTheme(parsed.value?.globalSettings || {}))
// 统计范围说明，和电脑端查看页顶上那行一样（RT3 第三轮）
const scopeNote = computed(() => (parsed.value ? dataScopeNote(parsed.value.globalSettings) : ''))
const widgets = computed(() => parsed.value?.widgets || [])
const filterWidgets = computed(() => widgets.value
	.filter((widget) => widget.widgetType === 'filter')
	.sort((left, right) => left.position.y - right.position.y || left.position.x - right.position.x))
const blocks = computed(() => buildMobileBlocks(widgets.value))
const pageTitle = computed(() => parsed.value?.pageName || props.nodeName || '仪表盘')
const pageDesc = computed(() => parsed.value?.pageDesc || '')
const runtimeUsesDraft = ref(props.schemaView === 'draft')
const queryMode = computed(() => (runtimeUsesDraft.value ? 'draft' : 'published'))

const pageShellStyle = computed(() => ({
	height: `${scrollHeight.value}px`,
	minHeight: `${scrollHeight.value}px`,
	maxHeight: `${scrollHeight.value}px`,
	background: theme.value.canvasBackground
}))
const scrollStyle = computed(() => ({ height: `${scrollHeight.value}px` }))
const detailScrollStyle = computed(() => ({
	height: `${scrollHeight.value}px`
}))
const detailCardStyle = computed(() => ({
	background: theme.value.cardBackground,
	color: theme.value.fontColor,
	borderRadius: `${theme.value.radius}px`
}))
const heroStyle = computed(() => ({
	background: theme.value.cardBackground,
	color: theme.value.fontColor,
	borderRadius: `${theme.value.radius}px`
}))
const filterPickerStyle = computed(() => {
	const windowHeight = uni.getSystemInfoSync().windowHeight || 667
	return { maxHeight: `${Math.floor(windowHeight * 0.56)}px` }
})
const filterPickerListStyle = computed(() => {
	const windowHeight = uni.getSystemInfoSync().windowHeight || 667
	return { maxHeight: `${Math.floor(windowHeight * 0.42)}px` }
})
const isAllPickerChecked = computed(() => {
	if (!optionPickerWidget.value || pickerValueMode.value !== 'multi') return false
	if (optionPickerDraft.noneSelected) return false
	const widgetId = optionPickerWidget.value.widgetId
	const options = (filterOptions[widgetId] || []).filter((item) => item.value !== '')
	if (!options.length) return false
	const values = pickerValues()
	return !values.length || values.length >= options.length
})
const detailResult = computed(() => {
	if (!detailWidget.value) return emptyResult()
	return widgetState[detailWidget.value.widgetId]?.result || emptyResult()
})
const detailLoading = computed(() => !!(detailWidget.value && widgetState[detailWidget.value.widgetId]?.loading))
const detailChart = computed(() => toChartModel(detailResult.value, detailWidget.value))
const detailChartColors = computed(() => {
	const widget = detailWidget.value
	if (!widget) return resolveChartPalette('platform')
	const custom = widget.style?.colors || widget.style?.palette
	if (Array.isArray(custom) && custom.length) return custom
	return resolveChartPalette(widget.style?.colorScheme)
})
const detailChartOptions = computed(() => resolveChartRenderOptions(detailWidget.value || {}, theme.value))
const detailPieTotal = computed(() => {
	const raw = detailResult.value?.series?.[0]?.data || []
	return raw.reduce((sum, value) => sum + (Number(value) || 0), 0)
})
const detailPieCenter = computed(() => resolvePieCenterDisplay(detailWidget.value || {}, detailPieTotal.value))
const detailCardChartStyle = computed(() => resolveChartCardStyle(detailWidget.value?.style || {}, theme.value))
const detailRanks = computed(() => resolveRankItems(detailResult.value, detailWidget.value))

function formatDetailCell(seriesItem, index) {
	if (!detailWidget.value) return '-'
	const metrics = detailWidget.value.dataBinding?.metrics || []
	const metric = metrics.find((item) => item.fieldId && item.fieldId === seriesItem.fieldId) || metrics[0] || {}
	return formatChartValue(seriesItem.data?.[index], detailWidget.value, {
		metric,
		calculation: seriesItem.calculation || metric.calculation
	})
}
const detailTableStyle = computed(() => ({
	minWidth: `${Math.max(320, (1 + detailChart.value.series.length) * 96)}px`
}))

function updatePageLayout() {
	scrollHeight.value = uni.getSystemInfoSync().windowHeight || 667
}

function blockKey(block, index) {
	if (block.type === 'metric-row') return `row-${block.widgets.map((widget) => widget.widgetId).join('-')}`
	if (block.type === 'filter') return `filter-${block.widget?.widgetId}`
	return block.widget?.widgetId || `block-${index}`
}

function formatLoadError(error, fallback) {
	const message = String(error?.message || '').trim()
	if (/timeout/i.test(message)) return '网络请求超时，请检查网络或稍后重试'
	return message || fallback
}

function resetWidgetState(list) {
	Object.keys(widgetState).forEach((key) => {
		delete widgetState[key]
	})
	list.forEach((widget) => {
		widgetState[widget.widgetId] = {
			loading: widgetNeedsQuery(widget),
			error: '',
			refused: false,
			notice: '',
			result: null
		}
	})
}

function resolveFilterState(widget) {
	return readFilterRuntime(widget, appliedFilterState)
}

function syncFilterWidgets(list) {
	const ids = new Set(list.map((widget) => widget.widgetId))
	Object.keys(appliedFilterState).forEach((key) => {
		if (!ids.has(key)) delete appliedFilterState[key]
	})
	list.forEach((widget) => {
		appliedFilterState[widget.widgetId] = readFilterRuntime(widget, appliedFilterState)
	})
}

function clearFilterRuntime() {
	Object.keys(appliedFilterState).forEach((key) => {
		delete appliedFilterState[key]
	})
}

function maybePruneFilterValues(widgetId) {
	if (!filterOptionsLoadOk[widgetId]) return
	const widget = filterWidgets.value.find((item) => item.widgetId === widgetId)
	if (!widget || widget.filterMeta?.kind !== 'dropdown') return
	const runtime = readFilterRuntime(widget, appliedFilterState)
	const mode = filterValueMode(runtime.operator)
	if (mode !== 'multi' && mode !== 'single') return
	const pruned = pruneFilterValues(
		{ operator: runtime.operator, values: runtime.values },
		filterOptions[widgetId] || []
	)
	const nextValues = pruned.values || []
	if (JSON.stringify(nextValues) !== JSON.stringify(runtime.values || [])) {
		updateFilterRuntime(filterWidgets.value, appliedFilterState, {
			widgetId,
			operator: runtime.operator,
			values: nextValues
		})
	}
}

async function loadSchema(accessPayload) {
	const useDraft = props.schemaView === 'draft' || parseIsSuperAdmin(accessPayload)
	runtimeUsesDraft.value = useDraft
	if (useDraft) {
		const payload = await fetchDashboardDraftSchema(props.systemAppId, props.columnId)
		return parseDashboardSchema(payload, props.nodeName)
	}
	const published = await fetchDashboardPublishedSchema(props.systemAppId, props.columnId)
	return published ? parseDashboardSchema(published, props.nodeName) : null
}

function queryBody(widget, runtimeFilters) {
	const filters = runtimeFilters || []
	if (widget.widgetType === 'table') {
		return {
			widget_id: widget.widgetId,
			page: 1,
			per_page: coerceTableRowLimit(widget.style?.tableRowLimit),
			filters,
			...resolveTableSort(widget),
			...(queryMode.value === 'draft' ? { widget: widget.raw } : {})
		}
	}
	const sort = resolveAggregateSort(widget)
	return {
		widget_id: widget.widgetId,
		filters,
		sort: sort || undefined,
		limit: resolveAggregateLimit(widget),
		...(queryMode.value === 'draft' ? { widget: widget.raw } : {})
	}
}

async function queryWidget(widget, { silent = false } = {}) {
	if (!widgetNeedsQuery(widget) || disposed) return
	const token = (widgetTokens[widget.widgetId] || 0) + 1
	widgetTokens[widget.widgetId] = token
	const state = widgetState[widget.widgetId]
	if (!state) return
	if (!silent) {
		state.loading = true
		state.error = ''
	}
	try {
		const runtimeFilters = collectPageFilters(widgets.value, widget, appliedFilterState)
		const body = queryBody(widget, runtimeFilters)
		const payload = widget.widgetType === 'table'
			? await fetchDashboardRuntimeTable(props.systemAppId, props.columnId, body, queryMode.value)
			: await fetchDashboardRuntimeAggregate(props.systemAppId, props.columnId, body, queryMode.value)
		if (disposed || widgetTokens[widget.widgetId] !== token) return
		const interpreted = interpretWidgetData(payload, widget)
		interpreted._queryMeta = {
			filters: runtimeFilters,
			widgetId: widget.widgetId,
			requestBody: body,
			sourceId: resolveDatasetId(widget),
			staticFilterCount: (widget.dataBinding?.filters || []).length
		}
		state.result = interpreted
		state.error = ''
		state.refused = false
		state.notice = aggregateNotice(payload)
	} catch (error) {
		if (disposed || widgetTokens[widget.widgetId] !== token) return
		if (isDashboardRefusal(error)) {
			// 按统计范围规则不给的：照服务端说的原因显示，重试也一样，不出「点击重试」
			state.result = null
			state.refused = true
			state.notice = ''
			state.error = refusalText(error?.message)
			return
		}
		state.refused = false
		if (!silent || !state.result) state.error = formatLoadError(error, '数据加载失败')
	} finally {
		if (!disposed && widgetTokens[widget.widgetId] === token) state.loading = false
	}
}

async function mapPool(items, limit, worker) {
	let cursor = 0
	async function run() {
		while (cursor < items.length) {
			const current = cursor
			cursor += 1
			await worker(items[current])
		}
	}
	const size = Math.min(limit, items.length)
	await Promise.all(Array.from({ length: size }, () => run()))
}

async function refreshData({ silent = false, widgetIds = null } = {}) {
	const targets = (widgetIds
		? widgets.value.filter((widget) => widgetIds.includes(widget.widgetId))
		: widgets.value.filter(widgetNeedsQuery))
	if (!targets.length) return
	await mapPool(targets, 4, (widget) => queryWidget(widget, { silent }))
	if (!disposed) updatedText.value = formatDateTime(new Date())
}

function clearRefreshTimer() {
	if (refreshTimer) {
		clearInterval(refreshTimer)
		refreshTimer = null
	}
}

async function refreshRuntimeDatasets() {
	try {
		const payload = await fetchDashboardRuntimeDataset(props.systemAppId, props.columnId, queryMode.value)
		ingestRuntimeQueryPayload(payload)
	} catch {
		// 缓存刷新失败不影响组件取数
	}
}

function setupAutoRefresh() {
	clearRefreshTimer()
	if (!parsed.value?.widgets?.length) return
	const pollMs = resolveDashboardPollIntervalMs(parsed.value?.globalSettings || {})
	refreshTimer = setInterval(async () => {
		await refreshRuntimeDatasets()
		await refreshData({
			silent: true,
			widgetIds: widgets.value.filter(widgetNeedsQuery).map((widget) => widget.widgetId)
		})
	}, pollMs)
}

async function reloadPage() {
	clearRefreshTimer()
	loading.value = true
	loadError.value = ''
	emptyMessage.value = ''
	detailWidget.value = null
	optionPickerWidget.value = null
	if (!props.systemAppId || !props.columnId) {
		emptyMessage.value = resolveEmptyMessage({ hasScope: false, schema: null })
		loading.value = false
		return
	}
	try {
		let accessPayload
		try {
			accessPayload = await fetchColumnEffectiveAccess(props.systemAppId, props.columnId)
		} catch (error) {
			loadError.value = error?.statusCode === 403 ? '暂无权限访问该仪表盘' : formatLoadError(error, '加载权限信息失败')
			return
		}
		if (!parseDashboardViewAccess(accessPayload)) {
			loadError.value = '暂无权限访问该仪表盘'
			return
		}
		const schema = await loadSchema(accessPayload)
		const empty = resolveEmptyMessage({ hasScope: true, schema })
		parsed.value = schema
		if (empty) {
			emptyMessage.value = empty
			return
		}
		const title = schema.pageName || props.nodeName
		if (title) uni.setNavigationBarTitle({ title })
		resetWidgetState(schema.widgets)
		clearFilterRuntime()
		clearRuntimeQueryDatasets()
		syncFilterWidgets(filterWidgets.value)
		loading.value = false
		try {
			const datasetPayload = await fetchDashboardRuntimeDataset(props.systemAppId, props.columnId, queryMode.value)
			ingestRuntimeQueryPayload(datasetPayload)
		} catch {
			// 数据集预热失败时，仍按组件单独取数
		}
		await loadFilterOptions()
		await refreshData()
		setupAutoRefresh()
	} catch (error) {
		loadError.value = formatLoadError(error, '加载仪表盘失败')
	} finally {
		if (!loadError.value && !emptyMessage.value) loading.value = false
		else loading.value = false
		updatePageLayout()
	}
}

function syncNavigationTitle(title) {
	const text = String(title || '').trim()
	if (text) uni.setNavigationBarTitle({ title: text })
}

function openDetail(widget) {
	if (!canOpenDetail(widget)) return
	detailWidget.value = widget
	syncNavigationTitle(widget.title || pageTitle.value)
	updatePageLayout()
}

function closeDetail() {
	detailWidget.value = null
	syncNavigationTitle(pageTitle.value)
	updatePageLayout()
}

function isOverlayOpen() {
	return !!optionPickerWidget.value || !!detailWidget.value
}

function closeTopOverlay() {
	if (optionPickerWidget.value) {
		closeOptionPicker()
		return true
	}
	if (detailWidget.value) {
		closeDetail()
		return true
	}
	return false
}

function filterSummary(widget) {
	const state = readFilterRuntime(widget, appliedFilterState)
	const values = (state.values || []).map((item) => String(item)).filter(Boolean)
	if (!values.length) return ''
	const mode = filterValueMode(state.operator)
	if (mode === 'multi') {
		if (values.length <= 2) return values.join('、')
		return `已选 ${values.length} 项`
	}
	const option = (filterOptions[widget.widgetId] || []).find((item) => String(item.value) === values[0])
	return option?.label || values[0]
}

function shouldDebounceFilterApply(widget, nextState) {
	const kind = widget?.filterMeta?.kind
	if (kind !== 'range' && kind !== 'time') return false
	const mode = filterValueMode(nextState.operator)
	return mode === 'range' || mode === 'single'
}

async function flushFilterApply(widgetId, { refresh = true } = {}) {
	const descendants = listLinkedDescendantIds(filterWidgets.value, widgetId)
	const reloadIds = [widgetId, ...descendants].filter((id) => {
		const widget = filterWidgets.value.find((item) => item.widgetId === id)
		return widget?.filterMeta?.kind === 'dropdown'
	})
	if (reloadIds.length) await loadFilterOptions(reloadIds)
	if (!refresh) return
	const ids = collectRefreshWidgetIds(widgets.value, filterWidgets.value, widgetId)
	if (!ids.length) return
	await refreshData({ widgetIds: ids })
}

async function applyFilterState(widgetId, nextState, { refresh = true, immediate = false } = {}) {
	const runtimeImmediate = nextState?.immediate === true
	const operator = nextState.operator
	const values = nextState.values || []
	updateFilterRuntime(filterWidgets.value, appliedFilterState, {
		widgetId,
		operator,
		values
	})
	const widget = filterWidgets.value.find((item) => item.widgetId === widgetId)
	const debounce = !immediate && !runtimeImmediate && shouldDebounceFilterApply(widget, { operator, values })
	if (debounce) {
		pendingFilterApplyId = widgetId
		if (filterApplyTimer) clearTimeout(filterApplyTimer)
		filterApplyTimer = setTimeout(() => {
			filterApplyTimer = null
			if (disposed || pendingFilterApplyId !== widgetId) return
			void flushFilterApply(widgetId, { refresh })
		}, 450)
		return
	}
	if (filterApplyTimer) {
		clearTimeout(filterApplyTimer)
		filterApplyTimer = null
	}
	pendingFilterApplyId = ''
	await flushFilterApply(widgetId, { refresh })
}

function openOptionPicker(widget) {
	optionPickerWidget.value = widget
	const state = readFilterRuntime(widget, appliedFilterState)
	optionPickerDraft.operator = state.operator
	optionPickerDraft.values = [...(state.values || [])]
	optionPickerDraft.noneSelected = false
	optionSearch[widget.widgetId] = ''
	loadFilterOptions([widget.widgetId])
}

function closeOptionPicker() {
	optionPickerWidget.value = null
}

const pickerValueMode = computed(() => {
	if (!optionPickerWidget.value) return 'none'
	return filterValueMode(optionPickerDraft.operator)
})

const filteredPickerOptions = computed(() => {
	if (!optionPickerWidget.value) return []
	const widgetId = optionPickerWidget.value.widgetId
	const search = String(optionSearch[widgetId] || '').trim().toLowerCase()
	const options = (filterOptions[widgetId] || []).filter((item) => item.value !== '')
	if (!search) return options
	const tokens = search.split(/\s+/).filter(Boolean)
	return options.filter((option) => {
		const text = `${option.label} ${option.value}`.toLowerCase()
		return tokens.every((token) => text.includes(token))
	})
})

function pickerAllOptions() {
	if (!optionPickerWidget.value) return []
	return (filterOptions[optionPickerWidget.value.widgetId] || []).filter((item) => item.value !== '')
}

function pickerValues() {
	return (optionPickerDraft.values || []).map((item) => String(item)).filter(Boolean)
}

function isPickerOptionChecked(value) {
	const text = String(value)
	if (pickerValueMode.value === 'single') return pickerValues().includes(text)
	if (optionPickerDraft.noneSelected) return false
	const values = pickerValues()
	if (!values.length) return true
	return values.includes(text)
}

function togglePickerOption(value) {
	const allOptions = pickerAllOptions()
	const text = String(value)
	let values = pickerValues()
	const wasNoneSelected = optionPickerDraft.noneSelected
	optionPickerDraft.noneSelected = false
	if (pickerValueMode.value === 'single') {
		optionPickerDraft.values = values.includes(text) ? [] : [text]
		return
	}
	// 反选（全不选）后点单项：应只选中该项，不能走「空=全选再反选」逻辑
	if (wasNoneSelected) {
		optionPickerDraft.values = [text]
		return
	}
	if (!values.length) {
		values = allOptions.map((item) => String(item.value)).filter((item) => item !== text)
	} else if (values.includes(text)) {
		values = values.filter((item) => item !== text)
		if (!values.length) {
			optionPickerDraft.noneSelected = true
			optionPickerDraft.values = []
			return
		}
	} else {
		values = values.concat(text)
		if (allOptions.length && values.length >= allOptions.length) {
			optionPickerDraft.noneSelected = false
			values = []
		}
	}
	optionPickerDraft.noneSelected = false
	optionPickerDraft.values = values
}

function selectAllOptionPicker() {
	optionPickerDraft.noneSelected = false
	optionPickerDraft.values = []
}

function togglePickerSelectAll() {
	if (isAllPickerChecked.value) {
		invertPickerSelection()
	} else {
		selectAllOptionPicker()
	}
}

function invertPickerSelection() {
	const allOptions = pickerAllOptions()
	const allValues = allOptions.map((item) => String(item.value))
	if (!allValues.length) return
	if (optionPickerDraft.noneSelected) {
		optionPickerDraft.noneSelected = false
		optionPickerDraft.values = []
		return
	}
	const values = pickerValues()
	if (!values.length) {
		optionPickerDraft.noneSelected = true
		optionPickerDraft.values = []
		return
	}
	const inverted = allValues.filter((item) => !values.includes(item))
	optionPickerDraft.noneSelected = false
	if (!inverted.length) {
		optionPickerDraft.noneSelected = true
		optionPickerDraft.values = []
	} else if (inverted.length >= allValues.length) {
		optionPickerDraft.values = []
	} else {
		optionPickerDraft.values = inverted
	}
}

function confirmOptionPicker() {
	if (!optionPickerWidget.value) return
	const widgetId = optionPickerWidget.value.widgetId
	const nextState = {
		operator: optionPickerDraft.operator,
		values: [...optionPickerDraft.values]
	}
	closeOptionPicker()
	void applyFilterState(widgetId, nextState)
}

async function loadFilterOptions(widgetIds) {
	const targets = filterWidgets.value.filter((widget) => {
		if (widget.filterMeta?.kind !== 'dropdown' || !widget.filterMeta.fieldId) return false
		if (widgetIds && !widgetIds.includes(widget.widgetId)) return false
		if (!readFilterTargets(widget).length) {
			filterOptions[widget.widgetId] = []
			return false
		}
		return true
	})
	await Promise.all(targets.map(async (widget) => {
		const seq = (filterOptionsSeq[widget.widgetId] || 0) + 1
		filterOptionsSeq[widget.widgetId] = seq
		filterOptionLoading[widget.widgetId] = true
		filterOptionsLoadOk[widget.widgetId] = false
		try {
			const sourceField = readFilterSourceField(widget)
			const datasets = distinctDatasetsForFilter(widget, widgets.value)
			const lists = await Promise.all(datasets.map(async (datasetId) => {
				const mapped = findMappedFilterField(sourceField, datasetId, widgets.value)
				const fieldId = mapped?.fieldId || sourceField?.fieldId
				if (!fieldId) return []
				const cascade = collectCascadeFilters(
					widget,
					filterWidgets.value,
					appliedFilterState,
					datasetId,
					widgets.value
				)
				try {
					const payload = await fetchDashboardRuntimeFieldDistinct(props.systemAppId, props.columnId, {
						dataset_id: datasetId,
						field_id: fieldId,
						filters: cascade,
						limit_per_field: 200
					}, queryMode.value)
					return parseFieldDistinctValues(payload, fieldId)
				} catch {
					return []
				}
			}))
			if (filterOptionsSeq[widget.widgetId] !== seq) return
			const merged = []
			const seen = new Set()
			lists.flat().forEach((item) => {
				if (!item.value || seen.has(item.value) || merged.length >= 60) return
				seen.add(item.value)
				merged.push(item)
			})
			filterOptions[widget.widgetId] = merged
			filterOptionsLoadOk[widget.widgetId] = true
			maybePruneFilterValues(widget.widgetId)
		} catch {
			if (filterOptionsSeq[widget.widgetId] !== seq) return
			filterOptionsLoadOk[widget.widgetId] = false
		} finally {
			if (filterOptionsSeq[widget.widgetId] === seq) {
				filterOptionLoading[widget.widgetId] = false
			}
		}
	}))
}

watch(
	() => [props.systemAppId, props.columnId, props.nodeName, props.schemaView],
	() => {
		reloadPage()
	},
	{ immediate: true }
)

onReady(() => {
	updatePageLayout()
})

onUnmounted(() => {
	disposed = true
	clearRefreshTimer()
	if (filterApplyTimer) {
		clearTimeout(filterApplyTimer)
		filterApplyTimer = null
	}
})

defineExpose({
	updatePageLayout,
	isOverlayOpen,
	closeTopOverlay,
	closeDetail,
	isDetailOpen: () => !!detailWidget.value
})
</script>

<style>
page {
	height: 100%;
	overflow: hidden;
	background: #eef3fb;
	box-sizing: border-box;
}

/* #ifdef H5 */
html,
body,
uni-page-body {
	height: 100%;
	overflow: hidden;
	background: #eef3fb;
}
/* #endif */
</style>

<style scoped>
.dashboard-page {
	width: 100%;
	overflow: hidden;
	display: flex;
	flex-direction: column;
	box-sizing: border-box;
}

.dashboard-scroll {
	width: 100%;
}

.dashboard-inner {
	padding: 24rpx 24rpx 48rpx;
	box-sizing: border-box;
}

.hero {
	padding: 28rpx;
	margin-bottom: 20rpx;
	box-shadow: 0 8rpx 24rpx rgba(31, 56, 88, 0.06);
	box-sizing: border-box;
}

.hero__title {
	display: block;
	font-size: 34rpx;
	font-weight: 700;
	line-height: 1.4;
}

.hero__desc,
.hero__time {
	display: block;
	margin-top: 8rpx;
	font-size: 24rpx;
	color: #64748b;
}

.hero__scope {
	display: block;
	margin-top: 12rpx;
	padding: 12rpx 16rpx;
	border-radius: 12rpx;
	background: rgba(37, 99, 235, 0.08);
	font-size: 24rpx;
	line-height: 1.6;
	color: #475569;
}

.metric-row {
	display: flex;
	flex-wrap: wrap;
	gap: 16rpx;
	margin-bottom: 20rpx;
}

.metric-row__item {
	flex: 1;
	min-width: 42%;
}

.state-wrap {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 48rpx;
}

.state-text {
	font-size: 28rpx;
	color: #64748b;
	text-align: center;
	line-height: 1.6;
}

.state-btn {
	margin-top: 24rpx;
	padding: 12rpx 32rpx;
	border-radius: 999rpx;
	background: #2563eb;
}

.state-btn__text {
	color: #fff;
	font-size: 26rpx;
}

.detail-screen {
	display: flex;
	flex-direction: column;
	height: 100%;
	background: #eef3fb;
}

.detail-scroll {
	width: 100%;
}

.detail-content {
	padding: 24rpx;
	box-sizing: border-box;
}

.detail-card {
	padding: 28rpx;
	box-sizing: border-box;
	box-shadow: 0 8rpx 28rpx rgba(15, 23, 42, 0.06);
}

.detail-card--chart {
	margin-bottom: 8rpx;
}

.detail-card--table {
	padding: 0;
	overflow: hidden;
}

.detail-state {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 16rpx;
	padding: 80rpx 0;
}

.detail-state__spinner {
	width: 48rpx;
	height: 48rpx;
	border: 4rpx solid #e2e8f0;
	border-top-color: #2563eb;
	border-radius: 50%;
	animation: detail-spin 0.8s linear infinite;
}

.detail-state__text {
	font-size: 26rpx;
	color: #94a3b8;
}

@keyframes detail-spin {
	to { transform: rotate(360deg); }
}

.detail-section {
	margin-top: 16rpx;
}

.detail-section__title {
	display: block;
	margin-bottom: 16rpx;
	padding-left: 8rpx;
	font-size: 28rpx;
	font-weight: 600;
	color: #334155;
}

.detail-table-scroll {
	width: 100%;
}

.detail-table {
	min-width: 100%;
}

.detail-table__row {
	display: flex;
	min-width: 100%;
	border-bottom: 1rpx solid #eef2f7;
}

.detail-table__row--head {
	background: #f8fafc;
}

.detail-table__row--head .detail-table__cell {
	color: #64748b;
	font-weight: 600;
	font-size: 24rpx;
}

.detail-table__row--zebra {
	background: #fafbfd;
}

.detail-table__cell {
	flex: 1;
	min-width: 140rpx;
	padding: 22rpx 20rpx;
	font-size: 26rpx;
	color: #334155;
	box-sizing: border-box;
}

.detail-table__cell--name {
	flex: 1.3;
}

.detail-table__cell--num {
	text-align: right;
	font-variant-numeric: tabular-nums;
}

.detail-table__hint {
	display: block;
	padding: 16rpx 24rpx 20rpx;
	font-size: 22rpx;
	color: #94a3b8;
	text-align: center;
}

.detail-rank {
	display: flex;
	align-items: center;
	gap: 16rpx;
	padding: 16rpx 0;
	border-bottom: 1rpx solid #eef2f7;
}

.detail-rank__index {
	width: 40rpx;
	color: #64748b;
	font-size: 24rpx;
}

.detail-rank__name {
	flex: 1;
	font-size: 28rpx;
}

.detail-rank__value {
	font-size: 28rpx;
	font-weight: 700;
	color: #2563eb;
}

.filter-hint {
	font-size: 24rpx;
	color: #94a3b8;
}

.filter-hint--warn {
	display: block;
	padding: 0 0 12rpx;
	color: #d97706;
}

.filter-hint--inline {
	margin: -8rpx 0 12rpx;
	padding: 0;
}

.filter-picker {
	display: flex;
	flex-direction: column;
	width: 100%;
	min-height: 320rpx;
	box-sizing: border-box;
}

.filter-picker__search {
	display: flex;
	align-items: center;
	flex-shrink: 0;
	margin: 0 32rpx 16rpx;
	padding: 0 24rpx;
	height: 72rpx;
	border-radius: 16rpx;
	background: #f3f4f6;
	box-sizing: border-box;
}

.filter-picker__search-icon {
	flex-shrink: 0;
	margin-right: 12rpx;
	font-size: 28rpx;
	color: #94a3b8;
}

.filter-picker__search-input {
	flex: 1;
	min-width: 0;
	height: 72rpx;
	font-size: 28rpx;
	color: #1f2937;
}

.filter-picker__placeholder {
	color: #b8bec9;
	font-size: 28rpx;
}

.filter-picker__list {
	flex: 1;
	min-height: 0;
	width: 100%;
	box-sizing: border-box;
}

.filter-picker__row {
	display: flex;
	align-items: center;
	min-height: 88rpx;
	padding: 0 32rpx;
	border-bottom: 1rpx solid #f3f4f6;
	box-sizing: border-box;
}

.filter-picker__row--select-all {
	border-bottom: 1rpx solid #ebedf0;
}

.filter-picker__row--active .filter-picker__label {
	color: #2563eb;
	font-weight: 500;
}

.filter-picker__label {
	flex: 1;
	min-width: 0;
	font-size: 30rpx;
	line-height: 1.4;
	color: #323233;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.filter-picker__check {
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
	width: 40rpx;
	height: 40rpx;
	margin-right: 20rpx;
	border: 2rpx solid #c8c9cc;
	border-radius: 8rpx;
	box-sizing: border-box;
}

.filter-picker__check--on {
	border-color: #2563eb;
	background: #2563eb;
}

.filter-picker__check--on text {
	color: #fff;
	font-size: 24rpx;
	line-height: 1;
}

.filter-picker__radio {
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
	width: 40rpx;
	height: 40rpx;
	margin-right: 20rpx;
	border: 2rpx solid #c8c9cc;
	border-radius: 50%;
	box-sizing: border-box;
}

.filter-picker__radio--on {
	border-color: #2563eb;
}

.filter-picker__radio-dot {
	width: 22rpx;
	height: 22rpx;
	border-radius: 50%;
	background: #2563eb;
}

.filter-picker__state {
	display: flex;
	align-items: center;
	justify-content: center;
	min-height: 240rpx;
	padding: 32rpx;
	box-sizing: border-box;
}

.filter-picker__state-text {
	font-size: 28rpx;
	color: #969799;
}

.filter-range {
	display: flex;
	align-items: center;
	gap: 12rpx;
}

.filter-box {
	flex: 1;
	height: 72rpx;
	line-height: 72rpx;
	padding: 0 20rpx;
	border-radius: 12rpx;
	background: #f3f5f8;
	color: #334155;
	font-size: 26rpx;
	box-sizing: border-box;
}

.filter-input {
	width: auto;
}

.filter-input--full {
	width: 100%;
}

.filter-range__sep {
	color: #94a3b8;
	flex-shrink: 0;
}
</style>
