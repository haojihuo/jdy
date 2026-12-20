import { computed, ref, shallowRef } from 'vue';
import { failedSections, sectionData } from '../customer-center-utils';

/**
 * 取数状态：loading / data / 「暂不可用」原因 / 重试。loader 不抛（service 层已把失败转成 available=false），这里再兜一层。
 * 页签数据是 C0 的 TabEnvelope 时，用 section(key) 取某个 ok 区块的 data，failed 列出不 ok 的区块（顶部提示）。
 */
export function useResult<T>(loader: () => Promise<Api.CustomerCenter.Result<T>>) {
  const loading = ref(false);
  const loaded = ref(false);
  const data = shallowRef<T | null>(null);
  const reason = ref<string | null>(null);
  let seq = 0;

  async function load() {
    seq += 1;
    const my = seq;
    loading.value = true;
    try {
      const res = await loader();
      if (my !== seq) return;
      data.value = res.available ? res.data : null;
      reason.value = res.available && res.data !== null ? null : res.reason || '数据暂不可用';
    } catch {
      if (my !== seq) return;
      data.value = null;
      reason.value = '数据暂不可用';
    } finally {
      if (my === seq) {
        loading.value = false;
        loaded.value = true;
      }
    }
  }

  return { loading, loaded, data, reason, load };
}

export function useTabEnvelope(loader: () => Promise<Api.CustomerCenter.Result<Api.CustomerCenter.TabEnvelope>>) {
  const r = useResult(loader);
  const failed = computed(() => failedSections(r.data.value));
  function section<T>(key: string): T | null {
    return sectionData<T>(r.data.value, key);
  }
  return { ...r, failed, section };
}
