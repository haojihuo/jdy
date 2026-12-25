<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import type { UploadFile, UploadFiles } from 'element-plus';
import { Picture } from '@element-plus/icons-vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import type { FormRuntimeMode, RuntimeFileItem } from '../types';
import { useRuntimeFileUpload } from '../composables/use-runtime-file-upload';
import { RUNTIME_DIALOG_FIELDS_KEY } from '../context';
import {
  formatRuntimeFileSize,
  resolveRuntimeUploadMaxCount,
  resolveRuntimeUploadMaxSizeMB,
  resolveRuntimeUploadTipText,
  runtimeFilesToUploadFiles,
} from '../utils/upload-file';

/** 子表单元格内最多平铺的缩略图数量，超出的以 +N 收起 */
const CELL_THUMB_LIMIT = 3;

defineOptions({ name: 'ImageUploadControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<RuntimeFileItem[] | undefined>();

const uploadLocked = computed(() => props.readonly === true || props.disabled === true);

const isListMode = computed(() => props.field.specialSettings?.displayMode === 'list');

const listType = computed(() => (isListMode.value ? 'text' : 'picture-card'));

const maxCount = computed(() => resolveRuntimeUploadMaxCount(props.field.specialSettings, 9));

const maxSizeMB = computed(() => resolveRuntimeUploadMaxSizeMB(props.field.specialSettings, 10));

const { onUploadChange, onUploadRemove, uploadProgress } = useRuntimeFileUpload({
  model,
  locked: uploadLocked,
  previewUrl: true,
  bizTag: 'image',
  maxSizeMB,
  maxCount,
});

const accept = computed(() => {
  const raw = props.field.specialSettings?.allowedTypes;
  return typeof raw === 'string' ? raw : '.jpg,.jpeg,.png,.gif,.webp';
});

const buttonText = computed(() => {
  const raw = props.field.specialSettings?.buttonText;
  return typeof raw === 'string' && raw.trim() ? raw.trim() : '上传图片';
});

const uploadTip = computed(() =>
  resolveRuntimeUploadTipText({
    specialSettings: props.field.specialSettings,
    maxCount: maxCount.value,
    maxSizeMB: maxSizeMB.value,
    unit: '张',
  }),
);

const uploadElFileList = computed(() =>
  runtimeFilesToUploadFiles(model.value, uploadProgress.value),
);

const displayFiles = computed(() => (Array.isArray(model.value) ? model.value : []));

const previewSrcList = computed(() =>
  displayFiles.value
    .map((file) => file.url)
    .filter((url): url is string => typeof url === 'string' && url.length > 0),
);

const imageViewerVisible = ref(false);
const imageViewerIndex = ref(0);

/** picture-card 列表的放大图标只发 on-preview，不接回调则点击无反应 */
function onUploadPreview(uploadFile: UploadFile): void {
  const url = typeof uploadFile.url === 'string' ? uploadFile.url : '';
  if (!url) return;
  const index = previewSrcList.value.indexOf(url);
  imageViewerIndex.value = index >= 0 ? index : 0;
  imageViewerVisible.value = true;
}

const runtimeDialogFieldsCtx = inject(RUNTIME_DIALOG_FIELDS_KEY, null);

/**
 * 子表行内改用紧凑单元格：格内只留缩略图条与触发按钮，
 * 完整上传面板收进浮层，避免图片卡按列宽换行把整行撑高。
 */
const isSubformCell = computed(
  () => runtimeDialogFieldsCtx?.find(props.field.id)?.containerType === 'subform',
);

const cellPanelVisible = ref(false);

const cellVisibleFiles = computed(() => displayFiles.value.slice(0, CELL_THUMB_LIMIT));

const cellOverflowCount = computed(() => Math.max(0, displayFiles.value.length - CELL_THUMB_LIMIT));

function handleUploadChange(_file: unknown, uploadFiles: UploadFiles) {
  onUploadChange(uploadFiles);
}
</script>

<template>
  <div
    v-if="isSubformCell"
    class="form-runtime-image-upload-control form-runtime-image-upload-control--cell"
    :data-mode="mode"
  >
    <div class="form-runtime-image-upload-control__cell-strip">
      <ElImage
        v-for="file in cellVisibleFiles"
        :key="file.uid"
        class="form-runtime-image-upload-control__cell-thumb"
        :src="file.url"
        :alt="file.name"
        fit="cover"
        :preview-src-list="previewSrcList"
        preview-teleported
      />
      <span v-if="cellOverflowCount > 0" class="form-runtime-image-upload-control__cell-more">
        +{{ cellOverflowCount }}
      </span>
      <span
        v-if="uploadLocked && !displayFiles.length"
        class="form-runtime-image-upload-control__cell-empty"
      >
        暂无图片
      </span>
    </div>

    <ElPopover
      v-if="!uploadLocked"
      v-model:visible="cellPanelVisible"
      trigger="click"
      placement="bottom-end"
      :width="360"
      popper-class="form-runtime-image-upload-cell-popper"
    >
      <template #reference>
        <button
          type="button"
          class="form-runtime-image-upload-control__cell-trigger"
          :title="buttonText"
          :aria-label="buttonText"
        >
          <ElIcon><Picture /></ElIcon>
        </button>
      </template>

      <ElUpload
        class="form-runtime-image-upload-control__upload"
        :list-type="listType"
        multiple
        :auto-upload="false"
        :disabled="uploadLocked"
        :accept="accept"
        :file-list="uploadElFileList"
        :on-preview="onUploadPreview"
        :on-remove="onUploadRemove"
        @change="handleUploadChange"
      >
        <ElButton v-if="isListMode" type="primary" :disabled="uploadLocked">
          {{ buttonText }}
        </ElButton>
        <div v-else class="form-runtime-image-upload-control__card-trigger">
          <span class="form-runtime-image-upload-control__card-trigger-icon">+</span>
          <span class="form-runtime-image-upload-control__card-trigger-text">{{ buttonText }}</span>
        </div>
        <template #tip>
          <span class="form-runtime-image-upload-control__tip">{{ uploadTip }}</span>
        </template>
      </ElUpload>
    </ElPopover>

    <ElImageViewer
      v-if="imageViewerVisible"
      :url-list="previewSrcList"
      :initial-index="imageViewerIndex"
      hide-on-click-modal
      teleported
      @close="imageViewerVisible = false"
    />
  </div>

  <div
    v-else
    class="form-runtime-image-upload-control"
    :data-mode="mode"
    :class="{
      'form-runtime-image-upload-control--list': isListMode,
      'form-runtime-image-upload-control--card': !isListMode,
    }"
  >
    <ElUpload
      v-if="!uploadLocked"
      class="form-runtime-image-upload-control__upload"
      :class="{ 'form-runtime-image-upload-control__upload--list': isListMode }"
      :list-type="listType"
      multiple
      :auto-upload="false"
      :disabled="uploadLocked"
      :accept="accept"
      :file-list="uploadElFileList"
      :on-preview="onUploadPreview"
      :on-remove="onUploadRemove"
      @change="handleUploadChange"
    >
      <ElButton v-if="isListMode" type="primary" :disabled="uploadLocked">
        {{ buttonText }}
      </ElButton>
      <div v-else class="form-runtime-image-upload-control__card-trigger">
        <span class="form-runtime-image-upload-control__card-trigger-icon">+</span>
        <span class="form-runtime-image-upload-control__card-trigger-text">{{ buttonText }}</span>
      </div>
      <template #tip>
        <span class="form-runtime-image-upload-control__tip">{{ uploadTip }}</span>
      </template>
    </ElUpload>

    <div v-else-if="!isListMode" class="form-runtime-image-upload-control__readonly-card">
      <span v-if="!displayFiles.length" class="form-runtime-image-upload-control__readonly-empty">
        暂无图片
      </span>
      <ElImage
        v-for="file in displayFiles"
        :key="file.uid"
        class="form-runtime-image-upload-control__readonly-thumb"
        :src="file.url"
        :alt="file.name"
        fit="cover"
        :preview-src-list="previewSrcList"
        preview-teleported
      />
    </div>

    <ul v-else class="form-runtime-image-upload-control__readonly-list">
      <li v-if="!displayFiles.length" class="form-runtime-image-upload-control__readonly-empty">
        暂无图片
      </li>
      <li
        v-for="file in displayFiles"
        :key="file.uid"
        class="form-runtime-image-upload-control__readonly-item"
      >
        <ElImage
          v-if="file.url"
          class="form-runtime-image-upload-control__readonly-mini"
          :src="file.url"
          :alt="file.name"
          fit="cover"
          :preview-src-list="previewSrcList"
          preview-teleported
        />
        <span v-else class="form-runtime-image-upload-control__readonly-mini-placeholder" />
        <span class="form-runtime-image-upload-control__name">{{ file.name }}</span>
        <span class="form-runtime-image-upload-control__size">
          {{ formatRuntimeFileSize(file.size) }}
        </span>
      </li>
    </ul>

    <ElImageViewer
      v-if="imageViewerVisible"
      :url-list="previewSrcList"
      :initial-index="imageViewerIndex"
      hide-on-click-modal
      teleported
      @close="imageViewerVisible = false"
    />
  </div>
</template>

<style scoped lang="scss">
.form-runtime-image-upload-control {
  width: 100%;
  min-width: 0;
}

.form-runtime-image-upload-control__upload {
  width: 100%;
}

.form-runtime-image-upload-control__upload--list :deep(.el-upload-list) {
  margin-top: 8px;
}

/* 子表单元格：整格压到单行高度，缩略图与触发按钮左右排布 */
.form-runtime-image-upload-control--cell {
  display: flex;
  align-items: center;
  gap: 6px;
}

.form-runtime-image-upload-control__cell-strip {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 4px;
  min-width: 0;
  overflow: hidden;
}

.form-runtime-image-upload-control__cell-thumb {
  flex-shrink: 0;
  width: 22px;
  height: 22px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 3px;
  overflow: hidden;
  cursor: pointer;
}

.form-runtime-image-upload-control__cell-more,
.form-runtime-image-upload-control__cell-empty {
  flex-shrink: 0;
  font-size: 12px;
  line-height: 1;
  color: var(--el-text-color-secondary);
  white-space: nowrap;
}

.form-runtime-image-upload-control__cell-trigger {
  box-sizing: border-box;
  display: inline-flex;
  flex: 0 0 28px;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 26px;
  margin: 0;
  padding: 0;
  border: 1px solid var(--el-border-color, #dcdfe6);
  border-radius: var(--cube-form-control-radius, 4px);
  background: var(--el-fill-color-blank, #fff);
  color: var(--el-text-color-secondary);
  font-size: 14px;
  line-height: 1;
  cursor: pointer;
}

.form-runtime-image-upload-control__cell-trigger:hover {
  border-color: var(--el-color-primary-light-5);
  color: var(--el-color-primary);
}

.form-runtime-image-upload-control__card-trigger {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  width: 100%;
  height: 100%;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.form-runtime-image-upload-control__card-trigger-icon {
  font-size: 22px;
  line-height: 1;
}

.form-runtime-image-upload-control__card-trigger-text {
  max-width: 100%;
  padding: 0 4px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.form-runtime-image-upload-control__tip {
  display: block;
  margin-top: 6px;
  font-size: 12px;
  line-height: 1.45;
  color: var(--el-text-color-secondary);
}

.form-runtime-image-upload-control__readonly-card {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.form-runtime-image-upload-control__readonly-thumb {
  width: 96px;
  height: 96px;
  border-radius: 6px;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
}

.form-runtime-image-upload-control__readonly-list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.form-runtime-image-upload-control__readonly-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
  font-size: 13px;
}

.form-runtime-image-upload-control__readonly-item:last-child {
  border-bottom: none;
}

.form-runtime-image-upload-control__readonly-mini {
  flex-shrink: 0;
  width: 40px;
  height: 40px;
  border-radius: 4px;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
}

.form-runtime-image-upload-control__readonly-mini-placeholder {
  flex-shrink: 0;
  width: 40px;
  height: 40px;
  border-radius: 4px;
  background: var(--el-fill-color-light);
  border: 1px solid var(--el-border-color-lighter);
}

.form-runtime-image-upload-control__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-primary);
}

.form-runtime-image-upload-control__size {
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.form-runtime-image-upload-control__readonly-empty {
  padding: 8px 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

/* Preview Theme：field.readonly 只读展示边框，仅 mode=preview */
.form-runtime-image-upload-control[data-mode='preview'] {
  .form-runtime-image-upload-control__readonly-card {
    width: 100%;
  }

  .form-runtime-image-upload-control__readonly-thumb {
    width: 96px;
    height: 96px;
    border-radius: var(--cube-form-control-radius, 8px);
    border: 1px solid var(--el-border-color-lighter);
    background: var(--el-fill-color-blank, #fff);
  }

  .form-runtime-image-upload-control__readonly-thumb :deep(img) {
    object-fit: cover;
  }

  .form-runtime-image-upload-control__readonly-list {
    box-sizing: border-box;
    padding: 8px 12px;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: var(--cube-form-control-radius, 8px);
    background: var(--el-fill-color-blank, #fff);
  }

  .form-runtime-image-upload-control__readonly-item {
    padding: 10px 0;
  }

  .form-runtime-image-upload-control__readonly-mini,
  .form-runtime-image-upload-control__readonly-mini-placeholder {
    border-radius: var(--cube-form-control-radius, 8px);
  }

  .form-runtime-image-upload-control__readonly-mini :deep(img) {
    object-fit: cover;
  }
}
</style>

<!-- 子表单元格浮层挂在 body 下，scoped 样式作用不到，按 popper-class 单独约束 -->
<style lang="scss">
.form-runtime-image-upload-cell-popper {
  max-height: min(60vh, 420px);
  overflow-y: auto;

  .el-upload,
  .el-upload-list {
    --el-upload-picture-card-size: 72px;
    --el-upload-list-picture-card-size: 72px;
  }

  .el-upload-list--picture-card .el-upload-list__item-actions span + span {
    margin-left: 10px;
  }

  .el-upload-list--picture-card .el-progress {
    width: 56px;
  }

  .el-upload-list--picture-card .el-progress-circle {
    width: 56px !important;
    height: 56px !important;
  }

  .el-upload-list--picture-card .el-progress__text {
    font-size: 12px !important;
  }
}
</style>
