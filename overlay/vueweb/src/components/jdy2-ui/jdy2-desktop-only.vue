<script setup lang="ts">
import { computed, ref } from 'vue';
import { useWindowSize } from '@vueuse/core';
import { ElButton } from 'element-plus';

/**
 * 设计器类页面的窄屏提示（审计 Z-174 / UI-05）。
 *
 * 表单设计器、仪表盘、聚合页、数据工厂设计器的左右栏是固定宽度，
 * 平板和手机上画布被挤没或属性面板跑出屏幕，用户会以为页面坏了。
 * 窗口宽度小于阈值时盖一层说明；仍然允许「继续使用」，只在本次页面里记住选择，
 * 不改设计器本身的布局。挂在设计器根元素里即可（fixed 定位，不占布局）。
 */
defineOptions({ name: 'Jdy2DesktopOnly' });

const props = withDefaults(
  defineProps<{
    /** 页面名称，用于提示语，例如「表单设计器」 */
    name?: string;
    /** 小于这个宽度（px）时提示 */
    minWidth?: number;
  }>(),
  { name: '设计器', minWidth: 1024 },
);

const { width } = useWindowSize();
const dismissed = ref(false);
const visible = computed(() => !dismissed.value && width.value > 0 && width.value < props.minWidth);
</script>

<template>
  <div
    v-if="visible"
    class="jdy2-desktop-only"
    role="alertdialog"
    aria-modal="true"
    aria-labelledby="jdy2-desktop-only-title"
  >
    <div class="jdy2-desktop-only__card">
      <h2 id="jdy2-desktop-only-title" class="jdy2-desktop-only__title">请在电脑端使用{{ name }}</h2>
      <p class="jdy2-desktop-only__text">
        {{ name }}需要较宽的屏幕（建议宽度 {{ minWidth }} 像素以上）。当前屏幕较窄，部分面板可能显示不全。
      </p>
      <ElButton type="primary" @click="dismissed = true">我知道了，继续使用</ElButton>
    </div>
  </div>
</template>

<style scoped>
.jdy2-desktop-only {
  position: fixed;
  inset: 0;
  z-index: 3000;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  background: rgb(15 23 42 / 55%);
}

.jdy2-desktop-only__card {
  max-width: 360px;
  padding: 24px;
  border-radius: 12px;
  background: var(--el-bg-color, #fff);
  text-align: center;
  box-shadow: 0 12px 32px rgb(15 23 42 / 20%);
}

.jdy2-desktop-only__title {
  margin: 0 0 12px;
  font-size: 18px;
  font-weight: 600;
  color: var(--el-text-color-primary, #1e293b);
}

.jdy2-desktop-only__text {
  margin: 0 0 20px;
  font-size: 14px;
  line-height: 1.6;
  color: var(--el-text-color-regular, #475569);
}
</style>
