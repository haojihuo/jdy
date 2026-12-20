import { ref } from 'vue';
import { defineStore } from 'pinia';
import {
  extractSystemAppErrorMessage,
  fetchAccessibleSystemApps,
  fetchDesignableSystemApps,
  mapSystemAppToConfigItem,
} from '@/service/api/system-app';
import { type SystemConfigItem, getSystemConfigList } from '@/service/mock/system-config';
import { SetupStoreId } from '@/enum';

export const useSystemConfigListStore = defineStore(SetupStoreId.SystemConfigList, () => {
  /** 全量系统（系统配置管理页） */
  const items = ref<SystemConfigItem[]>([]);
  /** 当前用户可访问系统（CUBE 侧栏） */
  const accessibleItems = ref<SystemConfigItem[]>([]);
  /** 当前用户可搭建系统（表单设计器 build_scope，供 CUBE 系统设置页） */
  const designableItems = ref<SystemConfigItem[]>([]);
  const loading = ref(false);
  const lastError = ref<string | null>(null);

  async function fetchList(keyword?: string) {
    loading.value = true;
    lastError.value = null;
    try {
      items.value = await getSystemConfigList(keyword);
      return true;
    } catch (error) {
      lastError.value = extractSystemAppErrorMessage(error);
      throw error;
    } finally {
      loading.value = false;
    }
  }

  async function fetchAccessibleList() {
    loading.value = true;
    lastError.value = null;
    try {
      const list = await fetchAccessibleSystemApps();
      accessibleItems.value = list.map(mapSystemAppToConfigItem);
      return true;
    } catch (error) {
      lastError.value = extractSystemAppErrorMessage(error);
      throw error;
    } finally {
      loading.value = false;
    }
  }

  async function fetchDesignableList() {
    loading.value = true;
    lastError.value = null;
    try {
      const list = await fetchDesignableSystemApps();
      designableItems.value = list.map(mapSystemAppToConfigItem);
      return true;
    } catch (error) {
      lastError.value = extractSystemAppErrorMessage(error);
      throw error;
    } finally {
      loading.value = false;
    }
  }

  function $reset() {
    items.value = [];
    accessibleItems.value = [];
    designableItems.value = [];
    loading.value = false;
    lastError.value = null;
  }

  return {
    items,
    accessibleItems,
    designableItems,
    loading,
    lastError,
    fetchList,
    fetchAccessibleList,
    fetchDesignableList,
    $reset,
  };
});
