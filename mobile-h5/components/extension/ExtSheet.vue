<template>
	<teleport to="body">
		<view v-if="sheet" class="ext-sheet" :class="{ 'ext-sheet--large': largeFont }" role="dialog" aria-modal="true" :aria-label="sheet.title">
			<view class="ext-sheet__mask" @click="dismiss" @touchmove.stop.prevent />
			<view class="ext-sheet__panel">
				<view class="ext-sheet__head">
					<text class="ext-sheet__title">{{ sheet.title }}</text>
					<text v-if="sheet.mode === 'rows' && hasEditable" class="ext-sheet__sub">点文字可以改</text>
					<text class="ext-sheet__close" role="button" aria-label="关闭" @click="dismiss">×</text>
				</view>

				<scroll-view scroll-y class="ext-sheet__body">
					<text v-if="sheet.note" class="ext-sheet__warn">{{ sheet.note }}。</text>
					<text v-for="(w, i) in warnings" :key="`w${i}`" class="ext-sheet__warn">{{ w }}</text>

					<template v-if="sheet.mode === 'rows'">
						<template v-for="row in sheet.rows" :key="row.key">
							<!-- 明细表：一条一张卡，认可哪条勾哪条 -->
							<view v-if="row.table" class="ext-table">
								<view class="ext-table__head">
									<text class="ext-table__title">{{ row.label }}：找到 {{ row.table.rows.length }} 条，要哪条就勾哪条</text>
									<text v-if="row.why" class="ext-row__why">{{ row.why }}</text>
									<text v-if="row.currentText" class="ext-row__now">{{ row.currentText }}，{{ row.mode === 'overwrite' ? '填入后会换掉' : '新的加在后面' }}</text>
								</view>
								<view
									v-for="line in row.table.rows"
									:key="line.index"
									class="ext-table__card"
									:class="{ 'ext-table__card--on': isPicked(row, line.index), 'ext-table__card--off': !row.usable }"
									role="checkbox"
									:aria-checked="isPicked(row, line.index)"
									@click="togglePick(row, line.index)"
								>
									<view class="ext-check" :class="{ 'ext-check--on': isPicked(row, line.index) }" />
									<view class="ext-table__cells">
										<template v-for="(cell, ci) in line.cells" :key="ci">
											<text v-if="ci === 0" class="ext-table__first">{{ cell.text }}</text>
											<text v-else-if="cell.text && cell.text !== '—'" class="ext-table__cell">{{ row.table.columns[ci].label }}：{{ cell.text }}</text>
											<text v-if="cell.blocked" class="ext-row__why">{{ row.table.columns[ci].label }}：{{ cell.blocked }}</text>
										</template>
									</view>
								</view>
							</view>

							<view v-else class="ext-row" :class="{ 'ext-row--review': row.level === 'review' && !row.fixed }">
								<view class="ext-row__tick" role="checkbox" :aria-checked="!!checked[row.key]" :aria-disabled="!canTick(row)" :aria-label="row.label" @click="toggle(row)">
									<view class="ext-check" :class="{ 'ext-check--on': checked[row.key], 'ext-check--off': !canTick(row) }" />
								</view>
								<view class="ext-row__main">
									<view class="ext-row__top">
										<text class="ext-row__label">{{ row.label }}</text>
										<text class="ext-tag" :class="`ext-tag--${row.key in edits ? 'edited' : row.level}`">{{ row.key in edits ? '您改过' : TAGS[row.level] }}</text>
									</view>
									<ExtInput v-if="editing === row.key" :type="row.type" :options="row.options" :model-value="row.key in edits ? edits[row.key] : initial(row)" auto-focus @update:model-value="edit(row, $event)" />
									<text v-else class="ext-row__value" :class="{ 'ext-row__value--none': row.level === 'missing', 'ext-row__value--link': canEdit(row) }" @click="startEdit(row)">{{ shownText(row) }}</text>
									<text v-if="row.why && !(row.key in edits)" class="ext-row__why">{{ row.why }}</text>
									<text v-if="row.currentText" class="ext-row__now">现在填的：{{ row.currentText }}</text>
									<text v-if="row.evidence" class="ext-row__now">{{ row.byRule ? '怎么算的' : '依据' }}：{{ row.evidence }}</text>
								</view>
							</view>
						</template>
						<text class="ext-sheet__foot-note">{{ sheet.rows.some((r) => r.judgement) ? '机器给的只是参考，由您来定。' : '识别只是帮您填字，对不对以原件为准。' }}</text>
					</template>

					<template v-else-if="sheet.mode === 'check'">
						<text v-if="!sheet.checks.length" class="ext-row__value">没有发现要提醒的。</text>
						<view v-for="c in sheet.checks" :key="c.key" class="ext-row">
							<view class="ext-row__main">
								<text class="ext-row__label">{{ c.label }}</text>
								<text class="ext-row__value" :class="{ 'ext-row__value--bad': c.pass === false }">{{ c.text }}</text>
								<text v-if="c.evidence" class="ext-row__now">依据：{{ c.evidence }}</text>
							</view>
						</view>
						<text class="ext-sheet__foot-note">只是提醒，不会改表单里的内容。</text>
					</template>

					<template v-else>
						<view v-for="s in sheet.specs" :key="s.key" class="ext-ask">
							<text class="ext-row__label">{{ s.label }}<text v-if="s.required" class="ext-ask__must">*</text></text>
							<ExtInput :type="s.type" :options="s.enum || []" :model-value="answers[s.key]" @update:model-value="answers[s.key] = $event" />
							<text v-if="s.description" class="ext-row__now">{{ s.description }}</text>
						</view>
						<text v-if="askNote" class="ext-row__why" role="alert">{{ askNote }}</text>
					</template>
				</scroll-view>

				<view class="ext-sheet__btns">
					<template v-if="sheet.mode === 'rows'">
						<view v-if="sheet.retake" class="ext-sheet__btn" role="button" @click="$emit('retake', sheet.retake)">重拍</view>
						<view class="ext-sheet__btn ext-sheet__btn--main" :class="{ 'ext-sheet__btn--off': !count }" role="button" @click="apply">{{ count ? `填入选中的 ${count} ${onlyTables ? '条' : '项'}` : '勾选后填入' }}</view>
					</template>
					<view v-else-if="sheet.mode === 'check'" class="ext-sheet__btn ext-sheet__btn--main" role="button" @click="sheet.close()">知道了</view>
					<view v-else class="ext-sheet__btn ext-sheet__btn--main" role="button" @click="submitAnswers">开始</view>
				</view>
			</view>
		</view>
	</teleport>
</template>

<script setup>
/** 对照卡（逐项勾选后填入）、检查结果、运行前补充信息，三种都是底部弹层 */
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { createScrollHold } from '@/utils/ui/page-scroll-lock.js'
import { tickedByDefault } from '@/utils/extension/rows.js'
import { useUiModeStore } from '@/store/ui-mode.js'
import ExtInput from './ExtInput.vue'

const props = defineProps({
	sheet: { type: Object, default: null }
})
defineEmits(['retake'])

const TAGS = { ok: '校验通过', clear: '清楚', unknown: '请核对', review: '请核对', missing: '没认出' }

const uiStore = useUiModeStore()
const largeFont = computed(() => uiStore.largeFontMode)
const hold = createScrollHold()

const checked = ref({})
const edits = ref({})
/** 明细表：每个出参勾了哪几条（工具返回的那个数组里的下标） */
const picked = ref({})
const editing = ref('')
const answers = reactive({})
const askNote = ref('')

const warnings = computed(() => props.sheet?.result?.warnings || [])
const onlyTables = computed(() => props.sheet?.rows?.every((r) => r.table))
const hasEditable = computed(() => props.sheet?.rows?.some((r) => !r.table && canEdit(r)))
const keys = computed(() => (props.sheet?.rows || []).filter((r) => (r.table ? picked.value[r.key]?.length : checked.value[r.key])).map((r) => r.key))
const count = computed(() => (props.sheet?.rows || []).reduce((n, r) => n + (r.table ? picked.value[r.key]?.length || 0 : checked.value[r.key] ? 1 : 0), 0))

watch(() => props.sheet, (s) => {
	if (!s) {
		hold.release()
		return
	}
	hold.hold()
	edits.value = {}
	editing.value = ''
	askNote.value = ''
	if (s.mode === 'rows') {
		checked.value = Object.fromEntries(s.rows.map((r) => [r.key, tickedByDefault(r)]))
		picked.value = Object.fromEntries(s.rows.filter((r) => r.table).map((r) => [r.key, tickedByDefault(r) ? r.table.rows.map((x) => x.index) : []]))
	}
	if (s.mode === 'prompt') {
		Object.keys(answers).forEach((k) => delete answers[k])
		s.specs.forEach((p) => { answers[p.key] = p.default ?? (p.type === 'multi_enum' ? [] : p.type === 'boolean' ? false : p.type === 'number' ? undefined : '') })
	}
}, { immediate: true })

onBeforeUnmount(() => hold.release())

const canEdit = (row) => !row.fixed
const canTick = (row) => (row.key in edits.value ? !row.fixed : row.usable)

function toggle(row) {
	if (canTick(row)) checked.value = { ...checked.value, [row.key]: !checked.value[row.key] }
}

const isPicked = (row, index) => (picked.value[row.key] || []).includes(index)

function togglePick(row, index) {
	if (!row.usable) return
	const now = picked.value[row.key] || []
	const next = now.includes(index) ? now.filter((i) => i !== index) : [...now, index]
	picked.value = { ...picked.value, [row.key]: next.sort((a, b) => a - b) }
}

// ---------- 就地改 ----------

const listOf = (raw) => (Array.isArray(raw) ? raw.map(String) : String(raw ?? '').split(/[,，、;；\n]+/).filter(Boolean))

function initial(row) {
	const raw = row.raw
	if (row.type === 'multi_enum') return listOf(raw)
	if (row.type === 'boolean') return raw === true || raw === 'true' ? true : raw === false || raw === 'false' ? false : undefined
	if (raw === null || raw === undefined) return ''
	return Array.isArray(raw) ? raw.map(String).join('、') : String(raw)
}

function startEdit(row) {
	if (canEdit(row)) editing.value = row.key
}

function edit(row, value) {
	edits.value = { ...edits.value, [row.key]: value }
	// 动手改过，说明人看过了
	const empty = value === '' || value === undefined || (Array.isArray(value) && !value.length)
	checked.value = { ...checked.value, [row.key]: !empty }
}

function shownText(row) {
	if (!(row.key in edits.value)) return row.level === 'missing' ? '没看清，请手工填写' : row.display
	const v = edits.value[row.key]
	return typeof v === 'boolean' ? (v ? '是' : '否') : Array.isArray(v) ? v.join('、') : String(v ?? '')
}

function apply() {
	if (!count.value) return
	const out = {}
	for (const row of props.sheet.rows) {
		if (row.table) {
			const want = picked.value[row.key] || []
			if (want.length && want.length < row.table.rows.length) out[row.key] = row.raw.filter((_, i) => want.includes(i))
		} else if (row.key in edits.value) out[row.key] = edits.value[row.key]
	}
	props.sheet.apply({ keys: keys.value, edits: out })
}

function submitAnswers() {
	const blank = (v) => v === undefined || v === null || v === '' || (Array.isArray(v) && !v.length)
	const missing = props.sheet.specs.find((s) => s.required && blank(answers[s.key]))
	if (missing) {
		askNote.value = `请先填好「${missing.label}」`
		return
	}
	props.sheet.submit({ ...answers })
}

function dismiss() {
	const s = props.sheet
	if (s.mode === 'prompt') s.cancel()
	else s.close()
}
</script>

<style scoped lang="scss">
.ext-sheet {
	position: fixed;
	inset: 0;
	z-index: 1200;
	/* 卡片挂在页面外面，接不到页面的字体，和 App.vue 写成一样 */
	font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Hiragino Sans GB', 'Microsoft YaHei', 'Helvetica Neue', Helvetica, Arial, sans-serif;
	font-size: 30rpx;
	line-height: 1.5;
	color: #1f2937;
}

.ext-sheet__mask {
	position: absolute;
	inset: 0;
	background: rgba(15, 23, 42, 0.45);
}

.ext-sheet__panel {
	position: absolute;
	left: 0;
	right: 0;
	bottom: 0;
	max-height: 86%;
	display: flex;
	flex-direction: column;
	border-radius: 32rpx 32rpx 0 0;
	background: #fff;
	padding-bottom: env(safe-area-inset-bottom);
	box-sizing: border-box;
	animation: ext-up 0.2s ease-out;
}

.ext-sheet__head {
	flex-shrink: 0;
	display: flex;
	align-items: center;
	gap: 16rpx;
	padding: 24rpx 12rpx 16rpx 32rpx;
	border-bottom: 1px solid #eef0f4;
}

.ext-sheet__title {
	flex: 1;
	min-width: 0;
	font-size: 34rpx;
	font-weight: 600;
}

.ext-sheet__sub {
	color: #6b7280;
	font-size: 24rpx;
}

.ext-sheet__close {
	width: 44px;
	height: 44px;
	line-height: 42px;
	text-align: center;
	color: #6b7280;
	font-size: 44rpx;
}

/* 高度跟着内容走，超过屏幕才滚：uni 的 scroll-view 自己没有高度 */
.ext-sheet__body {
	flex: 0 1 auto;
	min-height: 0;
	max-height: 62vh;
	/* 上下不留边距：留了会多出一层几像素的滚动 */
	padding: 0 32rpx;
	box-sizing: border-box;
	overflow-y: auto;
	-webkit-overflow-scrolling: touch;
}

.ext-sheet__warn {
	display: block;
	margin-top: 16rpx;
	padding: 16rpx 20rpx;
	border-radius: 12rpx;
	background: #fff7ed;
	color: #b45309;
	font-size: 26rpx;
}

.ext-row {
	display: flex;
	margin: 0 -32rpx;
	padding: 20rpx 32rpx 20rpx 12rpx;
	border-bottom: 1px solid #eef0f4;
}

.ext-row--review {
	background: #fff7ed;
}

.ext-row__tick {
	flex-shrink: 0;
	width: 44px;
	min-height: 44px;
	display: flex;
	align-items: flex-start;
	justify-content: center;
	padding-top: 6rpx;
	box-sizing: border-box;
}

.ext-row__main {
	flex: 1;
	min-width: 0;
}

.ext-row__main:first-child {
	padding-left: 20rpx;
}

.ext-row__top {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 16rpx;
}

.ext-row__label {
	min-width: 0;
	color: #6b7280;
	font-size: 26rpx;
}

.ext-row__value {
	display: block;
	padding: 8rpx 0;
	word-break: break-all;
	white-space: pre-wrap;
}

.ext-row__value--link {
	text-decoration: underline dotted #94a3b8;
	text-underline-offset: 8rpx;
}

.ext-row__value--none {
	color: #6b7280;
}

.ext-row__value--bad,
.ext-row__why {
	color: #b45309;
}

.ext-row__why,
.ext-row__now {
	display: block;
	font-size: 26rpx;
	word-break: break-all;
}

.ext-row__now {
	color: #6b7280;
}

.ext-check {
	flex-shrink: 0;
	position: relative;
	width: 40rpx;
	height: 40rpx;
	border: 2px solid #94a3b8;
	border-radius: 10rpx;
	background: #fff;
	box-sizing: border-box;
}

.ext-check--on {
	border-color: #2b6eff;
	background: #2b6eff;
}

.ext-check--on::after {
	content: '';
	position: absolute;
	left: 50%;
	top: 44%;
	width: 26%;
	height: 56%;
	border: solid #fff;
	border-width: 0 2px 2px 0;
	transform: translate(-50%, -50%) rotate(45deg);
}

.ext-check--off {
	border-color: #d8dce4;
	background: #f1f3f6;
}

.ext-tag {
	flex-shrink: 0;
	padding: 2rpx 14rpx;
	border-radius: 8rpx;
	font-size: 24rpx;
}

.ext-tag--ok,
.ext-tag--clear {
	background: #ecfdf3;
	color: #1a7f3c;
}

.ext-tag--unknown {
	background: #eef0f4;
	color: #4b5563;
}

.ext-tag--review {
	background: #fff;
	color: #b45309;
	box-shadow: inset 0 0 0 1px #f0b775;
}

.ext-tag--missing {
	background: #fef1f1;
	color: #c62828;
}

.ext-tag--edited {
	background: #eaf1ff;
	color: #1f5eff;
}

.ext-table {
	padding: 20rpx 0;
}

.ext-table__title {
	display: block;
	font-weight: 500;
}

.ext-table__card {
	display: flex;
	gap: 20rpx;
	margin-top: 16rpx;
	padding: 24rpx 20rpx;
	border: 1px solid #dfe3ea;
	border-radius: 16rpx;
}

.ext-table__card--on {
	border-color: #2b6eff;
	background: #f5f8ff;
}

.ext-table__card--off {
	opacity: 0.6;
}

.ext-table__cells {
	flex: 1;
	min-width: 0;
	word-break: break-all;
}

.ext-table__first {
	display: block;
	font-weight: 500;
}

.ext-table__cell {
	display: block;
	margin-top: 4rpx;
	color: #4b5563;
	font-size: 26rpx;
}

.ext-sheet__foot-note {
	display: block;
	padding: 20rpx 0 24rpx;
	text-align: center;
	color: #6b7280;
	font-size: 24rpx;
}

.ext-ask {
	padding: 16rpx 0;
}

.ext-ask__must {
	color: #c62828;
}

.ext-sheet__btns {
	flex-shrink: 0;
	display: flex;
	gap: 20rpx;
	padding: 20rpx 32rpx 24rpx;
	border-top: 1px solid #eef0f4;
}

.ext-sheet__btn {
	flex: 1;
	min-height: 46px;
	padding: 12rpx 24rpx;
	border: 1px solid #c3d5ff;
	border-radius: 44rpx;
	box-sizing: border-box;
	display: flex;
	align-items: center;
	justify-content: center;
	text-align: center;
	color: #1f5eff;
	font-size: 32rpx;
	font-weight: 500;
}

.ext-sheet__btn--main {
	flex: 2;
	border-color: #2b6eff;
	background: #2b6eff;
	color: #fff;
}

.ext-sheet__btn--off {
	border-color: #aac4ff;
	background: #aac4ff;
}

.ext-sheet--large {
	font-size: 38rpx;

	.ext-sheet__title,
	.ext-sheet__btn {
		font-size: 40rpx;
	}

	.ext-row__label,
	.ext-row__why,
	.ext-row__now,
	.ext-table__cell,
	.ext-tag,
	.ext-sheet__sub,
	.ext-sheet__warn,
	.ext-sheet__foot-note {
		font-size: 32rpx;
	}

	.ext-check {
		width: 48rpx;
		height: 48rpx;
	}
}

@keyframes ext-up {
	from {
		transform: translateY(40%);
	}
}

@media (prefers-reduced-motion: reduce) {
	.ext-sheet__panel {
		animation: none;
	}
}
</style>
