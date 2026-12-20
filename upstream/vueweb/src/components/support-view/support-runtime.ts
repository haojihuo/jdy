import axios from 'axios';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { ElMessageBox } from 'element-plus';
import type { WatermarkProps } from 'element-plus';
import { getServiceBaseURL } from '@/utils/service';
import {
  clearSupportSession,
  formatSupportRemaining,
  isSupportMode,
  readSupportSession,
  supportRemainingMs,
  supportToken,
} from './support-session';
import { supportEndedUrl } from './support-boot';

/**
 * Y3 代查看的运行时（patches.d/93 接进上游）：
 *   - service/request/shared.ts handleHttpUnauthorized：代查看标签页 401 → 结束代查看（不走 resetStore，那会清登录态跳登录页）；
 *   - store/modules/auth logout、头像「退出登录」：= 结束代查看；
 *   - App.vue：全屏水印（员工名 + 会话号 + 只读 + 时间，红色）。
 * 不 import router / store（shared.ts 被很多地方引，避免循环）；跳转用 location.replace 整页刷新。
 */

let ending = false;

export function endSupportSession(reason: 'expired' | 'exit' | string = 'expired'): void {
  if (ending) return;
  ending = true;
  clearSupportSession();
  window.location.replace(supportEndedUrl(reason));
}

/** 主动结束：先让网关结束会话（只读 token 立即失效），再清本地、尝试关标签页 */
export async function exitSupportView(confirm = true): Promise<void> {
  if (!isSupportMode()) return;
  if (confirm) {
    try {
      await ElMessageBox.confirm('结束后本标签页的只读会话立即失效，需要时请重新申请。', '结束代查看', {
        confirmButtonText: '结束代查看',
        cancelButtonText: '取消',
        type: 'warning',
      });
    } catch {
      return;
    }
  }
  const token = supportToken();
  if (token) {
    try {
      await axios.post(`${getServiceBaseURL()}/api/v1/support-view/exit`, {}, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
    } catch {
      // 已失效 / 网络失败：本地照样清；服务端会话到期自然失效
    }
  }
  clearSupportSession();
  try {
    window.close();
  } catch {
    // 不是脚本打开的标签页关不掉
  }
  window.setTimeout(() => window.location.replace(supportEndedUrl('exit')), 300);
}

/** patch 进 handleHttpUnauthorized 开头；返回 true 表示已处理 */
export function handleSupportUnauthorized(): boolean {
  if (!isSupportMode()) return false;
  endSupportSession('expired');
  return true;
}

/** base 布局里的横幅挂了几条（挂了就不再显示 App 级浮动条） */
export const supportBannerMounted = ref(0);

/** 水印时间（分钟级）：只在代查看标签页开定时器 */
export const supportClock = ref(Date.now());
if (typeof window !== 'undefined' && readSupportSession()) {
  window.setInterval(() => {
    supportClock.value = Date.now();
  }, 60_000);
}

export function supportWatermarkProps(now: Date = new Date()): WatermarkProps | null {
  const s = readSupportSession();
  if (!s) return null;
  const pad = (n: number) => String(n).padStart(2, '0');
  const stamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}`;
  const who = `平台协助 ${s.info.staff_name || ''}`.trim();
  return {
    content: [`${who} · 只读`, `${s.info.session_no || ''} ${stamp}`.trim()],
    cross: true,
    fontSize: 14,
    lineHeight: 18,
    gap: [110, 110],
    rotate: -18,
    zIndex: 9999,
    font: { color: 'rgba(220, 38, 38, 0.14)' },
  } as WatermarkProps;
}

/** 横幅用：会话信息 + 倒计时；到期主动结束（不等下一次请求 401） */
export function useSupportSession() {
  const session = readSupportSession();
  const now = ref(Date.now());
  let timer: number | undefined;
  const remainingMs = computed(() => (session ? supportRemainingMs(session.info, now.value) : null));
  const remainingText = computed(() => formatSupportRemaining(remainingMs.value));
  onMounted(() => {
    if (!session) return;
    timer = window.setInterval(() => {
      now.value = Date.now();
      if (remainingMs.value !== null && remainingMs.value <= 0) endSupportSession('expired');
    }, 15_000);
  });
  onBeforeUnmount(() => {
    if (timer) window.clearInterval(timer);
  });
  return { active: Boolean(session), info: session?.info ?? null, remainingText };
}
