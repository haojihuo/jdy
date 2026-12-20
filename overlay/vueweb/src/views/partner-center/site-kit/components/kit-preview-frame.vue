<script setup lang="ts">
import { computed } from 'vue';

/**
 * 预览框：服务端生成的整页 HTML 放进 <iframe srcdoc>。
 * sandbox 只给 allow-scripts（平台 kit.js 要跑轮播等行为），**不给 allow-same-origin / allow-forms / allow-popups / allow-top-navigation**：
 * 页面在不透明源里运行，碰不到伙伴中心的登录态、Cookie、localStorage 和父页面 DOM。
 */
const props = defineProps<{ html: string; device: 'desktop' | 'mobile'; loading?: boolean }>();

const width = computed(() => (props.device === 'mobile' ? 375 : 1280));
</script>

<template>
  <div class="frame-wrap" :class="device">
    <div v-if="!html" class="empty">{{ loading ? '生成预览…' : '没有可预览的内容（先修正下方错误）' }}</div>
    <div v-else class="stage" :style="{ width: `${width}px`, '--w': width }">
      <iframe
        class="frame"
        :srcdoc="html"
        sandbox="allow-scripts"
        referrerpolicy="no-referrer"
        title="素材预览"
        :style="{ width: `${width}px` }"
      />
    </div>
  </div>
</template>

<style scoped>
.frame-wrap { position: relative; flex: 1; min-height: 0; overflow: auto; background: var(--el-fill-color-light); }
.stage { margin: 12px auto; transform-origin: top left; }
.frame-wrap.desktop .stage { zoom: 0.5; }
.frame { display: block; height: 1200px; border: 0; background: #fff; box-shadow: 0 1px 4px rgba(0, 0, 0, 0.12); }
.frame-wrap.mobile .frame { height: 760px; }
.empty { padding: 40px; text-align: center; color: var(--el-text-color-secondary); font-size: 13px; }
</style>
