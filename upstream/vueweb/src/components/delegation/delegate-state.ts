import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { delegateRemainingMs, formatRemaining, readDelegateSession } from './delegate-session';
import { endDelegateSession } from './delegate-runtime';

/** 横幅是否已经挂在 base 布局里（挂了就不再显示 App 级的浮动条，避免两条） */
export const delegateBannerMounted = ref(0);

/** 水印上的时间（分钟级）：委托模式下每分钟走一次，App.vue 的水印 computed 依赖它刷新；非委托模式不开定时器 */
export const delegateClock = ref(Date.now());
if (typeof window !== 'undefined' && readDelegateSession()) {
  window.setInterval(() => {
    delegateClock.value = Date.now();
  }, 60_000);
}

/**
 * 委托会话的只读视图 + 倒计时。会话信息在进入时写定，进入 / 退出都会整页刷新，所以这里读一次即可。
 * 到期时（绝对 8 小时 / 授权到期）主动结束，不等下一次请求 401。
 */
export function useDelegateSession() {
  const session = readDelegateSession();
  const now = ref(Date.now());
  let timer: number | undefined;

  const remainingMs = computed(() => (session ? delegateRemainingMs(session.info, now.value) : null));
  const remainingText = computed(() => formatRemaining(remainingMs.value));

  onMounted(() => {
    if (!session) return;
    timer = window.setInterval(() => {
      now.value = Date.now();
      if (remainingMs.value !== null && remainingMs.value <= 0) endDelegateSession('expired');
    }, 30_000);
  });
  onBeforeUnmount(() => {
    if (timer) window.clearInterval(timer);
  });

  return { session, info: session?.info ?? null, active: Boolean(session), remainingText };
}
