<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import RichTextEditor from '../../canvas/rich-text-editor.vue';
import { useRichTextOssUpload } from '../composables/use-rich-text-oss-upload';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'RichTextControl' });

const props = defineProps<{
  field: FieldSchema;

  mode: FormRuntimeMode;

  readonly?: boolean;

  disabled?: boolean;
}>();

const model = defineModel<string | undefined>();

const minHeight = computed(() => {
  const raw = Number(props.field.specialSettings?.minHeight);

  return Number.isFinite(raw) && raw > 0 ? raw : 240;
});

const placeholder = computed(() => {
  const fromSpecial = props.field.specialSettings?.placeholder;
  if (typeof fromSpecial === 'string' && fromSpecial.trim()) {
    return fromSpecial.trim();
  }

  const fromField = (props.field as FieldSchema & { placeholder?: string }).placeholder;
  if (typeof fromField === 'string' && fromField.trim()) {
    return fromField.trim();
  }

  return '请输入内容';
});

const showToolbar = computed(() => {
  if (props.readonly) return false;

  if (props.field.specialSettings?.showToolbar === false) return false;

  return true;
});

const { imageUploadHandler, videoUploadHandler } = useRichTextOssUpload();
</script>

<template>
  <div class="form-runtime-rich-text-control" :data-mode="mode">
    <RichTextEditor
      v-model="model"
      class="form-runtime-rich-text-control__editor"
      :min-height="minHeight"
      :placeholder="placeholder"
      :readonly="readonly"
      :show-toolbar="showToolbar"
      :image-upload-handler="imageUploadHandler"
      :video-upload-handler="videoUploadHandler"
    />
  </div>
</template>

<style scoped lang="scss">
.form-runtime-rich-text-control {
  width: 100%;

  min-width: 0;
}

/* Preview Theme：编辑器边框样式，仅 mode=preview */

.form-runtime-rich-text-control[data-mode='preview'] {
  :deep(.rt-editor) {
    border-color: var(--el-border-color-lighter);

    border-radius: var(--cube-form-control-radius, 8px);

    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
  }
}
</style>
