import { reactive, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { router } from '@/router';
import { useAuthStore } from '@/store/modules/auth';
import {
  type CubeAiEngine,
  type CubeAiEngineModule,
  type CubeAiHold,
  type CubeAiSpeed,
  type CubeAiTargetRect,
  emptySnapshot,
} from '../contract';
import { type CubeChecklist, type CubeEvent, type CubeRun, type CubeStatus, type Lease, cubeApi, cubeError, releaseOnLeave } from './api';
import { type Planned, toBlock, toHolder, toPlan, toPlanned, toReport, toRun } from './map';
import { ENDED, PARKED, createTransport } from './transport';
import { you } from './words';
import type { Block, BuildPlan, FinishReport, Holder, RunBrief } from './types';

/**
 * 悬浮窗背后的全部状态。全站一份：审批流是另一个页面，跟着单个页面走的话，AI 从表单走到审批流时窗口就没了。
 */

export type Mode = 'ball' | 'window' | 'strip';
export type Page = 'list' | 'column' | 'designer' | 'flow' | 'other';

// D3 的引擎。写成可选：文件不在时不影响其余页面构建，只是不显示入口
const engineModules = import.meta.glob<CubeAiEngineModule>('../engine/index.ts');

const SPEED_KEY = 'jdy2-cube-ai:speed';
const LAST_KEY = 'jdy2-cube-ai:last';
const TAB_KEY = 'jdy2-cube-ai:tab';

function readLocal(key: string): string {
  try {
    return localStorage.getItem(key) ?? '';
  } catch {
    return '';
  }
}

function writeLocal(key: string, value: string) {
  try {
    if (value) localStorage.setItem(key, value);
    else localStorage.removeItem(key);
  } catch {
    // 存不了就只管这一次
  }
}

/** 每个标签页一个编号，放会话存储：刷新还是它，新开就是另一个 */
function tabId(): string {
  const make = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
  try {
    const id = sessionStorage.getItem(TAB_KEY) || make();
    sessionStorage.setItem(TAB_KEY, id);
    return id;
  } catch {
    return make();
  }
}

function savedSpeed(): CubeAiSpeed {
  const v = readLocal(SPEED_KEY);
  return v === 'slow' || v === 'fast' ? v : 'normal';
}

export interface LastRun {
  /** 谁的：同一台电脑换人登录，不能看到上一个人的系统名 */
  uid: string;
  id: number;
  name: string;
}

function savedLast(): LastRun | null {
  try {
    const v = JSON.parse(readLocal(LAST_KEY) || 'null') as LastRun | null;
    return v && Number(v.id) > 0 ? { uid: String(v.uid ?? ''), id: Number(v.id), name: String(v.name ?? '') } : null;
  } catch {
    return null;
  }
}

const state = reactive({
  status: null as CubeStatus | null,
  engineReady: false,
  page: 'other' as Page,
  /** 正开着的系统 */
  system: null as { id: number; name: string } | null,
  /** 栏目数；null = 还没读出来 */
  columns: null as number | null,
  /** 后台数出来的表单数：栏目树没读出来时也是空的，得两边都是 0 才算空系统 */
  formsTotal: null as number | null,
  /** 这个系统的情况读到了没有：没读到之前不摆入口，免得没权限的人看到它闪一下 */
  known: false,
  mode: 'ball' as Mode,
  loading: false,
  block: null as Block | null,
  holder: null as Holder | null,
  asked: false,
  sessionId: null as number | null,
  /** 当前或上次没搭完的搭建 */
  run: null as RunBrief | null,
  /** 回来时先问要不要接着搭 */
  resumeOffer: false,
  /** 本标签页正在让引擎干活的搭建 */
  activeRun: '',
  activeSystem: null as { id: number; name: string } | null,
  engine: emptySnapshot(),
  /** 停下的原因码，决定给哪几个按钮 */
  haltCode: '',
  /** 后台停掉这次搭建时，是不是因为没有权限了（那就连清单也看不了） */
  endedNoAccess: false,
  waiting: '',
  online: typeof navigator === 'undefined' ? true : navigator.onLine,
  plan: null as BuildPlan | null,
  /** 正在搭的这一次，清单上一共几张 */
  planned: null as Planned | null,
  planError: '',
  planLoading: false,
  report: null as FinishReport | null,
  reportError: '',
  /** 没搭成的想再搭：重新列一份清单，人点了才动手 */
  again: false,
  /** 上次搭完的时间：之后又说了要改什么，就得重新列清单 */
  lastFinishedAt: '',
  /** 别人请求把搭建权让给他 */
  leaseAsk: '',
  /** 正在进行的按钮动作，同一时刻只有一个 */
  acting: '',
  target: null as CubeAiTargetRect | null,
  last: savedLast(),
  /** 刚发生的一句话提醒，几秒后消失 */
  flash: '',
});

export type CubeAiState = typeof state;

/** 能不能看到入口：总开关、AI 编辑权限、这个系统在不在他能搭的范围里。已经打开的对话窗先留着，好说清楚原因 */
export function mayUse(s: CubeAiState): boolean {
  return s.status?.enabled === true && s.status.can_use && s.engineReady && (s.block?.kind !== 'forbidden' || s.mode === 'window');
}

let engine: CubeAiEngine | null = null;
let lease: Lease | null = null;
let leaseApp = 0;
let renewTimer: number | undefined;
let eventTimer: number | undefined;
let eventCursor = 0;
/** 第一次问动静拿到的是以前的，不能当成刚发生 */
let eventsFresh = false;
/** 人改过、AI 照着改的地方，搭完清单里说一声 */
let kept: string[] = [];
let planned: Record<string, string> = {};
let loadSeq = 0;
let selectColumn: ((columnId: number) => void) | null = null;
let flashTimer: number | undefined;

function flash(text: string, ms = 5000) {
  state.flash = text;
  window.clearTimeout(flashTimer);
  flashTimer = window.setTimeout(() => {
    state.flash = '';
  }, ms);
}

/** 同一时刻只跑一个动作：连点两下只算一下 */
async function once(key: string, work: () => Promise<void>) {
  if (state.acting) return;
  state.acting = key;
  try {
    await work();
  } catch (error) {
    const e = cubeError(error);
    const explained = ['CUBE_LEASE_HELD', 'CUBE_SYSTEM_PUBLISHED', 'CUBE_FORBIDDEN', 'CUBE_RUN_ACTIVE'].includes(e.code) && state.mode === 'window';
    // 窗口里马上会出一张卡说明同一件事，不说两遍
    if (!explained) ElMessage.error(e.message);
    // 点数刚被别人用掉：清单上的数字跟着变，直接给出能搭几张
    if (e.code === 'CUBE_POINTS_LOW') await loadPlan();
    if (['CUBE_LEASE_HELD', 'CUBE_LEASE_LOST', 'CUBE_SYSTEM_PUBLISHED', 'CUBE_FORBIDDEN', 'CUBE_RUN_ACTIVE'].includes(e.code)) await load();
  } finally {
    state.acting = '';
  }
}

// ---------- 开关和引擎 ----------

let booting: Promise<void> | null = null;

function boot() {
  booting ??= (async () => {
    const status = await cubeApi.status().catch(() => null);
    if (!status) {
      // 没读出来就当没开；下次换页面再问
      booting = null;
      return;
    }
    state.status = status;
    if (!status.enabled) return;
    const loader = Object.values(engineModules)[0];
    const mod = loader ? await loader().catch(() => null) : null;
    if (!mod) return;
    engine = mod.getCubeAiEngine();
    state.engineReady = mod.selfCheck();
    Object.assign(state.engine, engine.snapshot);
    engine.on('change', onEngine);
    engine.on('target', (rect) => {
      state.target = rect;
    });
    engine.setSpeed(savedSpeed());
    state.engine.speed = savedSpeed();
  })();
  return booting;
}

/** 换了账号：上一个人的状态一点都不能留 */
function reset() {
  stopTimers();
  engine?.stop();
  lease = null;
  booting = null;
  Object.assign(state, {
    status: null, engineReady: false, system: null, columns: null, mode: 'ball', block: null, holder: null, sessionId: null, run: null,
    known: false, formsTotal: null, resumeOffer: false, activeRun: '', activeSystem: null, plan: null, planned: null, report: null, again: false, lastFinishedAt: '', leaseAsk: '', asked: false, haltCode: '', endedNoAccess: false, waiting: '', last: null,
  });
}

// ---------- 现在在哪个系统 ----------

async function load() {
  const system = state.system;
  if (!system || !state.status?.enabled) return;
  loadSeq += 1;
  const seq = loadSeq;
  state.loading = true;
  try {
    const view = await cubeApi.system(system.id);
    if (seq !== loadSeq) return;
    // 直接打开或刷新审批流页面时，地址里没有系统名
    if (view.system?.name && state.system) state.system.name ||= view.system.name;
    state.block = toBlock(view);
    state.formsTotal = view.forms_total ?? 0;
    state.holder = state.activeRun ? null : toHolder(view);
    state.sessionId = view.binding?.session_id ?? null;
    state.run = toRun(view.resume);
    if (view.resume) state.planned = toPlanned(view.resume.checklist);
    const unfinished = state.run && state.run.status !== 'finished' && state.run.status !== 'stopped';
    state.resumeOffer = Boolean(unfinished) && !state.activeRun && !state.block;
    if (!unfinished && state.last?.id === system.id && !state.activeRun) forgetLast();
  } catch (error) {
    if (seq !== loadSeq) return;
    const e = cubeError(error, '没读出这个系统的情况');
    state.block = { kind: e.status === 403 ? 'forbidden' : 'error', message: e.message };
  } finally {
    if (seq === loadSeq) {
      state.loading = false;
      state.known = true;
    }
  }
}

function setSystem(id: number, name: string) {
  if (state.system?.id === id) {
    if (name) state.system.name = name;
    return;
  }
  state.system = { id, name };
  Object.assign(state, { known: false, columns: null, formsTotal: null, sessionId: null, run: null, plan: null, planError: '', report: null, reportError: '', again: false, lastFinishedAt: '', block: null, holder: null, resumeOffer: false, asked: false });
  if (!state.activeRun) state.mode = 'ball';
  void boot().then(async () => {
    await load();
    // 上次没搭完：回来先问，不自己开始
    if (state.system?.id !== id || state.activeRun) return;
    if (state.resumeOffer || createdId === id) void openWindow();
    createdId = 0;
  });
}

function remember(system: { id: number; name: string }) {
  state.last = { uid: useAuthStore().userInfo.userId, id: system.id, name: system.name };
  writeLocal(LAST_KEY, JSON.stringify(state.last));
}

function forgetLast() {
  state.last = null;
  writeLocal(LAST_KEY, '');
}

// ---------- 窗口 ----------

async function ensureSession() {
  if (state.sessionId || !state.system || state.block || state.holder) return;
  const app = state.system.id;
  const got = await cubeApi.open(app);
  if (state.system?.id === app) state.sessionId = got.session_id;
}

async function openWindow() {
  state.mode = 'window';
  void refreshReport();
  await boot();
  try {
    await ensureSession();
  } catch (error) {
    const e = cubeError(error, '对话没打开');
    state.block = { kind: e.status === 403 ? 'forbidden' : 'error', message: e.message };
  }
}

/** 收起：正在搭就变成细条，没在搭就变成小按钮 */
function collapse() {
  state.mode = state.activeRun ? 'strip' : 'ball';
}

async function refresh() {
  await load();
  if (state.mode === 'window') await openWindow();
}

// ---------- 清单 ----------

let planSeq = 0;
let checklist: CubeChecklist | null = null;

async function loadPlan() {
  if (!state.system || !state.sessionId) return;
  planSeq += 1;
  const seq = planSeq;
  state.planLoading = true;
  state.planError = '';
  try {
    const got = await cubeApi.preview(state.system.id, state.sessionId);
    if (seq !== planSeq) return;
    checklist = 'checklist' in got ? got.checklist : got;
    state.plan = toPlan(checklist, state.engine.speed, state.status?.limits.max_forms ?? 40);
  } catch (error) {
    if (seq === planSeq) state.planError = cubeError(error, '清单没算出来').message;
  } finally {
    if (seq === planSeq) state.planLoading = false;
  }
}

// ---------- 执行权 ----------

async function takeLease(app: number, takeover = false) {
  const key = `${LAST_KEY}:lease:${app}`;
  let old = '';
  try {
    old = sessionStorage.getItem(key) ?? '';
  } catch {
    // 没有就当新申请
  }
  const got = await cubeApi.lease(app, { tab: tabId(), ...(old ? { token: old } : {}), ...(takeover ? { takeover: true } : {}) });
  lease = { token: got.token, epoch: got.epoch };
  leaseApp = app;
  try {
    sessionStorage.setItem(key, got.token);
  } catch {
    // 刷新后重新申请就是
  }
  window.clearInterval(renewTimer);
  renewTimer = window.setInterval(renew, Math.max(3, got.renew_seconds || 10) * 1000);
}

async function renew() {
  if (!lease) return;
  const used = lease;
  try {
    await cubeApi.renew(leaseApp, used);
  } catch (error) {
    if (lease !== used) return;
    const e = cubeError(error);
    if (ENDED_CODES.includes(e.code)) {
      halt({ kind: 'failed', text: e.message }, e.code);
    } else if (e.code === 'CUBE_LEASE_LOST') {
      halt({ kind: 'lost', text: '这个系统换到别处在搭了，我先停手' }, e.code);
    } else if (e.code === 'OFFLINE') {
      halt({ kind: 'offline', text: e.message }, e.code);
    }
  }
}

function dropLease() {
  if (lease) releaseOnLeave(leaseApp, lease);
  lease = null;
  window.clearInterval(renewTimer);
}

function stopTimers() {
  window.clearInterval(renewTimer);
  window.clearTimeout(eventTimer);
}

// ---------- 后台有什么动静 ----------

function pollEvents() {
  window.clearTimeout(eventTimer);
  // 后台已经停了这次搭建：不再问
  if (!state.activeRun || state.haltCode === ENDED) return;
  const id = state.activeRun;
  eventTimer = window.setTimeout(async () => {
    try {
      const got = await cubeApi.events(id, eventCursor);
      if (state.activeRun !== id) return;
      eventCursor = got.next_after ?? eventCursor;
      got.events.forEach((event) => onEvent(event, eventsFresh));
      // 一次最多 100 条：没满才算追到头了
      if (got.events.length < 100) eventsFresh = true;
    } catch (error) {
      // 下一轮再问；真断网由续执行权那边发现。没权限了、搭建已经结束：后台已经停了
      const e = cubeError(error);
      if (state.activeRun === id && ENDED_CODES.includes(e.code)) {
        halt({ kind: 'failed', text: e.message }, e.code);
        return;
      }
    }
    pollEvents();
  }, state.status?.limits.poll_ms ?? 2500);
}

function noteChanges(changes: string[]) {
  kept = [...new Set([...kept, ...changes])].slice(0, 8);
}

function onEvent(event: CubeEvent, fresh: boolean) {
  const { type, data } = event;
  // 自己重新申请执行权也会留下这一条，编号比手里的大才是真被换走了
  if (type === 'lease.lost' && lease && Number(data?.epoch) > lease.epoch) halt({ kind: 'lost', text: '这个系统换到别处在搭了，我先停手' }, 'CUBE_LEASE_LOST');
  if (!fresh) return;
  if (type === 'lease.requested') state.leaseAsk = String(data?.user_name || '有同事');
  if (type === 'human.change' && Array.isArray(data?.changes) && data.changes.length) {
    const changes = data.changes.map((c: unknown) => you(String(c)));
    noteChanges(changes);
    flash(changes[0]);
  }
  if (type === 'batch.parked' && data?.title) flash(`「${data.title}」先放着了，搭完再一起看`);
  if (type === 'notice' && typeof data?.message === 'string') flash(data.message);
  // 不是这里点的停止（这里点的会先把 activeRun 清掉）：后台停的，多半是权限被收回
  if (type === 'run.status' && data?.status === 'stopped' && state.activeRun) {
    endedByServer(typeof data?.pause_text === 'string' && data.pause_text ? data.pause_text : '这次搭建在后台被停掉了，可能是你的搭建权限被收回了', false);
  }
}

// ---------- 引擎 ----------

/** 接口这样拒绝，说明这次搭建已经在后台停了，再试也没有用 */
// AI_FORBIDDEN：在「AI 系统设置 → 权限设置」里收回后，所有 AI 接口（连同查动静）都在网关后面的权限关口被拦下，
// 后台的「已停止」那条动静根本送不到，只能靠这个码认出来
const ENDED_CODES = ['CUBE_FORBIDDEN', 'CUBE_RUN_STATE', 'AI_FORBIDDEN'];
const NO_ACCESS_CODES = ['CUBE_FORBIDDEN', 'AI_FORBIDDEN'];
const NO_ACCESS_WORDS = '你的 AI 搭建权限被收回了，要接着搭，请找企业管理员重新授权';

/**
 * 后台把这次搭建停了：权限被收回（D1 会自动停掉）、在别的地方点了停止。
 * 细条留着，说清楚为什么停、搭好的都在；不给「再试一次」，只给「看看搭了什么」或「知道了」。
 */
function endedByServer(why: string, noAccess: boolean) {
  if (!state.activeRun || state.haltCode === ENDED) return;
  stopTimers();
  lease = null;
  state.endedNoAccess = noAccess;
  state.leaseAsk = '';
  const reason = you(why || '这次搭建在后台被停掉了').replace(/[。.，,\s]+$/, '');
  halt({ kind: 'failed', text: `${reason}。这次搭建已经停止，搭好并保存的都在` }, ENDED);
}

/** 停了以后人点「看看搭了什么」或「知道了」 */
async function closeEnded() {
  const id = state.activeRun;
  if (!id) return;
  const noAccess = state.endedNoAccess;
  engine?.stop();
  if (state.activeRun) endRun('stopped');
  state.haltCode = '';
  state.endedNoAccess = false;
  if (noAccess) {
    // 没权限了：清单也读不到，重新读一次系统情况，入口会跟着收起
    state.mode = 'ball';
    await load();
    return;
  }
  state.mode = 'window';
  await loadReport(id);
}

function halt(hold: CubeAiHold, code: string) {
  // 已经认定后台停了：引擎手里那一步随后会因为执行权已清掉报「换到别处」，不许把「已停止」盖掉
  if (state.haltCode === ENDED && code !== ENDED) return;
  if (ENDED_CODES.includes(code) && state.activeRun) {
    // 「搭建已经结束」那句是给程序看的，换成人话
    const why = code === 'CUBE_RUN_STATE' ? '' : code === 'AI_FORBIDDEN' && !/权/.test(hold.text) ? NO_ACCESS_WORDS : hold.text;
    endedByServer(why, NO_ACCESS_CODES.includes(code));
    return;
  }
  state.haltCode = code;
  engine?.hold(hold);
  if (hold.kind === 'lost') {
    lease = null;
    window.clearInterval(renewTimer);
  }
}

let lastStatus = '';

function onEngine(snapshot: typeof state.engine) {
  Object.assign(state.engine, snapshot);
  if (snapshot.status === 'running') {
    state.haltCode = '';
    state.waiting = '';
  }
  if (snapshot.status === lastStatus) return;
  const before = lastStatus;
  lastStatus = snapshot.status;
  if (snapshot.status === 'running' && state.activeRun && before !== 'running') {
    if (state.mode === 'window') state.mode = 'strip';
  }
  if (snapshot.status === 'held' && state.activeRun && lease && state.haltCode !== ENDED) {
    // 暂停写进后台，换台电脑也看得到；没写上不影响已经停住这件事
    void cubeApi.pause(state.activeRun, lease, snapshot.hold?.kind ?? 'pause', snapshot.hold?.text).catch(() => undefined);
  }
  if (snapshot.status === 'finished') void onFinished();
  if (snapshot.status === 'stopped' && state.activeRun) endRun('stopped');
}

function endRun(status: 'finished' | 'stopped') {
  if (state.run) state.run.status = status;
  dropLease();
  stopTimers();
  state.activeRun = '';
  state.activeSystem = null;
  state.target = null;
  state.leaseAsk = '';
  state.resumeOffer = false;
  forgetLast();
}

async function loadReport(id: string) {
  state.reportError = '';
  try {
    state.report = toReport(await cubeApi.summary(id), planned, kept);
    reportId = id;
    freshAt = Date.now();
    state.again = false;
  } catch (error) {
    state.reportError = cubeError(error, '清单没读出来').message;
  }
}

let freshAt = 0;
let reportId = '';
/** 人启用、发布、加人都在别的页面做，清单摆着不会自己变：回到清单时悄悄再读一遍。读不出来就留着原来的 */
async function refreshReport() {
  const id = reportId;
  if (!state.report || state.activeRun || Date.now() - freshAt < 3000) return;
  freshAt = Date.now();
  const sum = await cubeApi.summary(id).catch(() => null);
  if (sum && state.report && reportId === id && !state.activeRun) state.report = toReport(sum, planned, kept);
}

async function onFinished() {
  const id = state.activeRun;
  if (!id) return;
  endRun('finished');
  state.mode = 'window';
  await loadReport(id);
}

function launch(runId: string, system: { id: number; name: string }, fresh: boolean, progress?: CubeRun['progress']) {
  if (!engine) return;
  state.activeRun = runId;
  state.activeSystem = { ...system };
  state.holder = null;
  state.resumeOffer = false;
  state.report = null;
  state.again = false;
  state.haltCode = '';
  state.waiting = '正在准备';
  state.mode = 'strip';
  eventCursor = 0;
  eventsFresh = false;
  kept = [];
  lastStatus = '';
  remember(system);
  pollEvents();
  engine.start({
    runId,
    systemAppId: system.id,
    systemName: system.name,
    speed: state.engine.speed,
    ...(progress ? { progress } : {}),
    transport: createTransport({
      runId,
      fresh,
      lease: () => lease,
      halt,
      onWait: (say) => {
        state.waiting = say;
      },
      onChanges: noteChanges,
      onParked: () => {
        state.haltCode = PARKED;
      },
      ended: () => state.activeRun !== runId,
    }),
  });
}

let clientId = '';

/** 点了「开始搭」 */
function start(limit: number | null) {
  return once('start', async () => {
    const { system, sessionId } = state;
    if (!system || !sessionId) return;
    await takeLease(system.id);
    if (!lease) return;
    // 同一份清单反复点都是这一个编号，后台只认第一次
    clientId ||= crypto.randomUUID?.() ?? `${Date.now()}-${tabId()}`;
    try {
      const got = await cubeApi.start({
        system_app_id: system.id,
        session_id: sessionId,
        speed: state.engine.speed,
        lease,
        client_id: clientId,
        ...(limit ? { max_forms: limit } : {}),
      });
      const run = 'run' in got ? got.run : got;
      clientId = '';
      state.run = toRun(run);
      planned = Object.fromEntries((state.plan?.items ?? []).filter((i) => /\d/.test(i.detail)).map((i) => [i.name, i.detail]));
      state.planned = toPlanned(checklist, limit);
      launch(String(run.id), system, false, run.progress);
    } catch (error) {
      dropLease();
      throw error;
    }
  });
}

/** 上次没搭完，接着搭 */
function resumeSaved(takeover = false) {
  return once('resume', async () => {
    const { system, run } = state;
    if (!system || !run) return;
    await takeLease(system.id, takeover);
    if (!lease) return;
    try {
      const got = await cubeApi.resume(run.id, lease);
      launch(run.id, system, true, got.run?.progress);
      if (got.changes?.length) flash(you(got.changes[0]));
    } catch (error) {
      dropLease();
      throw error;
    }
  });
}

/** 正在搭的系统和停下来的页面不在眼前：先带他回去 */
async function goBack() {
  const system = state.activeSystem;
  if (!system) return;
  if (state.page === 'other' || state.page === 'list' || (state.system && state.system.id !== system.id)) {
    await router.push({ path: '/basic-settings/cube-system', query: { systemAppId: String(system.id) } });
  }
}

/** 停着的时候点「让 AI 继续」 */
function resume() {
  return once('resume', async () => {
    if (!state.activeRun || !engine) return;
    if (state.engine.hold?.kind === 'lost' || !lease) {
      await takeLease(state.activeSystem?.id ?? 0, true);
    } else {
      await renewNow();
    }
    if (lease) await cubeApi.resume(state.activeRun, lease);
    await goBack();
    state.mode = 'strip';
    state.haltCode = '';
    engine.resume();
  });
}

/** 停久了执行权会过期：接着搭之前先确认还在自己手里 */
async function renewNow() {
  if (!lease) return;
  try {
    await cubeApi.renew(leaseApp, lease);
  } catch (error) {
    if (cubeError(error).code !== 'CUBE_LEASE_LOST') throw error;
    await takeLease(leaseApp);
  }
}

function retry() {
  return once('retry', async () => {
    if (lease && state.activeRun) await cubeApi.resume(state.activeRun, lease);
    state.haltCode = '';
    engine?.retry();
  });
}

function skipFailed() {
  return once('skip', async () => {
    if (lease && state.activeRun) await cubeApi.resume(state.activeRun, lease);
    state.haltCode = '';
    engine?.skipFailed();
  });
}

function pause() {
  engine?.pause();
}

/** 停止：鼠标先停，再告诉后台别再画新的 */
function stop() {
  return once('stop', async () => {
    const id = state.activeRun || state.run?.id;
    if (!id) return;
    engine?.stop();
    await cubeApi.stop(id);
    if (state.activeRun) endRun('stopped');
    if (state.run) state.run.status = 'stopped';
    state.resumeOffer = false;
    state.mode = 'window';
    flash('已经停了。搭好并保存的都留着，没搭的不会再搭。');
    await loadReport(id);
  });
}

function setSpeed(speed: CubeAiSpeed) {
  if (state.engine.speed === speed) return;
  state.engine.speed = speed;
  writeLocal(SPEED_KEY, speed);
  engine?.setSpeed(speed);
  if (state.activeRun) void cubeApi.speed(state.activeRun, speed).catch(() => undefined);
}

function undoStep() {
  return once('undo', async () => engine?.undoStep());
}

function undoForm() {
  return once('undoForm', async () => engine?.undoForm());
}

function skipForm() {
  engine?.skipForm();
}

function setSkipAll(on: boolean) {
  engine?.setSkipAll(on);
}

/** 搭的时候要说话：先停手再听。在发送之前就停，不然 AI 在画布上一点，光标就从输入框跑走了 */
function listen() {
  if (state.activeRun && state.engine.status === 'running') halt({ kind: 'pause', text: '你要说话，我先停下' }, '');
}

function askHolder() {
  return once('ask', async () => {
    if (!state.system) return;
    await cubeApi.askLease(state.system.id);
    state.asked = true;
  });
}

function takeOver() {
  if (state.run && state.run.status !== 'finished' && state.run.status !== 'stopped') return resumeSaved(true);
  return once('take', async () => {
    if (!state.system) return;
    await takeLease(state.system.id, true);
    dropLease();
    state.holder = null;
    await ensureSession();
  });
}

/** 把搭建权让给同事：先停手，再放掉，让对方马上能接 */
function giveWay() {
  const mine = lease;
  state.leaseAsk = '';
  halt({ kind: 'lost', text: '已经让给同事来搭，我先停手' }, 'GIVEN');
  if (mine) releaseOnLeave(leaseApp, mine);
}

/** 没搭成的再搭一次：上一次已经收尾了，重新列一份只含剩下这些的清单，由人点开始 */
function again() {
  state.again = true;
  return loadPlan();
}

/** 刷新回来：上次已经搭完的，把清单再摆出来 */
async function loadLast() {
  const app = state.system?.id;
  if (!app || state.run || state.report || state.activeRun) return;
  const last = (await cubeApi.runs(app).catch(() => []))[0];
  if (!last || state.system?.id !== app || state.activeRun || !['done', 'stopped'].includes(last.status)) return;
  state.run = toRun(last);
  state.lastFinishedAt = last.finished_at ?? '';
  await loadReport(String(last.id));
}

// ---------- 页面告诉这里的事（补丁 99w 里调） ----------

/** cube 系统管理页：现在看的是哪个子页面、哪个系统 */
export function reportCubePage(page: 'list' | 'column' | 'designer' | 'print', system: { id: number; name: string } | null) {
  state.page = page === 'print' ? 'column' : page;
  if (system) setSystem(system.id, system.name);
  else if (!state.activeRun) {
    state.system = null;
    state.block = null;
    state.mode = 'ball';
  }
  void boot();
}

export function reportTree(systemAppId: number, count: number) {
  if (state.system?.id === systemAppId) state.columns = count;
}

export function registerTree(select: (columnId: number) => void) {
  selectColumn = select;
  return () => {
    if (selectColumn === select) selectColumn = null;
  };
}

let createdId = 0;

/** 刚新建的系统：进去以后直接把对话打开 */
export function noteCreated(id: number) {
  createdId = id;
}

/** 新建完要不要直接进去：开着 AI 搭建才进，没开就维持原来的样子 */
export function entersNewSystem(): boolean {
  return mayUse(state) && useAuthStore().formDesignerMaintainAccess === 'edit';
}

/** 路由变了 */
export function reportRoute(name: string, query: Record<string, unknown>) {
  if (name === 'basic-settings_cube-system') {
    if (state.page === 'other' || state.page === 'flow') state.page = 'list';
    void boot();
    return;
  }
  const flow = name === 'basic-settings_approval-flow-designer' || name === 'basic-settings_approval-flow';
  state.page = flow ? 'flow' : 'other';
  const id = Number(query.systemAppId);
  if (flow && id > 0) setSystem(id, state.system?.id === id ? state.system.name : '');
  if (!flow && state.activeRun && state.engine.status === 'running') {
    halt({ kind: 'away', text: '你去了别的页面，我先停下' }, '');
  }
}

// ---------- 去别处 ----------

async function openColumn(columnId: number | null) {
  if (!state.system) return;
  const query = { systemAppId: String(state.system.id), ...(columnId ? { nodeId: String(columnId) } : {}) };
  if (router.currentRoute.value.name !== 'basic-settings_cube-system') {
    await router.push({ path: '/basic-settings/cube-system', query });
    return;
  }
  if (state.page === 'designer') flash('先点左上角的返回，回到栏目列表再看');
  else if (columnId) selectColumn?.(columnId);
}

async function openFlow(columnId: number | null, name: string) {
  if (!state.system || !columnId) return;
  await router.push({
    path: '/basic-settings/approval-flow-designer',
    query: { systemAppId: String(state.system.id), columnId: String(columnId), name },
  });
}

/** 去「组织权限 → 系统管理」加能用这个系统的人 */
async function openMembers() {
  await router.push({ path: '/org-permission/system-manage' });
}

async function openLast() {
  if (!state.last) return;
  await router.push({ path: '/basic-settings/cube-system', query: { systemAppId: String(state.last.id) } });
}

// ---------- 全局监听，只装一次 ----------

let installed = false;
let plainTitle = '';

function install() {
  if (installed) return;
  installed = true;

  window.addEventListener('offline', () => {
    state.online = false;
    if (state.activeRun && state.engine.status === 'running') halt({ kind: 'offline', text: '网络断了，我停在这里' }, 'OFFLINE');
  });
  window.addEventListener('online', () => {
    state.online = true;
  });
  window.addEventListener('pagehide', () => {
    if (lease) releaseOnLeave(leaseApp, lease);
  });

  // 切到别的标签页时，标签标题上看得到搭到哪了
  watch(
    () => [state.activeRun, state.engine.index, state.engine.total, state.engine.status] as const,
    () => showTitle(),
  );
  document.addEventListener('visibilitychange', showTitle);

  const auth = useAuthStore();
  watch(
    () => auth.token,
    (now, before) => {
      if (before && now !== before) reset();
    },
  );
}

function showTitle() {
  const on = document.hidden && Boolean(state.activeRun) && state.engine.total > 0;
  if (on) {
    plainTitle ||= document.title;
    document.title = `${state.engine.status === 'held' ? 'AI 已停下' : 'AI 搭建'} ${state.engine.index}/${state.engine.total}`;
  } else if (plainTitle) {
    document.title = plainTitle;
    plainTitle = '';
  }
}

export const cubeAi = {
  state,
  install,
  flash,
  boot,
  load,
  refresh,
  openWindow,
  collapse,
  loadPlan,
  loadReport,
  refreshReport,
  openMembers,
  start,
  resumeSaved,
  resume,
  retry,
  skipFailed,
  closeEnded,
  pause,
  stop,
  setSpeed,
  undoStep,
  undoForm,
  skipForm,
  setSkipAll,
  listen,
  askHolder,
  takeOver,
  giveWay,
  again,
  loadLast,
  openColumn,
  openFlow,
  openLast,
  forgetLast,
  /** 替人打开栏目树上的「+」菜单。晚一拍：不然这次点击会马上又把菜单关掉 */
  openAddMenu: () => setTimeout(() => document.querySelector<HTMLElement>('.column-page__sidebar .el-dropdown button')?.click()),
};
