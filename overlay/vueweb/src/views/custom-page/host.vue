<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import type { TreeNode } from '@/service/api/system-column';
import {
  type CustomPageDto,
  CustomPageError,
  type CustomPageOpened,
  type CustomPageSource,
  type CustomPageVersionDto,
  fetchCustomPageVersion,
  fetchCustomPageVersions,
  fetchCustomPages,
  openCustomPage,
  queryCustomPage,
} from '@/service/api/custom-page';
import { systemManagePageKey } from '@/views/cube/system-manage/service/system-manage-page-key';
import CustomPageRecordDialog from './record-dialog.vue';
import { type RecordTarget, probeRecord } from './record-access';

/**
 * 「自定义页面」栏目的宿主：把编译好的页面放进沙箱框架，替它取数。
 *
 * 页面的代码是不可信的（以后是 AI 写的）。它在 <iframe sandbox="allow-scripts"> 里跑，没有同源身份：
 * 读不到平台的登录凭据，也不能自己联网（页面文件带着内容安全策略头）。它要什么只能发消息来要，
 * 这里只认「从这个框架发来的、格式对的」消息，用登录人自己的身份去调 /api/v1/pages/*，把结果递回去。
 * 页面拿到的永远只是这个人本来就看得到、而且写在页面数据清单里的那些数据。
 *
 * view = published：系统里打开栏目（看发布的那一版）；
 * view = draft    ：做页面的人看没发布的版本。不给 versionId 是最新一版（栏目配置里的预览），
 *                   给了就是那一版（设计工作台里的预览、看历史版本）。
 * bare            ：不要上面那条说明（设计工作台自己有工具条）。
 */
defineOptions({ name: 'CustomPageHost' });

const props = withDefaults(
  defineProps<{
    systemAppId?: number;
    columnId?: number;
    nodeName?: string;
    view?: 'published' | 'draft';
    versionId?: number | null;
    bare?: boolean;
  }>(),
  { systemAppId: 0, columnId: 0, nodeName: '', view: 'published', versionId: null, bare: false },
);

type HostState = 'idle' | 'loading' | 'ready' | 'empty' | 'unpublished' | 'failed' | 'denied' | 'error';

const emit = defineEmits<{
  /** 页面取到了（还没画出来） */
  opened: [value: CustomPageOpened];
  /** 状态变了：ready 之外的都带一句给人看的话 */
  state: [value: HostState, message: string];
  /** 页面自己画出来了 */
  ready: [];
}>();

const MARK = 1;
const MARK_KEY = '__pg';
/** 页面能要的东西只有这几样；别的一律不理 */
const METHODS = new Set(['boot', 'query', 'open', 'toast', 'confirm', 'fullscreen', 'report', 'ready']);
const BOOT_TIMEOUT_MS = 15000;
const MAX_PENDING_QUERIES = 12;

const state = ref<HostState>('idle');
const message = ref('');
const opened = ref<CustomPageOpened | null>(null);
const pageDto = ref<CustomPageDto | null>(null);
const currentVersion = ref<CustomPageVersionDto | null>(null);
const previewVersionId = ref<number | null>(null);
const canDesign = ref(false);
const frameRef = ref<HTMLIFrameElement | null>(null);
const boxRef = ref<HTMLElement | null>(null);
const frameReady = ref(false);
const frameSlow = ref(false);
const frameSeq = ref(0);
const fullscreen = ref(false);
const fakeFullscreen = ref(false);

/** 在系统里打开时才有（栏目配置的预览里没有）：用来响应页面的「打开另一个栏目」 */
const systemPage = inject(systemManagePageKey, null);

/** 页面要求打开的那一条记录（只读查看） */
const recordVisible = ref(false);
const recordTarget = ref<RecordTarget | null>(null);

let loadSeq = 0;
let bootTimer: ReturnType<typeof setTimeout> | undefined;
let pendingQueries = 0;
/** 数据源名字 → 它读的表单栏目号；从清单里认出来的那一份（后端回的数据源里没带栏目号时才用） */
let manifestColumns: Map<string, number> | null = null;

const isDraftView = computed(() => props.view === 'draft');
const pinnedVersionId = computed(() => {
  const id = Number(props.versionId);
  return isDraftView.value && Number.isInteger(id) && id > 0 ? id : null;
});
const frameSrc = computed(() => opened.value?.bundle.shell_url ?? '');
const frameKey = computed(() => `${opened.value?.bundle.key ?? ''}-${frameSeq.value}`);

const draftSummary = computed(() => {
  if (!isDraftView.value) return '';
  const page = pageDto.value;
  if (!page) return '这个栏目还没有页面内容。';
  const version = currentVersion.value;
  if (!version) return '这个页面还没有保存过版本。';
  const parts = [`最新是第 ${version.version_no} 版`];
  if (version.build_status === 'failed') parts.push('没有编译通过');
  else if (version.build_status === 'pending') parts.push('还没有编译');
  if (version.is_published) parts.push('已发布');
  else if (page.published_version_id) parts.push('还没有发布（系统里看到的是之前发布的那一版）');
  else parts.push('还没有发布（系统里还看不到）');
  return `${parts.join('，')}。`;
});

function clearBootTimer() {
  if (bootTimer) {
    clearTimeout(bootTimer);
    bootTimer = undefined;
  }
}

function resetFrame() {
  clearBootTimer();
  frameReady.value = false;
  frameSlow.value = false;
  pendingQueries = 0;
}

function armBootTimer() {
  clearBootTimer();
  bootTimer = setTimeout(() => {
    bootTimer = undefined;
    if (!frameReady.value) frameSlow.value = true;
  }, BOOT_TIMEOUT_MS);
}

function applyError(error: unknown) {
  const e = error instanceof CustomPageError ? error : new CustomPageError('页面打不开，请稍后再试');
  canDesign.value ||= e.canDesign;
  message.value = e.message;
  if (e.code === 'PAGE_EMPTY') state.value = 'empty';
  else if (e.code === 'PAGE_NOT_PUBLISHED') state.value = 'unpublished';
  else if (e.code === 'PAGE_NOT_BUILT') state.value = 'failed';
  else if (e.code === 'PAGE_NO_ACCESS' || e.status === 403) state.value = 'denied';
  else state.value = 'error';
}

/** 栏目配置里的预览：先看这个栏目的页面最新是哪一版 */
async function resolveDraftVersion(systemId: number, columnId: number): Promise<number | null | false> {
  const { items } = await fetchCustomPages(systemId);
  const page = items.find((item) => item.column_id === columnId) ?? null;
  pageDto.value = page;
  canDesign.value = true;
  if (!page) {
    state.value = 'empty';
    message.value = '这个栏目还没有页面内容';
    return false;
  }
  if (!page.current_version_id) {
    state.value = 'empty';
    message.value = '这个页面还没有保存过版本';
    return false;
  }
  const versions = await fetchCustomPageVersions(page.id);
  currentVersion.value = versions.items.find((item) => item.is_current) ?? null;
  if (currentVersion.value && currentVersion.value.build_status !== 'ok') {
    state.value = 'failed';
    message.value = '最新一版没有编译通过，预览不了';
    return false;
  }
  return page.current_version_id;
}

async function load() {
  const systemId = Number(props.systemAppId);
  const columnId = Number(props.columnId);
  loadSeq += 1;
  notices.value = {};
  const seq = loadSeq;
  resetFrame();
  opened.value = null;
  pageDto.value = null;
  currentVersion.value = null;
  previewVersionId.value = null;
  manifestColumns = null;
  recordVisible.value = false;
  message.value = '';
  if (!(systemId > 0) || !(columnId > 0)) {
    state.value = 'idle';
    return;
  }
  state.value = 'loading';
  try {
    let versionId: number | null = pinnedVersionId.value;
    if (isDraftView.value && versionId === null) {
      const resolved = await resolveDraftVersion(systemId, columnId);
      if (seq !== loadSeq) return;
      if (resolved === false) return;
      versionId = resolved;
    }
    const result = await openCustomPage(systemId, columnId, versionId);
    if (seq !== loadSeq) return;
    opened.value = result;
    previewVersionId.value = versionId;
    canDesign.value = result.can_design;
    frameSeq.value += 1;
    state.value = 'ready';
    emit('opened', result);
    armBootTimer();
  } catch (error) {
    if (seq !== loadSeq) return;
    applyError(error);
  }
}

function reload() {
  load().catch(() => undefined);
}

// ---------- 和页面之间的消息 ----------

interface PageCall {
  id: string;
  method: string;
  args: Record<string, unknown>;
}

/** 只认格式对的：{__pg: 1, type: 'call', id: 'c123', method: 认识的方法, args: 对象} */
function parseCall(data: unknown): PageCall | null {
  if (!data || typeof data !== 'object' || Array.isArray(data)) return null;
  const raw = data as Record<string, unknown>;
  if (raw[MARK_KEY] !== MARK || raw.type !== 'call') return null;
  if (typeof raw.id !== 'string' || !/^c\d{1,9}$/.test(raw.id)) return null;
  if (typeof raw.method !== 'string' || !METHODS.has(raw.method)) return null;
  const args = raw.args && typeof raw.args === 'object' && !Array.isArray(raw.args) ? raw.args : {};
  return { id: raw.id, method: raw.method, args: args as Record<string, unknown> };
}

function post(payload: Record<string, unknown>) {
  // 沙箱框架没有同源身份，目标来源只能写 '*'。收的一方是我们自己的转发页（shell），
  // 它被内容安全策略锁在本站的地址上，页面的代码没法把这一层换成别的网站。
  frameRef.value?.contentWindow?.postMessage(toCloneable({ [MARK_KEY]: MARK, ...payload }), '*');
}

/**
 * FD8 E04 P-04：opened / sources 是 Vue 响应式对象（Proxy），直接 postMessage 会抛
 * DataCloneError「#<Object> could not be cloned」。发出去的都是接口来的 JSON 数据，按 JSON 转成普通对象即可。
 */
function toCloneable<T>(v: T): T {
  try {
    return JSON.parse(JSON.stringify(v)) as T;
  } catch {
    return v;
  }
}

function reply(id: string, data: unknown) {
  post({ id, type: 'result', ok: true, data });
}

function replyError(id: string, code: string, reason: string) {
  post({ id, type: 'result', ok: false, error: { code, message: reason } });
}

function text(value: unknown, max: number, fallback = ''): string {
  if (typeof value !== 'string' && typeof value !== 'number') return fallback;
  const s = String(value).trim();
  return s ? s.slice(0, max) : fallback;
}

function findColumnNode(nodes: TreeNode[], columnId: number): TreeNode | null {
  for (const node of nodes) {
    if (node.kind !== 'group' && Number(node.column_id ?? node.id) === columnId) return node;
    if (node.children?.length) {
      const found = findColumnNode(node.children, columnId);
      if (found) return found;
    }
  }
  return null;
}

function handleBoot(call: PageCall) {
  const o = opened.value;
  if (!o) {
    replyError(call.id, 'NOT_READY', '页面还没有准备好');
    return;
  }
  reply(call.id, {
    viewer: o.viewer,
    page: { id: o.page.id, name: o.page.name, system_id: o.page.system_id, column_id: o.page.column_id },
    // 页面只需要知道数据源叫什么、有哪些字段；它读的是哪个栏目留在这一层（打开记录时用），不往沙箱里发
    sources: o.sources.map((s) => ({
      key: s.key,
      kind: s.kind,
      label: s.label,
      fields: s.fields,
      params: s.params,
      sortable: s.sortable,
      page_size: s.page_size,
      uses_me: s.uses_me,
    })),
    preview: previewVersionId.value !== null,
  });
}

/** 有些数不能按全部数据给（免得推出别人的数据）：页面代码不一定会说，这里统一提示。按数据源记，取到正常的数就撤掉 */
const notices = ref<Record<string, string>>({});
const notice = computed(() => [...new Set(Object.values(notices.value))].join('；'));

function setNotice(source: string, value?: string) {
  if ((notices.value[source] ?? '') === (value ?? '')) return;
  const { [source]: _old, ...rest } = notices.value;
  notices.value = value ? { ...rest, [source]: value } : rest;
}

async function handleQuery(call: PageCall) {
  const o = opened.value;
  if (!o) {
    replyError(call.id, 'NOT_READY', '页面还没有准备好');
    return;
  }
  const source = text(call.args.source, 32);
  if (!source) {
    replyError(call.id, 'PAGE_QUERY_INVALID', '没有说要取哪个数据源');
    return;
  }
  const params =
    call.args.params && typeof call.args.params === 'object' && !Array.isArray(call.args.params)
      ? (call.args.params as Record<string, unknown>)
      : {};
  if (pendingQueries >= MAX_PENDING_QUERIES) {
    replyError(call.id, 'PAGE_TOO_MANY', '同时取数太多了，请稍后再试');
    return;
  }
  pendingQueries += 1;
  const seq = loadSeq;
  try {
    const result = await queryCustomPage(o.page.id, { source, params }, previewVersionId.value);
    if (seq === loadSeq) {
      setNotice(source, result.notice);
      reply(call.id, result);
    }
  } catch (error) {
    const e = error instanceof CustomPageError ? error : new CustomPageError('数据暂时取不到');
    if (seq === loadSeq) replyError(call.id, e.code || 'PAGE_QUERY_FAILED', e.message);
  } finally {
    pendingQueries = Math.max(0, pendingQueries - 1);
  }
}

/**
 * 数据源读的是哪个表单栏目。后端回的数据源里带了栏目号就用它；
 * 没带的时候（后端还没补，见 page-service/docs/frontend-asks.md）有设计权限的人从这一版的清单里认，别人认不出来。
 */
async function columnOfSource(o: CustomPageOpened, source: CustomPageSource): Promise<number> {
  const direct = Number(source.column_id);
  if (Number.isInteger(direct) && direct > 0) return direct;
  if (!o.can_design) return 0;
  if (!manifestColumns) {
    const found = new Map<string, number>();
    try {
      const detail = await fetchCustomPageVersion(o.page.id, o.version.id);
      for (const item of detail.manifest?.sources ?? []) {
        const form = item?.from?.form;
        const columnId = Array.isArray(form) ? Number(form[1]) : 0;
        if (typeof item?.key === 'string' && Number.isInteger(columnId) && columnId > 0) found.set(item.key, columnId);
      }
    } catch {
      // 清单取不到就当认不出来
    }
    manifestColumns = found;
  }
  return manifestColumns.get(source.key) ?? 0;
}

/** 跳到本系统的另一个栏目。预览里不跳（那里没有栏目树）。 */
function gotoColumn(columnId: number): { opened: boolean; reason?: string } {
  if (!systemPage) {
    ElMessage.info('这里是预览，不跳转；发布以后在系统里打开才会跳到别的栏目');
    return { opened: false, reason: 'preview' };
  }
  const node = findColumnNode(systemPage.treeData.value, columnId);
  if (!node) {
    ElMessage.warning('要打开的栏目不在这个系统里，或者你没有权限看');
    return { opened: false, reason: 'no_access' };
  }
  systemPage.selectedNodeId.value = node.id;
  return { opened: true };
}

/** 打开一条记录的查看窗口。对那张表单没有权限、记录不在了，都只给一句提示。 */
async function showRecord(columnId: number, recordId: string, label: string): Promise<{ opened: boolean; reason?: string }> {
  const o = opened.value;
  if (!o) return { opened: false, reason: 'not_ready' };
  const seq = loadSeq;
  const probe = await probeRecord(o.page.system_id, columnId, recordId);
  if (seq !== loadSeq) return { opened: false, reason: 'not_ready' };
  if (probe.result !== 'ok') {
    const said = {
      denied: `你没有查看「${label || '这张表单'}」的权限，这条记录打不开。需要的话请联系管理员为你开通。`,
      missing: '这条记录已经不在了，刷新一下页面再看。',
      failed: '这条记录暂时打不开，请稍后再试。',
    };
    ElMessage.warning(said[probe.result]);
    return { opened: false, reason: probe.result === 'denied' ? 'no_access' : probe.result };
  }
  recordTarget.value = {
    systemId: o.page.system_id,
    columnId,
    recordId,
    definitionId: probe.definitionId,
    title: label ? `${label} · 查看` : '查看记录',
    schema: probe.schema,
  };
  recordVisible.value = true;
  return { opened: true };
}

/**
 * 页面的 sdk.open：
 *   { source: 'hazards', record: row._id }  打开这个数据源里的一条记录（只读查看）
 *   { source: 'hazards' }                    跳到这个数据源读的那个栏目
 *   { column: 187 }                          跳到本系统的另一个栏目（不是数据源的，比如另一个仪表盘）
 * 早先的写法 { column, record } 也认（老版本的页面还在用），当成「打开那个栏目里的这条记录」。
 */
async function handleOpen(call: PageCall) {
  const o = opened.value;
  if (!o) return replyError(call.id, 'NOT_READY', '页面还没有准备好');
  const recordId = text(call.args.record, 64);
  const sourceKey = text(call.args.source, 32);
  let columnId = 0;
  let label = '';

  if (sourceKey) {
    const source = o.sources.find((item) => item.key === sourceKey);
    if (!source) return replyError(call.id, 'UNKNOWN_SOURCE', `数据清单里没有名叫 ${sourceKey} 的数据源`);
    if (source.kind !== 'form') {
      return replyError(call.id, 'PAGE_OPEN_INVALID', '只有表单的数据源才有可以打开的记录和栏目，数据流没有');
    }
    label = source.label;
    const seq = loadSeq;
    columnId = await columnOfSource(o, source);
    if (seq !== loadSeq) return undefined;
    if (!columnId) {
      ElMessage.warning(recordId ? '这条记录暂时打不开。' : '这个栏目暂时打不开。');
      return reply(call.id, { opened: false, reason: 'unresolved' });
    }
  } else {
    columnId = Number(call.args.column);
    if (!Number.isInteger(columnId) || columnId <= 0) {
      return replyError(call.id, 'PAGE_OPEN_INVALID', '没有说要打开什么：sdk.open({ source: 数据源名字, record: 行的 _id })');
    }
  }

  if (!recordId) return reply(call.id, gotoColumn(columnId));
  if (!/^[a-f0-9]{24}$/i.test(recordId)) {
    return replyError(call.id, 'PAGE_OPEN_INVALID', 'record 要是这一行的 _id');
  }
  return reply(call.id, await showRecord(columnId, recordId, label));
}

function handleToast(call: PageCall) {
  const content = text(call.args.message, 200);
  if (!content) return reply(call.id, null);
  const type = text(call.args.type, 10, 'info');
  const kind = type === 'success' || type === 'warning' || type === 'error' ? type : 'info';
  ElMessage({ message: content, type: kind, grouping: true });
  return reply(call.id, null);
}

async function handleConfirm(call: PageCall) {
  const content = text(call.args.message, 500);
  if (!content) return reply(call.id, false);
  try {
    // 文字按纯文本显示（不当 HTML），页面没法往平台的对话框里塞标签
    await ElMessageBox.confirm(content, text(call.args.title, 40, '请确认'), {
      confirmButtonText: text(call.args.ok, 12, '确定'),
      cancelButtonText: text(call.args.cancel, 12, '取消'),
      type: 'warning',
    });
    return reply(call.id, true);
  } catch {
    return reply(call.id, false);
  }
}

async function setFullscreen(on: boolean) {
  const box = boxRef.value;
  if (!box) return;
  if (on) {
    try {
      await box.requestFullscreen();
      fullscreen.value = true;
    } catch {
      // 浏览器不让（不是用户点出来的、或者被策略关了）：退一步，铺满浏览器窗口
      fakeFullscreen.value = true;
      fullscreen.value = true;
    }
    return;
  }
  fakeFullscreen.value = false;
  if (document.fullscreenElement === box) {
    await document.exitFullscreen().catch(() => undefined);
  }
  fullscreen.value = false;
}

async function handleFullscreen(call: PageCall) {
  const want = typeof call.args.on === 'boolean' ? call.args.on : !fullscreen.value;
  await setFullscreen(want);
  reply(call.id, fullscreen.value);
}

function handleReady(call: PageCall) {
  frameReady.value = true;
  frameSlow.value = false;
  clearBootTimer();
  reply(call.id, null);
  emit('ready');
}

function handleReport(call: PageCall) {
  // 页面自己出的错：只留在控制台里，方便做页面的人查
  console.warn('[自定义页面]', text(call.args.kind, 20, 'error'), text(call.args.message, 500));
  reply(call.id, null);
}

function onMessage(event: MessageEvent) {
  const frame = frameRef.value;
  // 只认这个框架发来的；沙箱框架的来源是 "null"
  if (!frame || event.source !== frame.contentWindow || event.origin !== 'null') return;
  if (state.value !== 'ready') return;
  const call = parseCall(event.data);
  if (!call) return;
  switch (call.method) {
    case 'boot':
      handleBoot(call);
      break;
    case 'query':
      handleQuery(call).catch(() => undefined);
      break;
    case 'open':
      handleOpen(call).catch(() => replyError(call.id, 'PAGE_OPEN_FAILED', '暂时打不开，请稍后再试'));
      break;
    case 'toast':
      handleToast(call);
      break;
    case 'confirm':
      handleConfirm(call).catch(() => undefined);
      break;
    case 'fullscreen':
      handleFullscreen(call).catch(() => undefined);
      break;
    case 'ready':
      handleReady(call);
      break;
    default:
      handleReport(call);
  }
}

function onFullscreenChange() {
  if (fakeFullscreen.value) return;
  fullscreen.value = document.fullscreenElement === boxRef.value && boxRef.value !== null;
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && fakeFullscreen.value) setFullscreen(false).catch(() => undefined);
}

onMounted(() => {
  window.addEventListener('message', onMessage);
  document.addEventListener('fullscreenchange', onFullscreenChange);
  document.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
  loadSeq += 1;
  clearBootTimer();
  window.removeEventListener('message', onMessage);
  document.removeEventListener('fullscreenchange', onFullscreenChange);
  document.removeEventListener('keydown', onKeydown);
  if (document.fullscreenElement === boxRef.value && boxRef.value) {
    document.exitFullscreen().catch(() => undefined);
  }
});

watch(
  () => [props.systemAppId, props.columnId, props.view, pinnedVersionId.value] as const,
  () => {
    reload();
  },
  { immediate: true },
);

watch([state, message], () => emit('state', state.value, message.value));

/** 让页面里的 useQuery 重新取一次数（工作台的「刷新数据」）；页面没画出来时等于重新打开 */
function refreshData() {
  if (state.value === 'ready' && frameReady.value) post({ type: 'event', name: 'refresh', data: null });
  else reload();
}

defineExpose({ reload, refreshData, setFullscreen });
</script>

<template>
  <div class="custom-page-host" :class="{ 'custom-page-host--draft': isDraftView }">
    <div v-if="isDraftView && !bare" class="custom-page-host__bar">
      <div class="custom-page-host__bar-text">
        <strong>自定义页面</strong>
        <span>{{ draftSummary }}</span>
        <span class="custom-page-host__bar-hint">
          改页面内容、发布，点右上角的「设计页面」；谁能打开这个页面，用「设置谁能打开」。
        </span>
      </div>
      <ElButton size="small" :loading="state === 'loading'" @click="reload">刷新</ElButton>
    </div>

    <p v-if="state === 'ready' && notice" class="custom-page-host__notice" role="status">{{ notice }}</p>

    <div
      ref="boxRef"
      class="custom-page-host__box"
      :class="{ 'is-fake-fullscreen': fakeFullscreen }"
    >
      <template v-if="state === 'ready' && opened">
        <iframe
          :key="frameKey"
          ref="frameRef"
          class="custom-page-host__frame"
          :src="frameSrc"
          :title="nodeName || opened.page.name || '自定义页面'"
          sandbox="allow-scripts"
          referrerpolicy="no-referrer"
        />
        <div v-if="!frameReady && !frameSlow" v-loading="true" class="custom-page-host__mask" />
        <div v-else-if="!frameReady && frameSlow" class="custom-page-host__mask custom-page-host__mask--slow">
          <p>页面一直没有显示出来。</p>
          <ElButton size="small" @click="reload">重新打开</ElButton>
        </div>
        <button
          v-if="fakeFullscreen"
          type="button"
          class="custom-page-host__exit"
          @click="setFullscreen(false)"
        >
          退出全屏
        </button>
      </template>

      <div v-else-if="state === 'loading' || state === 'idle'" v-loading="state === 'loading'" class="custom-page-host__blank" />

      <div v-else class="custom-page-host__blank">
        <ElEmpty :image-size="88">
          <template #description>
            <p class="custom-page-host__title">
              <template v-if="state === 'empty'">这个栏目还没有页面内容</template>
              <template v-else-if="state === 'unpublished'">这个页面还没有发布</template>
              <template v-else-if="state === 'failed'">这一版页面打不开</template>
              <template v-else-if="state === 'denied'">无访问权限</template>
              <template v-else>页面打不开</template>
            </p>
            <p class="custom-page-host__desc">
              <template v-if="state === 'denied'">
                您没有访问「{{ nodeName || '当前栏目' }}」的权限，请联系管理员在发布配置中为您授权。
              </template>
              <template v-else-if="state === 'empty' || state === 'unpublished'">
                {{ canDesign ? '页面内容做好并发布以后，这里就能看到。' : '请联系管理员。' }}
              </template>
              <template v-else>{{ message }}</template>
            </p>
            <ul
              v-if="state === 'failed' && isDraftView && currentVersion?.build_errors?.length"
              class="custom-page-host__errors"
            >
              <li v-for="(item, index) in currentVersion.build_errors.slice(0, 20)" :key="index">
                <span v-if="item.line">第 {{ item.line }} 行：</span>{{ item.message }}
              </li>
            </ul>
            <ElButton v-if="state === 'error'" size="small" @click="reload">重试</ElButton>
          </template>
        </ElEmpty>
      </div>
    </div>

    <CustomPageRecordDialog v-if="recordTarget" v-model:visible="recordVisible" :target="recordTarget" />
  </div>
</template>

<style scoped lang="scss">
.custom-page-host {
  display: flex;
  flex-direction: column;
  width: 100%;
  height: 100%;
  min-height: 0;
  background: #f5f7fa;
}

.custom-page-host__bar {
  display: flex;
  flex: none;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 10px 16px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  background: var(--el-color-primary-light-9);
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 1.6;
}

.custom-page-host__notice {
  flex: none;
  margin: 0;
  padding: 8px 16px;
  background: var(--el-color-warning-light-9);
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 1.6;
}

.custom-page-host__bar-text {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  min-width: 0;

  strong {
    color: var(--el-text-color-primary);
    font-weight: 600;
  }
}

.custom-page-host__bar-hint {
  flex-basis: 100%;
  color: var(--el-text-color-secondary);
}

.custom-page-host__box {
  position: relative;
  flex: 1;
  min-height: 0;
  background: #f5f7fa;

  &.is-fake-fullscreen {
    position: fixed;
    inset: 0;
    z-index: 3000;
  }
}

.custom-page-host__frame {
  display: block;
  width: 100%;
  height: 100%;
  border: 0;
  background: #f5f7fa;
}

.custom-page-host__mask {
  position: absolute;
  inset: 0;
  background: #f5f7fa;
}

.custom-page-host__mask--slow {
  display: flex;
  flex-direction: column;
  gap: 12px;
  align-items: center;
  justify-content: center;
  color: var(--el-text-color-secondary);
  font-size: 13px;

  p {
    margin: 0;
  }
}

.custom-page-host__exit {
  position: absolute;
  top: 12px;
  right: 16px;
  z-index: 1;
  padding: 4px 12px;
  border: 1px solid var(--el-border-color);
  border-radius: 14px;
  background: rgb(255 255 255 / 92%);
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 20px;
  cursor: pointer;

  &:hover {
    color: var(--el-color-primary);
    border-color: var(--el-color-primary);
  }
}

.custom-page-host__blank {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
  min-height: 320px;
  padding: 24px;
}

.custom-page-host__title {
  margin: 0 0 8px;
  color: var(--el-text-color-primary);
  font-size: 16px;
  font-weight: 600;
  line-height: 1.5;
}

.custom-page-host__desc {
  max-width: 440px;
  margin: 0 auto 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  line-height: 1.6;
}

.custom-page-host__errors {
  max-width: 560px;
  max-height: 220px;
  margin: 0 auto 12px;
  padding: 10px 14px 10px 28px;
  overflow: auto;
  border-radius: 6px;
  background: var(--el-color-danger-light-9);
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 1.7;
  text-align: left;
}
</style>
