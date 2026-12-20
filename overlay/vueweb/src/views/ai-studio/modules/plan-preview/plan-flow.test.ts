import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as nodeModule from 'node:module';
import { afterEach, test } from 'node:test';
import axios, { AxiosError, type InternalAxiosRequestConfig } from 'axios';

/**
 * 计划模式在工作台里的走法：真的 useStudio + 接口层，只把服务端换成假的（契约 43 · 11.1 B 组）。
 * 开关记忆与置灰、发消息带模式、〔就这样做〕被会失效项 / 系统变过拦下、我还要改带 form_key、处理会失效、同步没完成。
 */

const STUBS: Record<string, string> = {
  '@/utils/service': `export const getServiceBaseURL = () => 'http://fake.invalid';`,
  '@/router': `export const router = { push() {} };`,
  '@/utils/system-app-channel': `export const broadcastSystemAppChanged = () => {};`,
  'request/shared': `export const getAuthorization = () => null;`,
  'element-plus': `
    const say = (o) => { globalThis.__toasts.push(typeof o === 'string' ? o : o?.message); return { close() {} }; };
    export const ElMessage = Object.assign(say, { error: say, success: say, warning: say, info: say });
    export const ElNotification = ElMessage;
    export const ElMessageBox = { confirm: async () => {}, alert: async () => {} };`,
};

type Resolve = (specifier: string, context: unknown, next: (s: string, c: unknown) => unknown) => unknown;
(nodeModule as unknown as { registerHooks: (hooks: { resolve: Resolve }) => void }).registerHooks({
  resolve(specifier, context, next) {
    const key = Object.keys(STUBS).find((k) => specifier === k || specifier.endsWith(`/${k}`));
    if (!key) return next(specifier, context);
    return { url: `data:text/javascript,${encodeURIComponent(STUBS[key])}`, format: 'module', shortCircuit: true };
  },
});

const toasts: string[] = [];
const disk = new Map<string, string>();
Object.assign(globalThis, {
  __toasts: toasts,
  window: globalThis,
  localStorage: {
    getItem: (k: string) => disk.get(k) ?? null,
    setItem: (k: string, v: string) => {
      disk.set(k, v);
    },
    removeItem: (k: string) => {
      disk.delete(k);
    },
  },
});

type Json = Record<string, any>;
const wait = (ms: number) =>
  new Promise((r) => {
    setTimeout(r, ms);
  });
const fixture = (name: string) => JSON.parse(readFileSync(new URL(`./fixtures/${name}`, import.meta.url), 'utf8')).data;

class Refuse extends Error {
  constructor(
    readonly status: number,
    readonly body: Json,
  ) {
    super('refused');
  }
}

const NOT_DONE = { needs_clarification: false, resume_stage: null, blueprint_id: null, version: null, proposal: null };

function fakeServer(opts: { applicable?: boolean } = {}) {
  const preview = fixture('preview.sample.json');
  const s = {
    session: {
      id: 88, mode: 'studio', stage: 'done', phase: 'published', status: 'idle', intent_text: '巡检', is_blank: false,
      can_modify: true, target_system_app_id: 5, published_blueprint_id: 812, turn: null, created_at: new Date().toISOString(),
      clarify: { round: 1, max_rounds: 3, can_ask_again: false },
      edit_mode: { value: 'plan', chosen: false, default: 'plan', applicable: opts.applicable ?? true },
    } as Json,
    preview,
    impact: fixture('impact.sample.json'),
    proposal: {
      id: 207, session_id: 88, version: 2, status: 'pending', instruction: '巡检单备注删了', selection: null,
      analysis: '', assumptions: [], plan: { summary: '我的方案', items: [] }, ops: [], questions: [], answers: {},
      open_questions: [], applied_blueprint_id: null, created_at: null, updated_at: null, kind: 'plan',
      plan_summary: {
        id: 31, status: 'draft', version: 2, preview_hash: preview.plan.preview_hash, headline: preview.headline,
        groups: [{ form: 'col_fix', name: '整改单', is_new: false, related_only: false, changed_since_previous: true, items: [{ status: 'invalid', text: '「巡检备注」会失效，要你定' }] }],
        counts: preview.counts, invalid_count: 1, can_accept: false, blocked_by: ['invalid'],
        since_previous_summary: preview.since_previous.summary, coverage_note: null,
      },
    } as Json | null,
    syncRun: null as Json | null,
    chatError: null as Refuse | null,
    putEditMode: (body: Json): unknown => ({ edit_mode: { value: body.mode, chosen: true, default: 'plan', applicable: true } }),
    accept: (_body: Json): unknown => ({ kind: 'accepted', ...NOT_DONE, rejected: [] }),
    calls: [] as Array<{ method: string; path: string; body: Json; params: Json }>,
    of: (part: string, method?: string) => s.calls.filter((c) => c.path.includes(part) && (!method || c.method === method)),
  };

  function answer({ method, path, body, params }: { method: string; path: string; body: Json; params: Json }): unknown {
    if (path.endsWith('/studio')) {
      return { session: s.session, app: { name: '' }, clarify: { modules: [], questions: [], answers: {}, selected_module_keys: [] }, columns: [], forms: {}, counts: {}, precheck: { issues: [] } };
    }
    if (path.endsWith('/messages')) return [];
    if (path.endsWith('/proposals/pending')) return s.proposal;
    if (path.endsWith('/edit-mode') && method === 'put') return s.putEditMode(body);
    if (path.endsWith('/preview')) return s.preview;
    if (path.endsWith('/impact')) return s.impact;
    if (path.endsWith('/accept')) return s.accept(body);
    if (path.endsWith('/refine') || path.endsWith('/resolve')) return { kind: 'proposal', ...NOT_DONE, rejected: [] };
    if (path.endsWith('/chat') && s.chatError) throw s.chatError;
    if (path.endsWith('/chat')) return { kind: 'question', ...NOT_DONE, rejected: [] };
    if (path.endsWith('/import')) return { session: s.session, run: params.kind === 'sync' ? s.syncRun : null };
    throw new Refuse(404, {});
  }

  axios.defaults.adapter = async (config: InternalAxiosRequestConfig) => {
    const path = new URL(config.url ?? '').pathname;
    const body = config.data ? JSON.parse(String(config.data)) : {};
    const params = (config.params ?? {}) as Json;
    const method = config.method ?? 'get';
    s.calls.push({ method, path, body, params });
    await wait(1);
    try {
      const data = JSON.parse(JSON.stringify({ data: answer({ method, path, body, params }) }));
      return { data, status: 200, statusText: '', headers: {}, config };
    } catch (e) {
      if (!(e instanceof Refuse)) throw new AxiosError('Network Error', 'ERR_NETWORK', config);
      const response = { data: e.body, status: e.status, statusText: '', headers: {}, config };
      throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, null, response);
    }
  };

  return s;
}

const scopes: Array<{ stop: () => void }> = [];
afterEach(() => {
  scopes.splice(0).forEach((x) => x.stop());
  disk.clear();
  toasts.length = 0;
});

async function open() {
  const { useStudio } = await import('../../composables/use-studio');
  const { effectScope } = await import('vue');
  const scope = effectScope();
  scopes.push(scope);
  const studio = scope.run(() => useStudio(88))!;
  await studio.bootstrap();
  return studio;
}

async function until(check: () => unknown, what: string) {
  const deadline = Date.now() + 3000;
  while (!check()) {
    if (Date.now() > deadline) assert.fail(`等不到：${what}`);
    // eslint-disable-next-line no-await-in-loop -- 就是在等
    await wait(5);
  }
}

test('开关：按会话带回的值显示；点一下立刻记住；失败弹回去并说一声', async () => {
  const server = fakeServer();
  const studio = await open();
  assert.equal(studio.editModeValue.value, 'plan');

  server.putEditMode = () => {
    throw new Refuse(500, { message: '服务器忙' });
  };
  await studio.setEditMode('direct');
  assert.equal(studio.editModeValue.value, 'plan', '失败了弹回去');
  assert.ok(toasts.length > 0, '失败要说一声');
  assert.deepEqual(server.of('/edit-mode', 'put')[0].body, { mode: 'direct' });

  server.putEditMode = (body) => ({ edit_mode: { value: body.mode, chosen: true, default: 'plan', applicable: true } });
  const switching = studio.setEditMode('direct');
  assert.equal(studio.editModeValue.value, 'direct', '开关先动，不等接口');
  await switching;
  assert.equal(studio.editModeValue.value, 'direct');
  assert.equal(studio.editModeInfo.value?.chosen, true);
});

test('首次搭建等不适用的阶段：开关置灰，点了不发请求，发消息也不带模式', async () => {
  const server = fakeServer({ applicable: false });
  server.proposal = null;
  const studio = await open();
  assert.equal(studio.editModeInfo.value?.applicable, false);
  await studio.setEditMode('direct');
  assert.equal(server.of('/edit-mode').length, 0);

  await studio.sendMessage({ text: '加个字段' });
  assert.equal(server.of('/chat')[0].body.edit_mode, undefined);
});

test('发消息带上开关当前值', async () => {
  const server = fakeServer();
  server.proposal = null;
  const studio = await open();
  await studio.sendMessage({ text: '巡检单的备注删了' });
  assert.equal(server.of('/chat')[0].body.edit_mode, 'plan');
});

test('有没定的会失效项：方案卡的〔就这样做〕不发请求，打开原型跳到那张单，再补数据条数', async () => {
  const server = fakeServer();
  const studio = await open();
  assert.ok(studio.planSummary.value, '方案带计划');

  await studio.acceptProposal();
  assert.equal(server.of('/accept').length, 0, '不发请求');
  assert.equal(studio.planView.open, true);
  assert.equal(studio.planView.tab, 'col_fix');
  assert.equal(server.of('/preview').length, 1);
  await until(() => server.of('/impact').length === 1 && studio.planPreview.value?.forms.col_inspect.records.status === 'known', '补数据条数');
  assert.equal(studio.planPreview.value?.forms.col_inspect.records.total, 126);
});

test('定好了：〔就这样做〕带上看过的原型 hash；成功后关弹窗', async () => {
  const server = fakeServer();
  server.preview.invalid[0].resolved = { choice: 'manual' };
  server.preview.plan.can_accept = true;
  server.preview.plan.blocked_by = [];
  server.proposal!.plan_summary.can_accept = true;
  server.proposal!.plan_summary.blocked_by = [];
  const studio = await open();
  await studio.openPlanPreview();
  await studio.acceptProposal();
  assert.deepEqual(server.of('/accept')[0].body, { preview_hash: server.preview.plan.preview_hash });
  assert.equal(studio.planView.open, false);
});

test('已发布系统：「先看方案」下〔就这样做〕成功后不自动同步，要客户点「同步到系统」；「直接改」照旧自动同步', async () => {
  const server = fakeServer();
  server.preview.invalid[0].resolved = { choice: 'manual' };
  server.preview.plan.can_accept = true;
  server.preview.plan.blocked_by = [];
  server.proposal!.plan_summary.can_accept = true;
  server.proposal!.plan_summary.blocked_by = [];
  server.accept = () => ({ kind: 'accepted', ...NOT_DONE, blueprint_id: 900, version: 9, rejected: [] });
  const studio = await open();
  await studio.acceptProposal();
  assert.equal(server.of('/accept').length, 1);
  assert.equal(server.of('/sync', 'post').length, 0, '先看方案：不自动同步');

  const direct = fakeServer();
  direct.session.edit_mode = { value: 'direct', chosen: true, default: 'plan', applicable: true };
  direct.proposal!.plan_summary.can_accept = true;
  direct.proposal!.plan_summary.blocked_by = [];
  direct.preview.invalid[0].resolved = { choice: 'manual' };
  direct.accept = () => ({ kind: 'accepted', ...NOT_DONE, blueprint_id: 900, version: 9, rejected: [] });
  const other = await open();
  await other.acceptProposal();
  assert.equal(direct.of('/accept').length, 1);
  assert.equal(direct.of('/sync', 'post').length, 1, '直接改：保持原来的自动同步');
});

test('被 plan.stale 拦下：重拉原型、回总览、提示再看一眼；被 plan.invalid_pending 拦下：跳到要你定的单', async () => {
  const server = fakeServer();
  server.proposal!.plan_summary.can_accept = true;
  server.proposal!.plan_summary.blocked_by = [];
  server.accept = () => ({
    kind: 'accept_failed', ...NOT_DONE,
    rejected: [{ code: 'plan.stale', message: '系统在你看方案之后改过，有 1 处和原型不一样了' }],
    preview_hash: 'new',
  });
  const studio = await open();
  await studio.acceptProposal();
  assert.equal(server.of('/accept').length, 1);
  assert.equal(studio.planView.open, true);
  assert.equal(studio.planView.tab, 'overview');
  assert.equal(server.of('/preview').length, 1);
  assert.ok(toasts.some((t) => t.includes('改过')));

  server.accept = () => ({
    kind: 'accept_failed', ...NOT_DONE,
    rejected: [{ code: 'plan.invalid_pending', message: '整改单的「巡检备注」会失效，先选一个处理办法' }],
    focus_form: 'col_fix',
  });
  studio.closePlanPreview();
  await studio.acceptProposal();
  assert.equal(studio.planView.open, true);
  assert.equal(studio.planView.tab, 'col_fix');
});

test('我还要改：在单据页签里点的，输入框提示那张单，发送走 refine 带 form_key；处理会失效只传选项', async () => {
  const server = fakeServer();
  const studio = await open();
  await studio.openPlanPreview('col_fix');
  studio.startRefine('col_fix');
  assert.equal(studio.planView.open, false);
  assert.deepEqual(studio.refineTarget.value, { formKey: 'col_fix', name: '整改单' });

  await studio.refinePlan('巡检备注留着，改成让人手填', 'col_fix');
  assert.deepEqual(server.of('/refine')[0].body, { text: '巡检备注留着，改成让人手填', form_key: 'col_fix' });
  assert.equal(studio.refineTarget.value, null);

  await studio.resolvePlanItem('inv_e_3f9a1c', 'manual');
  assert.deepEqual(server.of('/resolve')[0].body, { item_id: 'inv_e_3f9a1c', choice: 'manual' });
});

test('同步没完成：进来就挂红条；退回了不挂', async () => {
  const server = fakeServer();
  server.syncRun = { id: 9, kind: 'sync', status: 'failed', finished: true, errors: [], sync_state: 'incomplete', incomplete_phase: 'delete' };
  const studio = await open();
  await until(() => studio.syncIncomplete.value, '红条');
  assert.deepEqual(studio.syncIncomplete.value, { phase: 'delete' });

  const again = fakeServer();
  again.syncRun = { id: 10, kind: 'sync', status: 'rolled_back', finished: true, errors: [], sync_state: 'rolled_back', finished_at: new Date().toISOString() };
  const other = await open();
  await until(() => again.of('/import').some((c) => c.params.kind === 'sync'), '读同步状态');
  await wait(10);
  assert.equal(other.syncIncomplete.value, null);
});

test('同步没完成时改动被拒（409 SYNC_INCOMPLETE）：气泡上说白话，挂上「继续同步」红条', async () => {
  const server = fakeServer();
  server.proposal = null;
  server.chatError = new Refuse(409, { code: 'SYNC_INCOMPLETE', message: 'x' });
  const studio = await open();
  assert.equal(studio.syncIncomplete.value, null);
  await studio.sendMessage({ text: '加个字段' });
  assert.deepEqual(studio.syncIncomplete.value, { phase: null });
  assert.match(studio.locals.value[0].error, /继续同步/);
});
