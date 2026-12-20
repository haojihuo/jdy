/**
 * 迟到宿主 AUTH 是否应重新走 init。
 * 首次握手成功时 Token 会在 ensureEntered 之前到达，此时 authUser 仍为空，不能据此重入。
 * 仅当首次等待已超时、页面已进入拦截页时，才允许用晚到的 Token 再进一次门。
 */
export function shouldRetryInitOnLateHostAuth({
  gated = false,
  hostAuthTimedOut = false,
  retryUsed = false
} = {}) {
  return Boolean(gated && hostAuthTimedOut && !retryUsed);
}
