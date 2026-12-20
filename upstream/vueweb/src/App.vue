<script setup lang="ts">
import { computed } from 'vue';
import type { WatermarkProps } from 'element-plus';
import { useAppStore } from './store/modules/app';
import { useThemeStore } from './store/modules/theme';
import { useAuthStore } from './store/modules/auth';
import { UILocales } from './locales/ui';
import SupportViewShell from '@/components/support-view/support-shell.vue'; // jdy2-admin: Y3 app import
import { supportClock, supportWatermarkProps } from '@/components/support-view/support-runtime';
import DelegationShell from '@/components/delegation/delegation-shell.vue'; // jdy2-partner-F: app import
import { delegateWatermarkProps, installDelegationAxiosGuard } from '@/components/delegation/delegate-runtime';
import { delegateClock } from '@/components/delegation/delegate-state';

defineOptions({ name: 'App' });

// jdy2-partner-F: lock guard —— 设计锁 423 DESIGN_LOCKED_BY_DELEGATION 统一提示（只认这个码，其他错误原样往下传）
installDelegationAxiosGuard();

const appStore = useAppStore();
const themeStore = useThemeStore();
const authStore = useAuthStore();
const locale = computed(() => {
  return UILocales[appStore.locale];
});

const watermarkProps = computed<WatermarkProps>(() => {
  // jdy2-admin: Y3 support watermark —— 代查看全屏红色水印（员工名 + 会话号 + 只读 + 时间），不受主题水印开关影响
  const supportWm = supportWatermarkProps(new Date(supportClock.value));
  if (supportWm) return supportWm;
  // jdy2-partner-F: delegate watermark —— 委托模式强制水印（伙伴名 + 员工名 + 手机尾号 + 时间），不受主题水印开关影响
  const delegateWm = delegateWatermarkProps(new Date(delegateClock.value));
  if (delegateWm) return delegateWm;
  const content =
    themeStore.watermark.enableUserName && authStore.userInfo.userName
      ? authStore.userInfo.userName
      : themeStore.watermark.text;

  return {
    content: themeStore.watermark.visible ? content : '',
    cross: true,
    fontSize: 16,
    lineHeight: 16,
    gap: [100, 120],
    rotate: -15,
    zIndex: 9999,
  };
});
</script>

<template>
  <ElConfigProvider :locale="locale">
    <AppProvider>
      <ElWatermark class="h-full" v-bind="watermarkProps">
        <RouterView class="bg-layout" />
        <!-- jdy2-admin: Y3 app shell —— 代查看：全屏页浮动红条 + 页面拦截；非代查看不渲染 -->
        <SupportViewShell />
        <!-- jdy2-partner-F: app shell —— 委托模式浮动条（全屏页没有 base 布局横幅时）+ 页面拦截；非委托模式不渲染 -->
        <DelegationShell />
      </ElWatermark>
    </AppProvider>
  </ElConfigProvider>
</template>

<style scoped></style>
