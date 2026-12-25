<script setup lang="ts">
import { computed, defineAsyncComponent } from 'vue';
import { AdminLayout, LAYOUT_SCROLL_EL_ID } from '@sa/materials';
import type { LayoutMode } from '@sa/materials';
import { useAppStore } from '@/store/modules/app';
import { useThemeStore } from '@/store/modules/theme';
import GlobalHeader from '../modules/global-header/index.vue';
import GlobalSider from '../modules/global-sider/index.vue';
import GlobalTab from '../modules/global-tab/index.vue';
import GlobalContent from '../modules/global-content/index.vue';
import ThemeDrawer from '../modules/theme-drawer/index.vue';
import SubscriptionReadonlyBanner from '../modules/subscription-readonly-banner.vue';
import SupportViewBanner from '@/components/support-view/support-banner.vue'; // jdy2-admin: Y3 layout import
import MarketLicenseBanner from '@/components/market/market-license-banner.vue'; // jdy2-market: MF1 layout import
import DelegationBanner from '@/components/delegation/delegation-banner.vue'; // jdy2-partner-F: layout import
import SubscriptionExpiredDialog from '../modules/subscription-expired-dialog.vue';
import CubeAiFloat from '@/jdy2/cube-ai/ui/cube-ai-float.vue'; // jdy2-cube-ai: float import
import ReleaseBanner from '@/components/data-release/release-banner.vue'; // jdy2-release: layout import
import ReleaseFreezePage from '@/components/data-release/release-freeze-page.vue';
import { useLayoutCover } from '@/components/data-release/use-layout-cover';
import { setupMixMenuContext } from '../context';

defineOptions({ name: 'BaseLayout' });

const appStore = useAppStore();
const { releaseStore, covered, menuReady } = useLayoutCover(); // jdy2-release: layout state —— 查不到、开关没开时 me 为 null，布局和原来一样
const themeStore = useThemeStore();
const { childLevelMenus, isActiveFirstLevelMenuHasChildren } = setupMixMenuContext();

const GlobalMenu = defineAsyncComponent(() => import('../modules/global-menu/index.vue'));

const layoutMode = computed(() => {
  const vertical: LayoutMode = 'vertical';
  const horizontal: LayoutMode = 'horizontal';
  return themeStore.layout.mode.includes(vertical) ? vertical : horizontal;
});

const headerProps = computed(() => {
  const { mode, reverseHorizontalMix } = themeStore.layout;

  const headerPropsConfig: Record<UnionKey.ThemeLayoutMode, App.Global.HeaderProps> = {
    vertical: {
      showLogo: false,
      showMenu: false,
      showMenuToggler: true,
    },
    'vertical-mix': {
      showLogo: false,
      showMenu: false,
      showMenuToggler: false,
    },
    horizontal: {
      showLogo: true,
      showMenu: true,
      showMenuToggler: false,
    },
    'horizontal-mix': {
      showLogo: true,
      showMenu: true,
      showMenuToggler: reverseHorizontalMix && isActiveFirstLevelMenuHasChildren.value,
    },
  };

  return headerPropsConfig[mode];
});

const siderVisible = computed(() => themeStore.layout.mode !== 'horizontal');

const isVerticalMix = computed(() => themeStore.layout.mode === 'vertical-mix');

const isHorizontalMix = computed(() => themeStore.layout.mode === 'horizontal-mix');

const siderWidth = computed(() => getSiderWidth());

const siderCollapsedWidth = computed(() => getSiderCollapsedWidth());

function getSiderWidth() {
  const { reverseHorizontalMix } = themeStore.layout;
  const { width, mixWidth, mixChildMenuWidth } = themeStore.sider;

  if (isHorizontalMix.value && reverseHorizontalMix) {
    return isActiveFirstLevelMenuHasChildren.value ? width : 0;
  }

  let w = isVerticalMix.value || isHorizontalMix.value ? mixWidth : width;

  if (isVerticalMix.value && appStore.mixSiderFixed && childLevelMenus.value.length) {
    w += mixChildMenuWidth;
  }

  return w;
}

function getSiderCollapsedWidth() {
  const { reverseHorizontalMix } = themeStore.layout;
  const { collapsedWidth, mixCollapsedWidth, mixChildMenuWidth } = themeStore.sider;

  if (isHorizontalMix.value && reverseHorizontalMix) {
    return isActiveFirstLevelMenuHasChildren.value ? collapsedWidth : 0;
  }

  let w = isVerticalMix.value || isHorizontalMix.value ? mixCollapsedWidth : collapsedWidth;

  if (isVerticalMix.value && appStore.mixSiderFixed && childLevelMenus.value.length) {
    w += mixChildMenuWidth;
  }

  return w;
}
</script>

<template>
  <ReleaseFreezePage v-if="covered" />
  <AdminLayout
    v-else
    v-model:sider-collapse="appStore.siderCollapse"
    :mode="layoutMode"
    :scroll-el-id="LAYOUT_SCROLL_EL_ID"
    :scroll-mode="themeStore.layout.scrollMode"
    :is-mobile="appStore.isMobile"
    :full-content="appStore.fullContent"
    :fixed-top="themeStore.fixedHeaderAndTab"
    :header-height="themeStore.header.height"
    :tab-visible="themeStore.tab.visible"
    :tab-height="themeStore.tab.height"
    :content-class="appStore.contentXScrollable ? 'overflow-x-hidden' : ''"
    :sider-visible="siderVisible"
    :sider-width="siderWidth"
    :sider-collapsed-width="siderCollapsedWidth"
  >
    <template #header>
      <GlobalHeader v-bind="headerProps" />
    </template>
    <template #tab>
      <GlobalTab />
    </template>
    <template #sider>
      <GlobalSider />
    </template>
    <GlobalMenu v-if="menuReady" />
    <!-- Keep notice out of #tab: AdminLayout tab area has fixed tabHeight. -->
    <!-- jdy2-partner-F: layout banner —— 委托模式横幅（生产红 / 沙箱橙），非委托模式不渲染 -->
    <DelegationBanner />
    <!-- jdy2-admin: Y3 layout banner —— 代查看红色横幅（剩余时间、结束代查看），非代查看不渲染 -->
    <SupportViewBanner />
    <!-- jdy2-release: 到期规则生效的企业用新横幅，其余企业照旧 -->
    <ReleaseBanner v-if="releaseStore.me" />
    <SubscriptionReadonlyBanner v-else />
    <!-- jdy2-market: MF1 layout banner —— 市场应用授权受限（宽限 / 只读 / 冻结）横幅；没有受限应用时不渲染 -->
    <MarketLicenseBanner />
    <GlobalContent />
    <ThemeDrawer />
    <SubscriptionExpiredDialog />
    <!-- jdy2-cube-ai: float mount —— 开关没开时不渲染 -->
    <CubeAiFloat />
  </AdminLayout>
</template>

<style lang="scss">
#__SCROLL_EL_ID__ {
  @include scrollbar();
}
</style>
