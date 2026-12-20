<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { exitSupportView, supportBannerMounted, useSupportSession } from './support-runtime';

/**
 * Y3 代查看顶部红色横幅（base 布局，排在委托横幅之前；全屏页由 App.vue 的 SupportShell 补一条浮动条）。
 * 非代查看标签页不渲染任何东西。
 */
defineOptions({ name: 'SupportViewBanner' });

const props = withDefaults(defineProps<{ floating?: boolean }>(), { floating: false });
const { active, info, remainingText } = useSupportSession();
const company = computed(() => info?.company_name || (info ? `企业 ${info.company_id}` : ''));

onMounted(() => {
  if (active && !props.floating) supportBannerMounted.value += 1;
});
onBeforeUnmount(() => {
  if (active && !props.floating) supportBannerMounted.value -= 1;
});
</script>

<template>
  <div v-if="active" class="sv-banner" :class="{ 'sv-banner--floating': props.floating }">
    <span class="sv-banner__dot" />
    <span class="sv-banner__text">
      平台员工【{{ info?.staff_name || '平台客服' }}】正在只读查看【{{ company }}】
      <template v-if="info?.session_no">· 会话 {{ info.session_no }}</template>
      <template v-if="remainingText">· 剩余 {{ remainingText }}</template>
      · 不能修改、导出或下载附件，每次访问都记录并对客户可见
    </span>
    <button type="button" class="sv-banner__exit" @click="exitSupportView()">结束代查看</button>
  </div>
</template>

<style scoped>
.sv-banner {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 16px;
  font-size: 13px;
  line-height: 20px;
  color: #fff;
  background: linear-gradient(90deg, #991b1b, #dc2626);
}
.sv-banner--floating {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  z-index: 10000;
}
.sv-banner__dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #fff;
  box-shadow: 0 0 0 3px rgb(255 255 255 / 30%);
  flex: none;
}
.sv-banner__text {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.sv-banner__exit {
  flex: none;
  padding: 2px 12px;
  border: 1px solid rgb(255 255 255 / 70%);
  border-radius: 12px;
  background: transparent;
  color: #fff;
  cursor: pointer;
}
.sv-banner__exit:hover {
  background: rgb(255 255 255 / 18%);
}
</style>
