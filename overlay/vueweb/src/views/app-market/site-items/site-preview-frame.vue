<script setup lang="ts">
import { computed } from 'vue';
import type { PreviewItem } from './api';

/**
 * 一格预览：Q2 给 url（site-service /site-preview/<令牌>/，响应自带 CSP sandbox）就用 iframe src，
 * 给 html（Q2-包格式 §7.2：完整单页、行为脚本内联）就用 srcdoc；两种都只给 allow-scripts（不给 allow-same-origin：预览页拿不到平台的 cookie / localStorage）。
 * 手机按 375 宽缩放显示。
 */
defineOptions({ name: 'SitePreviewFrame' });

const props = defineProps<{ item: PreviewItem; height?: number }>();

const isMobile = computed(() => props.item.device === 'mobile');
const src = computed(() => (props.item.url && /^(https?:\/\/|\/)[^\s"'<>]+$/.test(props.item.url) ? props.item.url : null));
const width = computed(() => (isMobile.value ? 375 : 1280));
const boxW = computed(() => (isMobile.value ? 220 : 420));
const scale = computed(() => boxW.value / width.value);
const h = computed(() => props.height ?? (isMobile.value ? 420 : 300));
</script>

<template>
  <div class="spf" :style="{ width: `${boxW}px`, height: `${h}px` }">
    <div v-if="!item.ok" class="spf__err">渲染失败：{{ item.error || '未知原因' }}</div>
    <iframe
      v-else-if="src"
      class="spf__frame"
      :src="src"
      sandbox="allow-scripts"
      referrerpolicy="no-referrer"
      loading="lazy"
      :style="{ width: `${width}px`, height: `${h / scale}px`, transform: `scale(${scale})` }"
      title="预览"
    />
    <iframe
      v-else-if="item.html"
      class="spf__frame"
      :srcdoc="item.html"
      sandbox="allow-scripts"
      referrerpolicy="no-referrer"
      :style="{ width: `${width}px`, height: `${h / scale}px`, transform: `scale(${scale})` }"
      title="预览"
    />
    <div v-else class="spf__err">没有预览</div>
  </div>
</template>

<style scoped lang="scss">
.spf {
  position: relative;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
  &__frame {
    border: 0;
    transform-origin: 0 0;
    background: #fff;
  }
  &__err {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;
    padding: 12px;
    color: var(--el-color-danger);
    font-size: 12px;
    text-align: center;
  }
}
</style>
