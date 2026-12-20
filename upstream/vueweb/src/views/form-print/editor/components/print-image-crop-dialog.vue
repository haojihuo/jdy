<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { Check, RefreshLeft, ZoomIn, ZoomOut } from '@element-plus/icons-vue';
import Cropper from 'cropperjs';
import 'cropperjs/dist/cropper.css';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { compressImageDataUrl } from '../utils/compress-image';

defineOptions({ name: 'PrintImageCropDialog' });

const props = defineProps<{
  sourceUrl: string;
  fileName?: string;
  /** 宽/高；有值则锁定裁剪框比例，与当前表格格子对齐 */
  aspectRatio?: number;
}>();

const visible = defineModel<boolean>('visible', { required: true });

const emit = defineEmits<{
  confirm: [payload: { dataUrl: string; fileName: string }];
  cancel: [];
}>();

const imageRef = ref<HTMLImageElement>();
const confirming = ref(false);
let cropper: Cropper | null = null;

function destroyCropper() {
  cropper?.destroy();
  cropper = null;
}

function resolveAspectRatio(): number {
  const ratio = props.aspectRatio;
  return typeof ratio === 'number' && Number.isFinite(ratio) && ratio > 0 ? ratio : NaN;
}

function initCropper() {
  if (!imageRef.value) return;
  destroyCropper();
  cropper = new Cropper(imageRef.value, {
    viewMode: 1,
    dragMode: 'move',
    autoCropArea: 0.92,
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
    // 有格子比例则锁定；否则自由裁
    aspectRatio: resolveAspectRatio(),
  });
}

async function handleImageLoad() {
  await nextTick();
  initCropper();
}

watch(
  () => props.sourceUrl,
  (url) => {
    if (!url) destroyCropper();
  },
);

watch(visible, (show) => {
  if (!show) destroyCropper();
});

watch(
  () => props.aspectRatio,
  () => {
    if (!cropper || !visible.value) return;
    cropper.setAspectRatio(resolveAspectRatio());
  },
);

onBeforeUnmount(() => {
  destroyCropper();
});

function zoom(delta: number) {
  cropper?.zoom(delta);
}

function resetCrop() {
  cropper?.reset();
}

async function handleConfirm() {
  if (!cropper || confirming.value) return;
  confirming.value = true;
  try {
    const canvas = cropper.getCroppedCanvas({
      imageSmoothingEnabled: true,
      imageSmoothingQuality: 'high',
      maxWidth: 2400,
      maxHeight: 2400,
    });
    if (!canvas) {
      ElMessage.error('裁剪失败，请重试');
      return;
    }
    const raw = canvas.toDataURL('image/jpeg', 0.92);
    const dataUrl = await compressImageDataUrl(raw, {
      maxEdge: 1200,
      jpegQuality: 0.78,
      maxBytes: 800 * 1024,
      mime: 'image/jpeg',
    });
    emit('confirm', {
      dataUrl,
      fileName: props.fileName || 'image.jpg',
    });
    visible.value = false;
  } catch (error: unknown) {
    const message = error instanceof Error ? error.message : '图片处理失败';
    ElMessage.error(message);
  } finally {
    confirming.value = false;
  }
}

function handleClose() {
  visible.value = false;
  emit('cancel');
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="裁剪打印图片"
    width="640px"
    align-center
    :close-on-click-modal="false"
    @close="emit('cancel')"
  >
    <div class="print-image-crop">
      <div class="print-image-crop__stage">
        <img
          v-if="sourceUrl"
          ref="imageRef"
          :src="sourceUrl"
          alt="待裁剪图片"
          class="print-image-crop__image"
          @load="handleImageLoad"
        />
      </div>

      <div class="print-image-crop__toolbar">
        <span class="print-image-crop__tip">裁剪比例已锁定为当前格子，确认后铺满显示</span>
        <div class="print-image-crop__actions">
          <ElButton text :disabled="confirming" title="放大" @click="zoom(0.1)">
            <ElIcon><ZoomIn /></ElIcon>
          </ElButton>
          <ElButton text :disabled="confirming" title="缩小" @click="zoom(-0.1)">
            <ElIcon><ZoomOut /></ElIcon>
          </ElButton>
          <ElButton text :disabled="confirming" title="重置" @click="resetCrop">
            <ElIcon><RefreshLeft /></ElIcon>
          </ElButton>
        </div>
      </div>
    </div>

    <template #footer>
      <ElButton :disabled="confirming" @click="handleClose">取消</ElButton>
      <ElButton type="primary" :loading="confirming" @click="handleConfirm">
        <ElIcon v-if="!confirming" class="print-image-crop__confirm-icon">
          <Check />
        </ElIcon>
        确认插入
      </ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.print-image-crop {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.print-image-crop__stage {
  width: 100%;
  height: 420px;
  overflow: hidden;
  background: #f5f7fa;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.print-image-crop__image {
  display: block;
  max-width: 100%;
}

.print-image-crop__toolbar {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
}

.print-image-crop__tip {
  flex: 1;
  font-size: 13px;
  line-height: 1.4;
  color: var(--el-text-color-secondary);
}

.print-image-crop__actions {
  display: flex;
  flex-shrink: 0;
  gap: 4px;
}

.print-image-crop__confirm-icon {
  margin-right: 4px;
}
</style>
