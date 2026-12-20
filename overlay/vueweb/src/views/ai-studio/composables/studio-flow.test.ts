import assert from 'node:assert/strict';
import * as nodeModule from 'node:module';
import { afterEach, test } from 'node:test';
import axios, { AxiosError, type InternalAxiosRequestConfig } from 'axios';

/**
 * 工作台主流程：真的 useStudio + useTurn + 接口层，只把服务端和浏览器换成假的。
 * 打字节奏本身在 typewriter.test.ts 里测，这里看先后顺序和会不会重复、丢失。
 */

// ---------- 换掉离不开浏览器 / 路由的几个模块 ----------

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
    setItem: (k: string, v: string) => void disk.set(k, v),
    removeItem: (k: string) => void disk.delete(k),
  },
});

// ---------- 假服务端 ----------

type Json = Record<string, any>;
const iso = (ago = 0) => new Date(Date.now() - ago).toISOString();
const wait = (ms: number) => new Promise((r) => setTimeout(r, ms));

class Refuse extends Error {
  constructor(
    readonly status: number,
    readonly body: Json,
  ) {
    super('refused');
  }
}

function fakeServer() {
  const s = {
    session: {
      id: 1, mode: 'studio', stage: 'intent', phase: 'drafting', status: 'idle', intent_text: '', is_blank: true,
      can_modify: false, target_system_app_id: null, turn: null, created_at: iso(60_000),
      clarify: { round: 1, max_rounds: 3, can_ask_again: true },
    } as Json,
    messages: [] as Json[],
    actions: [] as Json[],
    events: [] as Json[],
    /** 收到的请求 */
    calls: [] as Array<{ method: string; path: string; body: Json }>,
    /** 下一次 /chat 怎么回；不设就正常收下 */
    chat: null as null | ((body: Json) => unknown),
    /** 收下一句话之后这一回合发生什么 */
    script: (async () => {}) as () => Promise<void>,
    listeners: new Set<(name: string, data: unknown) => void>(),
    eventId: 100,
    messageId: 10,
    say(patch: Json) {
      s.messageId += 1;
      const m = { id: s.messageId, stage: 'clarify', role: 'system', kind: 'say', content: '', payload: null, created_at: iso(), turn_id: null, client_id: null, ...patch };
      s.messages.push(m);
      return m;
    },
    begin(kind: string) {
      s.session.turn = { id: `t${s.eventId}`, kind, status: 'running', stage: 'clarify', label: '', message: null, started_at: iso(), finished_at: null, first_event_id: s.eventId + 1, last_event_id: s.eventId, alive: true };
      s.emit('begin', { kind });
    },
    emit(event: string, payload: Json) {
      s.eventId += 1;
      const e = { id: s.eventId, turn_id: s.session.turn.id, seq: s.events.length, event, payload, at: iso() };
      s.events.push(e);
      s.session.turn = { ...s.session.turn, last_event_id: s.eventId };
      s.listeners.forEach((l) => l(event, e));
    },
    finish(status: 'done' | 'failed' = 'done', payload: Json = {}) {
      s.emit(status, payload);
      s.session.turn = { ...s.session.turn, status, alive: false, message: payload.message ?? null };
      s.listeners.forEach((l) => l('end', { turn: s.session.turn }));
    },
    of: (part: string) => s.calls.filter((c) => c.path.includes(part)),
  };

  function answer(method: string, path: string, body: Json): unknown {
    if (path.endsWith('/studio')) {
      return { session: s.session, app: { name: '' }, clarify: { modules: [], questions: [], answers: {}, selected_module_keys: [] }, columns: [], forms: {}, counts: {}, precheck: { issues: [] } };
    }
    if (path.endsWith('/messages')) return s.messages;
    if (path.endsWith('/chat')) {
      if (s.chat) {
        const special = s.chat(body);
        if (special) return special;
      }
      const message = s.say({ role: 'user', content: body.text ?? '', client_id: body.client_id });
      s.begin('chat');
      void s.script();
      return { session: s.session, turn: s.session.turn, started: true, message };
    }
    const action = /\/actions(?:\/(\d+)(?:\/(confirm|reject))?)?$/.exec(path);
    if (action) {
      if (!action[1]) return s.actions;
      const i = s.actions.findIndex((a) => a.id === Number(action[1]));
      if (method === 'post') s.actions[i] = { ...s.actions[i], status: action[2] === 'confirm' ? 'done' : 'rejected', result: { message: '已修改 3 条' } };
      return s.actions[i];
    }
    if (path.endsWith('/proposals/pending')) return null;
    // 能力、附件这两个接口没上时也要能用
    throw new Refuse(404, {});
  }

  axios.defaults.adapter = async (config: InternalAxiosRequestConfig) => {
    const path = new URL(config.url ?? '').pathname;
    const body = config.data ? JSON.parse(String(config.data)) : {};
    s.calls.push({ method: config.method ?? 'get', path, body });
    await wait(1);
    try {
      const data = JSON.parse(JSON.stringify({ data: answer(config.method ?? 'get', path, body) }));
      return { data, status: 200, statusText: '', headers: {}, config };
    } catch (e) {
      if (!(e instanceof Refuse)) throw new AxiosError('Network Error', 'ERR_NETWORK', config);
      const response = { data: e.body, status: e.status, statusText: '', headers: {}, config };
      throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, null, response);
    }
  };

  globalThis.fetch = (async (input: string) => {
    const after = Number(new URL(input).searchParams.get('after'));
    const text = new TextEncoder();
    const body = new ReadableStream<Uint8Array>({
      start(c) {
        const send = (name: string, data: unknown) => {
          c.enqueue(text.encode(`event: ${name}\ndata: ${JSON.stringify(data)}\n\n`));
          if (name === 'end') {
            s.listeners.delete(send);
            c.close();
          }
        };
        send('turn', { turn: s.session.turn });
        s.events.filter((e) => e.id > after).forEach((e) => send(e.event as string, e));
        if (s.session.turn?.status === 'running') s.listeners.add(send);
        else send('end', { turn: s.session.turn });
      },
    });
    return new Response(body, { headers: { 'Content-Type': 'text/event-stream' } });
  }) as typeof fetch;

  return s;
}

async function enter() {
  const { useStudio } = await import('./use-studio');
  const { effectScope } = await import('vue');
  const scope = effectScope();
  scopes.push(scope);
  return scope.run(() => useStudio(1))!;
}

async function open() {
  const studio = await enter();
  await studio.bootstrap();
  return studio;
}

const scopes: Array<{ stop: () => void }> = [];
afterEach(() => {
  scopes.splice(0).forEach((s) => s.stop());
  disk.clear();
  toasts.length = 0;
});

async function until(check: () => unknown, what: string) {
  const deadline = Date.now() + 5000;
  while (!check()) {
    if (Date.now() > deadline) assert.fail(`等不到：${what}`);
    // eslint-disable-next-line no-await-in-loop -- 就是在等
    await wait(5);
  }
}

const userLines = (studio: Awaited<ReturnType<typeof open>>) => [
  ...studio.messages.value.filter((m) => m.role === 'user').map((m) => m.content),
  ...studio.locals.value.map((l) => l.text),
];

// ---------- 用例 ----------

test('首句发送：自己的话立刻出现，思考放完才出回答，结束后只有一份', async () => {
  const server = fakeServer();
  const thinking = '先分清楚谁来用、怎么流转。'.repeat(4);
  server.script = async () => {
    await wait(20);
    server.emit('thinking_delta', { scope: null, label: null, text: thinking });
    server.emit('status', { key: 'a', text: '需求分析完成', state: 'done' });
    server.session.is_blank = false;
    const m = server.say({ content: '你看看对不对', turn_id: server.session.turn.id });
    server.emit('say', { message_id: m.id, text: m.content });
    server.finish();
  };
  const studio = await open();
  assert.equal(studio.canSend.value, true);
  assert.equal(server.of('/clarify').length, 0, '空白会话不能自己开跑');

  const sending = studio.sendMessage({ text: ' 想管隐患排查 ', model: 'fast', deepThink: false });
  assert.deepEqual(userLines(studio), ['想管隐患排查']);
  assert.equal(studio.locals.value[0].state, 'sending');
  assert.equal(studio.busy.value, true);

  await until(() => studio.turn.reveal[0]?.text, '第一个字');
  assert.ok(studio.turn.reveal[0].text.length < thinking.length, '不能一下全出来');
  assert.equal(studio.turn.says.length, 0, '思考没放完就出了回答');
  assert.equal(studio.turn.statusLines.length, 0, '思考没放完就写分析完成');

  // 回答出来后一两毫秒就换成落库的那条，隔几毫秒看一眼会错过，所以盯着变化看
  const { watch } = await import('vue');
  let shownWhenAnswered: string | null = null;
  const unwatch = watch(
    () => studio.turn.says.length,
    (n) => {
      if (n && shownWhenAnswered === null) shownWhenAnswered = studio.turn.reveal[0]?.text ?? '';
    },
    { flush: 'sync' },
  );
  await until(() => shownWhenAnswered !== null, '回答');
  unwatch();
  assert.equal(shownWhenAnswered, thinking);

  assert.equal(await sending, true);
  assert.deepEqual(userLines(studio), ['想管隐患排查']);
  assert.equal(studio.messages.value.filter((m) => m.content === '你看看对不对').length, 1, '回答只能有一份');
  assert.equal(studio.busy.value, false);

  const [call] = server.of('/chat');
  assert.equal(call.body.text, '想管隐患排查');
  assert.equal(call.body.model, 'fast');
  assert.equal(call.body.deep_think, false);
  assert.ok(call.body.client_id);
  assert.deepEqual(toasts, []);
});

test('409 正在运行：话留在失败气泡上，同时把正在跑的那一回合接过来', async () => {
  const server = fakeServer();
  Object.assign(server.session, { stage: 'precheck', phase: 'ready', is_blank: false, can_modify: true });
  const studio = await open();

  server.chat = () => {
    server.begin('chat');
    void wait(60).then(() => {
      const m = server.say({ content: '那边改好了', turn_id: server.session.turn.id });
      server.emit('say', { message_id: m.id, text: m.content });
      server.finish();
    });
    throw new Refuse(409, { code: 'TURN_RUNNING', message: 'running' });
  };

  const sending = studio.sendMessage({ text: '再加一个字段' });
  await until(() => studio.locals.value[0]?.state === 'failed', '气泡标成失败');
  assert.match(studio.locals.value[0].error, /上一句还没处理完/);
  await until(() => studio.turn.status === 'running', '接上正在跑的回合');
  assert.equal(studio.busy.value, true);

  assert.equal(await sending, false);
  assert.ok(studio.messages.value.some((m) => m.content === '那边改好了'));
  assert.deepEqual(studio.locals.value.map((l) => [l.text, l.state]), [['再加一个字段', 'failed']]);
  assert.deepEqual(toasts, [], '原因在气泡上，不再弹红条');
});

test('断网失败后重新发送：编号不变、刷新也不丢，最后只有一条', async () => {
  const server = fakeServer();
  server.script = async () => server.finish();
  server.chat = () => {
    throw new Error('offline');
  };

  const before = await open();
  assert.equal(await before.sendMessage({ text: '整改期限改成 7 天' }), false);
  assert.match(before.locals.value[0].error, /网络不通/);
  assert.equal(before.busy.value, false);

  // 刷新页面
  const studio = await open();
  assert.deepEqual(studio.locals.value.map((l) => [l.text, l.state]), [['整改期限改成 7 天', 'failed']]);

  server.chat = null;
  assert.equal(await studio.resend(studio.locals.value[0].clientId), true);

  const ids = server.of('/chat').map((c) => c.body.client_id);
  assert.equal(ids.length, 2);
  assert.equal(ids[0], ids[1]);
  assert.deepEqual(userLines(studio), ['整改期限改成 7 天']);
  assert.equal([...disk.keys()].some((k) => k.includes('unsent')), false, '发出去了就不该再留本地');

  await studio.sendMessage({ text: '再来一句' });
  assert.notEqual(server.of('/chat')[2].body.client_id, ids[0], '新的一句要换编号');
});

test('其实已经发到了再重发：服务端说没开新回合，不会多出一条', async () => {
  const server = fakeServer();
  const studio = await open();
  let kept: Json = {};
  server.chat = (body) => {
    kept = server.say({ role: 'user', content: body.text, client_id: body.client_id });
    server.begin('chat');
    server.finish();
    throw new Error('回执丢了');
  };
  await studio.sendMessage({ text: '删掉备注' });
  server.chat = () => ({ session: server.session, turn: server.session.turn, started: false, message: kept });

  assert.equal(await studio.resend(studio.locals.value[0].clientId), true);
  assert.deepEqual(userLines(studio), ['删掉备注']);
});

test('刷新后重放：已经过去的思考直接摆出来，新到的才逐字，回合接着跑完', async () => {
  const server = fakeServer();
  Object.assign(server.session, { stage: 'clarify', is_blank: false, intent_text: '做个巡检' });
  server.say({ role: 'user', content: '做个巡检' });
  server.begin('clarify');
  const old = '旧的思考'.repeat(50);
  server.emit('thinking_delta', { scope: null, label: null, text: old });
  server.emit('agent', { expert_id: 1, name: '设备专家', role: 'lead', scope: '', state: 'working' });

  const studio = await enter();
  const booting = studio.bootstrap();
  // 实时的那部分要晚于刚连上的一瞬间
  void wait(700).then(() => {
    server.emit('thinking_delta', { scope: null, label: null, text: '新的思考'.repeat(10) });
    const m = server.say({ content: '分析好了', turn_id: server.session.turn.id });
    server.emit('say', { message_id: m.id, text: m.content });
    server.finish();
  });

  const startedAt = Date.now();
  await until(() => studio.turn.reveal[0]?.text.length === old.length, '旧内容摆出来');
  assert.ok(Date.now() - startedAt < 400, '旧内容不能重新逐字放');
  assert.equal(studio.turn.agents[0].name, '设备专家');

  await until(() => studio.turn.reveal[0].text.length > old.length, '新内容开始放');
  assert.ok(studio.turn.reveal[0].text.length < old.length + 40, '新内容要逐字');

  await booting;
  assert.equal(studio.messages.value.filter((m) => m.content === '分析好了').length, 1);
  assert.equal(server.of('/clarify').length, 0, '接着看，不能重跑一遍');
  assert.equal(studio.busy.value, false);
});

test('回合失败：原因留在会话上，不弹红条，还能接着发', async () => {
  const server = fakeServer();
  server.script = async () => server.finish('failed', { message: '模型没有响应' });
  const studio = await open();
  assert.equal(await studio.sendMessage({ text: '做个巡检' }), true, '话是发到了的');
  assert.equal(studio.session.value?.turn?.message, '模型没有响应');
  assert.deepEqual(userLines(studio), ['做个巡检']);
  assert.equal(studio.canSend.value, true);
  assert.deepEqual(toasts, []);
});

const pendingAction = (patch: Json = {}) => ({
  id: 5, kind: 'record_update', title: '修改 3 条', summary: '', risk: 'normal',
  preview: { columns: [], rows: [], total: 3, notes: [] }, status: 'pending', result: null,
  expires_at: new Date(Date.now() + 60_000).toISOString(), created_at: iso(), ...patch,
});

test('确认执行：没点之前不执行；连点只交一次；结果写回卡片', async () => {
  const server = fakeServer();
  Object.assign(server.session, { stage: 'precheck', phase: 'ready', is_blank: false });
  server.script = async () => {
    server.actions.push(pendingAction());
    const m = server.say({ content: '请确认', payload: { action_id: 5 }, turn_id: server.session.turn.id });
    server.emit('say', { message_id: m.id, text: m.content, action_id: 5 });
    // 故意不发 card 事件：断线漏掉时卡片也得出来
    server.finish();
  };
  const studio = await open();
  await studio.sendMessage({ text: '都改成加急' });

  assert.equal(studio.actions.value[0]?.status, 'pending');
  assert.equal(server.of('/confirm').length, 0);

  await Promise.all([studio.confirmAction(5), studio.confirmAction(5), studio.confirmAction(5)]);
  await studio.confirmAction(5);
  assert.equal(server.of('/confirm').length, 1);
  assert.equal(studio.actions.value[0].status, 'done');
  assert.equal(studio.actions.value[0].result?.message, '已修改 3 条');
});

test('取消、过期的操作都不会执行', async () => {
  const server = fakeServer();
  server.actions = [pendingAction(), pendingAction({ id: 6, expires_at: iso(1000) })];
  const studio = await open();
  await Promise.all([studio.rejectAction(5), studio.rejectAction(5)]);
  assert.equal(server.of('/reject').length, 1);
  await studio.confirmAction(5);
  await studio.confirmAction(6);
  assert.equal(studio.actions.value[0].status, 'rejected');
  assert.equal(server.of('/confirm').length, 0);
});
