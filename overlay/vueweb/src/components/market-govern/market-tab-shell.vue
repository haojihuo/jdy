<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import type { Component } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElAlert, ElEmpty, ElTabPane, ElTabs } from 'element-plus';
import { grantedMenuKeys } from './market-nav-state';
import { marketMenu, visibleTabs } from './market-admin-nav';
import { SHOW_AFTER_SALES } from './trade-flags';

/**
 * 市场管理六个菜单共用的外壳：标题 + 标签页，标签里原样放旧页面。
 * - 标签写在网址 ?tab= 里，能收藏、能发给别人；切标签时去掉别的参数（单号之类只属于原来那个标签）。
 * - 打开过的标签留着，切回来筛选还在；网址带了新的单号才重新打开那一页。
 * - 没有权限的标签不显示；网址指到没权限的标签时说明一句，再打开第一个能看的。
 */
defineOptions({ name: 'MarketTabShell' });

const props = defineProps<{
  menuKey: string;
  desc?: string;
  /** 标签 name → 页面 */
  pages: Record<string, Component>;
  /** 标签后面的数字 */
  counts?: Record<string, number | undefined>;
}>();

const route = useRoute();
const router = useRouter();
const menu = computed(() => marketMenu(props.menuKey));
const tabs = computed(() => visibleTabs(props.menuKey, grantedMenuKeys.value, { showAfterSales: SHOW_AFTER_SALES }));
const active = ref('');
const denied = ref('');
/** 每个标签上次带进来的参数；变了就重新打开那一页 */
const deep = reactive<Record<string, string>>({});

watch(
  () => [route.name, route.query, tabs.value] as const,
  () => {
    // 切去别的菜单时这一页还在退场动画里，不能跟着新网址变
    if (route.name !== props.menuKey) return;
    const { tab, ...rest } = route.query;
    const want = String(tab ?? '');
    const hit = tabs.value.find((t) => t.name === want);
    denied.value = !hit && want ? (menu.value?.tabs.find((t) => t.name === want)?.label ?? '') : '';
    active.value = (hit ?? tabs.value.find((t) => t.name === active.value) ?? tabs.value[0])?.name ?? '';
    if (active.value && Object.keys(rest).length) deep[active.value] = JSON.stringify(rest);
  },
  { immediate: true },
);

function pick(name: string | number) {
  router.replace({ path: route.path, query: { tab: String(name) } });
}
</script>

<template>
  <div class="mts">
    <header class="mts__head">
      <div>
        <h2>{{ menu?.title }}</h2>
        <p v-if="desc">{{ desc }}</p>
      </div>
      <slot name="extra" />
    </header>
    <ElAlert v-if="denied" class="mts__denied" type="warning" show-icon :closable="false" :title="`你没有「${denied}」的查看权限，需要的话请联系平台超级管理员。`" />
    <ElEmpty v-if="!tabs.length" description="这个菜单里还没有你能看的内容，需要的话请联系平台超级管理员" />
    <ElTabs v-else :model-value="active" class="mts__tabs" :class="{ 'is-single': tabs.length === 1 }" @update:model-value="pick">
      <ElTabPane v-for="t in tabs" :key="t.name" :name="t.name" lazy>
        <template #label>
          <span>{{ t.label }}</span>
          <span v-if="counts?.[t.name]" class="mts__count">{{ counts[t.name] }}</span>
        </template>
        <component :is="pages[t.name]" :key="deep[t.name] ?? ''" />
      </ElTabPane>
    </ElTabs>
  </div>
</template>

<style scoped lang="scss">
.mts__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 8px;

  h2 {
    margin: 0;
    font-size: 18px;
    font-weight: 700;
    color: var(--el-text-color-primary);
  }

  p {
    margin: 4px 0 0;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
}

.mts__denied {
  margin-bottom: 8px;
}

.mts__count {
  margin-left: 6px;
  padding: 0 6px;
  border-radius: 9px;
  background: var(--el-color-danger);
  color: #fff;
  font-size: 12px;
  line-height: 18px;
}

/* 外面已经有大标题了，里面旧页面的标题不再重复；说明和右边的按钮留着 */
.mts__tabs :deep(.pp-page > .pp-head h2) {
  display: none;
}

.mts__tabs :deep(.pp-page > .pp-head p) {
  margin-top: 0;
}

.mts__tabs.is-single > :deep(.el-tabs__header) {
  display: none;
}
</style>
