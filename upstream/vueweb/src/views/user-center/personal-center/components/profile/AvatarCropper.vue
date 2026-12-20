<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { Check, ZoomIn, ZoomOut } from '@element-plus/icons-vue';
import Cropper from 'cropperjs';
import 'cropperjs/dist/cropper.css';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  confirmAvatarCrop,
  createAvatarImageErrorHandler,
} from '../../composables/avatar-upload-guard';

defineOptions({ name: 'ProfileAvatarCropper' });

const MAX_SIZE_KB = 500;

const props = defineProps<{
  sourceUrl: string;
  uploading: boolean;
}>();

const visible = defineModel<boolean>('visible', { required: true });

const emit = defineEmits<{
  confirm: [blob: Blob];
  cancel: [];
}>();

const imageRef = ref<HTMLImageElement>();
const cropping = ref(false);
let cropper: Cropper | null = null;

function destroyCropper() {
  cropper?.destroy();
  cropper = null;
}

function initCropper() {
  if (!imageRef.value) return;
  destroyCropper();
  cropper = new Cropper(imageRef.value, {
    aspectRatio: 1,
    viewMode: 1,
    dragMode: 'move',
    autoCropArea: 0.85,
    responsive: true,
    restore: false,
    guides: true,
    center: true,
    highlight: true,
    cropBoxMovable: true,
    cropBoxResizable: true,
    toggleDragModeOnDblclick: false,
    zoomable: true,
    zoomOnWheel: true,
    scalable: true,
  });
}

async function handleImageLoad() {
  await nextTick();
  initCropper();
}

function handleClose() {
  visible.value = false;
  emit('cancel');
}

const imageError = createAvatarImageErrorHandler({
  isOpen: () => visible.value,
  warn: (message) => {
    ElMessage.warning(message);
  },
  destroyCropper,
  close: handleClose,
});

watch(
  () => props.sourceUrl,
  (url) => {
    imageError.reset();
    if (!url) {
      destroyCropper();
    }
  },
);

watch(visible, (show) => {
  if (!show) {
    destroyCropper();
    imageError.reset();
  }
});

onBeforeUnmount(() => {
  destroyCropper();
});

function zoom(delta: number) {
  cropper?.zoom(delta);
}

function canvasToBlob(quality: number): Promise<Blob | null> {
  return new Promise((resolve, reject) => {
    if (!cropper) {
      resolve(null);
      return;
    }

    try {
      const canvas = cropper.getCroppedCanvas({
        width: 256,
        height: 256,
        imageSmoothingEnabled: true,
        imageSmoothingQuality: 'high',
      });
      if (!canvas) {
        reject(new Error('裁剪画布生成失败'));
        return;
      }
      canvas.toBlob(
        (blob) => {
          if (!blob || blob.size === 0) {
            reject(new Error('裁剪图片转换失败'));
            return;
          }
          resolve(blob);
        },
        'image/jpeg',
        quality,
      );
    } catch (error) {
      reject(error);
    }
  });
}

const CROP_QUALITIES = [0.92, 0.84, 0.76, 0.68, 0.6, 0.55, 0.5];

async function getCroppedBlob(): Promise<Blob | null> {
  if (!cropper) throw new Error('裁剪器未就绪');

  async function tryQuality(index: number): Promise<Blob | null> {
    if (index >= CROP_QUALITIES.length) return null;

    const blob = await canvasToBlob(CROP_QUALITIES[index]);
    if (blob && blob.size / 1024 <= MAX_SIZE_KB) {
      return blob;
    }

    return tryQuality(index + 1);
  }

  return tryQuality(0);
}

async function handleConfirm() {
  await confirmAvatarCrop({
    busy: cropping.value || props.uploading,
    ready: cropper !== null,
    crop: getCroppedBlob,
    onStart: () => {
      cropping.value = true;
    },
    onFinish: () => {
      cropping.value = false;
    },
    onUpload: (blob) => {
      emit('confirm', blob);
    },
    warn: (message) => {
      ElMessage.warning(message);
    },
    fail: (message) => {
      ElMessage.error(message);
    },
  });
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="裁剪头像"
    width="560px"
    align-center
    :close-on-click-modal="false"
    @close="emit('cancel')"
  >
    <div class="avatar-cropper">
      <div class="avatar-cropper__stage">
        <img
          v-if="sourceUrl"
          ref="imageRef"
          :src="sourceUrl"
          alt="待裁剪图片"
          class="avatar-cropper__image"
          @load="handleImageLoad"
          @error="imageError.handle"
        />
      </div>

      <div class="avatar-cropper__toolbar">
        <span class="avatar-cropper__tip">拖动图片调整位置，滚轮或按钮缩放</span>
        <div class="avatar-cropper__actions">
          <ElButton text :disabled="uploading" @click="zoom(0.1)">
            <ElIcon><ZoomIn /></ElIcon>
          </ElButton>
          <ElButton text :disabled="uploading" @click="zoom(-0.1)">
            <ElIcon><ZoomOut /></ElIcon>
          </ElButton>
        </div>
      </div>

      <p class="avatar-cropper__hint">
        裁剪区域为正方形，确认后将上传 jpg 格式头像（不超过 500kb）
      </p>
    </div>

    <template #footer>
      <ElButton :disabled="uploading || cropping" @click="handleClose">取消</ElButton>
      <ElButton type="primary" :loading="uploading || cropping" @click="handleConfirm">
        <ElIcon v-if="!uploading && !cropping" class="avatar-cropper__confirm-icon">
          <Check />
        </ElIcon>
        确认上传
      </ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.avatar-cropper {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.avatar-cropper__stage {
  width: 100%;
  height: 360px;
  overflow: hidden;
  background: #f5f7fa;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.avatar-cropper__image {
  display: block;
  max-width: 100%;
}

.avatar-cropper__toolbar {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
}

.avatar-cropper__tip {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.avatar-cropper__actions {
  display: flex;
  gap: 4px;
}

.avatar-cropper__hint {
  margin: 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-placeholder);
}

.avatar-cropper__confirm-icon {
  margin-right: 4px;
}
</style>
