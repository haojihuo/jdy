import { type Ref, ref, watch } from 'vue';
import { fetchSystemShut } from '@/service/api/system-close';
import type { SystemShutKind } from '@/views/basic-settings/cube-system/system-config/close/system-close-model';

/** 地址里的系统不在「我能用的系统」里时，问一下是不是已经关闭或删除（旧链接、旧标签页） */
export function useSystemShut(systemId: Ref<number>, listed: Ref<boolean>) {
  const shut = ref<SystemShutKind | null>(null);
  let latest = 0;

  watch(
    [systemId, listed],
    async ([id, inList]) => {
      latest += 1;
      const mine = latest;
      shut.value = null;
      if (id <= 0 || inList) return;
      const kind = await fetchSystemShut(id);
      if (mine === latest) shut.value = kind;
    },
    { immediate: true },
  );

  return shut;
}
