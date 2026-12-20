<script setup lang="ts">
import { computed } from 'vue'; // jdy2-audit: Z-182 import
import { useFullscreen } from '@vueuse/core';
import { GLOBAL_HEADER_MENU_ID } from '@/constants/app';
import { useAppStore } from '@/store/modules/app';
import { useThemeStore } from '@/store/modules/theme';
import MobileEntryButton from '@/components/mobile-entry/mobile-entry-button.vue'; // jdy2-wxbind: header import
import MessageBell from '@/views/message-service/message-bell.vue';
import GlobalLogo from '../global-logo/index.vue';
import GlobalBreadcrumb from '../global-breadcrumb/index.vue';
import GlobalSearch from '../global-search/index.vue';
import ThemeButton from './components/theme-button.vue';
import SessionContext from './components/session-context.vue';
import UserAvatar from './components/user-avatar.vue';
import CompanySubscriptionButton from './components/company-subscription-button.vue';

defineOptions({ name: 'GlobalHeader' });

interface Props {
  /** Whether to show the logo */
  showLogo?: App.Global.HeaderProps['showLogo'];
  /** Whether to show the menu toggler */
  showMenuToggler?: App.Global.HeaderProps['showMenuToggler'];
  /** Whether to show the menu */
  showMenu?: App.Global.HeaderProps['showMenu'];
}

defineProps<Props>();

const appStore = useAppStore();
const themeStore = useThemeStore();
const { isFullscreen, toggle } = useFullscreen();

// jdy2-audit: Z-182 theme button
// 主题抽屉是 Soybean 模板给开发者用的（布局、主色、水印、复制配置），普通员工改了会写进 localStorage 长期生效，
// 客服复现问题时各人界面不一样。生产构建一律不显示；窄屏也不显示（Z-111）。
const jdy2ShowThemeButton = computed(() => import.meta.env.DEV && !appStore.isMobile);
</script>

<template>
  <DarkModeContainer class="h-full flex-y-center px-12px shadow-header">
    <GlobalLogo v-if="showLogo" class="h-full" :style="{ width: themeStore.sider.width + 'px' }" />
    <MenuToggler
      v-if="showMenuToggler"
      :collapsed="appStore.siderCollapse"
      @click="appStore.toggleSiderCollapse"
    />
    <div
      v-if="showMenu"
      :id="GLOBAL_HEADER_MENU_ID"
      class="h-full flex-y-center flex-1-hidden"
    ></div>
    <div v-else class="h-full flex-y-center flex-1-hidden">
      <GlobalBreadcrumb v-if="!appStore.isMobile" class="ml-12px" />
    </div>
    <div class="h-full flex-y-center justify-end">
      <!-- jdy2-audit: Z-111 subscription 窄屏隐藏套餐按钮 -->
      <div v-show="!appStore.isMobile">
        <CompanySubscriptionButton />
      </div>
      <!-- jdy2-audit: Z-111 search 窄屏隐藏搜索 -->
      <GlobalSearch v-if="themeStore.header.globalSearch.visible && !appStore.isMobile" />
      <div>
        <FullScreen v-if="!appStore.isMobile" :full="isFullscreen" @click="toggle" />
      </div>
      <LangSwitch
        v-if="appStore.i18nEnglishEnabled && themeStore.header.multilingual.visible"
        :lang="appStore.locale"
        :lang-options="appStore.localeOptions"
        @change-lang="appStore.changeLocale"
      />
      <!-- jdy2-audit: Z-111 Z-182 theme 主题按钮只在开发构建、宽屏显示 -->
      <div v-if="jdy2ShowThemeButton">
        <ThemeButton />
      </div>
      <!-- jdy2-wxbind: header button 手机端入口，窄屏（本来就在用手机）不显示 -->
      <MobileEntryButton v-if="!appStore.isMobile" />
      <MessageBell />
      <!-- jdy2-audit: Z-111 session 窄屏隐藏「企业 · 身份」（头像菜单里仍可看到） -->
      <SessionContext v-if="!appStore.isMobile" />
      <UserAvatar />
    </div>
  </DarkModeContainer>
</template>

<style scoped></style>
