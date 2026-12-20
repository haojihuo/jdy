/**
 * 跨域 iframe 宿主握手：通过 postMessage 接收 Token / companyId / userId。
 * Token 仅存内存，不写 URL / localStorage / Cookie。
 */

export const HOST_MSG = {
  CHILD_READY: "QRSTUDIO_CHILD_READY",
  HOST_AUTH: "QRSTUDIO_HOST_AUTH",
  HOST_AUTH_CLEAR: "QRSTUDIO_HOST_AUTH_CLEAR",
  /** 宿主页签切回：已登录则只刷新业务数据，不重走 bootstrap */
  HOST_RESUME: "QRSTUDIO_HOST_RESUME"
};

/** localhost / 127.0.0.1 / ::1 互相视为等价，避免宿主与 iframe 主机名写法不一致。 */
export function originAliases(origin) {
  if (!origin || typeof origin !== "string") return [];
  let url;
  try {
    url = new URL(origin);
  } catch {
    return [];
  }
  const aliases = new Set([url.origin]);
  const host = url.hostname;
  const loopbacks = ["localhost", "127.0.0.1", "[::1]", "::1"];
  if (loopbacks.includes(host)) {
    for (const h of ["localhost", "127.0.0.1"]) {
      const next = new URL(url.href);
      next.hostname = h;
      aliases.add(next.origin);
    }
  }
  return [...aliases];
}

/**
 * @param {string} origin
 * @param {{ allowedOrigins?: string[], allowDevHostOrigins?: boolean }} [opts]
 */
export function isAllowedHostOrigin(origin, opts = {}) {
  if (!origin || typeof origin !== "string") return false;
  const allowed = Array.isArray(opts.allowedOrigins) ? opts.allowedOrigins : [];
  const candidates = originAliases(origin);
  for (const item of allowed) {
    for (const alias of originAliases(item)) {
      if (candidates.includes(alias)) return true;
    }
  }
  if (opts.allowDevHostOrigins === false) return false;

  let url;
  try {
    url = new URL(origin);
  } catch {
    return false;
  }
  if (url.protocol !== "http:" && url.protocol !== "https:") return false;
  const host = url.hostname;
  if (host === "localhost" || host === "127.0.0.1" || host === "[::1]" || host === "::1") {
    return true;
  }
  if (/^192\.168\.\d{1,3}\.\d{1,3}$/.test(host)) return true;
  if (/^10\.\d{1,3}\.\d{1,3}\.\d{1,3}$/.test(host)) return true;
  if (/^172\.(1[6-9]|2\d|3[0-1])\.\d{1,3}\.\d{1,3}$/.test(host)) return true;
  return false;
}

/**
 * @param {unknown} data
 * @returns {{ type: string, version: number, token?: string, companyId?: string|number, userId?: string|number } | null}
 */
export function parseHostMessage(data) {
  if (!data || typeof data !== "object") return null;
  const msg = /** @type {Record<string, unknown>} */ (data);
  if (msg.version !== 1) return null;
  if (typeof msg.type !== "string") return null;
  return /** @type {any} */ (msg);
}

/**
 * @param {{
 *   allowedOrigins?: string[],
 *   allowDevHostOrigins?: boolean,
 *   onAuth?: (payload: { token: string, companyId?: any, userId?: any }) => void,
 *   onClear?: () => void,
 *   onResume?: () => void
 * }} options
 */
export function createHostBridge(options = {}) {
  const allowedOrigins = options.allowedOrigins || [];
  const allowDevHostOrigins = options.allowDevHostOrigins !== false;
  let stopped = false;
  let authResolved = false;
  /** @type {number[]} */
  const announceTimers = [];
  /** @type {(value: { source: 'host'|'timeout', data?: any }) => void} */
  let resolveWait = () => {};
  const waitPromise = new Promise(resolve => {
    resolveWait = resolve;
  });

  function originOk(origin) {
    return isAllowedHostOrigin(origin, { allowedOrigins, allowDevHostOrigins });
  }

  function announceReady() {
    if (stopped || typeof window === "undefined" || !window.parent || window.parent === window) return;
    const targets = new Set();
    if (document.referrer) {
      try {
        const refOrigin = new URL(document.referrer).origin;
        if (originOk(refOrigin)) {
          // postMessage 的 targetOrigin 必须与父窗口的真实 origin 完全一致，
          // 不能把 localhost 和 127.0.0.1 的等价校验别名一起发送出去。
          targets.add(refOrigin);
        }
      } catch {
        // ignore
      }
    }
    if (!targets.size) {
      const ancestorOrigin = window.location.ancestorOrigins?.[0];
      if (ancestorOrigin && originOk(ancestorOrigin)) targets.add(ancestorOrigin);
    }
    // Firefox 无 ancestorOrigins，父页也可能不带 referrer：再用配置里的原始 origin 试发，
    // 仍然不用 localhost/127.0.0.1 别名，避免 postMessage 目标与父窗口不一致。
    if (!targets.size) {
      for (const origin of allowedOrigins) {
        if (origin && originOk(origin)) targets.add(origin);
      }
    }
    const payload = { type: HOST_MSG.CHILD_READY, version: 1 };
    targets.forEach(origin => {
      try {
        window.parent.postMessage(payload, origin);
      } catch {
        // ignore：目标 Origin 与 parent 不一致时浏览器会抛错
      }
    });
  }

  function onMessage(event) {
    if (stopped) return;
    if (typeof window !== "undefined" && event.source !== window.parent) return;
    if (!originOk(event.origin)) return;
    const msg = parseHostMessage(event.data);
    if (!msg) return;

    if (msg.type === HOST_MSG.HOST_AUTH) {
      const token = msg.token == null ? "" : String(msg.token).trim();
      if (!token) return;
      const payload = {
        token,
        companyId: msg.companyId,
        userId: msg.userId
      };
      options.onAuth?.(payload);
      if (!authResolved) {
        authResolved = true;
        resolveWait({ source: "host", data: payload });
      }
      return;
    }

    if (msg.type === HOST_MSG.HOST_AUTH_CLEAR) {
      options.onClear?.();
      return;
    }

    if (msg.type === HOST_MSG.HOST_RESUME) {
      options.onResume?.();
    }
  }

  function start() {
    if (typeof window === "undefined") return;
    window.addEventListener("message", onMessage);
    announceReady();
    // iframe load / 宿主监听注册可能晚于首次 READY，补发几次降低握手丢失
    [300, 1000, 2500].forEach(delay => {
      announceTimers.push(
        window.setTimeout(() => {
          if (!stopped && !authResolved) announceReady();
        }, delay)
      );
    });
  }

  function stop() {
    stopped = true;
    announceTimers.forEach(id => clearTimeout(id));
    announceTimers.length = 0;
    if (typeof window !== "undefined") {
      window.removeEventListener("message", onMessage);
    }
  }

  /**
   * @param {number} timeoutMs
   * @returns {Promise<{ source: 'host'|'timeout', data?: any }>}
   */
  function waitForHostAuth(timeoutMs) {
    if (authResolved) return waitPromise;
    const ms = Math.max(0, Number(timeoutMs) || 0);
    if (ms <= 0) {
      if (!authResolved) {
        authResolved = true;
        resolveWait({ source: "timeout" });
      }
      return waitPromise;
    }
    return Promise.race([
      waitPromise,
      new Promise(resolve => {
        setTimeout(() => {
          if (!authResolved) {
            authResolved = true;
            resolveWait({ source: "timeout" });
          }
          resolve({ source: "timeout" });
        }, ms);
      })
    ]);
  }

  return { start, stop, waitForHostAuth, announceReady };
}

/**
 * 将宿主信息挂到内存中的 QRStudioHost（不落盘）。
 * @param {{ token: string, companyId?: any, userId?: any }} auth
 */
export function installMemoryHost(auth) {
  if (typeof window === "undefined" || !auth?.token) return;
  // 同域已注入的外部 Host 不覆盖
  if (window.QRStudioHost && window.QRStudioHost.__external) return;
  const token = String(auth.token);
  const companyId = auth.companyId;
  const userId = auth.userId;
  window.QRStudioHost = {
    __external: false,
    getToken: async () => token,
    getCompanyId: async () => (companyId == null || companyId === "" ? null : companyId),
    getUserId: async () => (userId == null || userId === "" ? null : userId)
  };
}
