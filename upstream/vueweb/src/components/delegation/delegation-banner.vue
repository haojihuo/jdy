<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { delegateBannerMounted, useDelegateSession } from './delegate-state';
import { exitDelegation } from './delegate-runtime';

/**
 * 委托模式顶部横幅（base 布局里，位置同订阅只读横幅）。生产（数据维护）红色、沙箱橙色。
 * 非委托模式不渲染任何东西。
 */
defineOptions({ name: 'DelegationBanner' });

const { active, info, remainingText } = useDelegateSession();

const isProd = computed(() => info?.mode === 'production');
const who = computed(() => [info?.partner_name, info?.user_display].filter(Boolean).join(' · ') || '服务商');
const where = computed(() => {
  const company = info?.target_company_name || '客户企业';
  return isProd.value ? `${company} · 生产环境（数据维护）` : `${company} · 沙箱（搭建）`;
});

onMounted(() => {
  if (active) delegateBannerMounted.value += 1;
});
onBeforeUnmount(() => {
  if (active) delegateBannerMounted.value -= 1;
});
</script>

<template>
  <div v-if="active" class="dlg-banner" :class="isProd ? 'dlg-banner--prod' : 'dlg-banner--sandbox'">
    <span class="dlg-banner__dot" />
    <span class="dlg-banner__text">
      您正以【{{ who }}】身份在【{{ where }}】工作
      <template v-if="info?.delegation_no">· 委托单 {{ info.delegation_no }}</template>
      <template v-if="remainingText">· 剩余 {{ remainingText }}</template>
      · 所有操作均被记录
    </span>
    <button type="button" class="dlg-banner__exit" @click="exitDelegation()">退出委托</button>
  </div>
</template>

<style scoped>
.dlg-banner {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 16px;
  font-size: 13px;
  line-height: 20px;
  color: #fff;
}
.dlg-banner--sandbox {
  background: linear-gradient(90deg, #ea580c, #f97316);
}
.dlg-banner--prod {
  background: linear-gradient(90deg, #b91c1c, #dc2626);
}
.dlg-banner__dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #fff;
  box-shadow: 0 0 0 3px rgb(255 255 255 / 30%);
  flex: none;
}
.dlg-banner__text {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.dlg-banner__exit {
  flex: none;
  padding: 2px 12px;
  border: 1px solid rgb(255 255 255 / 70%);
  border-radius: 12px;
  background: transparent;
  color: #fff;
  cursor: pointer;
}
.dlg-banner__exit:hover {
  background: rgb(255 255 255 / 18%);
}
</style>
