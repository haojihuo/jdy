<script setup lang="ts">
import { ref } from 'vue';
import { ElIcon } from 'element-plus';
import { Close, Loading, Plus } from '@element-plus/icons-vue';
import { SAMPLE_ACCEPT, type SamplePhoto } from '../shared/sample-image';

/** 一排照片小图：上传中转圈，失败可以重传，能移除 */
defineOptions({ name: 'ExtPhotoStrip' });

defineProps<{ photos: SamplePhoto[]; canAdd: boolean; disabled?: boolean; addText?: string }>();
const emit = defineEmits<{ (e: 'add', files: File[]): void; (e: 'remove', uid: string): void; (e: 'retry', uid: string): void }>();

const picker = ref<HTMLInputElement | null>(null);

function onPick() {
  const files = Array.from(picker.value?.files ?? []);
  if (picker.value) picker.value.value = '';
  if (files.length) emit('add', files);
}

defineExpose({ pick: () => picker.value?.click() });
</script>

<template>
  <div class="ps">
    <div v-for="p in photos" :key="p.uid" class="ps-item">
      <img :src="p.preview" :alt="p.name" />
      <span v-if="p.state === 'uploading'" class="ps-mask" role="status" aria-label="正在上传"><ElIcon class="is-loading"><Loading /></ElIcon></span>
      <button v-else-if="p.state === 'failed'" type="button" class="ps-mask is-failed" @click="$emit('retry', p.uid)">没传上，点这里重传</button>
      <button type="button" class="ps-rm" :disabled="disabled" :aria-label="`移除「${p.name}」`" @click="$emit('remove', p.uid)"><ElIcon><Close /></ElIcon></button>
    </div>
    <button v-if="canAdd" type="button" class="ps-item ps-add" :disabled="disabled" @click="picker?.click()">
      <ElIcon><Plus /></ElIcon>
      {{ addText || '选照片' }}
    </button>
    <input ref="picker" type="file" class="ps-file" :accept="SAMPLE_ACCEPT" multiple tabindex="-1" aria-hidden="true" @change="onPick" />
  </div>
</template>

<style scoped lang="scss">
.ps {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.ps-item {
  position: relative;
  width: 96px;
  height: 68px;
  overflow: hidden;
  background: #5a6270;
  border-radius: 8px;

  img {
    width: 100%;
    height: 100%;
    object-fit: contain;
  }
}

.ps-mask {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 4px;
  font-size: 12px;
  line-height: 1.4;
  color: #fff;
  background: rgb(16 24 40 / 55%);
  border: none;

  &.is-failed {
    cursor: pointer;
  }
}

.ps-rm {
  position: absolute;
  top: 2px;
  right: 2px;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  font-size: 12px;
  color: #fff;
  cursor: pointer;
  background: rgb(16 24 40 / 60%);
  border: none;
  border-radius: 50%;
}

.ps-add {
  display: flex;
  flex-direction: column;
  gap: 2px;
  align-items: center;
  justify-content: center;
  font: inherit;
  font-size: 12px;
  color: var(--at-muted);
  cursor: pointer;
  background: var(--at-fill);
  border: 1px dashed var(--at-line);

  &:hover:not(:disabled) {
    color: var(--at-blue-ink);
    border-color: var(--at-blue);
  }
}

.ps-file {
  display: none;
}
</style>
