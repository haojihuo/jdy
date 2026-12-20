import { type MenuLoadDecision, resolveMenuLoad } from '@/router/server-menu-access';

/** 一次菜单请求开始时的登录会话。token 与企业标识一起比较。 */
export interface MenuSessionStamp {
  token: string;
  companyId: string;
}

interface MenuLoadRequest {
  serial: number;
  token: string;
  companyId: string;
  signal: AbortSignal;
}

/**
 * 菜单请求代次。
 * 计数放在 store 状态之外，Pinia 重置不会把它拨回 0，避免旧请求与新请求序号撞车。
 */
export function createMenuLoadGate() {
  let serial = 0;
  let active: {
    serial: number;
    token: string;
    companyId: string;
    abort: AbortController;
  } | null = null;

  function begin(session: MenuSessionStamp): MenuLoadRequest {
    active?.abort.abort();
    serial += 1;
    const abort = new AbortController();
    active = {
      serial,
      token: session.token,
      companyId: session.companyId,
      abort,
    };
    return {
      serial,
      token: session.token,
      companyId: session.companyId,
      signal: abort.signal,
    };
  }

  function invalidate() {
    serial += 1;
    active?.abort.abort();
    active = null;
  }

  function isCurrent(request: MenuLoadRequest, sessionNow: MenuSessionStamp): boolean {
    return (
      active !== null &&
      active.serial === request.serial &&
      sessionNow.token !== '' &&
      sessionNow.token === request.token &&
      sessionNow.companyId === request.companyId
    );
  }

  return { begin, invalidate, isCurrent };
}

export type MenuLoadGate = ReturnType<typeof createMenuLoadGate>;

/**
 * 拉取菜单并决定是否写入授权。
 * 只有仍是最新请求、会话未变且当前仍登录时才提交结果。过期的成功、失败和异常都不提交。
 */
export async function loadAuthoritativeMenu(input: {
  gate: MenuLoadGate;
  readSession: () => MenuSessionStamp;
  fetchMenu: (signal: AbortSignal) => Promise<{ data: unknown; error: unknown }>;
  applyDecision: (decision: MenuLoadDecision) => void;
}): Promise<void> {
  const started = input.readSession();
  const request = input.gate.begin(started);
  input.applyDecision({ authoritative: false, menus: null });

  if (started.token === '') return;

  let payload: unknown = null;
  let failed = true;
  try {
    const result = await input.fetchMenu(request.signal);
    payload = result.data;
    failed = Boolean(result.error);
  } catch {
    failed = true;
  }

  const current = input.readSession();
  if (!input.gate.isCurrent(request, current)) return;

  input.applyDecision(
    resolveMenuLoad({
      hasToken: current.token !== '',
      payload,
      failed,
    }),
  );
}

/** route store 使用的菜单加载器。失效会作废在途请求，并清空当前授权。 */
export function createRouteMenuController(options: {
  readSession: () => MenuSessionStamp;
  fetchMenu: (signal: AbortSignal) => Promise<{ data: unknown; error: unknown }>;
  commit: (decision: MenuLoadDecision) => void;
}) {
  const gate = createMenuLoadGate();

  return {
    invalidate() {
      gate.invalidate();
      options.commit({ authoritative: false, menus: null });
    },
    load() {
      return loadAuthoritativeMenu({
        gate,
        readSession: options.readSession,
        fetchMenu: options.fetchMenu,
        applyDecision: options.commit,
      });
    },
  };
}
