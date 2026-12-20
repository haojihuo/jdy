<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElButton, ElImage } from 'element-plus';
import { fetchGuideImage } from '@/service/api/ai-guide';
import { isVideo } from './guide-view';

/** 配图、短视频：带登录凭证取回来再显示。图片点击放大；视频点了才下载。换内容或离开时释放本地地址 */
const props = withDefaults(defineProps<{ name: string; caption?: string; width?: number }>(), {
  caption: '',
  width: 360,
});

const src = ref('');
const failed = ref(false);
const loading = ref(false);
const video = computed(() => isVideo(props.name));
let controller: AbortController | null = null;

function release() {
  controller?.abort();
  controller = null;
  if (src.value) URL.revokeObjectURL(src.value);
  src.value = '';
}

async function load() {
  release();
  failed.value = false;
  loading.value = true;
  const current = new AbortController();
  controller = current;
  try {
    const blob = await fetchGuideImage(props.name, current.signal);
    if (!current.signal.aborted) src.value = URL.createObjectURL(blob);
  } catch {
    if (!current.signal.aborted) failed.value = true;
  } finally {
    if (controller === current) loading.value = false;
  }
}

watch(
  () => props.name,
  () => {
    if (video.value) {
      release();
      loading.value = false;
      failed.value = false;
    } else load();
  },
  { immediate: true },
);
onBeforeUnmount(release);
</script>

<template>
  <figure class="guide-image" :style="{ width: `${width}px` }">
    <div v-if="failed" class="guide-image__box">
      {{ video ? '视频' : '图片' }}没有加载出来
      <ElButton link type="primary" @click="load">重试</ElButton>
    </div>
    <!-- 教程短片没有声音 -->
    <video
      v-else-if="video && src"
      :src="src"
      :aria-label="caption || '操作演示'"
      class="guide-image__img"
      controls
      autoplay
      muted
      loop
      playsinline
    />
    <button
      v-else-if="video"
      type="button"
      class="guide-image__play"
      :disabled="loading"
      @click="load"
    >
      <span class="guide-image__triangle" aria-hidden="true" />
      {{ loading ? '正在加载视频…' : '播放操作演示' }}
    </button>
    <ElImage
      v-else-if="src"
      :src="src"
      :alt="caption || '操作截图'"
      :preview-src-list="[src]"
      preview-teleported
      hide-on-click-modal
      fit="contain"
      class="guide-image__img"
    />
    <div v-else class="guide-image__box">正在加载图片…</div>
    <figcaption v-if="caption">{{ caption }}</figcaption>
  </figure>
</template>

<style scoped lang="scss">
.guide-image {
  max-width: 100%;
  margin: 0;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  overflow: hidden;

  figcaption {
    padding: 6px 10px;
    border-top: 1px solid var(--el-border-color-lighter);
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }
}

.guide-image__img {
  display: block;
  width: 100%;
}

.guide-image__play {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  width: 100%;
  height: 120px;
  border: 0;
  background: var(--el-fill-color-light);
  color: var(--el-color-primary);
  font-size: 13px;
  cursor: pointer;

  &:hover {
    background: var(--el-color-primary-light-9);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary);
    outline-offset: -2px;
  }
}

.guide-image__triangle {
  border-style: solid;
  border-width: 7px 0 7px 12px;
  border-color: transparent transparent transparent currentcolor;
}

.guide-image__box {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 90px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
