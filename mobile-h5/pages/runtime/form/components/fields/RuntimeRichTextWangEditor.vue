<template>
	<view class="rt-editor" :style="{ minHeight: `${minHeightPx}px` }">
		<Toolbar
			v-if="editorRef && showToolbar"
			class="rt-editor__toolbar"
			:editor="editorRef"
			:default-config="toolbarConfig"
		/>
		<Editor
			v-model="htmlValue"
			class="rt-editor__editor"
			:default-config="editorConfig"
			@on-created="handleCreated"
		/>
	</view>
</template>

<script setup>
import { computed, onBeforeUnmount, shallowRef, watch } from 'vue'
import { Editor, Toolbar } from '@wangeditor/editor-for-vue'
import '@wangeditor/editor/dist/css/style.css'
import {
	buildRichTextEditorConfig,
	normalizeRichTextEditorHtml
} from '@/utils/field/rich-text-editor-config.js'
import { createRichTextOssUploadHandlers } from '@/utils/field/rich-text-oss-upload.js'
import { sanitizeRichHtml } from '@/utils/core/safe-url.js'

const props = defineProps({
	modelValue: {
		type: String,
		default: ''
	},
	minHeight: {
		type: Number,
		default: 240
	},
	placeholder: {
		type: String,
		default: '请输入内容'
	},
	readonly: {
		type: Boolean,
		default: false
	},
	showToolbar: {
		type: Boolean,
		default: true
	},
	resolveBizId: {
		type: Function,
		default: (tag) => tag
	}
})

const emit = defineEmits(['update:modelValue'])

const editorRef = shallowRef(null)
// 交给编辑器（v-model 初值、setHtml）之前一律先过滤（XS / RS P1-H3）：wangEditor 的 setHtml 会保留 iframe / javascript: 链接等。
// 没有可疑内容时 sanitizeRichHtml 原样返回，不会让编辑器来回触发更新。
// 编辑器自己刚吐出来的内容不再清理：它已经在编辑器里，每次按键都重新解析一遍会卡。
let editorEmitted = null
const htmlValue = computed({
	get: () => {
		const val = props.modelValue || ''
		return val === editorEmitted ? val : sanitizeRichHtml(val)
	},
	set: (val) => {
		editorEmitted = val || ''
		emit('update:modelValue', editorEmitted)
	}
})

const minHeightPx = computed(() => {
	const v = Number(props.minHeight ?? 240)
	return Number.isFinite(v) ? Math.max(160, v) : 240
})

const toolbarConfig = computed(() => ({}))

const uploadHandlers = computed(() => createRichTextOssUploadHandlers(props.resolveBizId))

const editorConfig = computed(() =>
	buildRichTextEditorConfig({
		placeholder: props.placeholder,
		readonly: props.readonly,
		imageUploadHandler: uploadHandlers.value.imageUploadHandler,
		videoUploadHandler: uploadHandlers.value.videoUploadHandler
	})
)

function handleCreated(editor) {
	editorRef.value = editor
	// 从别的网页复制来的内容也先清理（编辑器粘贴时同样直接解析原文）
	const insertHtml = editor.dangerouslyInsertHtml.bind(editor)
	editor.dangerouslyInsertHtml = (html, isRecursive) =>
		insertHtml(isRecursive ? html : sanitizeRichHtml(html), isRecursive)
	const next = normalizeRichTextEditorHtml(htmlValue.value)
	if (!next && normalizeRichTextEditorHtml(editor.getHtml())) {
		editor.clear()
	}
}

watch(
	htmlValue,
	(safe) => {
		const editor = editorRef.value
		if (!editor) return
		const nextHtml = normalizeRichTextEditorHtml(safe)
		const currentHtml = normalizeRichTextEditorHtml(editor.getHtml())
		if (nextHtml === currentHtml) return
		if (!nextHtml) {
			editor.clear()
			return
		}
		editor.setHtml(safe)
	}
)

onBeforeUnmount(() => {
	const editor = editorRef.value
	if (editor) editor.destroy()
	editorRef.value = null
})
</script>

<style scoped lang="scss">
.rt-editor {
	border: 1rpx solid #e5e7eb;
	border-radius: 12rpx;
	overflow: hidden;
	background: #fff;
	display: flex;
	flex-direction: column;
	width: 100%;
	box-sizing: border-box;
}

.rt-editor__toolbar {
	border-bottom: 1rpx solid #e5e7eb;
	flex-shrink: 0;
	overflow-x: auto;
	-webkit-overflow-scrolling: touch;
}

.rt-editor__editor {
	flex: 1;
	min-height: 0;
	overflow: hidden;
}
</style>
