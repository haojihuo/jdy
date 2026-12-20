<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton } from 'element-plus';
import { useMarketFeatures } from './market-features';

/**
 * 「从应用市场安装」按钮（系统配置列表「新建系统」旁，79 补丁挂载）。
 * 市场菜单没下发（市场没开 / 没权限）时不渲染。
 */
defineOptions({ name: 'MarketInstallEntry' });

const router = useRouter();
const features = useMarketFeatures();
const visible = computed(() => features.menuHas('app-market_search') || features.menuHas('app-market_home'));

function go() {
  router.push({ name: (features.menuHas('app-market_search') ? 'app-market_search' : 'app-market_home') as never, query: { type: 'APP_SYSTEM' } });
}
</script>

<template>
  <ElButton v-if="visible" class="shrink-0" @click="go">从应用市场安装</ElButton>
</template>
