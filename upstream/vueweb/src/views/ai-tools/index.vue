<script setup lang="ts">
import { defineAsyncComponent, nextTick, onActivated, shallowRef, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useTabStore } from '@/store/modules/tab';
import { extName } from '@/utils/ext-name';
import ListClassic from './center/list-classic.vue';

/**
 * 扩展中心（原「AI 小工具」）。路由名和网址 /ai-tools 不变，旧链接、收藏照常能打开。
 * 总开关开着用新页面，关着用旧页面（契约 product/76 第 1 节）。旧页面直接带上，不单独下载：关着时和改版前一样快。
 */
defineOptions({ name: 'AiTools' });

const ListPage = defineAsyncComponent(() => import('./center/list-page.vue'));

const route = useRoute();
const tabStore = useTabStore();

/**
 * 进来时网址里要打开的那一个（?edit=编号，可带 at=test）。
 * 总开关可能晚到：先挂旧页面、再换成新页面。编号记在这里，换页面不会丢；谁打开了（或说了打不开）就清掉，只开一次。
 */
const entry = shallowRef(readEntry());
function readEntry() {
  const id = Number(route.query.edit);
  if (!Number.isFinite(id) || id <= 0 || route.query.build) return null;
  return { id, test: route.query.at === 'test' };
}

/** 路由标题是写死的旧名字，页签和窗口标题在这里跟着开关改 */
async function syncTitle() {
  await nextTick();
  if (route.name !== 'ai-tools') return;
  tabStore.setTabLabel(extName.center, tabStore.getTabIdByRoute(route));
  document.title = extName.center;
}
watch(() => [extName.center, route.fullPath], syncTitle, { immediate: true });
onActivated(syncTitle);
</script>

<template>
  <ListPage v-if="extName.enabled" :entry="entry" @entry-done="entry = null" />
  <ListClassic v-else @entry-done="entry = null" />
</template>
