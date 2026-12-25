<template>
	<view v-if="mark || items.length || hint" class="ext-bar">
		<text v-if="mark" class="ext-bar__mark" :class="{ 'ext-bar__mark--changed': mark === 'changed' }">{{ mark === 'changed' ? '识别后您改过' : '识别填入' }}</text>
		<view v-for="it in items" :key="it.binding.id" class="ext-bar__item">
			<text v-if="!it.state.ok" class="ext-bar__note">{{ it.state.reason }}</text>
			<template v-else>
				<view v-if="it.entry.phase === 'running' || it.entry.phase === 'uploading'" class="ext-bar__run" role="status">
					<view class="ext-bar__spin" />
					<view class="ext-bar__run-main">
						<text class="ext-bar__run-text">{{ it.entry.phase === 'uploading' ? it.entry.text : it.progress || '正在识别，请稍等' }}</text>
						<view v-if="it.percent" class="ext-bar__track"><view class="ext-bar__fill" :style="{ width: `${it.percent}%` }" /></view>
						<text v-if="it.entry.phase === 'running'" class="ext-bar__run-tip">可以接着填别的，也可以直接提交</text>
					</view>
				</view>
				<template v-else>
					<text v-if="it.entry.text" class="ext-bar__state" :class="`ext-bar__state--${it.entry.phase}`" :role="it.entry.phase === 'error' ? 'alert' : 'status'">{{ it.entry.text }}</text>
					<view class="ext-bar__btns">
						<view v-if="it.entry.phase === 'ready'" class="ext-bar__btn ext-bar__btn--main" role="button" @click="host.openCard(it.entry)">去核对</view>
						<view
							class="ext-bar__btn"
							:class="{ 'ext-bar__btn--main': it.entry.phase !== 'ready' && it.entry.phase !== 'done', 'ext-bar__btn--off': waiting }"
							role="button"
							@click="start(it.binding)"
						>{{ waiting ? '等照片传完' : it.again ? '再识别' : it.label }}</view>
						<view v-if="retakable && it.entry.phase !== 'ready'" class="ext-bar__btn" role="button" @click="retake(it.binding)">重拍</view>
					</view>
					<text v-if="it.price" class="ext-bar__note">{{ it.price }}</text>
				</template>
			</template>
		</view>
		<text v-if="hint" class="ext-bar__note">提交前检查只在电脑上做，手机提交不会检查</text>
	</view>
</template>

<script setup>
/**
 * 字段下面的「识别并填写」。字段上没挂扩展时什么都不画、也不发请求；后台没开手机开关（meta.ext.mobile）时也不画。
 * 手机上只有「点按钮」和「拍完自动」两种触发，规则和电脑端共用一份（utils/extension/generated）。
 */
import { computed, inject, onBeforeUnmount, watch } from 'vue'
import { hasUploadingFile } from '@/utils/field/upload-field.js'
import { resolveRuntimeFieldReadonly } from '@/utils/form-runtime/field-visibility.js'
import { EXT_CONTEXT_KEY, EXT_HOST_KEY, isUpload, progressText, urlsOf } from '@/utils/extension/host.js'
import { bindingsOf } from '@/utils/extension/fields.js'
import { buttonText } from '@/utils/extension/names.js'
import { pickAndUpload } from '@/utils/extension/retake.js'

const props = defineProps({
	field: { type: Object, required: true }
})

const host = inject(EXT_HOST_KEY, null)
const context = inject(EXT_CONTEXT_KEY, null)
const uploadScope = inject('runtimeUploadScope', () => ({}))

/** 字段值在哪条记录里：主表是整张表单，明细里是这一行（明细按行号复用组件，删行后会换成别的行） */
const record = computed(() => context?.().record || null)
const bindings = computed(() => (host && record.value && context().editable ? bindingsOf(props.field).filter((b) => !host.pointless(b)) : []))
const shown = computed(() => (host?.on.value ? bindings.value : []).filter((b) => host.stateOf(b)?.shown))
const ctx = () => ({ field: props.field, record: record.value })
const value = computed(() => record.value?.[props.field.id])
const waiting = computed(() => isUpload(props.field) && hasUploadingFile(value.value))
const mark = computed(() => (host?.on.value && record.value ? host.markOf(record.value, props.field.id) : ''))
const hint = computed(() => shown.value.some((b) => b.trigger === 'before_submit'))
const retakable = computed(() => shown.value.length > 0 && !waiting.value && !resolveRuntimeFieldReadonly(props.field) && host.canRetake(ctx()))

const items = computed(() => shown.value.filter((b) => b.trigger === 'button' || b.trigger === 'auto_on_upload').map((binding) => {
	const state = host.stateOf(binding)
	const entry = host.entryOf(ctx(), binding)
	const progress = entry.progress
	const price = state.item?.price?.text || ''
	return {
		binding,
		state,
		entry,
		label: buttonText(binding, state.item?.tool),
		again: entry.phase === 'done' || entry.phase === 'ready',
		progress: progress ? progressText(progress) : '',
		percent: progress?.total ? Math.max(6, Math.round((progress.steps.filter((s) => s.status === 'succeeded').length / progress.total) * 100)) : 0,
		price
	}
}))

// 总开关关着时 load 什么都不做；开了会再走一遍
watch([bindings, () => host?.on.value], ([list]) => list.forEach((b) => host.load(b)), { immediate: true })

function start(binding) {
	if (waiting.value) return
	host.run(ctx(), binding, 'button')
}

function retake(binding) {
	host.retake(ctx(), binding, (field, onStart) => pickAndUpload(field, uploadScope(), onStart))
}

// ---------- 拍完自动识别 ----------

let timer = null

function checkPhotos() {
	clearTimeout(timer)
	timer = null
	if (!bindings.value.length || !isUpload(props.field)) return
	const at = ctx()
	const photo = host.photoStateOf(at)
	const uploading = hasUploadingFile(value.value)
	const urls = urlsOf(value.value)
	// 第一次看到：本来就有的照片不算新拍的
	if (photo.settled === null) photo.settled = uploading ? '' : urls
	if (uploading) {
		photo.armed = true
		return
	}
	if (urls === photo.settled) {
		photo.armed = false
		return
	}
	const fresh = photo.armed && urls !== ''
	Object.assign(photo, { settled: urls, armed: false })
	bindings.value.forEach((b) => host.photoChanged(at, b))
	const auto = fresh && bindings.value.find((b) => b.trigger === 'auto_on_upload')
	if (!auto) return
	// 一次选了几张会一张接一张传，等都传完再认
	timer = setTimeout(async () => {
		timer = null
		await host.centerKnown
		await host.load(auto)
		if (record.value === at.record) host.run(at, auto, 'auto')
	}, 400)
}

watch([record, () => urlsOf(value.value), waiting, bindings], checkPhotos, { immediate: true })

onBeforeUnmount(() => {
	if (!timer) return
	clearTimeout(timer)
	// 刚传完就切走了：记着，回来接着认
	Object.assign(host.photoStateOf(ctx()), { settled: '', armed: true })
})
</script>

<style scoped lang="scss">
.ext-bar {
	margin-top: 16rpx;
	font-size: 26rpx;
	line-height: 1.5;
}

.ext-bar__mark {
	display: inline-block;
	padding: 2rpx 14rpx;
	border-radius: 8rpx;
	background: #ecfdf3;
	color: #1a7f3c;
	font-size: 24rpx;
}

.ext-bar__mark--changed {
	background: #eaf1ff;
	color: #1f5eff;
}

.ext-bar__item + .ext-bar__item {
	margin-top: 20rpx;
}

.ext-bar__btns {
	display: flex;
	flex-wrap: wrap;
	gap: 20rpx;
}

.ext-bar__btn {
	flex: 1 1 auto;
	min-width: 200rpx;
	min-height: 44px;
	padding: 12rpx 28rpx;
	border: 1px solid #c3d5ff;
	border-radius: 50rpx;
	box-sizing: border-box;
	background: #fff;
	color: #1f5eff;
	font-size: 30rpx;
	font-weight: 500;
	display: flex;
	align-items: center;
	justify-content: center;
	text-align: center;
}

.ext-bar__btn--main {
	flex-grow: 2;
	border-color: #2b6eff;
	background: #2b6eff;
	color: #fff;
}

.ext-bar__btn:active {
	opacity: 0.7;
}

.ext-bar__btn--off {
	opacity: 0.55;
}

.ext-bar__state {
	display: block;
	margin-bottom: 14rpx;
	color: #1a7f3c;
}

.ext-bar__state--ready {
	color: #1f5eff;
}

.ext-bar__state--error {
	color: #b45309;
}

.ext-bar__note {
	display: block;
	margin-top: 12rpx;
	color: #6b7280;
	font-size: 24rpx;
}

.ext-bar__run {
	display: flex;
	align-items: flex-start;
	gap: 20rpx;
	padding: 24rpx;
	border-radius: 16rpx;
	background: #f0f5ff;
}

.ext-bar__spin {
	flex-shrink: 0;
	width: 34rpx;
	height: 34rpx;
	margin-top: 2rpx;
	border: 4rpx solid #c3d5ff;
	border-top-color: #2b6eff;
	border-radius: 50%;
	box-sizing: border-box;
	animation: ext-spin 0.9s linear infinite;
}

.ext-bar__run-main {
	flex: 1;
	min-width: 0;
}

.ext-bar__run-text {
	display: block;
	color: #1f2937;
}

.ext-bar__run-tip {
	display: block;
	margin-top: 6rpx;
	color: #6b7280;
	font-size: 24rpx;
}

.ext-bar__track {
	height: 10rpx;
	margin: 12rpx 0 4rpx;
	border-radius: 5rpx;
	background: #d6e2ff;
	overflow: hidden;
}

.ext-bar__fill {
	height: 100%;
	border-radius: 5rpx;
	background: #2b6eff;
	transition: width 0.3s;
}

@keyframes ext-spin {
	to {
		transform: rotate(360deg);
	}
}

@media (prefers-reduced-motion: reduce) {
	.ext-bar__spin {
		animation-duration: 3s;
	}
}
</style>
