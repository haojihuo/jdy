<script lang="ts">
// jdy2-wxbind: watch import
import { type Component, computed, defineComponent, onMounted, provide, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useResizeObserver } from '@vueuse/core';
import type { TableInstance } from 'element-plus';
import { useAuthStore } from '@/store/modules/auth';
import { wechatEditAccessKey } from './use-wechat-access';
import { bindGuideRequest } from '@/components/mobile-entry/h5-entry'; // jdy2-wxbind: tab import
import MobileEntry from './mobile-entry/page.vue';
import WechatAutoReply from './wechat-auto-reply/page.vue';
import WechatConfig from './wechat-config/page.vue';
import WechatDomainVerify from './wechat-domain-verify/page.vue';
import WechatMenu from './wechat-menu/page.vue';
import WechatMessage from './wechat-message/page.vue';
import WechatPublish from './wechat-publish/page.vue';
import WechatPush from './wechat-push/page.vue';
import WechatReceive from './wechat-receive/page.vue';

export type WechatSortOrder = 'ascending' | 'descending' | null;

export interface WechatSortState {
  prop: string;
  order: WechatSortOrder;
}

export const WECHAT_PAGE_SIZES = [10, 15, 20, 50];
export const WECHAT_DEFAULT_PAGE_SIZE = 15;

export function compareText(a?: string | null, b?: string | null) {
  return (a || '').localeCompare(b || '', 'zh-CN');
}

export function compareDateTime(a?: string | null, b?: string | null) {
  return new Date(a || 0).getTime() - new Date(b || 0).getTime();
}

export function compareNumber(a = 0, b = 0) {
  return a - b;
}

export function applyWechatTableSort<T>(
  list: T[],
  sortState: WechatSortState | undefined,
  sorters: Record<string, (a: T, b: T) => number>,
) {
  if (!sortState?.prop || !sortState.order) return list;
  const sorter = sorters[sortState.prop];
  if (!sorter) return list;
  const direction = sortState.order === 'descending' ? -1 : 1;
  return [...list].sort((a, b) => sorter(a, b) * direction);
}

export function paginateWechatList<T>(list: T[], page: number, pageSize: number) {
  const start = (page - 1) * pageSize;
  return list.slice(start, start + pageSize);
}

export function useWechatTableSort(
  refetch: () => void,
  options?: {
    resetPage?: () => void;
    tableRef?: { value: TableInstance | undefined };
  },
) {
  const sortState = ref<WechatSortState>({ prop: '', order: null });

  function handleSortChange({ prop, order }: { prop: string; order: WechatSortOrder }) {
    sortState.value = {
      prop: prop || '',
      order: order ?? null,
    };
    options?.resetPage?.();
    refetch();
  }

  function resetSort() {
    sortState.value = { prop: '', order: null };
    options?.tableRef?.value?.clearSort();
  }

  return {
    sortState,
    handleSortChange,
    resetSort,
  };
}

export function useWechatTableHeight() {
  const tableWrapRef = ref<HTMLElement | null>(null);
  const tableHeight = ref(320);

  useResizeObserver(tableWrapRef, (entries) => {
    const entry = entries[0];
    if (!entry) return;
    const height = Math.floor(entry.contentRect.height);
    if (height > 0) tableHeight.value = height;
  });

  return { tableWrapRef, tableHeight };
}

export function useWechatImagePreview() {
  const imagePreviewVisible = ref(false);
  const imagePreviewUrl = ref('');

  function openImagePreview(url?: string) {
    if (!url) return;
    imagePreviewUrl.value = url;
    imagePreviewVisible.value = true;
  }

  return {
    imagePreviewVisible,
    imagePreviewUrl,
    openImagePreview,
  };
}

type WechatTabKey =
  | 'entry' // jdy2-wxbind: tab key
  | 'config'
  | 'menu'
  | 'message'
  | 'auto-reply'
  | 'publish'
  | 'push'
  | 'receive'
  | 'domain-verify';

interface WechatTabItem {
  key: WechatTabKey;
  label: string;
  component: Component;
}

const wechatTabs: WechatTabItem[] = [
  { key: 'entry', label: '手机端入口', component: MobileEntry }, // jdy2-wxbind: first tab
  { key: 'menu', label: '公众号菜单', component: WechatMenu },
  { key: 'message', label: '微信消息', component: WechatMessage },
  { key: 'auto-reply', label: '自动回复', component: WechatAutoReply },
  { key: 'publish', label: '发布信息', component: WechatPublish },
  { key: 'push', label: '消息推送', component: WechatPush },
  { key: 'receive', label: '接收消息', component: WechatReceive },
  { key: 'domain-verify', label: '域名校验', component: WechatDomainVerify },
  { key: 'config', label: '高级设置', component: WechatConfig }, // jdy2-wxbind: last tab
];

const listTabKeys: WechatTabKey[] = ['message', 'auto-reply', 'publish', 'push', 'receive'];

export default defineComponent({
  name: 'UserCenterWechatService',
  setup() {
    const router = useRouter();
    const authStore = useAuthStore();
    const allowed = ref(false);
    const canEdit = computed(() => allowed.value);
    provide(wechatEditAccessKey, canEdit);
    onMounted(async () => {
      const access =
        authStore.wechatServiceAccess === 'edit'
          ? 'edit'
          : await authStore.refreshWechatServiceAccess();
      if (access !== 'edit') {
        await router.replace({ name: '403' });
        return;
      }
      allowed.value = true;
    });
    const activeTab = ref<WechatTabKey>('entry'); // jdy2-wxbind: default tab
    // 顶栏点「绑定公众号」时页面可能已经开着、停在别的页签
    watch(bindGuideRequest, () => {
      activeTab.value = 'entry';
    });

    const isListTab = computed(() => listTabKeys.includes(activeTab.value));

    const activeComponent = computed(
      () =>
        wechatTabs.find((tab) => tab.key === activeTab.value)?.component ?? wechatTabs[0].component,
    );

    function selectTab(key: WechatTabKey) {
      activeTab.value = key;
    }

    return {
      allowed,
      wechatTabs,
      activeTab,
      isListTab,
      activeComponent,
      selectTab,
    };
  },
});
</script>

<template>
  <div class="wechat-service-layout h-full min-h-0">
    <div
      class="wechat-service-layout__panel h-full min-h-0 flex flex-col overflow-hidden card-wrapper"
    >
      <header class="wechat-service-layout__header flex-shrink-0">
        <nav class="wechat-tabs" role="tablist">
          <button
            v-for="tab in wechatTabs"
            :key="tab.key"
            type="button"
            role="tab"
            class="wechat-tabs__item"
            :class="{ 'wechat-tabs__item--active': activeTab === tab.key }"
            :aria-selected="activeTab === tab.key"
            @click="selectTab(tab.key)"
          >
            <span class="wechat-tabs__label">{{ tab.label }}</span>
          </button>
        </nav>
      </header>
      <main
        class="wechat-service-layout__content min-h-0 flex-1 p-16px"
        :class="
          activeTab === 'menu'
            ? 'overflow-x-auto overflow-y-hidden'
            : isListTab
              ? 'flex flex-col overflow-hidden'
              : 'overflow-y-auto'
        "
      >
        <KeepAlive v-if="allowed">
          <component
            :is="activeComponent"
            :key="activeTab"
            :class="{ 'min-h-0 flex-1': isListTab }"
          />
        </KeepAlive>
      </main>
    </div>
  </div>
</template>

<style scoped lang="scss">
.wechat-service-layout__panel {
  border: 1px solid var(--el-border-color-lighter);
  background: rgb(var(--container-bg-color));
}

.wechat-service-layout__header {
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.wechat-tabs {
  display: flex;
  flex-wrap: nowrap;
  align-items: stretch;
  margin: 0;
  padding: 0 16px;
  overflow-x: auto;
  background: rgb(var(--container-bg-color));
}

.wechat-tabs__item {
  position: relative;
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  height: 44px;
  margin: 0;
  padding: 0 16px;
  border: none;
  border-radius: 0;
  background: transparent;
  color: var(--el-text-color-regular);
  font-size: var(--el-font-size-base);
  line-height: 1;
  white-space: nowrap;
  cursor: pointer;

  &:hover {
    color: var(--el-text-color-primary);
  }

  &--active {
    color: var(--el-color-primary);
    font-weight: 500;

    &::after {
      position: absolute;
      right: 0;
      bottom: 0;
      left: 0;
      height: 2px;
      background: var(--el-color-primary);
      content: '';
    }
  }
}

.wechat-tabs__label {
  flex-shrink: 0;
}
</style>

<style lang="scss">
@use './wechat-page.scss';
@use './wechat-dialog.scss';
</style>
