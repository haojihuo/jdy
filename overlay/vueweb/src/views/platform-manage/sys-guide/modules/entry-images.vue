<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElInput, ElMessage } from 'element-plus';
import { type GuideImageRef, uploadGuideImage } from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import GuideImage from './guide-image.vue';
import { IMAGE_MAX_KB, VIDEO_MAX_MB, imageFileError } from './guide-view';

/** 配图和短视频编辑：上传、写说明、移除。最多 6 个 */
const MAX = 6;
const images = defineModel<GuideImageRef[]>({ required: true });
const uploading = ref(false);
const fileRef = ref<HTMLInputElement | null>(null);

const readDataUrl = (file: File) =>
  new Promise<string>((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result));
    reader.onerror = () => reject(new Error('文件读取失败，请换一个再试'));
    reader.readAsDataURL(file);
  });

async function onPick(e: Event) {
  const input = e.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;
  const problem = imageFileError(file);
  if (problem) {
    ElMessage.warning(problem);
    return;
  }
  uploading.value = true;
  try {
    const { name } = await uploadGuideImage(await readDataUrl(file));
    if (images.value.some((i) => i.name === name)) ElMessage.info('这个文件已经在里面了');
    else images.value = [...images.value, { name, caption: '' }];
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '上传失败'));
  } finally {
    uploading.value = false;
  }
}

function setCaption(index: number, caption: string) {
  images.value = images.value.map((img, i) => (i === index ? { ...img, caption } : img));
}

function remove(index: number) {
  images.value = images.value.filter((_, i) => i !== index);
}
</script>

<template>
  <div class="images">
    <div v-for="(img, i) in images" :key="img.name" class="images__item">
      <GuideImage :name="img.name" :width="180" />
      <ElInput
        :model-value="img.caption"
        size="small"
        maxlength="100"
        placeholder="说明这张图或视频看什么"
        @update:model-value="setCaption(i, $event)"
      />
      <ElButton link type="danger" size="small" @click="remove(i)">移除</ElButton>
    </div>
    <div class="images__add">
      <input
        ref="fileRef"
        type="file"
        accept="image/png,image/jpeg,image/webp,video/mp4"
        hidden
        @change="onPick"
      />
      <ElButton :loading="uploading" :disabled="images.length >= MAX" @click="fileRef?.click()">
        上传图片或视频
      </ElButton>
      <span>
        图片不超过 {{ IMAGE_MAX_KB }} KB，MP4 视频不超过 {{ VIDEO_MAX_MB }} MB，最多 {{ MAX }} 个
      </span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.images {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  width: 100%;
}

.images__item {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  width: 180px;
}

.images__add {
  width: 100%;

  span {
    margin-left: 10px;
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }
}
</style>
