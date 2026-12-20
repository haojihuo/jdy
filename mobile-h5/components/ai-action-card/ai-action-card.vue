<template>
	<view v-if="state === 'pending' || state === 'executing'" class="act" :class="{ 'act--danger': danger }">
		<view class="act-head">
			<text class="act-title">{{ action.title }}</text>
			<text v-if="impact" class="act-impact">{{ impact }}</text>
		</view>
		<text v-if="action.summary" class="act-summary">{{ action.summary }}</text>

		<view v-for="(row, i) in visibleRows" :key="i" class="act-row">
			<text v-if="rows.length > 1 || row.title" class="act-row__title">{{ row.title || `第 ${i + 1} 条` }}</text>
			<view v-for="cell in row.cells" :key="cell.label" class="act-cell">
				<text class="act-cell__label">{{ cell.label }}</text>
				<view v-if="row.kind === 'update'" class="act-cell__value">
					<text class="act-old">{{ cell.before }}</text>
					<text class="act-arrow">改成</text>
					<text class="act-new">{{ cell.after }}</text>
				</view>
				<text v-else class="act-cell__value">{{ row.kind === 'add' ? cell.after : cell.before }}</text>
			</view>
		</view>
		<view v-if="!all && rows.length > ROWS_SHOWN" class="act-more" @click="all = true">
			<text class="act-more__text">再看 {{ rows.length - ROWS_SHOWN }} 条</text>
		</view>
		<text v-else-if="hiddenCount > 0" class="act-note">还有 {{ hiddenCount }} 条没有列出来，会一起处理</text>
		<text v-for="note in notes" :key="note" class="act-note">{{ note }}</text>

		<view v-if="state === 'executing' || working === 'confirm'" class="act-doing"><text class="act-doing__text">正在执行，请稍等…</text></view>
		<view v-else class="act-btns">
			<view class="act-btn act-btn--ghost" :class="{ 'act-btn--off': !!working }" @click="onReject">
				<text class="act-btn__ghost-text">{{ working === 'reject' ? '正在取消…' : '取消' }}</text>
			</view>
			<view class="act-btn" :class="{ 'act-btn--off': !!working, 'act-btn--danger': danger }" @click="onConfirm">
				<text class="act-btn__text">{{ danger ? '确认删除' : '确认' }}</text>
			</view>
		</view>
		<text v-if="state === 'pending' && !working" class="act-note">不点确认，什么都不会改</text>
	</view>
	<view v-else class="act-settled">
		<app-icon :name="state === 'done' ? 'check' : state === 'failed' ? 'alert-circle' : 'x'" :size="24" :color="state === 'done' ? '#15803d' : state === 'failed' ? '#b91c1c' : '#64748b'" />
		<text class="act-settled__text">{{ settledText(action, state) }}</text>
	</view>
</template>

<script setup>
/**
 * AI 要动数据 / 规则之前的确认卡。点一下就锁住，连点只交一次；删除类再问一遍。
 * 锁由父页面的 working 控制：'' 可点；'confirm' / 'reject' 已经交出去了。
 */
import { computed, onUnmounted, ref } from 'vue'
import { actionState, dangerText, diffRows, impactText, isDeleting, settledText } from '@/utils/ai/action-view.js'

const ROWS_SHOWN = 3

const props = defineProps({
	action: { type: Object, required: true },
	working: { type: String, default: '' }
})
const emit = defineEmits(['confirm', 'reject'])

const now = ref(Date.now())
const timer = setInterval(() => {
	now.value = Date.now()
}, 15000)
onUnmounted(() => clearInterval(timer))

const all = ref(false)
let asking = false

const state = computed(() => actionState(props.action, now.value))
const danger = computed(() => isDeleting(props.action))
const impact = computed(() => impactText(props.action))
const rows = computed(() => diffRows(props.action))
const visibleRows = computed(() => (all.value ? rows.value : rows.value.slice(0, ROWS_SHOWN)))
const hiddenCount = computed(() => Math.max(0, (Number(props.action.preview?.total) || 0) - visibleRows.value.length))
const notes = computed(() => (Array.isArray(props.action.preview?.notes) ? props.action.preview.notes.filter(Boolean) : []))

const canClick = () => !props.working && !asking && actionState(props.action) === 'pending'

const onConfirm = () => {
	if (!canClick()) return
	if (!danger.value) {
		emit('confirm')
		return
	}
	asking = true
	uni.showModal({
		title: dangerText(props.action),
		content: '删除后找不回来。',
		confirmText: '确认删除',
		confirmColor: '#dc2626',
		success: (res) => {
			if (res.confirm) emit('confirm')
		},
		complete: () => {
			asking = false
		}
	})
}

const onReject = () => {
	if (canClick()) emit('reject')
}
</script>

<style scoped>
.act {
	flex: 1;
	min-width: 0;
	padding: 28rpx;
	border-radius: 24rpx;
	background: #fff;
	border: 2rpx solid #bfdbfe;
	box-sizing: border-box;
}
.act--danger {
	border-color: #fecaca;
}
.act-head {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
}
.act-title {
	flex: 1;
	min-width: 0;
	font-size: 30rpx;
	font-weight: 600;
	color: #111827;
}
.act-impact {
	flex-shrink: 0;
	margin-left: 16rpx;
	font-size: 24rpx;
	line-height: 42rpx;
	color: #b45309;
}
.act-summary {
	display: block;
	margin-top: 12rpx;
	font-size: 27rpx;
	line-height: 1.6;
	color: #475569;
}
.act-row {
	margin-top: 16rpx;
	padding: 16rpx 20rpx;
	border-radius: 14rpx;
	background: #f6f8fc;
}
.act-row__title {
	display: block;
	margin-bottom: 6rpx;
	font-size: 26rpx;
	font-weight: 600;
	color: #334155;
}
.act-cell {
	display: flex;
	padding: 6rpx 0;
	font-size: 26rpx;
	line-height: 1.5;
}
.act-cell__label {
	flex-shrink: 0;
	width: 168rpx;
	color: #64748b;
}
.act-cell__value {
	flex: 1;
	min-width: 0;
	color: #111827;
	word-break: break-all;
}
.act-old {
	color: #94a3b8;
}
.act-arrow {
	margin: 0 12rpx;
	font-size: 24rpx;
	color: #64748b;
}
.act-new {
	font-weight: 600;
	color: #1d4ed8;
}
.act-more {
	padding: 16rpx 0 0;
}
.act-more__text {
	font-size: 26rpx;
	color: #2563eb;
}
.act-note {
	display: block;
	margin-top: 14rpx;
	font-size: 24rpx;
	line-height: 1.5;
	color: #94a3b8;
}
.act-btns {
	display: flex;
	margin-top: 24rpx;
}
.act-btn {
	flex: 1;
	display: flex;
	align-items: center;
	justify-content: center;
	height: 80rpx;
	margin-left: 20rpx;
	border-radius: 16rpx;
	background: #2b6eff;
}
.act-btn--danger {
	background: #dc2626;
}
.act-btn--ghost {
	margin-left: 0;
	background: #eef2f7;
}
.act-btn--off {
	opacity: 0.5;
}
.act-btn__text {
	font-size: 28rpx;
	font-weight: 600;
	color: #fff;
}
.act-btn__ghost-text {
	font-size: 28rpx;
	color: #334155;
}
.act-doing {
	margin-top: 24rpx;
	text-align: center;
}
.act-doing__text {
	font-size: 27rpx;
	color: #2563eb;
}
.act-settled {
	display: flex;
	align-items: flex-start;
	padding: 12rpx 0;
}
.act-settled__text {
	flex: 1;
	min-width: 0;
	margin-left: 12rpx;
	font-size: 26rpx;
	line-height: 1.5;
	color: #475569;
}
</style>
