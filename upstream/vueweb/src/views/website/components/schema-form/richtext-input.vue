<script setup lang="ts">
import '@wangeditor/editor/dist/css/style.css';
import { computed, onBeforeUnmount, shallowRef } from 'vue';
import { Editor, Toolbar } from '@wangeditor/editor-for-vue';
import type { IDomEditor } from '@wangeditor/editor';
import { jdy2SanitizeRichHtml } from '@/utils/jdy2-rich-html';

/**
 * 企业官网 S3：区块参数里的富文本（format / x-widget = richtext）。
 * 工具栏只留白名单能表达的格式（段落、加粗、斜体、下划线、列表、链接、标题），不给图片 / 视频 / 代码 / 表格；
 * 存的是 HTML，site-service 保存时按白名单标签再过滤一遍（H7），前端不是最后一道。
 */
defineOptions({ name: 'WebsiteRichtextInput' });

const model = defineModel<string>({ default: '' });
const props = withDefaults(defineProps<{ placeholder?: string; minHeight?: number }>(), { placeholder: '', minHeight: 140 });

// 编辑器解析内容时会直接执行内容里的脚本，所以只把清理过的内容交给它；它自己刚吐出来的不再清理，免得每次按键都解析一遍
let editorEmitted: string | null = null;
const safeHtml = computed(() => (model.value === editorEmitted ? editorEmitted : jdy2SanitizeRichHtml(model.value)));
function handleEditorUpdate(html: string): void {
  editorEmitted = html;
  model.value = html;
}

const editorRef = shallowRef<IDomEditor | null>(null);

const toolbarConfig = {
  toolbarKeys: ['headerSelect', 'bold', 'italic', 'underline', '|', 'bulletedList', 'numberedList', '|', 'insertLink', 'clearStyle', 'undo', 'redo'],
};
const editorConfig = { placeholder: props.placeholder || '请输入内容', MENU_CONF: {} };

function handleCreated(editor: IDomEditor): void {
  editorRef.value = editor;
  // 从别的网页粘贴来的内容也先清理
  const insertHtml = editor.dangerouslyInsertHtml.bind(editor);
  editor.dangerouslyInsertHtml = (html: string, isRecursive?: boolean) =>
    insertHtml(isRecursive ? html : jdy2SanitizeRichHtml(html), isRecursive);
}

onBeforeUnmount(() => {
  editorRef.value?.destroy();
  editorRef.value = null;
});
</script>

<template>
  <div class="wrt">
    <Toolbar v-if="editorRef" class="wrt__toolbar" :editor="editorRef" :default-config="toolbarConfig" mode="simple" />
    <Editor
      :model-value="safeHtml"
      class="wrt__editor"
      :style="{ minHeight: `${props.minHeight}px` }"
      :default-config="editorConfig"
      mode="simple"
      @update:model-value="handleEditorUpdate"
      @on-created="handleCreated"
    />
  </div>
</template>

<style scoped lang="scss">
.wrt {
  width: 100%;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  overflow: hidden;
}
.wrt__toolbar {
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.wrt__editor {
  overflow-y: auto;
  max-height: 320px;
}
</style>
