import { ref } from 'vue';
import type { SystemConfigItem } from '@/service/api/system-app';
import { fetchDesignableByState } from '@/service/api/system-close';
import { useSystemConfigListStore } from '@/store/modules/system-config-list';
import { type SystemStateFilter, pickByState } from './system-close-model';

/**
 * 系统配置页的列表：使用中 / 已关闭 / 全部。
 * 使用中的照旧放在共用 store 里；已关闭的只留在本页，不写回 store，免得跑到别的页面去。
 */
export function useSystemStateList() {
  const store = useSystemConfigListStore();
  const stateFilter = ref<SystemStateFilter>('active');
  const systems = ref<SystemConfigItem[]>(pickByState(store.designableItems, 'active'));
  const listLoading = ref(false);
  const listFailed = ref(false);
  let latest = 0;

  /** 快速切换筛选时只认最后一次 */
  async function loadByState() {
    latest += 1;
    const mine = latest;
    const state = stateFilter.value;
    listLoading.value = true;
    try {
      const [filtered] = await Promise.all([
        state === 'active' ? null : fetchDesignableByState(state),
        store.fetchDesignableList(),
      ]);
      if (mine !== latest) return;
      systems.value = pickByState(filtered ?? store.designableItems, state);
      listFailed.value = false;
    } catch (error) {
      if (mine !== latest) return;
      systems.value = [];
      listFailed.value = true;
      throw error;
    } finally {
      if (mine === latest) listLoading.value = false;
    }
  }

  return { stateFilter, systems, listLoading, listFailed, loadByState };
}
