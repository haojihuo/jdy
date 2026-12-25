<template>
	<view class="pcl" :class="marks.errors.length ? 'pcl--error' : 'pcl--warning'">
		<view class="pcl-head" @click="emit('toggle')">
			<app-icon :name="marks.errors.length ? 'alert-circle' : 'lightbulb'" :size="32" :color="marks.errors.length ? '#dc2626' : '#b45309'" />
			<view class="pcl-head-body">
				<text class="pcl-title">{{ head.main }}</text>
				<text v-if="head.soft" class="pcl-soft">{{ head.soft }}</text>
			</view>
			<text class="pcl-toggle">{{ open ? '收起' : '展开看看' }}</text>
		</view>
		<text v-if="note" class="pcl-note">{{ note }}</text>
		<template v-if="open">
			<view v-for="sec in sections" :key="sec.level" class="pcl-sec">
				<text class="pcl-sec-title" :class="`pcl-sec-title--${sec.level}`">{{ sec.title }}</text>
				<view v-for="it in sec.items" :key="it.id" class="pcl-item" :class="{ 'pcl-item--on': it.id === activeId }" @click="emit('jump', it)">
					<view class="pcl-tag" :class="`pcl-tag--${sec.level}`">
						<app-icon :name="sec.icon" :size="22" color="#fff" />
						<text class="pcl-tag-text">{{ sec.tag }}</text>
					</view>
					<view class="pcl-body">
						<text class="pcl-where">{{ it.columnName }}{{ it.tabLabel ? ` · ${it.tabLabel}` : '' }}</text>
						<text class="pcl-msg">{{ it.message }}</text>
						<text v-if="it.suggestion" class="pcl-hint">{{ it.suggestion }}</text>
					</view>
					<app-icon class="pcl-arrow" name="chevron-right" :size="28" color="#94a3b8" />
				</view>
				<view v-if="sec.more" class="pcl-more" @click="showAll[sec.level] = true">
					<text class="pcl-more-text">再看 {{ sec.more }} 条</text>
				</view>
			</view>
		</template>
	</view>
</template>

<script setup>
/** 自检问题清单：要改的在前、建议在后。点一条交给父页面跳过去 */
import { computed, reactive } from 'vue'
import { fixHint, headline } from '@/utils/ai/precheck-marks.js'

const SHOWN = 20

const props = defineProps({
	marks: { type: Object, required: true },
	open: { type: Boolean, default: false },
	activeId: { type: String, default: '' },
	note: { type: String, default: '' },
	/** 剩下的错都能先不建 */
	canSkip: { type: Boolean, default: false }
})
const emit = defineEmits(['toggle', 'jump'])

const showAll = reactive({ error: false, warning: false })
const head = computed(() => headline(props.marks, props.canSkip))
const sections = computed(() =>
	[
		{ level: 'error', tag: '要改', icon: 'alert-circle', title: `要改的（${fixHint(props.canSkip)}）`, rows: props.marks.errors },
		{ level: 'warning', tag: '建议', icon: 'lightbulb', title: '建议（不影响发布，可以不改）', rows: props.marks.warnings }
	]
		.filter((s) => s.rows.length)
		.map((s) => {
			const items = showAll[s.level] ? s.rows : s.rows.slice(0, SHOWN)
			return { ...s, items, more: s.rows.length - items.length }
		})
)
</script>

<style scoped>
.pcl {
	margin-top: 14rpx;
	border-radius: 18rpx;
	border: 2rpx solid #fcd34d;
	background: #fffbeb;
	overflow: hidden;
}

.pcl--error {
	border-color: #fca5a5;
	background: #fef2f2;
}

.pcl-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 12rpx;
	min-height: 88rpx;
	padding: 14rpx 18rpx;
	box-sizing: border-box;
}

.pcl-head-body { flex: 1; min-width: 0; }

.pcl-title {
	display: block;
	font-size: 25rpx;
	font-weight: 700;
	color: #92400e;
	line-height: 1.45;
}

.pcl--error .pcl-title { color: #b91c1c; }

.pcl-soft,
.pcl-note {
	display: block;
	font-size: 22rpx;
	color: #92400e;
	line-height: 1.5;
}

.pcl-note { padding: 0 18rpx 14rpx; }

.pcl-toggle {
	font-size: 23rpx;
	color: #2b6eff;
	flex-shrink: 0;
}

.pcl-sec { padding: 0 14rpx 14rpx; }

.pcl-sec-title {
	display: block;
	padding: 6rpx 4rpx 10rpx;
	font-size: 22rpx;
	font-weight: 700;
	color: #92400e;
}

.pcl-sec-title--error { color: #b91c1c; }

.pcl-item {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 12rpx;
	margin-bottom: 10rpx;
	padding: 16rpx 14rpx;
	border-radius: 14rpx;
	border: 2rpx solid transparent;
	background: #fff;
}

.pcl-item--on { border-color: #2b6eff; }

.pcl-tag {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 4rpx;
	padding: 4rpx 10rpx;
	border-radius: 8rpx;
	background: #b45309;
	flex-shrink: 0;
}

.pcl-tag--error { background: #dc2626; }

.pcl-tag-text {
	font-size: 20rpx;
	font-weight: 700;
	color: #fff;
}

.pcl-body { flex: 1; min-width: 0; }

.pcl-where,
.pcl-msg,
.pcl-hint {
	display: block;
	line-height: 1.5;
	word-break: break-word;
	overflow-wrap: anywhere;
}

.pcl-where {
	font-size: 22rpx;
	color: #475569;
	font-weight: 600;
}

.pcl-msg {
	font-size: 25rpx;
	color: #0f172a;
}

.pcl-hint {
	font-size: 22rpx;
	color: #64748b;
}

.pcl-arrow { align-self: center; flex-shrink: 0; }

.pcl-more {
	height: 72rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.pcl-more-text {
	font-size: 24rpx;
	color: #2b6eff;
}
</style>
