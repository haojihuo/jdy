<script setup lang="ts">
import { computed } from 'vue';
import type { UploadFiles } from 'element-plus';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import type { FormRuntimeMode, RuntimeFileItem } from '../types';
import { useRuntimeFileUpload } from '../composables/use-runtime-file-upload';
import {
  formatRuntimeFileSize,
  resolveRuntimeAttachmentAllowedTypes,
  resolveRuntimeUploadMaxCount,
  resolveRuntimeUploadMaxSizeMB,
  resolveRuntimeUploadTipText,
  runtimeFilesToUploadFiles,
} from '../utils/upload-file';

defineOptions({ name: 'AttachmentControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<RuntimeFileItem[] | undefined>();

const uploadLocked = computed(() => props.readonly === true || props.disabled === true);

const maxCount = computed(() => resolveRuntimeUploadMaxCount(props.field.specialSettings, 9));

const maxSizeMB = computed(() => resolveRuntimeUploadMaxSizeMB(props.field.specialSettings, 20));

const accept = computed(() =>
  resolveRuntimeAttachmentAllowedTypes(props.field.specialSettings?.allowedTypes),
);

const { onUploadChange, onUploadRemove, uploadProgress } = useRuntimeFileUpload({
  model,
  locked: uploadLocked,
  previewUrl: false,
  bizTag: 'attachment',
  maxSizeMB,
  maxCount,
  allowedTypes: accept,
});

const buttonText = computed(() => {
  const raw = props.field.specialSettings?.buttonText;
  return typeof raw === 'string' && raw.trim() ? raw.trim() : '上传附件';
});

const uploadTip = computed(() =>
  resolveRuntimeUploadTipText({
    specialSettings: props.field.specialSettings,
    maxCount: maxCount.value,
    maxSizeMB: maxSizeMB.value,
    unit: '个',
  }),
);

const uploadElFileList = computed(() =>
  runtimeFilesToUploadFiles(model.value, uploadProgress.value),
);

const displayFiles = computed(() => (Array.isArray(model.value) ? model.value : []));

function handleUploadChange(_file: unknown, uploadFiles: UploadFiles) {
  onUploadChange(uploadFiles);
}
</script>

<template>
  <div class="form-runtime-attachment-control" :data-mode="mode">
    <ElUpload
      v-if="!uploadLocked"
      class="form-runtime-attachment-control__upload"
      list-type="text"
      multiple
      :auto-upload="false"
      :disabled="uploadLocked"
      :accept="accept"
      :file-list="uploadElFileList"
      :on-remove="onUploadRemove"
      @change="handleUploadChange"
    >
      <ElButton type="primary" :disabled="uploadLocked">{{ buttonText }}</ElButton>
      <template #tip>
        <span class="form-runtime-attachment-control__tip">{{ uploadTip }}</span>
      </template>
    </ElUpload>

    <ul v-else class="form-runtime-attachment-control__readonly-list">
      <li v-if="!displayFiles.length" class="form-runtime-attachment-control__readonly-empty">
        暂无附件
      </li>
      <li
        v-for="file in displayFiles"
        :key="file.uid"
        class="form-runtime-attachment-control__readonly-item"
      >
        <span class="form-runtime-attachment-control__name">{{ file.name }}</span>
        <span class="form-runtime-attachment-control__size">
          {{ formatRuntimeFileSize(file.size) }}
        </span>
      </li>
    </ul>
  </div>
</template>

<style scoped lang="scss">
.form-runtime-attachment-control {
  width: 100%;
  min-width: 0;
}

.form-runtime-attachment-control__upload {
  width: 100%;
}

.form-runtime-attachment-control__upload :deep(.el-upload-list) {
  margin-top: 8px;
}

.form-runtime-attachment-control__tip {
  display: block;
  margin-top: 6px;
  font-size: 12px;
  line-height: 1.45;
  color: var(--el-text-color-secondary);
}

.form-runtime-attachment-control__readonly-list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.form-runtime-attachment-control__readonly-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 8px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
  font-size: 13px;
}

.form-runtime-attachment-control__readonly-item:last-child {
  border-bottom: none;
}

.form-runtime-attachment-control__name {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-primary);
}

.form-runtime-attachment-control__size {
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.form-runtime-attachment-control__readonly-empty {
  padding: 8px 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

/* Preview Theme：field.readonly 只读列表边框，仅 mode=preview */
.form-runtime-attachment-control[data-mode='preview'] {
  .form-runtime-attachment-control__readonly-list {
    box-sizing: border-box;
    padding: 8px 12px;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: var(--cube-form-control-radius, 8px);
    background: var(--el-fill-color-blank, #fff);
  }

  .form-runtime-attachment-control__readonly-item {
    padding: 10px 0;
  }
}
</style>
