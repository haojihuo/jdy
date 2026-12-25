<script setup lang="ts">
import '@wangeditor/editor/dist/css/style.css';
import { computed, nextTick, onBeforeUnmount, onMounted, shallowRef, watch } from 'vue';
import { Editor, Toolbar } from '@wangeditor/editor-for-vue';
import type { IDomEditor } from '@wangeditor/editor';
import { cacheVideoDimensions, getCachedVideoDimensions } from './video-metadata';
import { jdy2SanitizeRichHtml } from '@/utils/jdy2-rich-html'; // jdy2-xa: rich text import（换掉 jdy2-audit: Z-172 import）
import {
  type RichTextImageUploadHandler,
  type RichTextVideoUploadHandler,
  buildRichTextEditorConfig,
} from './rich-text-editor-config';

defineOptions({ name: 'RichTextEditor' });

const modelValue = defineModel<string>({ default: '' });

// jdy2-xa: rich text value —— 编辑器解析内容时会直接执行 <img onerror> 这类脚本，所以只把清理过的内容交给它
// （换掉原来的 jdy2-audit: Z-172 watch：那一版是内容进了编辑器之后才回写，晚了一步）。
// 编辑器自己刚吐出来的内容不再清理：它已经在编辑器里，每次按键都重新解析一遍会卡。
let editorEmitted: string | null = null;
const safeHtml = computed(() =>
  modelValue.value === editorEmitted ? editorEmitted : jdy2SanitizeRichHtml(modelValue.value),
);
function handleEditorUpdate(html: string): void {
  editorEmitted = html;
  modelValue.value = html;
}

const props = defineProps<{
  minHeight?: number;
  readonly?: boolean;
  placeholder?: string;
  showToolbar?: boolean;
  imageUploadHandler?: RichTextImageUploadHandler;
  videoUploadHandler?: RichTextVideoUploadHandler;
}>();

const editorRef = shallowRef<IDomEditor | null>(null);
const editorRoot = shallowRef<HTMLElement | null>(null);
const videoWarnings = shallowRef<Array<{ video: HTMLVideoElement; message: string; url: string }>>(
  [],
);
const videoSizes = shallowRef<Array<{ video: HTMLVideoElement; width: number; height: number }>>(
  [],
);
let mediaObserver: MutationObserver | undefined;
const preparedVideoSources = new WeakMap<HTMLVideoElement, string>();

function getVideoSource(video: HTMLVideoElement): string {
  return video.currentSrc || video.src || video.querySelector('source')?.src || '';
}

function inspectVideo(event: Event): void {
  const video = event.target;
  if (!(video instanceof HTMLVideoElement)) return;
  updateVideoState(video, event.type);
}

function updateVideoState(video: HTMLVideoElement, eventType: string): void {
  if (video.videoWidth > 0 && video.videoHeight > 0) {
    cacheVideoDimensions(getVideoSource(video), {
      width: video.videoWidth,
      height: video.videoHeight,
    });
    const configured = getConfiguredVideoDimensions(video);
    applyVideoDimensions(video, {
      width: configured?.width || video.videoWidth,
      height: configured?.height || video.videoHeight,
      configured: Boolean(configured),
    });
  }
  const sizes = videoSizes.value.filter((item) => item.video !== video);
  videoSizes.value =
    video.videoWidth > 0 && video.videoHeight > 0 && eventType !== 'loadstart'
      ? [...sizes, { video, width: video.videoWidth, height: video.videoHeight }]
      : sizes;
  const remaining = videoWarnings.value.filter((item) => item.video !== video);
  let message = '';
  if (eventType === 'error' && video.error?.code !== 1) {
    message = '视频加载或解码失败，请检查文件地址或尝试其他浏览器。';
  } else if (eventType !== 'loadstart' && !video.videoWidth && !video.videoHeight) {
    message = '未识别到视频画面，当前浏览器可能不支持该视频编码。';
  }
  const src = getVideoSource(video);
  // 原文件入口只允许网页或本地上传生成的地址。
  const url = /^(https?:|blob:)/i.test(src) ? src : '';
  videoWarnings.value = message ? [...remaining, { video, message, url }] : remaining;
}

function getConfiguredVideoDimensions(
  video: HTMLVideoElement,
): { width: number; height: number } | undefined {
  const source = video.querySelector('source')?.src || video.src;
  const node = editorRef.value
    ?.getElemsByType('video')
    .find((item) => (item as { src?: string }).src === source) as
    | { width?: string; height?: string }
    | undefined;
  const width = Number(node?.width || video.getAttribute('width'));
  const height = Number(node?.height || video.getAttribute('height'));
  return Number.isFinite(width) && width > 0 && Number.isFinite(height) && height > 0
    ? { width, height }
    : undefined;
}

function applyVideoDimensions(
  video: HTMLVideoElement,
  size: { width: number; height: number; configured?: boolean },
): void {
  const { width, height, configured = false } = size;
  video.style.aspectRatio = `${width} / ${height}`;
  // 手动设置的尺寸优先，不再被自动适配的视口高度上限覆盖。
  video.style.width = configured
    ? `${width}px`
    : `min(${width}px, calc(min(55vh, 560px) * ${width / height}))`;
  video.style.maxHeight = configured ? 'none' : '';
}

function prepareVideos(): void {
  const root = editorRoot.value;
  if (!root) return;
  videoSizes.value = videoSizes.value.filter((item) => root.contains(item.video));
  videoWarnings.value = videoWarnings.value.filter((item) => root.contains(item.video));
  root.querySelectorAll('video').forEach((video) => {
    // 新上传的视频已将宽高保存到 HTML，元数据未返回也能先恢复正确比例。
    const source = video.querySelector('source')?.src || video.src;
    const cached = getCachedVideoDimensions(source);
    const configured = getConfiguredVideoDimensions(video);
    const dimensions = configured || cached;
    if (dimensions) {
      applyVideoDimensions(video, {
        width: dimensions.width,
        height: dimensions.height,
        configured: Boolean(configured),
      });
    }
    // 读取元数据即可确定宽高，不自动播放，也不强制下载完整视频。
    if (video.preload !== 'metadata') video.preload = 'metadata';
    // 编辑器将地址放在子级 source 中；初始资源选择未启动时显式触发一次。
    // 按元素和地址去重，避免输入正文或打开工具栏时重载、打断播放。
    if (source && preparedVideoSources.get(video) !== source) {
      preparedVideoSources.set(video, source);
      if (video.readyState === 0 && (video.networkState === 0 || video.networkState === 3)) {
        video.load();
      }
    }
    if (
      video.readyState >= 1 &&
      !videoSizes.value.some((item) => item.video === video) &&
      !videoWarnings.value.some((item) => item.video === video)
    ) {
      updateVideoState(video, video.error ? 'error' : 'loadedmetadata');
    }
  });
}

onMounted(() => {
  mediaObserver = new MutationObserver(prepareVideos);
  if (editorRoot.value) {
    mediaObserver.observe(editorRoot.value, {
      childList: true,
      subtree: true,
      attributes: true,
      attributeFilter: ['src', 'width', 'height'],
    });
  }
  prepareVideos();
});

watch(modelValue, async () => {
  await nextTick();
  prepareVideos();
});

const minHeightPx = computed(() => {
  const v = Number(props.minHeight ?? 240);
  return Number.isFinite(v) ? Math.max(160, v) : 240;
});

const toolbarConfig = computed(() => ({}));
const editorConfig = computed(() =>
  buildRichTextEditorConfig({
    placeholder: props.placeholder,
    readonly: props.readonly,
    imageUploadHandler: props.imageUploadHandler,
    videoUploadHandler: props.videoUploadHandler,
    getEditor: () => editorRef.value,
  }),
);

function normalizeEditorHtml(html: string | undefined | null): string {
  const raw = String(html ?? '').trim();
  if (!raw || raw === '<p><br></p>' || raw === '<p></p>') return '';
  return raw;
}

function handleCreated(editor: IDomEditor) {
  editorRef.value = editor;
  // jdy2-xa: rich text paste —— 从别的网页复制来的内容也先清理（编辑器粘贴时同样直接解析原文）
  const insertHtml = editor.dangerouslyInsertHtml.bind(editor);
  editor.dangerouslyInsertHtml = (html: string, isRecursive?: boolean) =>
    insertHtml(isRecursive ? html : jdy2SanitizeRichHtml(html), isRecursive);
  // 创建时若父级已是空值，确保编辑器不残留上一次实例的内容
  const next = normalizeEditorHtml(modelValue.value);
  if (!next && normalizeEditorHtml(editor.getHtml())) {
    editor.clear();
  }
}

/** 外部 v-model 被清空/替换时，同步到编辑器内部 HTML（wangEditor 对外部置空不一定自动清空） */
// jdy2-xa: rich text sync —— 外部换内容时，同样只用清理过的
watch(safeHtml, (next) => {
  const editor = editorRef.value;
  if (!editor) return;
  const nextHtml = normalizeEditorHtml(next);
  const currentHtml = normalizeEditorHtml(editor.getHtml());
  if (nextHtml === currentHtml) return;
  if (!nextHtml) {
    editor.clear();
    return;
  }
  editor.setHtml(String(next ?? ''));
});

onBeforeUnmount(() => {
  mediaObserver?.disconnect();
  const editor = editorRef.value;
  if (editor) editor.destroy();
  editorRef.value = null;
});
</script>

<template>
  <div
    ref="editorRoot"
    class="rt-editor"
    :style="{ minHeight: `${minHeightPx}px` }"
    @loadstart.capture="inspectVideo"
    @loadedmetadata.capture="inspectVideo"
    @loadeddata.capture="inspectVideo"
    @resize.capture="inspectVideo"
    @error.capture="inspectVideo"
  >
    <!-- 仅在编辑器实例就绪后挂载 Toolbar，避免 @wangeditor Toolbar 在 editor 已就绪但 selector ref 尚未就绪时提前 return，导致 createToolbar 永远不执行、工具栏空白 -->
    <Toolbar
      v-if="editorRef && props.showToolbar !== false"
      class="rt-editor__toolbar"
      :editor="editorRef"
      :default-config="toolbarConfig"
    />
    <Editor
      :model-value="safeHtml"
      class="rt-editor__editor"
      @update:model-value="handleEditorUpdate"
      :default-config="editorConfig"
      @on-created="handleCreated"
    />
    <div v-if="videoWarnings.length" class="rt-editor__video-warnings" role="status">
      <div v-for="(warning, index) in videoWarnings" :key="index">
        {{ warning.message }}
        <a v-if="warning.url" :href="warning.url" target="_blank" rel="noopener noreferrer">
          打开原文件
        </a>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.rt-editor {
  border: 1px solid var(--el-border-color);
  border-radius: 12px;
  // 工具栏的链接、视频等面板会超出编辑器高度，不能在此裁剪。
  overflow: visible;
  background: #fff;
  display: flex;
  flex-direction: column;
}

.rt-editor__toolbar {
  border-bottom: 1px solid var(--el-border-color);
  border-radius: 12px 12px 0 0;
}

.rt-editor__editor {
  flex: 1;
  min-height: 0;
}

.rt-editor__video-warnings {
  margin: 8px 12px 12px;
  padding: 10px 12px;
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 1.6;

  a {
    margin-left: 8px;
    color: var(--el-color-primary);
  }
}

// 隔离表单项继承的行高，让占位文字和正文使用相同的文字基线。
.rt-editor :deep(.w-e-text-container) {
  line-height: 1.6;
  border-radius: 0 0 12px 12px;
}

.rt-editor :deep(.w-e-text-placeholder) {
  top: 16px; // 正文上边框 1px + 首段上外边距 15px
  line-height: 1.6;
  font-style: normal;
}

// 插入视频等浮层默认层级很低，会被后面的标签页盖住底部按钮。
.rt-editor :deep(.w-e-modal),
.rt-editor :deep(.w-e-drop-panel) {
  z-index: 30;
  background-color: #fff;
}

.rt-editor :deep(.w-e-text-container .w-e-modal) {
  padding: 16px 15px 4px;
}

// 视频外层默认铺满编辑区，并带一块比画面更大的格子底。收成视频本身的尺寸。
.rt-editor :deep(.w-e-textarea-video-container) {
  width: fit-content;
  max-width: 100%;
  margin: 10px 0;
  padding: 0;
  border: 0;
  border-radius: 0;
  background: none;
  line-height: 0;
}

.rt-editor :deep(.w-e-textarea-video-container video),
.rt-editor :deep(.w-e-textarea-video-container iframe) {
  display: block;
  max-width: 100%;
  height: auto;
}

// 宽度、高度同时按比例约束，避免竖屏视频原始高度撑出弹框。
// 仅作用于原生视频，iframe 沿用已有尺寸规则。
.rt-editor :deep(.w-e-textarea-video-container video) {
  width: auto;
  height: auto;
  max-height: min(55vh, 560px);
  object-fit: contain;
}

// 表格在编辑和只读查看中使用相同的细网格，保留编辑器的列宽拖拽命中区。
.rt-editor :deep(.w-e-text-container [data-slate-editor]) {
  .table-container {
    margin: 16px 0;
    padding: 0;
    border: 0;
    border-radius: 6px;
  }

  table {
    border-collapse: collapse;
    border-color: #dfe5ee;
  }

  table td,
  table th {
    // wangEditor 为可拖拽表头内联设置 3px 右边框，仅覆盖其宽度。
    border: 1px solid #dfe5ee;
    border-right-width: 1px !important;
    padding: 9px 12px;
    line-height: 1.6;
    vertical-align: middle;
  }

  table th {
    background-color: #f5f7fb;
    font-weight: 600;
  }

  table td p,
  table th p {
    margin: 0;
  }

  &[contenteditable='true'] table th[style*='col-resize'],
  &[contenteditable='true'] table td[style*='col-resize'] {
    border-right-color: var(--el-color-primary);
  }
}
</style>
