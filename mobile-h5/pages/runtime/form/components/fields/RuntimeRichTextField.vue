<template>
	<view class="rich-field">
		<view v-if="!readonly && platformCapability.tip" class="rich-field__platform-tip">
			<text class="rich-field__platform-tip-text">{{ platformCapability.tip }}</text>
		</view>

		<!-- #ifdef H5 -->
		<RuntimeRichTextWangEditor
			v-if="!readonly"
			:model-value="modelValue"
			:min-height="settings.minHeight"
			:placeholder="settings.placeholder"
			:resolve-biz-id="resolveRichTextBizId"
			@update:model-value="emitHtml"
		/>
		<RuntimeRichTextWangEditor
			v-else
			:model-value="modelValue"
			:min-height="settings.minHeight"
			readonly
			:show-toolbar="false"
		/>
		<!-- #endif -->

		<!-- #ifdef MP-WEIXIN || APP-PLUS -->
		<view v-if="!readonly" class="rich-field__toolbar">
			<text class="rich-field__tool-btn" @click="insertImage">插入图片</text>
		</view>
		<editor
			v-if="!readonly"
			:id="editorId"
			class="rich-field__editor-native runtime-control-box"
			:style="editorStyle"
			:placeholder="settings.placeholder"
			@ready="onEditorReady"
			@input="onEditorInput"
		/>
		<!-- #endif -->

		<!-- #ifndef H5 || MP-WEIXIN || APP-PLUS -->
		<view
			v-if="!readonly"
			class="runtime-control-box runtime-control-box--textarea rich-field__editor"
			:style="editorStyle"
		>
			<textarea
				:value="modelValue || ''"
				class="rich-field__textarea"
				:placeholder="settings.placeholder"
				placeholder-class="runtime-input__placeholder"
				:style="editorStyle"
				@input="onTextareaInput"
			/>
		</view>
		<!-- #endif -->

		<!-- #ifndef H5 -->
		<view
			v-if="readonly"
			class="runtime-readonly runtime-control-box runtime-control-box--readonly runtime-control-box--textarea-readonly runtime-readonly--multiline rich-field__readonly"
			:style="editorStyle"
		>
			<rich-text v-if="hasHtml" :nodes="safeHtml" />
			<text v-else>—</text>
		</view>
		<!-- #endif -->
	</view>
</template>

<script setup>
import { computed, watch, getCurrentInstance, nextTick, inject } from 'vue'
import { uploadOssFile } from '@/api/oss.js'
import {
	getRichTextSpecialSettings,
	getRichTextPlatformCapability,
	stripRichTextHtml
} from '@/utils/field/rich-text-field.js'
import { validateUploadFileBeforeAdd } from '@/utils/field/upload-field.js'
import { sanitizeRichHtml } from '@/utils/core/safe-url.js'
// #ifdef H5
import RuntimeRichTextWangEditor from './RuntimeRichTextWangEditor.vue'
// #endif

const RICH_TEXT_IMAGE_MAX_MB = 20
const RICH_TEXT_IMAGE_TYPES = '.jpg,.jpeg,.png,.gif,.webp'

const props = defineProps({
	field: {
		type: Object,
		required: true
	},
	modelValue: {
		type: String,
		default: ''
	},
	readonly: {
		type: Boolean,
		default: false
	}
})

const emit = defineEmits(['update:modelValue'])

const runtimeUploadScope = inject('runtimeUploadScope', () => ({ systemId: '', columnId: '' }))

const instance = getCurrentInstance()
const editorId = `rich-editor-${props.field?.id || 'default'}`
let editorCtx = null
let syncingFromModel = false

const settings = computed(() => getRichTextSpecialSettings(props.field))
const platformCapability = computed(() => getRichTextPlatformCapability())

const editorStyle = computed(() => ({
	minHeight: `${settings.value.minHeight}px`
}))

const hasHtml = computed(() => stripRichTextHtml(props.modelValue) !== '')
// 只读回显前先过滤（XS / RS P1-H3）：数据可能来自别人（含公开表单的匿名填写者），不能原样交给 rich-text / 编辑器
const safeHtml = computed(() => sanitizeRichHtml(props.modelValue))

function emitHtml(html) {
	emit('update:modelValue', html || '')
}

function onTextareaInput(e) {
	emitHtml(e.detail.value)
}

function onEditorInput(e) {
	if (syncingFromModel) return
	emitHtml(e.detail.html || '')
}

function onEditorReady() {
	// #ifdef MP-WEIXIN || APP-PLUS
	uni.createSelectorQuery()
		.in(instance.proxy)
		.select(`#${editorId}`)
		.context((res) => {
			editorCtx = res.context
			syncEditorHtml(props.modelValue)
		})
		.exec()
	// #endif
}

function syncEditorHtml(html) {
	if (!editorCtx || props.readonly) return
	const next = sanitizeRichHtml(html || '')
	syncingFromModel = true
	editorCtx.setContents({
		html: next,
		success: () => {
			syncingFromModel = false
		},
		fail: () => {
			syncingFromModel = false
		}
	})
}

watch(
	() => props.modelValue,
	(val) => {
		if (props.readonly || !editorCtx) return
		nextTick(() => syncEditorHtml(val))
	}
)

function resolveRichTextBizId(tag = 'richtext-image') {
	const scope = typeof runtimeUploadScope === 'function' ? runtimeUploadScope() : runtimeUploadScope
	const parts = [scope?.systemId, scope?.columnId, tag]
		.map((part) => (part === null || part === undefined ? '' : String(part).trim()))
		.filter(Boolean)
	return parts.join('-') || tag
}

async function insertImage() {
	if (props.readonly || !editorCtx) return
	uni.chooseImage({
		count: 1,
		sizeType: ['compressed', 'original'],
		sourceType: ['album', 'camera'],
		success: async (res) => {
			const path = res.tempFilePaths?.[0]
			if (!path) return
			try {
				const fileName = path.split('/').pop() || 'image.jpg'
				const meta = res.tempFiles?.[0]
				const check = validateUploadFileBeforeAdd({
					fileName,
					fileSize: meta?.size || 0,
					currentCount: 0,
					maxCount: 1,
					maxSizeMB: RICH_TEXT_IMAGE_MAX_MB,
					allowedTypes: RICH_TEXT_IMAGE_TYPES,
					unit: '张'
				})
				if (!check.allowed) {
					uni.showToast({ title: check.message, icon: 'none' })
					return
				}
				uni.showLoading({ title: '上传中', mask: true })
				const uploaded = await uploadOssFile(meta?.file || path, {
					fileName,
					bizId: resolveRichTextBizId('richtext-image')
				})
				editorCtx.insertImage({
					src: uploaded.url,
					alt: fileName,
					width: '100%'
				})
			} catch (e) {
				uni.showToast({ title: e?.message || '图片上传失败', icon: 'none' })
			} finally {
				uni.hideLoading()
			}
		}
	})
}
</script>

<style scoped lang="scss">
.rich-field {
	width: 100%;
	box-sizing: border-box;
}

.rich-field__platform-tip {
	margin-bottom: 12rpx;
	padding: 16rpx 20rpx;
	background: #fff7e8;
	border-radius: 8rpx;
	box-sizing: border-box;
}

.rich-field__platform-tip-text {
	font-size: 24rpx;
	color: #ed6a0c;
	line-height: 1.5;
}

.rich-field__toolbar {
	display: flex;
	justify-content: flex-end;
	margin-bottom: 8rpx;
}

.rich-field__tool-btn {
	font-size: 24rpx;
	color: #1989fa;
	padding: 8rpx 0;
}

.rich-field__editor-native {
	width: 100%;
	box-sizing: border-box;
	padding: 12rpx 16rpx;
	background: #fff;
}

.rich-field__editor,
.rich-field__readonly {
	box-sizing: border-box;
}

.rich-field__textarea {
	width: 100%;
	min-height: inherit;
	font-size: 28rpx;
	line-height: 1.6;
	color: #1f2937;
	box-sizing: border-box;
}
</style>
