<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { SimpleScrollbar } from '@sa/materials';
import type { RouteKey } from '@elegant-router/types';
import { GLOBAL_SIDER_MENU_ID } from '@/constants/app';
import { useAppStore } from '@/store/modules/app';
import { useRouteStore } from '@/store/modules/route';
import { partnerOpenKeys } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider
import { useMenu, useSiderMenus } from '../../../context';
import MenuItem from '../components/menu-item.vue';

defineOptions({ name: 'VerticalMenu' });

const route = useRoute();
const appStore = useAppStore();
const routeStore = useRouteStore();
const { selectedKey, selectedKeyDummy, handleSelect } = useMenu();
const { inPartner, siderMenus } = useSiderMenus(); // jdy2-partner-sider

// const inverted = computed(() => !themeStore.darkMode && themeStore.sider.inverted);

const expandedKeys = ref<string[]>([]);

/** 伙伴中心默认展开的分类；换栏、收起展开、菜单刷新时重建菜单，展开状态不和工作台互相串 */
const openKeys = computed(() =>
  inPartner.value ? partnerOpenKeys(siderMenus.value, selectedKey.value) : expandedKeys.value,
);
const menuKey = computed(() =>
  inPartner.value ? `partner-${siderMenus.value.map((m) => m.key).join()}-${appStore.siderCollapse}` : 'main',
);

function updateExpandedKeys() {
  if (appStore.siderCollapse || !selectedKey.value) {
    expandedKeys.value = [];
    return;
  }
  expandedKeys.value = routeStore.getSelectedMenuKeyPath(selectedKey.value);
}

watch(
  () => route.name,
  () => {
    updateExpandedKeys();
  },
  { immediate: true },
);
</script>

<template>
  <Teleport :to="`#${GLOBAL_SIDER_MENU_ID}`">
    <SimpleScrollbar>
      <ElMenu
        :key="menuKey"
        mode="vertical"
        :default-active="selectedKeyDummy"
        :default-openeds="openKeys"
        :collapse="appStore.siderCollapse"
        :collapse-transition="false"
        @select="(val) => handleSelect(val as RouteKey)"
      >
        <MenuItem v-for="item in siderMenus" :key="item.key" :item="item" :index="item.key" />
      </ElMenu>
    </SimpleScrollbar>
  </Teleport>
</template>

<style scoped></style>
