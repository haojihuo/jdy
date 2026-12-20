<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElDialog, ElEmpty, ElMessage } from 'element-plus';
import { extractWebsiteErrorMessage, websiteApi } from '@/service/api/website';
import { assetState, displayUrl, loadAssets, rememberAsset } from './asset-cache';

/**
 * 企业官网 S3：图片 / 文件参数（format = image | media | file）。
 * 上传走 site-service 素材接口（POST /website/assets，S1 自动出 480/960/1600 宽 webp），配置里存 `asset:<id>`；
 * 也能从本站素材库里选。图片只收 jpg / png / webp / gif（svg 可带脚本，不收），文件收 pdf / doc / xls / mp4；≤ 10MB。
 */
defineOptions({ name: 'WebsiteImageInput' });

const model = defineModel<string>({ default: '' });
const props = withDefaults(defineProps<{ compact?: boolean; kind?: 'image' | 'file' }>(), { compact: false, kind: 'image' });

const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
const FILE_EXT = /\.(pdf|docx?|xlsx?|mp4)$/i;
const MAX_BYTES = 10 * 1024 * 1024;

const input = ref<HTMLInputElement | null>(null);
const uploading = ref(false);
const libraryVisible = ref(false);

const accept = computed(() => (props.kind === 'image' ? IMAGE_TYPES.join(',') : '.pdf,.doc,.docx,.xls,.xlsx,.mp4'));
const thumb = computed(() => (props.kind === 'image' ? displayUrl(model.value) : ''));
const isSample = computed(() => /^static:/.test(model.value || ''));
const library = computed(() => assetState().list.filter((a) => (props.kind === 'image' ? (a.kind || 'image') === 'image' : true)));

function pick(): void {
  input.value?.click();
}

async function onFile(e: Event): Promise<void> {
  const el = e.target as HTMLInputElement;
  const file = el.files?.[0];
  el.value = '';
  if (!file) return;
  if (props.kind === 'image' ? !IMAGE_TYPES.includes(file.type) : !FILE_EXT.test(file.name)) {
    ElMessage.warning(props.kind === 'image' ? '只支持 jpg / png / webp / gif 图片' : '只支持 pdf / doc / xls / mp4 文件');
    return;
  }
  if (file.size > MAX_BYTES) {
    ElMessage.warning('文件不能超过 10MB');
    return;
  }
  uploading.value = true;
  try {
    const api = await websiteApi();
    const asset = await api.uploadAsset(file);
    rememberAsset(asset);
    model.value = `asset:${asset.id}`;
  } catch (error) {
    ElMessage.error(extractWebsiteErrorMessage(error, '上传失败'));
  } finally {
    uploading.value = false;
  }
}

async function openLibrary(): Promise<void> {
  libraryVisible.value = true;
  await loadAssets(true);
}

function choose(id: number | string): void {
  model.value = `asset:${id}`;
  libraryVisible.value = false;
}
</script>

<template>
  <div class="wimg" :class="{ 'wimg--compact': props.compact }">
    <div class="wimg__thumb" @click="pick">
      <img v-if="thumb" :src="thumb" alt="" referrerpolicy="no-referrer" />
      <span v-else-if="model" class="wimg__name">{{ model }}</span>
      <span v-else class="wimg__ph">{{ props.kind === 'image' ? '点击上传' : '上传文件' }}</span>
    </div>
    <div class="wimg__ops">
      <ElButton size="small" :loading="uploading" @click="pick">{{ model ? '更换' : '上传' }}</ElButton>
      <ElButton size="small" text @click="openLibrary">素材库</ElButton>
      <ElButton v-if="model" size="small" text type="danger" @click="model = ''">清除</ElButton>
      <span v-if="isSample" class="wimg__tip">平台示例图，建议换成自己的照片</span>
    </div>
    <input ref="input" type="file" class="hidden" :accept="accept" @change="onFile" />

    <ElDialog v-model="libraryVisible" title="本站素材" width="640px" append-to-body>
      <ElEmpty v-if="library.length === 0" description="还没有上传过素材" :image-size="80" />
      <div class="wimg-lib">
        <div v-for="a in library" :key="String(a.id)" class="wimg-lib__item" @click="choose(a.id)">
          <img v-if="(a.kind || 'image') === 'image' && a.url" :src="a.url" alt="" referrerpolicy="no-referrer" />
          <span v-else>{{ a.name || a.id }}</span>
        </div>
      </div>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.wimg {
  display: flex;
  gap: 10px;
  align-items: center;
  width: 100%;
}
.wimg__thumb {
  width: 96px;
  height: 64px;
  flex-shrink: 0;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  overflow: hidden;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  background: var(--el-fill-color-lighter);
  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
}
.wimg--compact .wimg__thumb {
  width: 64px;
  height: 44px;
}
.wimg__name {
  font-size: 11px;
  color: var(--el-text-color-secondary);
  word-break: break-all;
  padding: 2px;
}
.wimg__ph {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.wimg__ops {
  display: flex;
  flex-wrap: wrap;
  gap: 2px;
  align-items: center;
}
.wimg__tip {
  font-size: 12px;
  color: var(--el-color-warning);
}
.wimg-lib {
  display: grid;
  grid-template-columns: repeat(5, 1fr);
  gap: 8px;
  max-height: 420px;
  overflow-y: auto;
}
.wimg-lib__item {
  aspect-ratio: 4 / 3;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  overflow: hidden;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  word-break: break-all;
  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
  &:hover {
    border-color: var(--el-color-primary);
  }
}
</style>
