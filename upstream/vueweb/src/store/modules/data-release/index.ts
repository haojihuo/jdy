import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { defineStore } from 'pinia';
import axios from 'axios';
import { fetchReleaseMe } from '@/service/api/release-me';
import { dropDownload } from '@/components/data-release/release-download-task';
import { FREEZE_OPEN_ROUTES, type ReleaseMe, bannerView, isBlocked } from '@/components/data-release/release-model';
import type { ExportFlag } from '@/components/data-release/release-export-model';
import { useAuthStore } from '../auth';

/**
 * 本企业的到期、冻结状态（契约 product/67 §12）。me = null 时页面和没有这个功能完全一样：
 * 开关没开、规则没生效、接口失败、接口还没上线（404）、返回看不懂，都是 null。
 */
export const useReleaseStore = defineStore('jdy2-release', () => {
  const me = ref<ReleaseMe | null>(null);
  /** 整包导出入口；null = 没有这个功能。续费后 me 是 null，但在做的、做好的导出还能看 */
  const exp = ref<ExportFlag | null>(null);
  const blocked = computed(() => isBlocked(me.value));
  const banner = computed(() => bannerView(me.value));
  const stayFreeOpen = ref(false);
  let seq = 0;
  let last = 0;

  async function refresh() {
    const mine = ++seq;
    last = Date.now();
    let next: { me: ReleaseMe | null; exp: ExportFlag | null };
    try {
      next = await fetchReleaseMe();
    } catch {
      next = { me: null, exp: null }; // 不知道就照现在的样子，不能显示成已到期或已冻结
    }
    if (mine !== seq) return;
    me.value = next.me;
    exp.value = next.exp;
  }

  /** 冻结时整页换成说明；费用中心和改密码页除外 */
  const coversRoute = (name: unknown) => blocked.value && !FREEZE_OPEN_ROUTES.includes(String(name ?? ''));
  const since = () => Date.now() - last;
  function clear() {
    seq += 1;
    me.value = null;
    exp.value = null;
    stayFreeOpen.value = false;
    dropDownload(); // 换企业、退出登录：别把上一家的数据接着下完
  }

  return { me, exp, blocked, banner, stayFreeOpen, refresh, coversRoute, since, clear };
});

const POLL_MS = 5 * 60 * 1000;
let hooked = false;

/** 别的请求被冻结闸门挡了：马上重新查一次状态（10 秒内只查一次） */
function hookFrozenResponse() {
  if (hooked) return;
  hooked = true;
  axios.interceptors.response.use(undefined, (error) => {
    const code = (error as { response?: { data?: { code?: string } } })?.response?.data?.code;
    if (code === 'COMPANY_FROZEN' || code === 'COMPANY_RELEASED') {
      const store = useReleaseStore();
      if (store.since() > 10_000) void store.refresh();
    }
    return Promise.reject(error);
  });
}

/** 放在基础布局里：进来查一次、换企业再查；只有状态生效时才每 5 分钟和切回页面时再查 */
export function useReleaseWatch() {
  const store = useReleaseStore();
  const auth = useAuthStore();
  hookFrozenResponse();
  watch(
    () => [auth.isLogin, auth.userInfo.companyId] as const,
    ([login, cid], old) => {
      if (!old || old[0] !== login || old[1] !== cid) store.clear();
      if (login && cid) void store.refresh();
    },
    { immediate: true },
  );
  const tick = () => {
    if (store.me && auth.isLogin && document.visibilityState === 'visible' && store.since() > 60_000) void store.refresh();
  };
  let timer: ReturnType<typeof setInterval> | undefined;
  onMounted(() => {
    timer = setInterval(tick, POLL_MS);
    document.addEventListener('visibilitychange', tick);
  });
  onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', tick);
  });
  return store;
}
