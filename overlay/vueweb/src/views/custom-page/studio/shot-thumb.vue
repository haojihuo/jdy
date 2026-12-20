<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { ElImageViewer } from 'element-plus';
import { CustomPageError, fetchAssistantShot } from '@/service/api/custom-page';
import { shotCache as cache } from './chat-timeline';

/**
 * 助手看的那张预览截图：一张缩略图，点开看大图。
 * 截图不是图片地址，接口回的是一段带 base64 的 JSON（网关只转 JSON），取回来转成本地的图片地址。
 * 服务器只留最近 20 张，更早的会取不到。
 */
defineOptions({ name: 'CustomPageShotThumb' });

const props = defineProps<{ pageId: number; shotId: string; width: number; height: number }>();

const state = ref<'loading' | 'ready' | 'gone' | 'failed'>('loading');
const url = ref('');
const viewing = ref(false);
let alive = true;

async function load() {
  const key = `${props.pageId}/${props.shotId}`;
  const hit = cache.get(key);
  if (hit) {
    url.value = hit;
    state.value = 'ready';
    return;
  }
  state.value = 'loading';
  try {
    const shot = await fetchAssistantShot(props.pageId, props.shotId);
    if (!alive) return;
    if (!shot?.data) {
      state.value = 'gone';
      return;
    }
    const mime = /^image\/(png|jpeg|webp)$/.test(shot.mime) ? shot.mime : 'image/png';
    const dataUrl = `data:${mime};base64,${shot.data}`;
    if (cache.size >= 8) cache.delete(cache.keys().next().value as string);
    cache.set(key, dataUrl);
    url.value = dataUrl;
    state.value = 'ready';
  } catch (error) {
    if (!alive) return;
    const e = error instanceof CustomPageError ? error : null;
    state.value = e?.status === 404 ? 'gone' : 'failed';
  }
}

onMounted(() => {
  load().catch(() => undefined);
});

onBeforeUnmount(() => {
  alive = false;
});
</script>

<template>
  <div class="pg-shot">
    <button
      v-if="state === 'ready'"
      type="button"
      class="pg-shot__thumb"
      :aria-label="`看大图（${width} × ${height}）`"
      @click="viewing = true"
    >
      <img :src="url" alt="助手看的预览截图" />
      <span class="pg-shot__zoom">点开看大图</span>
    </button>
    <div v-else-if="state === 'loading'" class="pg-shot__blank" aria-busy="true">正在取截图…</div>
    <div v-else-if="state === 'gone'" class="pg-shot__blank">这张截图已经清掉了（只留最近 20 张）</div>
    <div v-else class="pg-shot__blank">
      截图没有取到
      <button type="button" class="atx-link" @click="load">再取一次</button>
    </div>
    <ElImageViewer v-if="viewing" :url-list="[url]" hide-on-click-modal teleported @close="viewing = false" />
  </div>
</template>

<style lang="scss">
.pg-shot__thumb {
  position: relative;
  display: block;
  width: 100%;
  max-width: 280px;
  padding: 0;
  overflow: hidden;
  cursor: zoom-in;
  background: var(--at-fill);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
  transition: border-color 0.15s;

  img {
    display: block;
    width: 100%;
    max-height: 180px;
    object-fit: cover;
    object-position: top;
  }

  &:hover {
    border-color: var(--at-blue-line);
  }

  &:hover .pg-shot__zoom,
  &:focus-visible .pg-shot__zoom {
    opacity: 1;
  }
}

.pg-shot__zoom {
  position: absolute;
  right: 6px;
  bottom: 6px;
  padding: 2px 8px;
  font-size: 12px;
  color: #fff;
  background: rgb(26 34 51 / 78%);
  border-radius: 6px;
  opacity: 0;
  transition: opacity 0.15s;
}

.pg-shot__blank {
  display: flex;
  gap: 8px;
  align-items: center;
  max-width: 280px;
  padding: 10px 12px;
  font-size: 12px;
  color: var(--at-faint);
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);
}
</style>
