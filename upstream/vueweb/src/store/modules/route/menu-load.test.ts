import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  type MenuGrantNode,
  decideRouteAccess,
  hasMenuGrant,
} from '../../../router/server-menu-access';
import { type MenuSessionStamp, createRouteMenuController } from './menu-load';

interface MenuResponse {
  data: unknown;
  error: unknown;
}

interface PendingMenu {
  token: string;
  companyId: string;
  signal: AbortSignal;
  resolve: (value: MenuResponse) => void;
  reject: (reason?: unknown) => void;
}

function createHarness() {
  let token = '';
  let companyId = '';
  const state = {
    authoritative: false,
    menus: [] as MenuGrantNode[],
  };
  const pending: PendingMenu[] = [];

  const runtime = createRouteMenuController({
    readSession: () => ({ token, companyId }),
    fetchMenu(signal) {
      return new Promise<MenuResponse>((resolve, reject) => {
        pending.push({ token, companyId, signal, resolve, reject });
      });
    },
    commit(decision) {
      if (decision.authoritative && decision.menus !== null) {
        state.authoritative = true;
        state.menus = decision.menus;
        return;
      }
      state.authoritative = false;
      state.menus = [];
    },
  });

  function setSession(session: MenuSessionStamp) {
    token = session.token;
    companyId = session.companyId;
  }

  function startLoad() {
    const loading = runtime.load();
    const request = pending[pending.length - 1];
    assert.ok(request);
    return { loading, request };
  }

  return { state, runtime, setSession, startLoad };
}

function keysOf(menus: readonly MenuGrantNode[]) {
  return menus.map((item) => item.routeKey);
}

function canOpenQr(state: { authoritative: boolean; menus: readonly MenuGrantNode[] }) {
  return decideRouteAccess({
    routeName: 'basic-settings_qr-code',
    isConstant: false,
    requiresServerMenu: true,
    requiresWechatService: false,
    activeMenu: '',
    isLogin: true,
    mustChangePassword: false,
    wechatResolved: true,
    wechatAccess: null,
    menuGranted: (routeKey) => hasMenuGrant(state.authoritative, state.menus, routeKey),
  });
}

test('企业 A 未完成时切到 B，A 后成功也不能覆盖 B', async () => {
  const harness = createHarness();
  harness.setSession({ token: 'token-a', companyId: 'company-a' });
  const companyA = harness.startLoad();

  harness.runtime.invalidate();
  harness.setSession({ token: 'token-b', companyId: 'company-b' });
  const companyB = harness.startLoad();

  companyB.request.resolve({ data: { menus: [{ routeKey: 'cube' }] }, error: null });
  await companyB.loading;
  companyA.request.resolve({
    data: { menus: [{ routeKey: 'basic-settings_qr-code' }] },
    error: null,
  });
  await companyA.loading;

  assert.equal(harness.state.authoritative, true);
  assert.deepEqual(keysOf(harness.state.menus), ['cube']);
});

test('过期请求失败或抛错时，不清空新会话授权', async () => {
  const failed = createHarness();
  failed.setSession({ token: 'token-a', companyId: 'company-a' });
  const companyA = failed.startLoad();
  failed.runtime.invalidate();
  failed.setSession({ token: 'token-b', companyId: 'company-b' });
  const companyB = failed.startLoad();
  companyB.request.resolve({ data: { menus: [{ routeKey: 'cube' }] }, error: null });
  await companyB.loading;
  companyA.request.resolve({ data: null, error: new Error('company A failed') });
  await companyA.loading;
  assert.deepEqual(keysOf(failed.state.menus), ['cube']);
  assert.equal(failed.state.authoritative, true);

  const thrown = createHarness();
  thrown.setSession({ token: 'token-a', companyId: 'company-a' });
  const oldLoad = thrown.startLoad();
  thrown.runtime.invalidate();
  thrown.setSession({ token: 'token-b', companyId: 'company-b' });
  const nextLoad = thrown.startLoad();
  nextLoad.request.resolve({
    data: { menus: [{ routeKey: 'org-permission_internal-org' }] },
    error: null,
  });
  await nextLoad.loading;
  oldLoad.request.reject(new Error('company A aborted'));
  await oldLoad.loading;
  assert.equal(thrown.state.authoritative, true);
  assert.deepEqual(keysOf(thrown.state.menus), ['org-permission_internal-org']);
});

test('退出后旧请求返回，不能恢复旧菜单', async () => {
  const harness = createHarness();
  harness.setSession({ token: 'token-a', companyId: 'company-a' });
  const loading = harness.startLoad();
  loading.request.resolve({
    data: { menus: [{ routeKey: 'basic-settings_data-factory' }] },
    error: null,
  });
  await loading.loading;
  assert.equal(harness.state.authoritative, true);

  harness.setSession({ token: 'token-a', companyId: 'company-a' });
  const abandoned = harness.startLoad();
  harness.runtime.invalidate();
  harness.setSession({ token: '', companyId: '' });
  abandoned.request.resolve({
    data: { menus: [{ routeKey: 'basic-settings_data-factory' }] },
    error: null,
  });
  await abandoned.loading;

  assert.equal(harness.state.authoritative, false);
  assert.deepEqual(harness.state.menus, []);
  assert.deepEqual(canOpenQr(harness.state), { kind: 'redirect', name: '403' });
});

test('同一会话后发的请求先返回时，先发请求不能覆盖', async () => {
  const harness = createHarness();
  harness.setSession({ token: 'token-a', companyId: 'company-a' });
  const first = harness.startLoad();
  const second = harness.startLoad();

  second.request.resolve({
    data: { menus: [{ routeKey: 'basic-settings_data-factory' }] },
    error: null,
  });
  await second.loading;
  first.request.resolve({ data: { menus: [{ routeKey: 'basic-settings_qr-code' }] }, error: null });
  await first.loading;

  assert.equal(harness.state.authoritative, true);
  assert.deepEqual(keysOf(harness.state.menus), ['basic-settings_data-factory']);
  assert.equal(canOpenQr(harness.state).kind, 'redirect');
});

test('重置后沿用同一登录态，旧请求仍不能写回新结果', async () => {
  const harness = createHarness();
  harness.setSession({ token: 'token-a', companyId: 'company-a' });
  const beforeReset = harness.startLoad();

  harness.runtime.invalidate();
  const afterReset = harness.startLoad();

  afterReset.request.resolve({ data: { menus: [{ routeKey: 'cube' }] }, error: null });
  await afterReset.loading;
  beforeReset.request.resolve({
    data: { menus: [{ routeKey: 'basic-settings_qr-code' }] },
    error: null,
  });
  await beforeReset.loading;

  assert.deepEqual(keysOf(harness.state.menus), ['cube']);
  assert.equal(beforeReset.request.signal.aborted, true);
  assert.equal(afterReset.request.signal.aborted, false);
});

test('最新请求返回空菜单时保持空授权', async () => {
  const harness = createHarness();
  harness.setSession({ token: 'token-a', companyId: 'company-a' });
  const granted = harness.startLoad();
  granted.request.resolve({
    data: { menus: [{ routeKey: 'basic-settings_qr-code' }] },
    error: null,
  });
  await granted.loading;

  const empty = harness.startLoad();
  empty.request.resolve({ data: { menus: [] }, error: null });
  await empty.loading;

  assert.equal(harness.state.authoritative, true);
  assert.deepEqual(harness.state.menus, []);
  assert.equal(
    hasMenuGrant(harness.state.authoritative, harness.state.menus, 'basic-settings_qr-code'),
    false,
  );
  assert.deepEqual(canOpenQr(harness.state), { kind: 'redirect', name: '403' });
});

test('最新请求失败时不能放行受限页面', async () => {
  const harness = createHarness();
  harness.setSession({ token: 'token-a', companyId: 'company-a' });
  const granted = harness.startLoad();
  granted.request.resolve({
    data: { menus: [{ routeKey: 'basic-settings_qr-code' }] },
    error: null,
  });
  await granted.loading;
  assert.equal(canOpenQr(harness.state).kind, 'next');

  const failed = harness.startLoad();
  failed.request.resolve({
    data: { menus: [{ routeKey: 'basic-settings_qr-code' }] },
    error: new Error('offline'),
  });
  await failed.loading;

  assert.equal(harness.state.authoritative, false);
  assert.deepEqual(harness.state.menus, []);
  assert.deepEqual(canOpenQr(harness.state), { kind: 'redirect', name: '403' });

  const thrown = harness.startLoad();
  thrown.request.reject(new Error('socket closed'));
  await thrown.loading;
  assert.equal(harness.state.authoritative, false);
  assert.deepEqual(canOpenQr(harness.state), { kind: 'redirect', name: '403' });
});
