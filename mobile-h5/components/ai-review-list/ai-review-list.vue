<template>
	<view class="rv">
		<view class="rv-head" @click="review.total && emit('toggle')">
			<app-icon :name="review.total ? 'lightbulb' : 'check'" :size="32" :color="review.total ? '#2b6eff' : '#16a34a'" />
			<view class="rv-head-body">
				<text class="rv-title">{{ review.total ? `检查了一遍，有 ${review.total} 条建议` : '检查了一遍，没有要提醒的' }}</text>
				<text class="rv-soft">不影响发布</text>
			</view>
			<text v-if="review.total" class="rv-toggle">{{ open ? '收起' : '展开看看' }}</text>
		</view>
		<template v-if="open">
			<view v-for="item in shown" :key="item.key" class="rv-item">
				<text class="rv-group">{{ { link: '联动', todo: '发布时先没建的' }[item.group] || '流程' }}</text>
				<text class="rv-text"><text v-if="item.confirm" class="rv-ask">请确认：</text>{{ item.text }}</text>
				<view class="rv-acts">
					<view v-if="item.fix" class="rv-btn rv-btn--main" :class="{ 'rv-btn--off': busy }" @click="onFix(item)">
						<text class="rv-btn-main-text">{{ item.fix.label }}</text>
					</view>
					<view v-if="item.places.length" class="rv-btn" @click="emit('jump', item)">
						<text class="rv-btn-text">去看看</text>
					</view>
					<view class="rv-btn" :class="{ 'rv-btn--off': busy }" @click="!busy && emit('dismiss', item.keys)">
						<text class="rv-btn-text">不用管</text>
					</view>
				</view>
			</view>
			<view v-if="review.items.length > SHOWN" class="rv-more" @click="all = !all">
				<text class="rv-toggle">{{ all ? '只看前 5 条' : `还有 ${review.items.length - SHOWN} 条` }}</text>
			</view>
		</template>
		<view v-if="review.dismissed" class="rv-more" @click="!busy && emit('restore')">
			<text class="rv-toggle">找回「不用管」的 {{ review.dismissed }} 条</text>
		</view>
		<slot />
	</view>
</template>

<script setup>
/** 生成后的检查建议：先列 5 条；程序能改的一键改，要 AI 改的只把话填进输入框 */
import { computed, ref } from 'vue'

const SHOWN = 5

const props = defineProps({
	review: { type: Object, required: true },
	open: { type: Boolean, default: false },
	busy: { type: Boolean, default: false }
})
const emit = defineEmits(['toggle', 'jump', 'fix', 'ask', 'dismiss', 'restore'])

const all = ref(false)
const shown = computed(() => (all.value ? props.review.items : props.review.items.slice(0, SHOWN)))

function onFix(item) {
	if (props.busy) return
	if (item.fix.type === 'program') emit('fix', item)
	else emit('ask', item.fix.ask)
}
</script>

<style scoped>
.rv {
	margin-top: 14rpx;
	border-radius: 18rpx;
	border: 2rpx solid #bfdbfe;
	background: #f5f9ff;
	overflow: hidden;
}

.rv-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 12rpx;
	min-height: 88rpx;
	padding: 14rpx 18rpx;
	box-sizing: border-box;
}

.rv-head-body { flex: 1; min-width: 0; }

.rv-title {
	display: block;
	font-size: 25rpx;
	font-weight: 700;
	color: #1e3a8a;
	line-height: 1.45;
}

.rv-soft {
	display: block;
	font-size: 22rpx;
	color: #475569;
}

.rv-toggle {
	font-size: 23rpx;
	color: #2b6eff;
	flex-shrink: 0;
}

.rv-item {
	margin: 0 14rpx 12rpx;
	padding: 16rpx 14rpx;
	border-radius: 14rpx;
	background: #fff;
}

.rv-group {
	display: block;
	font-size: 21rpx;
	font-weight: 600;
	color: #64748b;
}

.rv-text {
	display: block;
	font-size: 25rpx;
	line-height: 1.55;
	color: #0f172a;
	word-break: break-word;
	overflow-wrap: anywhere;
}

.rv-ask { color: #b45309; }

.rv-acts {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 12rpx;
	margin-top: 12rpx;
}

.rv-btn {
	display: flex;
	align-items: center;
	justify-content: center;
	min-height: 64rpx;
	padding: 0 22rpx;
	border-radius: 12rpx;
	border: 2rpx solid #e2e8f0;
	box-sizing: border-box;
}

.rv-btn--main {
	border-color: #2b6eff;
	background: #eff5ff;
}

.rv-btn--off { opacity: 0.5; }

.rv-btn-text {
	font-size: 23rpx;
	color: #475569;
}

.rv-btn-main-text {
	font-size: 23rpx;
	font-weight: 600;
	color: #2b6eff;
}

.rv-more {
	min-height: 72rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}
</style>
