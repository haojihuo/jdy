<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, provide, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElIcon,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPopover,
  ElSelect,
  ElSkeleton,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { ArrowLeft, CircleCheckFilled, Delete, Rank, Setting, WarningFilled } from '@element-plus/icons-vue';
import { type Connection, ConnectionMode, type Edge, type EdgeMouseEvent, MarkerType, type Node, type NodeDragEvent, type NodeMouseEvent, VueFlow, useVueFlow } from '@vue-flow/core';
import { Background } from '@vue-flow/background';
import { Controls } from '@vue-flow/controls';
import '@vue-flow/core/dist/style.css';
import '@vue-flow/core/dist/theme-default.css';
import '@vue-flow/controls/dist/style.css';
import {
  PURPOSES,
  archiveFlowVersion,
  copyFlowVersion,
  dryRunFlow,
  fetchFlowDraft,
  fetchFlowVersion,
  fetchFlowVersions,
  fetchFlows,
  fetchMetrics,
  fetchOptions,
  fetchReviewers,
  fetchWalletTypes,
  formatTime,
  partnerErrorText,
  publishFlow,
  saveFlowDraft,
  showPartnerError,
  validateFlow,
} from '@/service/api/partner-flow';
import FlowNode from './flow-node.vue';
import NodeConfig from './node-config.vue';
import {
  DESIGNER_KEY,
  type DesignerOptions,
  NODE_META,
  PALETTE_GROUPS,
  PORT_LABEL,
  type Problem,
  backEdgeIds,
  connectProblem,
  emptyGraph,
  findNode,
  gotoLinks,
  graphFromServer,
  graphToServer,
  newNode,
  portsOf,
  uid,
  validateGraph,
} from './model';

/**
 * 伙伴流程画布设计器（P2 §3.2、§3.5、§3.6、§8.2）。
 *
 * 左：节点库（拖到画布或点击添加，接在选中节点后面）+ 问题清单；中：vue-flow 画布；右：选中节点的配置面板。
 * 顶栏：版本切换、流程设置、校验、试运行、保存草稿、发布。
 * 只有草稿可编辑；发布 = 服务端校验 + 编译 + 冻结，之后只读；要改就「基于 vN 新建草稿」。
 * 图数据（graph）是唯一数据源，vue-flow 的 nodes / edges 都由它算出来，拖动结束时把坐标写回。
 */
defineOptions({ name: 'PartnerFlowDesigner' });

const props = defineProps<{ code: string }>();
const emit = defineEmits<{ back: [] }>();

const loading = ref(false);
const loadError = ref('');
const version = ref<Api.PartnerFlow.FlowVersion | null>(null);
const versions = ref<Api.PartnerFlow.VersionRow[]>([]);
const graph = reactive<Api.PartnerFlow.Graph>({ nodes: [], edges: [] });
const settings = reactive<Api.PartnerFlow.FlowSettings & { name?: string }>({});
const savedSnapshot = ref('');
const saving = ref(false);

const readonly = computed(() => version.value?.status !== 'draft');
const purpose = computed(() => version.value?.purpose);
const selectedId = ref<string | null>(null);
const selectedEdge = ref<string | null>(null);
const pathIds = ref<Set<string>>(new Set());
const serverProblems = ref<Problem[]>([]);

const options = reactive<DesignerOptions>({ posts: [], papers: [], trainings: [], walletTypes: [], metrics: [], flows: [], reviewers: [] });

// ---------------- 校验 ----------------
const clientProblems = computed(() => validateGraph(graph, purpose.value));
const allProblems = computed(() => [...clientProblems.value, ...serverProblems.value]);
const problemsByNode = computed(() => {
  const map = new Map<string, Problem[]>();
  allProblems.value.forEach((p) => {
    if (p.nodeId) map.set(p.nodeId, [...(map.get(p.nodeId) ?? []), p]);
  });
  return map;
});
const errorCount = computed(() => allProblems.value.filter((p) => p.level === 'error').length);

provide(DESIGNER_KEY, { graph, readonly, purpose, options, problems: problemsByNode, selectedId, pathIds });

const dirty = computed(() => !readonly.value && snapshot() !== savedSnapshot.value);

function snapshot() {
  return JSON.stringify({ graph, settings });
}

// ---------------- 加载 ----------------
function applyVersion(v: Api.PartnerFlow.FlowVersion) {
  version.value = v;
  const g = v.graph && Array.isArray(v.graph.nodes) && v.graph.nodes.length ? graphFromServer(v.graph) : emptyGraph();
  graph.nodes = JSON.parse(JSON.stringify(g.nodes ?? []));
  graph.edges = JSON.parse(JSON.stringify(g.edges ?? [])).map((e: Api.PartnerFlow.GraphEdge) => ({ ...e, id: e.id || uid('e') }));
  graph.nodes.forEach((n) => {
    if (!n.config) n.config = {};
    if (!n.position) n.position = { x: 0, y: 0 };
  });
  Object.keys(settings).forEach((k) => delete (settings as Record<string, unknown>)[k]);
  Object.assign(settings, { withdraw_rule: 'before_payment', max_visits: 10, ...(v.settings ?? {}), name: v.name });
  savedSnapshot.value = snapshot();
  selectedId.value = null;
  selectedEdge.value = null;
  serverProblems.value = [];
  pathIds.value = new Set();
  fitted = false;
}

async function load() {
  loading.value = true;
  loadError.value = '';
  try {
    const [v, vs] = await Promise.all([fetchFlowDraft(props.code), fetchFlowVersions(props.code).catch(() => [])]);
    applyVersion(v);
    versions.value = vs;
  } catch (e) {
    loadError.value = partnerErrorText(e, '读取流程失败');
  } finally {
    loading.value = false;
  }
}

async function loadOptions() {
  const safe = <T,>(p: Promise<T>, fallback: T) => p.catch(() => fallback);
  const [posts, papers, trainings, walletTypes, metrics, flows, reviewers] = await Promise.all([
    safe(fetchOptions('review-posts'), []),
    safe(fetchOptions('exam-papers'), []),
    safe(fetchOptions('trainings'), []),
    safe(fetchWalletTypes(), []),
    safe(fetchMetrics(), []),
    safe(fetchFlows(), []),
    safe(fetchReviewers(), []),
  ]);
  Object.assign(options, { posts, papers, trainings, walletTypes, metrics, flows, reviewers });
}

onMounted(() => {
  load();
  loadOptions();
  window.addEventListener('beforeunload', onBeforeUnload);
});
onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload));

function onBeforeUnload(e: BeforeUnloadEvent) {
  if (dirty.value) {
    e.preventDefault();
    e.returnValue = '';
  }
}

async function confirmLeave(): Promise<boolean> {
  if (!dirty.value) return true;
  try {
    await ElMessageBox.confirm('草稿有未保存的修改，离开后会丢失。', '未保存', { confirmButtonText: '不保存离开', cancelButtonText: '留下', type: 'warning' });
    return true;
  } catch {
    return false;
  }
}

onBeforeRouteLeave(confirmLeave);
onBeforeRouteUpdate(confirmLeave);

// ---------------- 画布 ----------------
const flowId = `partner-flow-${Math.random().toString(36).slice(2, 8)}`;
const { fitView, screenToFlowCoordinate, viewportHelper, areNodesInitialized } = useVueFlow(flowId);

const flowNodes = computed<Node[]>(() =>
  graph.nodes.map((n) => ({ id: n.id, type: 'pf', position: { x: n.position.x, y: n.position.y }, deletable: false, draggable: !readonly.value })),
);

const backIds = computed(() => backEdgeIds(graph));

const flowEdges = computed<Edge[]>(() => {
  const list: Edge[] = graph.edges.map((e) => {
    const back = backIds.value.has(e.id);
    const picked = selectedEdge.value === e.id;
    const onPath = pathIds.value.has(e.source) && pathIds.value.has(e.target);
    const src = findNode(graph, e.source);
    const multi = src ? portsOf(src).length > 1 : false;
    let color = back ? '#e6a23c' : '#9aa5b5';
    if (onPath) color = '#22a559';
    if (picked) color = 'var(--el-color-primary)';
    const portLabel = multi ? (src && portsOf(src).find((p) => p.id === e.port)?.label) || PORT_LABEL[e.port ?? ''] || '' : '';
    return {
      id: e.id,
      source: e.source,
      target: e.target,
      sourceHandle: e.port ?? null,
      deletable: false,
      label: back ? `退回${portLabel ? ` · ${portLabel}` : ''}` : portLabel,
      class: [back ? 'is-back' : '', picked ? 'is-picked' : '', onPath ? 'is-path' : ''].join(' ').trim(),
      markerEnd: { type: MarkerType.ArrowClosed, color, width: 14, height: 14 },
    };
  });
  gotoLinks(graph).forEach((l) => {
    list.push({
      id: `goto:${l.source}`,
      source: l.source,
      target: l.target,
      deletable: false,
      selectable: false,
      label: '跳转',
      class: 'is-goto',
      markerEnd: { type: MarkerType.ArrowClosed, color: '#e6a23c', width: 14, height: 14 },
    });
  });
  return list;
});

let fitted = false;
watch(
  [() => viewportHelper.value.viewportInitialized, areNodesInitialized],
  async ([ready, measured]) => {
    if (fitted || !ready || !measured) return;
    fitted = true;
    await nextTick();
    fitView({ padding: 0.2, maxZoom: 1 });
  },
);

const selectedNode = computed(() => findNode(graph, selectedId.value));

function onNodeClick(e: NodeMouseEvent) {
  selectedId.value = e.node.id;
  selectedEdge.value = null;
}

function onEdgeClick(e: EdgeMouseEvent) {
  if (e.edge.id.startsWith('goto:') || readonly.value) return;
  selectedEdge.value = e.edge.id;
  selectedId.value = null;
}

function onPaneClick() {
  selectedId.value = null;
  selectedEdge.value = null;
}

function onDragStop(e: NodeDragEvent) {
  e.nodes.forEach((gn) => {
    const n = findNode(graph, gn.id);
    if (n) n.position = { x: Math.round(gn.position.x), y: Math.round(gn.position.y) };
  });
}

function onConnect(c: Connection) {
  if (readonly.value) return;
  const problem = connectProblem(graph, c.source, c.target);
  if (problem) {
    ElMessage.warning(problem);
    return;
  }
  const port = c.sourceHandle ?? 'next';
  // 每个出口只能连一条线：重连就替换
  graph.edges = graph.edges.filter((e) => !(e.source === c.source && (e.port ?? 'next') === port));
  graph.edges.push({ id: uid('e'), source: c.source, target: c.target, port });
}

function addNode(type: Api.PartnerFlow.NodeType, at?: { x: number; y: number }) {
  if (readonly.value || NODE_META[type].reserved) return;
  if (type === 'start' && graph.nodes.some((n) => n.type === 'start')) {
    ElMessage.warning('只能有一个「开始」');
    return;
  }
  if (graph.nodes.length >= 60) {
    ElMessage.warning('一个流程最多 60 个节点');
    return;
  }
  const from = findNode(graph, selectedId.value);
  const pos = at ?? (from ? { x: from.position.x + 280, y: from.position.y } : { x: 200, y: 60 + graph.nodes.length * 30 });
  const n = newNode(type, pos, graph);
  graph.nodes.push(n);
  // 点击添加时，若选中节点只有一个出口且还没连，顺手接上
  if (!at && from) {
    const ports = portsOf(from);
    if (ports.length === 1 && !graph.edges.some((e) => e.source === from.id)) {
      graph.edges.push({ id: uid('e'), source: from.id, target: n.id, port: ports[0].id });
    }
  }
  selectedId.value = n.id;
}

function onPaletteDragStart(e: DragEvent, type: Api.PartnerFlow.NodeType) {
  e.dataTransfer?.setData('application/x-partner-node', type);
  if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move';
}

function onDrop(e: DragEvent) {
  const type = e.dataTransfer?.getData('application/x-partner-node') as Api.PartnerFlow.NodeType | undefined;
  if (!type || !NODE_META[type]) return;
  const p = screenToFlowCoordinate({ x: e.clientX, y: e.clientY });
  addNode(type, { x: Math.round(p.x - 110), y: Math.round(p.y - 30) });
}

async function removeSelected() {
  if (readonly.value) return;
  if (selectedEdge.value) {
    graph.edges = graph.edges.filter((e) => e.id !== selectedEdge.value);
    selectedEdge.value = null;
    return;
  }
  const n = selectedNode.value;
  if (!n || n.type === 'start') return;
  try {
    await ElMessageBox.confirm(`删除节点「${n.name}」？它的连线和配置会一起删掉。`, '删除节点', { type: 'warning', confirmButtonText: '删除' });
  } catch {
    return;
  }
  graph.edges = graph.edges.filter((e) => e.source !== n.id && e.target !== n.id);
  graph.nodes = graph.nodes.filter((x) => x.id !== n.id);
  graph.nodes.forEach((x) => {
    if (x.type === 'goto' && x.config?.target === n.id) x.config.target = null;
  });
  selectedId.value = null;
}

function onKeydown(e: KeyboardEvent) {
  const el = e.target as HTMLElement | null;
  if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable)) return;
  if (e.key === 'Delete' || e.key === 'Backspace') {
    e.preventDefault();
    removeSelected();
  }
}

/** 自动排列：按去掉回边后的最长路径分层，层内按出现顺序摆 */
async function autoLayout() {
  if (readonly.value) return;
  const back = backIds.value;
  const layer = new Map<string, number>();
  const start = graph.nodes.find((n) => n.type === 'start');
  const out = new Map<string, string[]>();
  graph.edges.filter((e) => !back.has(e.id)).forEach((e) => out.set(e.source, [...(out.get(e.source) ?? []), e.target]));
  const visit = (id: string, d: number, guard: number) => {
    if (guard > 200) return;
    if ((layer.get(id) ?? -1) >= d) return;
    layer.set(id, d);
    (out.get(id) ?? []).forEach((t) => visit(t, d + 1, guard + 1));
  };
  if (start) visit(start.id, 0, 0);
  const maxLayer = Math.max(0, ...layer.values());
  const rows = new Map<number, number>();
  graph.nodes.forEach((n) => {
    const l = layer.get(n.id) ?? maxLayer + 1;
    const r = rows.get(l) ?? 0;
    rows.set(l, r + 1);
    n.position = { x: 40 + l * 280, y: 60 + r * 170 };
  });
  await nextTick();
  fitView({ padding: 0.2, maxZoom: 1, duration: 200 });
}

// ---------------- 保存 / 校验 / 发布 ----------------
async function save(silent = false): Promise<boolean> {
  if (readonly.value) return true;
  saving.value = true;
  try {
    const { name, ...rest } = settings;
    const v = await saveFlowDraft(props.code, { name, graph: graphToServer(graph), settings: rest, updated_at: version.value?.updated_at ?? null });
    if (version.value) {
      if (v?.version) version.value.version = v.version;
      if (v?.updated_at) version.value.updated_at = v.updated_at;
    }
    savedSnapshot.value = snapshot();
    if (!silent) ElMessage.success('草稿已保存');
    return true;
  } catch (e) {
    showPartnerError(e, '保存失败');
    return false;
  } finally {
    saving.value = false;
  }
}

const validating = ref(false);
async function runServerValidate(): Promise<Api.PartnerFlow.ValidateResult | null> {
  if (dirty.value && !(await save(true))) return null;
  validating.value = true;
  try {
    const r = await validateFlow(props.code);
    serverProblems.value = r.problems.map((p) => ({ level: p.level, nodeId: p.node_id ?? null, text: p.message, server: true }));
    return r;
  } catch (e) {
    showPartnerError(e, '校验失败');
    return null;
  } finally {
    validating.value = false;
  }
}

async function validateNow() {
  const r = await runServerValidate();
  if (!r) return;
  if (r.ok && !clientProblems.value.some((p) => p.level === 'error')) ElMessage.success(r.problems.length ? `校验通过，有 ${r.problems.length} 条警告` : '校验通过');
  else ElMessage.warning('有错误需要修改，见左侧问题清单');
}

const publish = reactive({ visible: false, result: null as Api.PartnerFlow.ValidateResult | null, submitting: false });

async function openPublish() {
  if (clientProblems.value.some((p) => p.level === 'error')) {
    ElMessage.warning('先把左侧列出的错误改完');
    return;
  }
  const r = await runServerValidate();
  if (!r) return;
  if (!r.ok) {
    ElMessage.warning('服务端校验未通过，见左侧问题清单');
    return;
  }
  publish.result = r;
  publish.visible = true;
}

async function doPublish() {
  publish.submitting = true;
  try {
    const r = await publishFlow(props.code);
    publish.visible = false;
    ElMessage.success(`已发布 v${r?.version ?? ''}`);
    await load();
  } catch (e) {
    showPartnerError(e, '发布失败');
  } finally {
    publish.submitting = false;
  }
}

// ---------------- 版本 ----------------
const versionsOpen = ref(false);

async function viewVersion(v: number) {
  if (!(await confirmLeave())) return;
  try {
    applyVersion(await fetchFlowVersion(props.code, v));
    versionsOpen.value = false;
  } catch (e) {
    showPartnerError(e, '读取版本失败');
  }
}

async function copyVersion(v: number) {
  const hasDraft = versions.value.some((x) => x.status === 'draft');
  try {
    await ElMessageBox.confirm(
      hasDraft ? `已有草稿，基于 v${v} 新建会覆盖当前草稿，确定？` : `基于 v${v} 新建草稿？`,
      '新建草稿',
      { type: hasDraft ? 'warning' : 'info' },
    );
  } catch {
    return;
  }
  try {
    applyVersion(await copyFlowVersion(props.code, v));
    versions.value = await fetchFlowVersions(props.code).catch(() => versions.value);
    versionsOpen.value = false;
    ElMessage.success('已新建草稿');
  } catch (e) {
    showPartnerError(e, '新建草稿失败');
  }
}

async function archive(row: Api.PartnerFlow.VersionRow) {
  try {
    await ElMessageBox.confirm(
      row.in_flight ? `v${row.version} 还有 ${row.in_flight} 个在途实例，归档后只停止新建，在途实例按原版本跑完。确定？` : `归档 v${row.version}？`,
      '归档版本',
      { type: 'warning' },
    );
  } catch {
    return;
  }
  try {
    await archiveFlowVersion(props.code, row.version);
    versions.value = await fetchFlowVersions(props.code);
    ElMessage.success('已归档');
  } catch (e) {
    showPartnerError(e, '归档失败');
  }
}

// ---------------- 设置 / 试运行 ----------------
const settingsOpen = ref(false);

const dry = reactive({ visible: false, text: '{\n  "apply.purpose": "onboard"\n}', running: false, result: null as Api.PartnerFlow.DryRunResult | null, error: '' });

async function runDry() {
  let vars: Record<string, unknown>;
  try {
    vars = JSON.parse(dry.text || '{}');
  } catch {
    dry.error = '变量不是合法的 JSON';
    return;
  }
  if (dirty.value && !(await save(true))) return;
  dry.running = true;
  dry.error = '';
  try {
    dry.result = await dryRunFlow(props.code, vars);
    pathIds.value = new Set((dry.result?.path ?? []).map((p) => p.node_id));
  } catch (e) {
    dry.error = partnerErrorText(e, '试运行失败');
  } finally {
    dry.running = false;
  }
}

function clearPath() {
  pathIds.value = new Set();
  dry.result = null;
}

const NODE_TYPES = Object.keys(NODE_META) as Api.PartnerFlow.NodeType[];
function paletteOf(group: string) {
  return NODE_TYPES.filter((t) => t !== 'start' && NODE_META[t].group === group).map((t) => ({ t, m: NODE_META[t] }));
}

const problemList = computed(() =>
  allProblems.value.map((p, i) => ({ ...p, key: i, nodeName: p.nodeId ? findNode(graph, p.nodeId)?.name ?? p.nodeId : '' })),
);

function locate(nodeId: string | null) {
  if (!nodeId) return;
  selectedId.value = nodeId;
  fitView({ nodes: [nodeId], maxZoom: 1, duration: 200, padding: 0.6 });
}

const STATUS_TAG: Record<string, { label: string; type: 'success' | 'warning' | 'info' }> = {
  draft: { label: '草稿', type: 'warning' },
  published: { label: '已发布', type: 'success' },
  archived: { label: '已归档', type: 'info' },
};

async function back() {
  if (await confirmLeave()) {
    savedSnapshot.value = snapshot();
    emit('back');
  }
}
</script>

<template>
  <div class="pfd">
    <header class="pfd-top">
      <ElButton link :icon="ArrowLeft" @click="back">流程列表</ElButton>
      <template v-if="version">
        <h2 class="pfd-name">{{ settings.name || version.name || code }}</h2>
        <span class="pfd-code">{{ code }}</span>
        <ElTag v-if="version.purpose" size="small" effect="plain">{{ PURPOSES[version.purpose]?.label }}</ElTag>
        <ElTag size="small" :type="STATUS_TAG[version.status]?.type">v{{ version.version }} {{ STATUS_TAG[version.status]?.label }}</ElTag>
        <span v-if="dirty" class="pfd-dirty">● 未保存</span>
      </template>
      <div class="pfd-top__ops">
        <ElButton size="small" @click="versionsOpen = true">版本（{{ versions.length }}）</ElButton>
        <ElButton size="small" :icon="Setting" @click="settingsOpen = true">设置</ElButton>
        <ElButton size="small" @click="dry.visible = true">试运行</ElButton>
        <ElButton size="small" :loading="validating" @click="validateNow">校验</ElButton>
        <template v-if="!readonly">
          <ElButton size="small" type="primary" plain :loading="saving" :disabled="!dirty" @click="save()">保存草稿</ElButton>
          <ElButton size="small" type="primary" @click="openPublish">发布</ElButton>
        </template>
        <ElButton v-else-if="version" size="small" type="primary" @click="copyVersion(version.version)">基于 v{{ version.version }} 新建草稿</ElButton>
      </div>
    </header>

    <ElSkeleton v-if="loading && !version" :rows="10" animated class="p-16px" />
    <ElAlert v-else-if="loadError" type="error" :title="loadError" show-icon :closable="false" class="m-16px" />

    <div v-else class="pfd-main" :class="{ 'has-panel': selectedNode }">
      <!-- 左：节点库 + 问题 -->
      <aside class="pfd-side">
        <template v-if="!readonly">
          <p class="pfd-hint">拖到画布，或先选中一个节点再点击（新节点接在它后面）。</p>
          <div v-for="g in PALETTE_GROUPS" :key="g" class="pfd-group">
            <div class="pfd-group__title">{{ g }}</div>
            <template v-for="{ t, m } in paletteOf(g)" :key="t">
              <ElTooltip :content="m.hint" placement="right" :show-after="400">
                <button
                  type="button"
                  class="pfd-item"
                  :class="{ 'is-reserved': m.reserved }"
                  :draggable="!m.reserved"
                  @dragstart="onPaletteDragStart($event, t)"
                  @click="addNode(t)"
                >
                  <ElIcon><component :is="m.icon" /></ElIcon>
                  <span>{{ m.label }}</span>
                  <ElTag v-if="m.reserved" size="small" type="info">即将开通</ElTag>
                </button>
              </ElTooltip>
            </template>
          </div>
        </template>
        <ElAlert v-else type="info" :closable="false" show-icon title="只读：已发布 / 已归档版本不能修改" description="点右上角「基于此版本新建草稿」后再编辑。" />

        <div class="pfd-group__title pfd-group__title--gap">
          检查
          <span v-if="errorCount" class="pfd-err">{{ errorCount }} 个错误</span>
        </div>
        <p v-if="!problemList.length" class="pfd-ok">
          <ElIcon><CircleCheckFilled /></ElIcon>
          没有发现问题
        </p>
        <ul v-else class="pfd-problems">
          <li v-for="p in problemList" :key="p.key" :class="p.level === 'error' ? 'is-error' : 'is-warning'" @click="locate(p.nodeId)">
            <ElIcon><WarningFilled /></ElIcon>
            <span>
              <b v-if="p.nodeName">{{ p.nodeName }}：</b>{{ p.text }}
              <em v-if="p.server">（服务端）</em>
            </span>
          </li>
        </ul>
      </aside>

      <!-- 中：画布 -->
      <section class="pfd-canvas" tabindex="0" aria-label="流程画布" @keydown="onKeydown" @dragover.prevent @drop.prevent="onDrop">
        <VueFlow
          :id="flowId"
          :nodes="flowNodes"
          :edges="flowEdges"
          :min-zoom="0.25"
          :max-zoom="1.5"
          :delete-key-code="null"
          :connection-mode="ConnectionMode.Strict"
          :connection-radius="26"
          :snap-to-grid="true"
          :snap-grid="[10, 10]"
          :zoom-on-double-click="false"
          :nodes-connectable="!readonly"
          @connect="onConnect"
          @node-click="onNodeClick"
          @edge-click="onEdgeClick"
          @pane-click="onPaneClick"
          @node-drag-stop="onDragStop"
        >
          <Background :gap="20" :size="1.4" color="#c9d0db" />
          <Controls :show-interactive="false" position="bottom-left" />
          <template #node-pf="nodeProps">
            <FlowNode :id="nodeProps.id" :flow-id="flowId" />
          </template>
        </VueFlow>
        <div class="pfd-tools">
          <ElButton v-if="selectedEdge && !readonly" size="small" type="danger" plain :icon="Delete" @click="removeSelected">删除连线</ElButton>
          <ElButton v-if="pathIds.size" size="small" @click="clearPath">清除试运行路径</ElButton>
          <ElButton v-if="!readonly" size="small" :icon="Rank" @click="autoLayout">自动排列</ElButton>
          <ElPopover placement="bottom-end" trigger="click" :width="340">
            <template #reference>
              <ElButton size="small">怎么画</ElButton>
            </template>
            <ol class="pfd-guide">
              <li>从节点右侧的圆点拖线到下一个节点；每个出口只能连一条线，重连会替换。</li>
              <li>审核有「通过 / 驳回 / 退回」三个出口，驳回、退回可不连（走默认）。</li>
              <li>连回前面节点的线会显示为橙色虚线「退回」；环上必须有需要人办理的节点。</li>
              <li>「条件判断」每个分支一个出口，外加必连的「默认」。</li>
              <li>点中连线后按 Delete 删除；点中节点后按 Delete 删除节点。</li>
            </ol>
          </ElPopover>
        </div>
      </section>

      <!-- 右：配置 -->
      <aside v-if="selectedNode" class="pfd-panel">
        <NodeConfig :key="selectedNode.id" :node="selectedNode" @remove="removeSelected" @close="selectedId = null" />
      </aside>
    </div>

    <!-- 版本列表 -->
    <ElDrawer v-model="versionsOpen" title="版本" size="560px">
      <ElTable :data="versions" size="small" border>
        <ElTableColumn label="版本" width="70">
          <template #default="{ row }">v{{ row.version }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="80">
          <template #default="{ row }">
            <ElTag size="small" :type="STATUS_TAG[row.status]?.type">{{ STATUS_TAG[row.status]?.label ?? row.status }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="在途" width="60" align="right">
          <template #default="{ row }">{{ row.in_flight ?? 0 }}</template>
        </ElTableColumn>
        <ElTableColumn label="发布" min-width="130">
          <template #default="{ row }">
            <div>{{ formatTime(row.published_at || row.updated_at) }}</div>
            <div class="pfd-muted">{{ row.published_by_name }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="170">
          <template #default="{ row }">
            <ElButton link type="primary" size="small" @click="viewVersion(row.version)">查看</ElButton>
            <ElButton v-if="row.status !== 'draft'" link size="small" @click="copyVersion(row.version)">新建草稿</ElButton>
            <ElButton v-if="row.status === 'published'" link type="danger" size="small" @click="archive(row)">归档</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <p class="pfd-muted mt-8px">新申请总是用最新发布版；旧版本有在途实例时只能停止新建，不能删除。</p>
    </ElDrawer>

    <!-- 设置 -->
    <ElDialog v-model="settingsOpen" title="流程设置" width="480px">
      <ElForm label-width="140px" :disabled="readonly">
        <ElFormItem label="流程名称">
          <ElInput v-model="settings.name" maxlength="40" />
        </ElFormItem>
        <ElFormItem label="企业可撤回">
          <ElSelect v-model="settings.withdraw_rule">
            <ElOption value="none" label="不允许撤回" />
            <ElOption value="before_first_review" label="首次审核前" />
            <ElOption value="before_payment" label="缴费前（默认）" />
            <ElOption value="any" label="任何时候" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="每节点最多进入">
          <ElInputNumber v-model="settings.max_visits" :min="1" :max="30" controls-position="right" />
          <span class="pfd-muted ml-6px">次（防死循环，最多 30）</span>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton type="primary" @click="settingsOpen = false">确定</ElButton>
      </template>
    </ElDialog>

    <!-- 试运行 -->
    <ElDialog v-model="dry.visible" title="试运行（不落库）" width="560px">
      <p class="pfd-muted">给定变量（门槛指标、表单字段、审核结果等，key 同条件判断里的变量），看流程会经过哪些节点。经过的节点会在画布上标绿。</p>
      <ElInput v-model="dry.text" type="textarea" :rows="8" class="pfd-mono" />
      <ElAlert v-if="dry.error" type="error" :title="dry.error" :closable="false" show-icon class="mt-8px" />
      <ol v-if="dry.result" class="pfd-path">
        <li v-for="(p, i) in dry.result.path" :key="i">
          {{ p.name || findNode(graph, p.node_id)?.name || p.node_id }}
          <span v-if="p.port" class="pfd-muted">→ {{ PORT_LABEL[p.port] ?? p.port }}</span>
        </li>
      </ol>
      <p v-if="dry.result?.message" class="pfd-muted">{{ dry.result.message }}</p>
      <template #footer>
        <ElButton @click="dry.visible = false">关闭</ElButton>
        <ElButton type="primary" :loading="dry.running" @click="runDry">运行</ElButton>
      </template>
    </ElDialog>

    <!-- 发布确认 -->
    <ElDialog v-model="publish.visible" title="发布流程" width="480px">
      <template v-if="publish.result">
        <p>发布后本版本冻结，之后新发起的申请使用新版本。</p>
        <p v-if="publish.result.in_flight">
          当前有 <b>{{ publish.result.in_flight }}</b> 个在途申请，将继续按
          <b>v{{ publish.result.current_version ?? '旧版本' }}</b> 运行。
        </p>
        <ElAlert
          v-if="publish.result.problems.length"
          type="warning"
          :closable="false"
          show-icon
          :title="`有 ${publish.result.problems.length} 条警告`"
          :description="publish.result.problems.map((p) => p.message).join('；')"
        />
      </template>
      <template #footer>
        <ElButton @click="publish.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="publish.submitting" @click="doPublish">确认发布</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.pfd {
  display: flex;
  flex-direction: column;
  height: calc(100vh - 140px);
  min-height: 560px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
  overflow: hidden;
}

.pfd-top {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  padding: 8px 12px;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.pfd-name {
  margin: 0;
  font-size: 15px;
  font-weight: 700;
}

.pfd-code {
  font-family: ui-monospace, Menlo, monospace;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pfd-dirty {
  font-size: 12px;
  color: var(--el-color-warning);
}

.pfd-top__ops {
  display: flex;
  gap: 6px;
  margin-left: auto;
}

.pfd-main {
  display: grid;
  flex: 1;
  grid-template-columns: 220px 1fr;
  min-height: 0;
}

.pfd-main.has-panel {
  grid-template-columns: 220px 1fr 420px;
}

.pfd-side {
  padding: 10px;
  overflow-y: auto;
  border-right: 1px solid var(--el-border-color-lighter);
  background: var(--el-fill-color-lighter);
}

.pfd-hint,
.pfd-muted {
  margin: 0 0 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pfd-group {
  margin-bottom: 8px;
}

.pfd-group__title {
  margin: 4px 0;
  font-size: 12px;
  font-weight: 600;
  color: var(--el-text-color-regular);
}

.pfd-group__title--gap {
  display: flex;
  justify-content: space-between;
  margin-top: 14px;
}

.pfd-err {
  color: var(--el-color-danger);
}

.pfd-item {
  display: flex;
  gap: 6px;
  align-items: center;
  width: 100%;
  padding: 6px 8px;
  margin-bottom: 4px;
  font-size: 12px;
  text-align: left;
  cursor: grab;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-bg-color);
}

.pfd-item:hover {
  border-color: var(--el-color-primary-light-5);
  color: var(--el-color-primary);
}

.pfd-item.is-reserved {
  cursor: not-allowed;
  opacity: 0.6;
}

.pfd-ok {
  display: flex;
  gap: 4px;
  align-items: center;
  font-size: 12px;
  color: var(--el-color-success);
}

.pfd-problems {
  margin: 0;
  padding: 0;
  list-style: none;
}

.pfd-problems li {
  display: flex;
  gap: 4px;
  padding: 4px 2px;
  font-size: 12px;
  line-height: 1.4;
  cursor: pointer;
  border-radius: 4px;
}

.pfd-problems li:hover {
  background: var(--el-fill-color);
}

.pfd-problems li.is-error {
  color: var(--el-color-danger);
}

.pfd-problems li.is-warning {
  color: var(--el-color-warning-dark-2);
}

.pfd-problems em {
  font-style: normal;
  color: var(--el-text-color-secondary);
}

.pfd-canvas {
  position: relative;
  min-width: 0;
  outline: none;
}

.pfd-tools {
  position: absolute;
  top: 10px;
  right: 10px;
  display: flex;
  gap: 6px;
}

.pfd-panel {
  min-width: 0;
  overflow: hidden;
  border-left: 1px solid var(--el-border-color-lighter);
}

.pfd-guide {
  margin: 0;
  padding-left: 18px;
  font-size: 12px;
  line-height: 1.7;
}

.pfd-mono :deep(textarea) {
  font-family: ui-monospace, Menlo, monospace;
}

.pfd-path {
  padding-left: 20px;
  margin: 10px 0 0;
  font-size: 13px;
  line-height: 1.8;
}

.pfd :deep(.vue-flow__edge.is-back .vue-flow__edge-path),
.pfd :deep(.vue-flow__edge.is-goto .vue-flow__edge-path) {
  stroke: #e6a23c;
  stroke-dasharray: 6 4;
}

.pfd :deep(.vue-flow__edge.is-path .vue-flow__edge-path) {
  stroke: #22a559;
  stroke-width: 2.4;
}

.pfd :deep(.vue-flow__edge.is-picked .vue-flow__edge-path) {
  stroke: var(--el-color-primary);
  stroke-width: 2.4;
}

.pfd :deep(.vue-flow__edge-textbg) {
  fill: var(--el-bg-color);
}

.pfd :deep(.vue-flow__edge-text) {
  font-size: 11px;
}
</style>
