/**
 * jdy2：站内信 HTTP 兜底轮询（由 patch-upstream.mjs 接进 mqtt/index.ts）。
 * 实时推送没连上（5174 默认 VITE_MQTT_ENABLED=false）时，上游只在登录那一刻拉一次角标；
 * 这里在页面可见时按间隔调用 initMessageService 里的 refreshInbox（角标 1 次；已打开收件箱时节流补拉列表）。
 * 收件人由 crontab 按登录 Token 判定，轮询不带任何 MQTT 凭证。
 *
 * VITE_MESSAGE_POLL_MS：MQTT 未连上时的间隔，默认 45000；0 关闭。最小 15000。
 * MQTT 已连上时只做低频兜底（间隔 ×6，至少 5 分钟），新消息照常走推送。
 */
import { mqttRuntimeStatus } from './mqtt-client';

const DEFAULT_POLL_MS = 45_000;
const MIN_POLL_MS = 15_000;
const CONNECTED_MIN_MS = 300_000;

let pollTimer: ReturnType<typeof setTimeout> | null = null;
let visibilityHandler: (() => void) | null = null;
let lastRefreshAt = 0;

function basePollMs(): number {
  const raw = Number(import.meta.env.VITE_MESSAGE_POLL_MS ?? DEFAULT_POLL_MS);
  if (!Number.isFinite(raw) || raw <= 0) return 0;
  return Math.max(MIN_POLL_MS, raw);
}

function currentPollMs(base: number): number {
  return mqttRuntimeStatus.value === 'connected' ? Math.max(CONNECTED_MIN_MS, base * 6) : base;
}

function isVisible(): boolean {
  return typeof document === 'undefined' || document.visibilityState !== 'hidden';
}

export function stopJdy2BadgePoll(): void {
  if (pollTimer) {
    clearTimeout(pollTimer);
    pollTimer = null;
  }
  if (visibilityHandler && typeof document !== 'undefined') {
    document.removeEventListener('visibilitychange', visibilityHandler);
  }
  visibilityHandler = null;
}

export function startJdy2BadgePoll(refresh: () => void): void {
  stopJdy2BadgePoll();
  const base = basePollMs();
  if (!base) return;
  lastRefreshAt = Date.now();

  const tick = () => {
    pollTimer = null;
    if (isVisible()) {
      lastRefreshAt = Date.now();
      refresh();
    }
    pollTimer = setTimeout(tick, currentPollMs(base));
  };
  pollTimer = setTimeout(tick, currentPollMs(base));

  // 切回标签页时若已超过一个间隔，立刻补一次，不等下一个 tick
  visibilityHandler = () => {
    if (!isVisible()) return;
    if (Date.now() - lastRefreshAt < currentPollMs(base)) return;
    lastRefreshAt = Date.now();
    refresh();
  };
  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', visibilityHandler);
  }
}
