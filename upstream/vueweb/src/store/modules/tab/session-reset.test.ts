import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { Script } from 'node:vm';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';
import { installTestDom } from '../../../hooks/common/test-dom';

installTestDom();

function tabOf(path: string, fixedIndex?: number): App.Global.Tab {
  const name = path.slice(1);
  return {
    id: path,
    label: name,
    routeKey: name as App.Global.Tab['routeKey'],
    routePath: path as App.Global.Tab['routePath'],
    fullPath: path,
    fixedIndex,
    localIcon: 'menu-default',
    i18nKey: null,
  };
}

function routeOf(path: string, fixedIndex?: number): App.Global.TabRoute {
  return {
    name: path.slice(1),
    path,
    fullPath: path,
    query: {},
    meta: { title: path.slice(1), fixedIndexInTab: fixedIndex },
  } as App.Global.TabRoute;
}

function loadCompiled(filename: string, requireMock: (name: string) => unknown) {
  const source = readFileSync(new URL(filename, import.meta.url), 'utf8');
  const code = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  }).outputText;
  const module = { exports: {} as Record<string, unknown> };
  new Script(`(function(require, module, exports) { ${code}\n })`).runInThisContext()(
    requireMock,
    module,
    module.exports,
  );
  return module.exports;
}

async function loadTabStore() {
  const vue = await import('vue');
  const routes = [
    { name: 'session-tab-a' },
    { name: 'session-tab-b' },
    { name: 'session-tab-fixed' },
  ];
  const storage = new Map<string, unknown>();
  const localStg = {
    get(key: string) {
      return storage.has(key) ? storage.get(key) : null;
    },
    set(key: string, value: unknown) {
      storage.set(key, value);
    },
    remove(key: string) {
      storage.delete(key);
    },
  };
  const router = { getRoutes: () => routes };
  const routeStore = { routeHome: 'home', resetRouteCache() {} };
  const pushed: string[] = [];
  const shared = loadCompiled('./shared.ts', (name) => {
    if (name === '@/locales') return { $t: (key: string) => key };
    if (name === '@/router/elegant/transform') {
      return { getRoutePath: (routeName: string) => (routeName === 'home' ? '/home' : '') };
    }
    throw new Error(`Unexpected shared import: ${name}`);
  });
  const exports = loadCompiled('./index.ts', (name) => {
    if (name === 'vue') return vue;
    if (name === 'pinia') return { defineStore: (_id: string, setup: () => unknown) => setup };
    if (name === '@vueuse/core') return { useEventListener() {} };
    if (name === '@/router') return { router };
    if (name === '@/store/modules/route') return { useRouteStore: () => routeStore };
    if (name === '@/hooks/common/router') {
      return { useRouterPush: () => ({ routerPush: async (path: string) => pushed.push(path) }) };
    }
    if (name === '@/utils/storage') return { localStg };
    if (name === '@/enum') return { SetupStoreId: { Tab: 'tab' } };
    if (name === '../theme') return { useThemeStore: () => ({ tab: { cache: true } }) };
    if (name === './shared') return shared;
    throw new Error(`Unexpected import: ${name}`);
  });
  const useTabStore = exports.useTabStore as () => any;
  return { store: useTabStore(), localStg, pushed };
}

test('重新登录清空上一会话标签，已登录刷新仍可从缓存恢复', async () => {
  const { store, localStg, pushed } = await loadTabStore();
  const previous = [tabOf('/session-tab-a'), tabOf('/session-tab-fixed', 1)];
  localStg.set('globalTabs', previous);
  store.initHomeTab();
  store.initTabStore(routeOf('/session-tab-b'));
  const restored = store.tabs.value.map((tab: App.Global.Tab) => tab.id);
  assert.ok(restored.includes('/session-tab-a'));
  assert.ok(restored.includes('/session-tab-fixed'));
  assert.ok(restored.includes('/session-tab-b'));

  store.activeTabId.value = '/session-tab-fixed';
  await store.clearTabs();
  const afterCloseAll = store.tabs.value.map((tab: App.Global.Tab) => tab.id);
  assert.equal(afterCloseAll.includes('/session-tab-a'), false);
  assert.equal(afterCloseAll.includes('/session-tab-b'), false);
  assert.equal(afterCloseAll.includes('/session-tab-fixed'), true);
  assert.deepEqual(pushed, []);

  store.resetTabs();
  assert.deepEqual(store.tabs.value, []);
  assert.equal(store.activeTabId.value, '');
  assert.equal(localStg.get('globalTabs'), null);

  store.initHomeTab();
  store.initTabStore(routeOf('/session-tab-b'));
  const nextSession = store.tabs.value.map((tab: App.Global.Tab) => tab.id);
  assert.equal(nextSession.includes('/session-tab-a'), false);
  assert.equal(nextSession.includes('/session-tab-fixed'), false);
  assert.ok(nextSession.includes('/session-tab-b'));

  store.addTab(routeOf('/session-tab-fixed', 1));
  store.resetTabs();
  store.initHomeTab();
  const homeOnly = store.tabs.value.map((tab: App.Global.Tab) => tab.id);
  assert.equal(homeOnly.includes('/session-tab-fixed'), false);
  assert.equal(homeOnly.includes('/home'), true);
});

test('退出和成功登录都走 resetTabs，刷新用户信息不会清标签', () => {
  const here = dirname(fileURLToPath(import.meta.url));
  const auth = readFileSync(join(here, '../auth/index.ts'), 'utf8');
  const resetStart = auth.indexOf('async function resetStore()');
  const loginStart = auth.indexOf('async function loginByTokenAndEnter(');
  const enterStart = auth.indexOf('async function enterWorkbench(');
  const initStart = auth.indexOf('async function initUserInfo()');
  const resetBody = auth.slice(resetStart, loginStart);
  const loginBody = auth.slice(loginStart, auth.indexOf('async function login(', loginStart));
  const initBody = auth.slice(initStart, auth.indexOf('return {', initStart));

  assert.equal(auth.includes('checkTabClear'), false);
  assert.equal(auth.includes('clearTabs'), false);
  assert.equal(resetBody.includes('tabStore.resetTabs()'), true);
  assert.ok(loginBody.indexOf('tabStore.resetTabs()') < loginBody.indexOf('enterWorkbench(false)'));
  assert.equal(
    enterStart > 0 && auth.slice(enterStart, loginStart).includes('tabStore.initHomeTab()'),
    true,
  );
  assert.equal(initBody.includes('resetTabs'), false);

  const menu = readFileSync(
    join(here, '../../../layouts/modules/global-tab/context-menu.vue'),
    'utf8',
  );
  assert.equal(menu.includes('clearTabs'), true);
  assert.equal(menu.includes('resetTabs'), false);
});
