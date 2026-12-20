<script setup lang="ts">
import { computed } from 'vue';
import { jdy2IsAllowedIframePageUrl } from '@/utils/jdy2-safe-url';

/**
 * jdy2-audit: Z-030 整文件覆盖上游的 src/views/_builtin/iframe-page/[url].vue（SoybeanAdmin 模板自带的遗留页，业务没有入口）。
 *
 * 上游把路由参数原样绑到 <iframe :src>。Vue 不过滤 src，所以
 * /iframe-page/javascript:... 这样一个站内链接，登录用户点一下就在本站执行脚本，token 在 localStorage 里直接被拿走。
 *
 * 这里改成白名单：只嵌 https 且主机在白名单内的地址（本站 + 构建时 VITE_IFRAME_PAGE_ALLOWED_HOSTS 列的主机），
 * 其余一律不渲染 iframe，只给一句说明。另外给 iframe 加 sandbox（不给 allow-same-origin / allow-top-navigation），
 * 即使白名单里的页面被人做了手脚，也读不到本站的存储、不能把整个页面带走。
 *
 * 为什么整文件覆盖而不是锚点补丁：原文件只有 15 行，要改的就是唯一那一行模板，
 * 而锚点补丁在模板里只能插不能改。上游以后改这个文件不会自动合进来，需要人工对一下（已登记在 G 交接单）。
 */
interface Props {
  url: string;
}

const props = defineProps<Props>();

const safeUrl = computed(() => {
  const raw = String(props.url ?? '').trim();
  return jdy2IsAllowedIframePageUrl(raw) ? raw : '';
});
</script>

<template>
  <div class="h-full">
    <iframe
      v-if="safeUrl"
      id="iframePage"
      class="size-full"
      :src="safeUrl"
      sandbox="allow-scripts allow-forms allow-popups allow-downloads"
      referrerpolicy="no-referrer"
    ></iframe>
    <div v-else class="size-full flex items-center justify-center text-14px text-#909399">
      该地址不在允许嵌入的范围内，未加载。
    </div>
  </div>
</template>

<style scoped></style>
