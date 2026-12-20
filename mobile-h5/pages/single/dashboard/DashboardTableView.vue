<template>
	<view class="table-view" :class="tableClass" :style="tableStyle">
		<text v-if="showLastUpdate" class="table-view__meta">数据最后更新 {{ lastUpdate }}</text>
		<!-- 表头：页面纵向滚动时吸顶；横向与表体 scrollLeft 同步 -->
		<view v-if="options.showHeader" class="table-head-sticky">
			<!-- 冻结列分栏：不参与横滚，避免 transform 补偿颤抖 -->
			<view v-if="freezeActive" class="table-head-split">
				<view class="table-freeze-side" :style="freezeSideStyle">
					<table
						class="table-head-table"
						:class="{ 'table-head-table--subform': hasSubformHeader }"
						:style="freezeSideTableStyle"
					>
						<colgroup>
							<col v-if="options.showIndex" :style="indexColStyle" />
							<col v-if="firstLeafColumn" :style="leafColStyle(firstLeafColumn)" />
						</colgroup>
						<thead>
							<tr v-if="!hasSubformHeader">
								<th
									v-if="options.showIndex"
									class="table-th table-th--index"
									:style="headThStyle"
								>序号</th>
								<th
									v-if="firstLeafColumn"
									class="table-th"
									:style="headThStyle"
								>{{ firstLeafColumn.name || firstLeafColumn.fieldId }}</th>
							</tr>
							<tr v-else>
								<th
									v-if="options.showIndex"
									class="table-th table-th--index table-th--rowspan-2"
									:style="headThRowspanStyle"
								>序号</th>
								<th
									v-if="firstTopColumn"
									class="table-th table-th--rowspan-2"
									:style="headThRowspanStyle"
								>{{ firstTopColumn.name || firstTopColumn.fieldId }}</th>
							</tr>
						</thead>
					</table>
				</view>
				<scroll-view
					scroll-x
					class="table-scroll table-scroll--head"
					:show-scrollbar="false"
					:scroll-left="headScrollLeft"
					:scroll-with-animation="false"
				>
					<view class="table-wrap" :style="scrollWrapStyle">
						<table
							class="table-head-table"
							:class="{ 'table-head-table--subform': splitScrollHeadDoubleRow }"
							:style="scrollHeadTableStyle"
						>
							<colgroup>
								<col
									v-for="(leaf, index) in scrollLeafColumns"
									:key="`scroll-colgroup-${leaf.fieldId}-${index}`"
									:style="leafColStyle(leaf)"
								/>
							</colgroup>
							<thead>
								<tr v-if="!splitScrollHeadDoubleRow">
									<th
										v-for="(leaf, index) in scrollLeafColumns"
										:key="`scroll-th-${leaf.fieldId}-${index}`"
										class="table-th"
										:style="headThStyle"
									>{{ leaf.name || leaf.fieldId }}</th>
								</tr>
								<tr v-else-if="!scrollHasSubformHeader">
									<th
										v-for="(leaf, index) in scrollLeafColumns"
										:key="`scroll-th-tall-${leaf.fieldId}-${index}`"
										class="table-th table-th--rowspan-2"
										:style="headThRowspanStyle"
									>{{ leaf.name || leaf.fieldId }}</th>
								</tr>
								<template v-else>
									<tr>
										<template v-for="column in scrollHeadColumns" :key="`scroll-group-${column.fieldId}`">
											<th
												v-if="column.fieldType === 'subform' && column.children?.length"
												:colspan="Math.max(1, column.children.length)"
												class="table-th table-th--group"
												:style="headThStyle"
											>{{ column.name }}</th>
											<th
												v-else
												rowspan="2"
												class="table-th table-th--rowspan-2"
												:style="headThRowspanStyle"
											>{{ column.name }}</th>
										</template>
									</tr>
									<tr>
										<template v-for="column in scrollHeadColumns" :key="`scroll-child-${column.fieldId}`">
											<template v-if="column.fieldType === 'subform' && column.children?.length">
												<th
													v-for="(child, childIndex) in column.children"
													:key="`${column.fieldId}.${child.fieldId}-${childIndex}`"
													class="table-th table-th--child"
													:style="headThStyle"
												>{{ child.name || child.fieldId }}</th>
											</template>
										</template>
									</tr>
								</template>
							</thead>
						</table>
					</view>
				</scroll-view>
			</view>
			<scroll-view
				v-else
				scroll-x
				class="table-scroll table-scroll--head"
				:show-scrollbar="false"
				:scroll-left="headScrollLeft"
				:scroll-with-animation="false"
			>
				<view class="table-wrap" :style="wrapStyle">
					<table
						class="table-head-table"
						:class="{ 'table-head-table--subform': hasSubformHeader }"
						:style="headTableStyle"
					>
						<colgroup>
							<col v-if="options.showIndex" :style="indexColStyle" />
							<col
								v-for="(leaf, index) in model.leafColumns"
								:key="`colgroup-${leaf.fieldId}-${index}`"
								:style="leafColStyle(leaf)"
							/>
						</colgroup>
						<thead>
							<tr v-if="!hasSubformHeader">
								<th v-if="options.showIndex" class="table-th table-th--index">序号</th>
								<th
									v-for="(leaf, index) in model.leafColumns"
									:key="`th-${leaf.fieldId}-${index}`"
									class="table-th"
									:style="headThAlignStyle"
								>{{ leaf.name || leaf.fieldId }}</th>
							</tr>
							<template v-else>
								<tr>
									<th v-if="options.showIndex" rowspan="2" class="table-th table-th--index">序号</th>
									<template v-for="column in model.columns" :key="`group-${column.fieldId}`">
										<th
											v-if="column.fieldType === 'subform' && column.children?.length"
											:colspan="Math.max(1, column.children.length)"
											class="table-th table-th--group"
											:style="headThAlignStyle"
										>{{ column.name }}</th>
										<th
											v-else
											rowspan="2"
											class="table-th"
											:style="headThAlignStyle"
										>{{ column.name }}</th>
									</template>
								</tr>
								<tr>
									<template v-for="column in model.columns" :key="`child-${column.fieldId}`">
										<template v-if="column.fieldType === 'subform' && column.children?.length">
											<th
												v-for="(child, childIndex) in column.children"
												:key="`${column.fieldId}.${child.fieldId}-${childIndex}`"
												class="table-th table-th--child"
												:style="headThAlignStyle"
											>{{ child.name || child.fieldId }}</th>
										</template>
									</template>
								</tr>
							</template>
						</thead>
					</table>
				</view>
			</scroll-view>
		</view>
		<view
			class="table-scroll-shell"
			:class="{ 'is-auto-scroll': autoScrollEnabled }"
		>
			<view
				v-show="scrollable"
				class="table-scroll-fade table-scroll-fade--left"
				:class="{ 'is-visible': canScrollLeft }"
				:style="fadeLeftStyle"
			/>
			<view
				v-show="scrollable"
				class="table-scroll-fade table-scroll-fade--right"
				:class="{ 'is-visible': canScrollRight }"
				:style="fadeRightStyle"
			/>
			<view
				v-show="scrollable"
				class="table-scroll-btn table-scroll-btn--left"
				:class="{ 'is-visible': canScrollLeft }"
				@click.stop="scrollTable('left')"
			>
				<text class="table-scroll-btn__icon">‹</text>
			</view>
			<view
				v-show="scrollable"
				class="table-scroll-btn table-scroll-btn--right"
				:class="{ 'is-visible': canScrollRight }"
				@click.stop="scrollTable('right')"
			>
				<text class="table-scroll-btn__icon">›</text>
			</view>
			<scroll-view
				v-if="freezeActive"
				:scroll-y="autoScrollEnabled"
				class="table-scroll table-scroll--body table-scroll--body-split"
				:class="{ 'is-auto-scroll-body': autoScrollEnabled }"
				:style="autoScrollShellStyle"
				:scroll-top="autoScrollScrollTopBind"
				:show-scrollbar="false"
				:scroll-with-animation="false"
				@scroll="onVerticalBodyScroll"
				@touchstart="onAutoScrollTouchStart"
				@touchend="onAutoScrollTouchEnd"
				@touchcancel="onAutoScrollTouchEnd"
			>
				<view class="table-body-split">
					<view class="table-freeze-side" :style="freezeSideStyle">
						<view
							v-for="(entry, visualIndex) in model.bodyRows"
							:key="`freeze-${bodyRowKey(entry, visualIndex)}`"
							class="table-row"
							:class="{ 'table-row--zebra': options.zebra && entry.visualIndex % 2 === 1 }"
							:style="rowStyle"
						>
							<view
								v-if="options.showIndex"
								class="table-cell table-cell--index"
								:style="indexCellStyle"
							>
								<text v-if="entry.isFirstLine">{{ entry.rowIndex + 1 }}</text>
							</view>
							<view
								v-if="firstLeafColumn"
								class="table-cell"
								:style="leafCellStyle(firstLeafColumn)"
							>
								<text :class="textClass">{{ cellText(entry, firstLeafColumn) }}</text>
							</view>
						</view>
						<view
							v-if="options.showSummary && model.bodyRows.length && model.summaryCells.length"
							class="table-row table-row--summary"
							:style="rowStyle"
						>
							<view v-if="options.showIndex" class="table-cell table-cell--index" :style="indexCellStyle" />
							<view
								v-if="model.summaryCells[0]"
								class="table-cell"
								:style="leafCellStyle(model.summaryCells[0].leaf)"
							>
								<text :class="textClass">{{ model.summaryCells[0].text }}</text>
							</view>
						</view>
					</view>
					<scroll-view
						scroll-x
						class="table-scroll table-scroll--body-inner"
						:scroll-left="bodyScrollLeftProp"
						:show-scrollbar="false"
						:scroll-with-animation="false"
						@scroll="onBodyScroll"
					>
						<view class="table-wrap" :style="scrollWrapStyle">
							<view
								v-for="(entry, visualIndex) in model.bodyRows"
								:key="bodyRowKey(entry, visualIndex)"
								class="table-row"
								:class="{ 'table-row--zebra': options.zebra && entry.visualIndex % 2 === 1 }"
								:style="rowStyle"
							>
								<view
									v-for="(leaf, colIndex) in scrollLeafColumns"
									:key="`cell-${leaf.fieldId}-${visualIndex}-${colIndex}`"
									class="table-cell"
									:style="leafCellStyle(leaf)"
								>
									<text :class="textClass">{{ cellText(entry, leaf) }}</text>
								</view>
							</view>
							<view
								v-if="options.showSummary && model.bodyRows.length && model.summaryCells.length"
								class="table-row table-row--summary"
								:style="rowStyle"
							>
								<view
									v-for="(cell, colIndex) in scrollSummaryCells"
									:key="`sum-${cell.leaf.fieldId}`"
									class="table-cell"
									:style="leafCellStyle(cell.leaf)"
								>
									<text :class="textClass">{{ cell.text }}</text>
								</view>
							</view>
						</view>
					</scroll-view>
				</view>
			</scroll-view>
			<scroll-view
				v-else
				scroll-x
				:scroll-y="autoScrollEnabled"
				class="table-scroll table-scroll--body"
				:class="{ 'is-auto-scroll-body': autoScrollEnabled }"
				:style="autoScrollShellStyle"
				:scroll-left="bodyScrollLeftProp"
				:scroll-top="autoScrollScrollTopBind"
				:show-scrollbar="false"
				:scroll-with-animation="false"
				@scroll="onBodyScroll"
				@touchstart="onAutoScrollTouchStart"
				@touchend="onAutoScrollTouchEnd"
				@touchcancel="onAutoScrollTouchEnd"
			>
				<view class="table-wrap" :style="wrapStyle">
					<view
						v-for="(entry, visualIndex) in model.bodyRows"
						:key="bodyRowKey(entry, visualIndex)"
						class="table-row"
						:class="{ 'table-row--zebra': options.zebra && entry.visualIndex % 2 === 1 }"
						:style="rowStyle"
					>
						<view
							v-if="options.showIndex"
							class="table-cell table-cell--index"
							:style="indexCellStyle"
						>
							<text v-if="entry.isFirstLine">{{ entry.rowIndex + 1 }}</text>
						</view>
						<view
							v-for="(leaf, colIndex) in model.leafColumns"
							:key="`cell-${leaf.fieldId}-${visualIndex}-${colIndex}`"
							class="table-cell"
							:style="leafCellStyle(leaf)"
						>
							<text :class="textClass">{{ cellText(entry, leaf) }}</text>
						</view>
					</view>
					<view v-if="options.showSummary && model.bodyRows.length && model.summaryCells.length" class="table-row table-row--summary">
						<view v-if="options.showIndex" class="table-cell table-cell--index" :style="indexCellStyle" />
						<view
							v-for="(cell, colIndex) in model.summaryCells"
							:key="`sum-${cell.leaf.fieldId}`"
							class="table-cell"
							:style="leafCellStyle(cell.leaf)"
						>
							<text :class="textClass">{{ cell.text }}</text>
						</view>
					</view>
				</view>
			</scroll-view>
		</view>
		<view v-if="scrollable" class="table-scroll-hint">
			<text class="table-scroll-hint__text">左右滑动查看更多 · 共 {{ scrollHintCount }} 项</text>
		</view>
	</view>
</template>

<script setup>
import { computed, getCurrentInstance, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import {
	TABLE_AUTO_SCROLL_BOTTOM_HOLD_MS,
	TABLE_AUTO_SCROLL_FRAME_MS,
	TABLE_AUTO_SCROLL_RESUME_MS,
	buildTableViewModel,
	formatTableLeafCell,
	isDataFactoryWidget,
	tableColumnWidthPx
} from './dashboard-display.js'

const props = defineProps({
	widget: { type: Object, required: true },
	result: { type: Object, default: () => ({}) },
	options: { type: Object, required: true }
})

const instance = getCurrentInstance()
const scrollable = ref(false)
const canScrollLeft = ref(false)
const canScrollRight = ref(false)
/** 表头跟随用；表体手势滚动时不回写 scroll-left，避免双向绑定抖动 */
const headScrollLeft = ref(0)
/** 仅按钮滚动时短暂绑定；null 表示表体由用户手势控制 */
const bodyScrollLeft = ref(null)
const maxScrollLeft = ref(0)
const viewportWidthPx = ref(0)
const windowHeightPx = ref(640)
const scrollStepPx = ref(240)
const verticalScrollTop = ref(0)
const verticalScrollPosition = ref(0)
let bodyScrollReleaseTimer = 0
let autoScrollTimer = 0
let autoScrollResumeTimer = 0
let autoScrollBottomHoldTimer = 0
let autoScrollLastTs = 0
let autoScrollPaused = false
let scrollStateRaf = 0

const model = computed(() => buildTableViewModel(props.widget, props.result))
const lastUpdate = computed(() => model.value.lastUpdate || '')
const showLastUpdate = computed(() => isDataFactoryWidget(props.widget) && !!lastUpdate.value)

/** 与 PC tableHasEmbeddedSubforms 一致：存在带子字段的子表列时才双行表头 */
const hasSubformHeader = computed(() => {
	const columns = model.value.columns || []
	const hasEmbedded = columns.some(
		(column) => column.fieldType === 'subform' && column.children?.length
	)
	if (!hasEmbedded) return false
	const topLevelFlatCount = columns.filter((column) => column.fieldType !== 'subform').length
	const leafCount = model.value.leafColumns?.length || 0
	return leafCount > topLevelFlatCount
})

/** 序号列宽（px）：表头 colgroup 与表体 flex 必须同一数值 */
const indexColumnWidth = computed(() => {
	if (!props.options.showIndex) return 0
	try {
		return Math.round(uni.upx2px(96))
	} catch {
		return 56
	}
})

const indexCellStyle = computed(() => {
	const widthPx = indexColumnWidth.value
	if (!widthPx) return {}
	return {
		flex: `0 0 ${widthPx}px`,
		minWidth: `${widthPx}px`,
		maxWidth: `${widthPx}px`,
		width: `${widthPx}px`
	}
})

const isFitColumnWidth = computed(() => props.options.columnWidth === 'fit')

const fixedContentWidthPx = computed(() => (
	indexColumnWidth.value + model.value.leafColumns.reduce(
		(sum, leaf) => sum + tableColumnWidthPx(leaf.fieldType, leaf),
		0
	)
))

/** 列总宽超出视口：fit/normal 均需横滚（移动端 fit 不能压成「姓...」） */
const horizontalOverflow = computed(() => (
	fixedContentWidthPx.value > viewportWidthPx.value + 8
))

/** 仅列能放进视口时 true fit 均分；否则退化为固定列宽 + 横滚 */
const useFitLayout = computed(() => (
	isFitColumnWidth.value && !horizontalOverflow.value
))

const contentWidthPx = computed(() => {
	if (useFitLayout.value) return viewportWidthPx.value || 320
	return fixedContentWidthPx.value
})

const textOverflowEffective = computed(() => (
	props.options.textOverflowEffective
		|| (props.options.autoScroll ? 'ellipsis' : props.options.textOverflow)
		|| 'ellipsis'
))

const autoScrollEnabled = computed(() => (
	props.options.autoScroll === true && model.value.bodyRows.length > 0
))

const verticalRowCount = computed(() => {
	let rows = model.value.bodyRows.length
	if (props.options.showSummary && model.value.summaryCells.length && rows > 0) rows += 1
	return rows
})

const verticalContentHeightPx = computed(() => (
	verticalRowCount.value * (props.options.rowHeight || 32)
))

const autoScrollMaxHeightPx = computed(() => {
	if (!autoScrollEnabled.value) return 0
	const rowH = props.options.rowHeight || 32
	const contentH = verticalContentHeightPx.value
	const cap = Math.round(Math.max(rowH * 4, (windowHeightPx.value || 640) * 0.38))
	return Math.min(contentH, cap)
})

const autoScrollEligible = computed(() => (
	autoScrollEnabled.value && verticalContentHeightPx.value > autoScrollMaxHeightPx.value + 1
))

const autoScrollScrollTopBind = computed(() => {
	if (!autoScrollEligible.value || autoScrollPaused) return undefined
	return verticalScrollTop.value
})

const autoScrollShellStyle = computed(() => {
	if (!autoScrollEnabled.value) return {}
	return { maxHeight: `${autoScrollMaxHeightPx.value}px` }
})

const scrollHintCount = computed(() => {
	const rows = model.value.rows?.length || 0
	return rows > 0 ? rows : model.value.leafColumns.length
})

const bodyScrollLeftProp = computed(() => {
	if (bodyScrollLeft.value === null || bodyScrollLeft.value === undefined) return undefined
	return bodyScrollLeft.value
})

const scrollableByWidth = computed(() => horizontalOverflow.value)

/** 与 PC：仅真正 fit 均分时不冻结；溢出横滚时与 normal 相同 */
const freezeActive = computed(() => {
	if (useFitLayout.value) return false
	if (props.options.freezeFirst === false || props.options.freezeFirst === 'false') return false
	return scrollable.value || scrollableByWidth.value
})

const firstLeafColumn = computed(() => model.value.leafColumns[0] || null)

const firstTopColumn = computed(() => {
	const columns = model.value.columns || []
	return columns.find((column) => column.fieldType !== 'subform') || null
})

const scrollLeafColumns = computed(() => (
	freezeActive.value ? model.value.leafColumns.slice(1) : model.value.leafColumns
))

const scrollHeadColumns = computed(() => {
	if (!freezeActive.value) return model.value.columns || []
	let skippedFirstFlat = false
	return (model.value.columns || []).filter((column) => {
		if (!skippedFirstFlat && column.fieldType !== 'subform') {
			skippedFirstFlat = true
			return false
		}
		return true
	})
})

const scrollHasSubformHeader = computed(() => {
	if (!freezeActive.value) return hasSubformHeader.value
	const columns = scrollHeadColumns.value
	const hasEmbedded = columns.some(
		(column) => column.fieldType === 'subform' && column.children?.length
	)
	if (!hasEmbedded) return false
	const topLevelFlatCount = columns.filter((column) => column.fieldType !== 'subform').length
	return scrollLeafColumns.value.length > topLevelFlatCount
})

/** 分栏冻结时左右表头必须同高：全局有子表双行时，冻结侧固定 2 倍行高 */
const splitScrollHeadDoubleRow = computed(() => (
	freezeActive.value ? hasSubformHeader.value : scrollHasSubformHeader.value
))

const scrollSummaryCells = computed(() => (
	freezeActive.value ? model.value.summaryCells.slice(1) : model.value.summaryCells
))

const freezeSideWidthPx = computed(() => {
	if (!firstLeafColumn.value) return indexColumnWidth.value
	return indexColumnWidth.value + tableColumnWidthPx(
		firstLeafColumn.value.fieldType,
		firstLeafColumn.value
	)
})

const scrollPaneWidthPx = computed(() => (
	Math.max(0, fixedContentWidthPx.value - (freezeActive.value ? freezeSideWidthPx.value : 0))
))

const freezeSideStyle = computed(() => ({
	width: `${freezeSideWidthPx.value}px`,
	minWidth: `${freezeSideWidthPx.value}px`,
	flex: `0 0 ${freezeSideWidthPx.value}px`
}))

const scrollWrapStyle = computed(() => ({
	width: `${scrollPaneWidthPx.value}px`,
	minWidth: `${scrollPaneWidthPx.value}px`
}))

const freezeSideTableStyle = computed(() => ({
	width: `${freezeSideWidthPx.value}px`,
	minWidth: `${freezeSideWidthPx.value}px`
}))

const scrollHeadTableStyle = computed(() => ({
	width: `${scrollPaneWidthPx.value}px`,
	minWidth: `${scrollPaneWidthPx.value}px`
}))

const stickyLeafIndex = computed(() => {
	if (!freezeActive.value) return -1
	return 0
})

const frozenLeaf = computed(() => {
	if (stickyLeafIndex.value < 0) return null
	return model.value.leafColumns[stickyLeafIndex.value] || null
})

function isLeafSticky(index) {
	return stickyLeafIndex.value === index
}

function isGroupColumnSticky(column) {
	if (stickyLeafIndex.value < 0 || !frozenLeaf.value) return false
	if (column.fieldType === 'subform') {
		return frozenLeaf.value.parentId === column.fieldId
	}
	return frozenLeaf.value.fieldId === column.fieldId && !frozenLeaf.value.parentId
}

function isSubformChildSticky(column, childIndex) {
	if (stickyLeafIndex.value < 0 || !frozenLeaf.value) return false
	if (frozenLeaf.value.parentId !== column.fieldId) return false
	const firstChild = column.children?.[0]
	return childIndex === 0 && firstChild && frozenLeaf.value.fieldId === firstChild.fieldId
}

const headTableStyle = computed(() => {
	if (useFitLayout.value) {
		return { width: '100%', minWidth: '100%' }
	}
	return {
		width: `${contentWidthPx.value}px`,
		minWidth: `${contentWidthPx.value}px`
	}
})

const headRowHeightPx = computed(() => props.options.rowHeight || 32)

const headThAlignStyle = computed(() => ({
	textAlign: props.options.align
}))

const headThStyle = computed(() => ({
	textAlign: props.options.align,
	height: `${headRowHeightPx.value}px`,
	minHeight: `${headRowHeightPx.value}px`,
	boxSizing: 'border-box'
}))

const headThRowspanStyle = computed(() => ({
	textAlign: props.options.align,
	height: `${headRowHeightPx.value * 2}px`,
	minHeight: `${headRowHeightPx.value * 2}px`,
	boxSizing: 'border-box'
}))

const indexColStyle = computed(() => ({
	width: `${indexColumnWidth.value}px`
}))

function leafColStyle(leaf) {
	if (useFitLayout.value) return {}
	return { width: `${tableColumnWidthPx(leaf.fieldType, leaf)}px` }
}

const tableClass = computed(() => ({
	'is-plot-transparent': props.options.plotTransparent,
	'is-bordered': props.options.showBorder !== false,
	'is-scrollable': scrollable.value,
	'is-freeze-first': freezeActive.value,
	'is-split-freeze': freezeActive.value,
	'has-subform-header': hasSubformHeader.value,
	'is-indexed': props.options.showIndex,
	'is-fit': useFitLayout.value,
	'is-wrapped': textOverflowEffective.value === 'wrap' && useFitLayout.value
}))

const fadeColor = computed(() => (
	props.options.isDark ? 'rgba(17, 24, 39, 0.92)' : 'rgba(255, 255, 255, 0.96)'
))

const fadeTransparent = computed(() => (
	props.options.isDark ? 'rgba(17, 24, 39, 0)' : 'rgba(255, 255, 255, 0)'
))

const fadeLeftStyle = computed(() => ({
	background: `linear-gradient(to right, ${fadeColor.value}, ${fadeTransparent.value})`
}))

const fadeRightStyle = computed(() => ({
	background: `linear-gradient(to left, ${fadeColor.value}, ${fadeTransparent.value})`
}))

const tableStyle = computed(() => {
	const plotTransparent = props.options.plotTransparent || props.options.plotBackground === 'transparent'
	const bodyCellBackground = plotTransparent
		? (props.options.background || '#ffffff')
		: (props.options.plotBackground || props.options.background || '#ffffff')
	return {
	color: props.options.color,
	background: plotTransparent ? 'transparent' : (props.options.plotBackground || bodyCellBackground),
	'--table-body-cell-bg': bodyCellBackground,
	'--table-head-row-bg': props.options.headerSurfaceBackground || props.options.headerBackground || '#f8fafc',
	'--table-head-cell-bg': props.options.headerCellBackground ?? props.options.headerSurfaceBackground ?? '#f8fafc',
	'--table-freeze-col-bg': props.options.freezeColumnBackground || props.options.stickyBackground || '#ffffff',
	'--table-sticky-bg': props.options.freezeColumnBackground || props.options.stickyBackground || '#ffffff',
	'--table-summary-bg': props.options.summaryBackground || props.options.stickyOcclusionBackground || '#f8fafc',
	'--table-zebra-bg': props.options.zebraBackground || '#fafbfd',
	'--table-freeze-zebra-bg': props.options.freezeZebraBackground || props.options.zebraBackground || '#f3f5f9',
	'--table-border-color': props.options.borderColor || '#e8eef7',
	'--table-sticky-attachment': props.options.plotTransparent ? 'fixed' : 'scroll',
	'--table-index-col-width': props.options.showIndex ? `${indexColumnWidth.value}px` : '0px',
	'--table-freeze-side-width': freezeActive.value ? `${freezeSideWidthPx.value}px` : '0px',
	'--table-row-height': `${headRowHeightPx.value}px`
	}
})

const wrapStyle = computed(() => {
	if (useFitLayout.value) {
		return { width: '100%', minWidth: '100%' }
	}
	return {
		width: `${contentWidthPx.value}px`,
		minWidth: `${contentWidthPx.value}px`
	}
})

const rowStyle = computed(() => ({
	minHeight: `${props.options.rowHeight}px`
}))

const textClass = computed(() => ({
	'table-cell__text': true,
	'table-cell__text--wrap': textOverflowEffective.value === 'wrap' && useFitLayout.value
}))

function leafCellStyle(column) {
	if (useFitLayout.value) {
		return {
			textAlign: props.options.align,
			flex: '1 1 0',
			minWidth: '0',
			width: '0'
		}
	}
	const widthPx = tableColumnWidthPx(column?.fieldType, column)
	return {
		textAlign: props.options.align,
		flex: `0 0 ${widthPx}px`,
		minWidth: `${widthPx}px`,
		width: `${widthPx}px`
	}
}

function cellText(entry, leaf) {
	if (leaf.parentId) {
		return formatTableLeafCell(entry.row, leaf, entry.lineIndex, props.widget)
	}
	if (!entry.isFirstLine) return ''
	return formatTableLeafCell(entry.row, leaf, 0, props.widget)
}

function bodyRowKey(entry, visualIndex) {
	const id = entry.row?.id || entry.row?._id
	const base = id !== undefined && id !== null && id !== '' ? String(id) : `row-${entry.rowIndex}`
	return `${base}-${entry.lineIndex}-${visualIndex}`
}

function updateScrollState(left) {
	const nextLeft = left > 4
	const nextRight = left < maxScrollLeft.value - 4
	if (canScrollLeft.value !== nextLeft) canScrollLeft.value = nextLeft
	if (canScrollRight.value !== nextRight) canScrollRight.value = nextRight
}

function scheduleScrollState(left) {
	if (scrollStateRaf) return
	scrollStateRaf = scheduleFrame(() => {
		scrollStateRaf = 0
		updateScrollState(left)
	})
}

function releaseBodyScrollControl() {
	clearTimeout(bodyScrollReleaseTimer)
	bodyScrollReleaseTimer = setTimeout(() => {
		bodyScrollLeft.value = null
	}, 180)
}

function updateViewportWidth() {
	try {
		const sys = uni.getSystemInfoSync()
		const horizontalInset = uni.upx2px(28 * 2 + 8 * 2 + 32)
		viewportWidthPx.value = Math.max(160, (Number(sys.windowWidth) || 375) - horizontalInset)
		windowHeightPx.value = Number(sys.windowHeight) || 640
	} catch {
		viewportWidthPx.value = 320
		windowHeightPx.value = 640
	}
}

function clearAutoScrollTimer(id) {
	if (id) clearTimeout(id)
	return 0
}

function stopAutoScrollLoop() {
	if (autoScrollTimer) {
		clearInterval(autoScrollTimer)
		autoScrollTimer = 0
	}
	autoScrollLastTs = 0
}

function clearAutoScrollTimers() {
	autoScrollResumeTimer = clearAutoScrollTimer(autoScrollResumeTimer)
	autoScrollBottomHoldTimer = clearAutoScrollTimer(autoScrollBottomHoldTimer)
}

function stepAutoScroll() {
	if (!autoScrollEligible.value || autoScrollPaused || autoScrollResumeTimer) {
		stopAutoScrollLoop()
		return
	}
	if (autoScrollBottomHoldTimer) {
		stopAutoScrollLoop()
		return
	}
	const maxScroll = Math.max(0, verticalContentHeightPx.value - autoScrollMaxHeightPx.value)
	if (maxScroll <= 1) {
		stopAutoScrollLoop()
		return
	}
	const ts = typeof performance !== 'undefined' ? performance.now() : Date.now()
	if (!autoScrollLastTs) autoScrollLastTs = ts
	const dt = Math.min(50, Math.max(0, ts - autoScrollLastTs))
	autoScrollLastTs = ts
	if (verticalScrollPosition.value >= maxScroll - 1) {
		stopAutoScrollLoop()
		autoScrollBottomHoldTimer = setTimeout(() => {
			autoScrollBottomHoldTimer = 0
			if (!autoScrollEligible.value || autoScrollPaused) return
			verticalScrollPosition.value = 0
			verticalScrollTop.value = verticalScrollTop.value === 0 ? 0.01 : 0
			nextTick(() => {
				verticalScrollTop.value = 0
				evaluateAutoScroll()
			})
		}, TABLE_AUTO_SCROLL_BOTTOM_HOLD_MS)
		return
	}
	const speed = props.options.autoScrollPxPerSecond || 36
	verticalScrollPosition.value = Math.min(
		maxScroll,
		verticalScrollPosition.value + (speed * dt) / 1000
	)
	verticalScrollTop.value = verticalScrollPosition.value
}

function evaluateAutoScroll() {
	stopAutoScrollLoop()
	if (!autoScrollEligible.value) {
		clearAutoScrollTimers()
		autoScrollPaused = false
		verticalScrollPosition.value = 0
		verticalScrollTop.value = 0
		return
	}
	if (autoScrollPaused || autoScrollResumeTimer || autoScrollBottomHoldTimer) return
	verticalScrollPosition.value = verticalScrollTop.value
	autoScrollLastTs = typeof performance !== 'undefined' ? performance.now() : Date.now()
	autoScrollTimer = setInterval(stepAutoScroll, TABLE_AUTO_SCROLL_FRAME_MS)
}

function onAutoScrollTouchStart() {
	if (!autoScrollEnabled.value) return
	autoScrollPaused = true
	stopAutoScrollLoop()
	autoScrollBottomHoldTimer = clearAutoScrollTimer(autoScrollBottomHoldTimer)
	autoScrollResumeTimer = clearAutoScrollTimer(autoScrollResumeTimer)
}

function onAutoScrollTouchEnd() {
	if (!autoScrollEnabled.value) return
	autoScrollResumeTimer = clearAutoScrollTimer(autoScrollResumeTimer)
	autoScrollResumeTimer = setTimeout(() => {
		autoScrollResumeTimer = 0
		autoScrollPaused = false
		evaluateAutoScroll()
	}, TABLE_AUTO_SCROLL_RESUME_MS)
}


function applyScrollMetrics(maxScroll) {
	if (useFitLayout.value) {
		maxScrollLeft.value = 0
		scrollable.value = false
		headScrollLeft.value = 0
		bodyScrollLeft.value = null
		updateScrollState(0)
		return
	}
	const fallbackMax = Math.max(0, fixedContentWidthPx.value - viewportWidthPx.value)
	const resolvedMax = maxScroll > 0 ? maxScroll : fallbackMax
	maxScrollLeft.value = resolvedMax
	scrollable.value = resolvedMax > 8 || scrollableByWidth.value
	scrollStepPx.value = Math.max(
		240,
		Math.round((viewportWidthPx.value || 320) * 0.55)
	)
	const currentLeft = headScrollLeft.value
	if (currentLeft > resolvedMax) {
		headScrollLeft.value = resolvedMax
		bodyScrollLeft.value = resolvedMax
		releaseBodyScrollControl()
	}
	updateScrollState(Math.min(currentLeft, resolvedMax))
}

function measureTableScroll() {
	updateViewportWidth()
	nextTick(() => {
		setTimeout(() => {
			const proxy = instance?.proxy
			if (!proxy) {
				applyScrollMetrics(0)
				return
			}
			const bodySelector = freezeActive.value
				? '.table-scroll--body-inner'
				: '.table-scroll--body'
			uni.createSelectorQuery()
				.in(proxy)
				.select(bodySelector)
				.boundingClientRect()
				.select(`${bodySelector} .table-wrap`)
				.boundingClientRect()
				.exec((res) => {
					const viewport = res?.[0]
					const content = res?.[1]
					if (!viewport?.width || !content?.width) {
						applyScrollMetrics(0)
						return
					}
					const maxScroll = Math.max(0, content.width - viewport.width)
					applyScrollMetrics(maxScroll)
				})
		}, 120)
	})
}

function scheduleFrame(callback) {
	const schedule = typeof requestAnimationFrame === 'function'
		? requestAnimationFrame
		: (fn) => setTimeout(fn, 16)
	return schedule(callback)
}

function onBodyScroll(event) {
	const left = Math.round(Number(event?.detail?.scrollLeft) || 0)
	if (headScrollLeft.value !== left) {
		headScrollLeft.value = left
	}
	scheduleScrollState(left)
	if (autoScrollEnabled.value && !autoScrollTimer && !freezeActive.value) {
		verticalScrollPosition.value = Math.round(Number(event?.detail?.scrollTop) || 0)
	}
}

function onVerticalBodyScroll(event) {
	if (autoScrollEnabled.value && !autoScrollTimer) {
		verticalScrollPosition.value = Math.round(Number(event?.detail?.scrollTop) || 0)
	}
}

function scrollTable(direction) {
	const delta = direction === 'right' ? scrollStepPx.value : -scrollStepPx.value
	const current = headScrollLeft.value
	const next = Math.max(0, Math.min(maxScrollLeft.value, current + delta))
	if (next === current) return
	headScrollLeft.value = next
	bodyScrollLeft.value = next + (direction === 'right' ? 0.01 : -0.01)
	nextTick(() => {
		bodyScrollLeft.value = next
		updateScrollState(next)
		releaseBodyScrollControl()
	})
}

watch(
	() => [model.value.leafColumns.length, model.value.bodyRows.length, contentWidthPx.value],
	() => measureTableScroll()
)

watch(scrollableByWidth, (value) => {
	if (value && !scrollable.value) {
		applyScrollMetrics(0)
	}
})

watch(
	() => [
		autoScrollEligible.value,
		props.options.autoScrollSpeed,
		model.value.bodyRows.length,
		autoScrollMaxHeightPx.value
	],
	() => {
		nextTick(() => evaluateAutoScroll())
	}
)

watch([isFitColumnWidth, horizontalOverflow, freezeActive], () => {
	nextTick(() => measureTableScroll())
})

onMounted(() => {
	measureTableScroll()
	nextTick(() => evaluateAutoScroll())
})

onUnmounted(() => {
	stopAutoScrollLoop()
	clearAutoScrollTimers()
	clearTimeout(bodyScrollReleaseTimer)
})
</script>

<style scoped>
.table-view {
	padding: 0 8rpx 8rpx;
	box-sizing: border-box;
}

.table-view.is-scrollable .table-scroll-shell {
	margin-bottom: 4rpx;
}

.table-view__meta {
	display: block;
	margin-bottom: 12rpx;
	font-size: 22rpx;
	color: #94a3b8;
}

.table-head-sticky {
	position: sticky;
	top: 0;
	z-index: 20;
	background: var(--table-head-row-bg, #f8fafc);
	background-attachment: var(--table-sticky-attachment, scroll);
	box-shadow: 0 4rpx 12rpx rgba(15, 23, 42, 0.06);
	transform: translateZ(0);
	-webkit-backface-visibility: hidden;
}

.table-head-sticky.is-static {
	position: relative;
	box-shadow: none;
}

.table-row--empty .table-cell--empty {
	justify-content: center;
	padding: 24rpx 16rpx;
	color: #94a3b8;
}

.table-scroll-shell {
	position: relative;
	width: 100%;
	overflow: hidden;
}

.table-scroll--body.is-auto-scroll-body {
	box-sizing: border-box;
}

/* fit 自适应：列均分容器宽，不横滚（对齐 PC is-fit） */
.table-view.is-fit .table-wrap {
	display: block;
	width: 100%;
	min-width: 100%;
}

.table-view.is-fit .table-head-table {
	width: 100%;
	table-layout: fixed;
}

.table-view.is-fit .table-row {
	width: 100%;
}

.table-view.is-fit .table-cell:not(.table-cell--index) {
	flex: 1 1 0;
	min-width: 0;
	width: 0;
	max-width: none;
}

.table-view.is-fit .table-head-table .table-th:not(.table-th--index) {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.table-view.is-fit.is-wrapped .table-head-table .table-th:not(.table-th--index) {
	white-space: normal;
	word-break: break-all;
}

.table-view.is-fit.is-wrapped .table-cell__text {
	overflow: hidden;
	overflow-wrap: anywhere;
}

.table-scroll {
	width: 100%;
	white-space: nowrap;
}

.table-scroll--head {
	width: 100%;
	pointer-events: none;
}

.table-wrap {
	display: inline-block;
	vertical-align: top;
}

.table-head,
.table-row {
	display: flex;
	align-items: stretch;
	border-bottom: 1rpx solid var(--table-border-color, #e8eef7);
}

/* 边框跟 PC 一致：竖线画在单元格上，避免表体 flex 行只有外框无线 */
.table-view.is-bordered .table-head-table .table-th,
.table-view.is-bordered .table-cell {
	border-right: 1rpx solid var(--table-border-color, #e8eef7);
}

.table-view.is-bordered .table-head-table .table-th:first-child,
.table-view.is-bordered .table-row .table-cell:first-child {
	border-left: 1rpx solid var(--table-border-color, #e8eef7);
}

.table-view.is-bordered .table-head-table thead tr:first-child .table-th {
	border-top: 1rpx solid var(--table-border-color, #e8eef7);
}

.table-view.is-bordered .table-row--summary .table-cell {
	border-top: 1rpx solid var(--table-border-color, #e8eef7);
}

.table-head {
	background: var(--table-head-row-bg, #f8fafc);
}

.table-head-table {
	border-collapse: collapse;
	table-layout: fixed;
	background: transparent;
}

.table-head-table .table-th {
	padding: 12rpx 10rpx;
	box-sizing: border-box;
	font-size: 24rpx;
	line-height: 1.4;
	font-weight: 600;
	color: inherit;
	background: var(--table-head-cell-bg, var(--table-head-row-bg, #f8fafc));
	background-attachment: var(--table-sticky-attachment, scroll);
	border-bottom: 1rpx solid var(--table-border-color, #e8eef7);
	vertical-align: middle;
	word-break: break-all;
}

.table-head-table .table-th--index {
	width: var(--table-index-col-width, 56px);
	min-width: var(--table-index-col-width, 56px);
	max-width: var(--table-index-col-width, 56px);
	text-align: center;
	box-sizing: border-box;
	background: var(--table-head-cell-bg, var(--table-head-row-bg, #f8fafc));
	background-attachment: var(--table-sticky-attachment, scroll);
}

.table-head-table .table-th--group {
	text-align: center;
	font-weight: 700;
}

.table-head-table .table-th--child {
	font-size: 22rpx;
}

.table-head-split,
.table-body-split {
	display: flex;
	align-items: stretch;
	width: 100%;
}

.table-head-split .table-scroll--head {
	flex: 1;
	min-width: 0;
	width: 0;
}

.table-head-split .table-th {
	vertical-align: middle;
}

.table-view.has-subform-header.is-split-freeze .table-head-split {
	min-height: calc(var(--table-row-height, 32px) * 2);
}

.table-head-table .table-th--rowspan-2 {
	vertical-align: middle;
	height: calc(var(--table-row-height, 32px) * 2);
	min-height: calc(var(--table-row-height, 32px) * 2);
	max-height: calc(var(--table-row-height, 32px) * 2);
	box-sizing: border-box;
}

.table-freeze-side {
	flex-shrink: 0;
	z-index: 2;
	background: var(--table-body-cell-bg, #ffffff);
}

.table-head-split .table-freeze-side {
	background: var(--table-head-row-bg, #f8fafc);
}

.table-scroll--body-inner {
	flex: 1;
	min-width: 0;
	width: 0;
}

.table-view.is-split-freeze .table-scroll-fade--left {
	left: var(--table-freeze-side-width, 0);
}

.table-view.is-split-freeze.is-bordered .table-freeze-side .table-row .table-cell:last-child,
.table-view.is-split-freeze.is-bordered .table-head-split .table-freeze-side .table-th:last-child {
	border-right: 1rpx solid var(--table-border-color, #e8eef7);
	box-shadow: inset -1rpx 0 0 0 var(--table-border-color, #e8eef7);
}

.table-row--summary {
	background: var(--table-summary-bg, #f8fafc);
	font-weight: 600;
}

.table-row--zebra {
	background: var(--table-zebra-bg, #fafbfd);
}

.table-cell {
	padding: 12rpx 10rpx;
	box-sizing: border-box;
	display: flex;
	align-items: center;
	justify-content: flex-start;
	font-size: 24rpx;
	line-height: 1.4;
}

.table-cell--index {
	flex: 0 0 var(--table-index-col-width, 56px);
	width: var(--table-index-col-width, 56px);
	min-width: var(--table-index-col-width, 56px);
	max-width: var(--table-index-col-width, 56px);
	justify-content: center;
	box-sizing: border-box;
	background: var(--table-body-cell-bg, transparent);
}

.table-row--zebra .table-cell--index {
	background: var(--table-zebra-bg, #fafbfd);
}

.table-row--summary .table-cell--index {
	background: var(--table-summary-bg, #f8fafc);
}

.table-cell--group {
	justify-content: center;
}

.table-cell__text {
	width: 100%;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.table-cell__text--wrap {
	white-space: normal;
	word-break: break-all;
}

.table-scroll-fade {
	position: absolute;
	top: 0;
	bottom: 0;
	width: 48rpx;
	z-index: 2;
	pointer-events: none;
	opacity: 0;
	transition: opacity 0.15s ease;
}

.table-scroll-fade.is-visible {
	opacity: 1;
}

.table-scroll-fade--left {
	left: 0;
}

.table-scroll-fade--right {
	right: 0;
}

.table-scroll-btn {
	position: absolute;
	top: 50%;
	transform: translateY(-50%);
	width: 52rpx;
	height: 52rpx;
	border-radius: 50%;
	background: rgba(255, 255, 255, 0.96);
	box-shadow: 0 4rpx 16rpx rgba(15, 23, 42, 0.12);
	display: flex;
	align-items: center;
	justify-content: center;
	z-index: 3;
	opacity: 0;
	pointer-events: none;
	transition: opacity 0.15s ease;
}

.table-scroll-btn.is-visible {
	opacity: 1;
	pointer-events: auto;
}

.table-scroll-btn--left {
	left: 4rpx;
}

.table-scroll-btn--right {
	right: 4rpx;
}

.table-scroll-btn__icon {
	font-size: 34rpx;
	line-height: 1;
	color: #64748b;
	font-weight: 600;
}

.table-scroll-hint {
	margin-top: 12rpx;
	text-align: center;
}

.table-scroll-hint__text {
	font-size: 22rpx;
	color: #94a3b8;
	line-height: 1.4;
}
</style>
