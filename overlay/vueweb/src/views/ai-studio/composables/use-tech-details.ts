import { computed, ref } from 'vue';
import { useAuthStore } from '@/store/modules/auth';
import { loadPartnerEntry, usePartnerEntry } from '@/components/partner/use-partner-entry';
import { defaultsOn } from './plain-words';

/**
 * 「看技术细节」开关（product/41 第 6 节）：打开后，AI 的原话、字段类型、审批节点、操作清单照原样显示。
 * 按人记在本机；没点过时，企业管理员和服务商默认打开，其他人默认关（第 9 节拍板点 1 的建议）。
 * 工作台和系统里的悬浮窗共用这一个开关。
 */

const STORE_PREFIX = 'jdy2.ai-studio.tech-details.';
const chosen = ref<boolean | null>(null);
let loadedFor = '';

function storeKey(): string {
  const info = useAuthStore().userInfo as unknown as Record<string, unknown>;
  return `${STORE_PREFIX}${String(info.companyId ?? '')}:${String(info.userId ?? info.id ?? '')}`;
}

function readChoice(key: string): boolean | null {
  try {
    const raw = localStorage.getItem(key);
    if (raw === '1') return true;
    return raw === '0' ? false : null;
  } catch {
    return null;
  }
}

export function useTechDetails() {
  const auth = useAuthStore();
  const partner = usePartnerEntry();
  const key = storeKey();

  // 换了企业或换了人：重新读他自己的选择
  if (loadedFor !== key) {
    loadedFor = key;
    chosen.value = readChoice(key);
    loadPartnerEntry().catch(() => undefined);
  }

  const on = computed<boolean>({
    get: () => {
      if (chosen.value !== null) return chosen.value;
      const info = auth.userInfo as unknown as Record<string, unknown>;
      return defaultsOn(info.identity, info.isOwner, partner.isPartner.value);
    },
    set: (value) => {
      chosen.value = value;
      try {
        localStorage.setItem(storeKey(), value ? '1' : '0');
      } catch {
        // 无痕模式写不进：本次打开期间照样生效
      }
    },
  });

  return { on };
}
