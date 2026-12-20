<script setup lang="ts">
import { computed, nextTick, onMounted, provide, ref, watch } from 'vue';
import { ElIcon, ElMessage, ElMessageBox, ElPopover } from 'element-plus';
import { CircleCheckFilled, Delete, QuestionFilled, Rank, WarningFilled } from '@element-plus/icons-vue';
import { type Connection, ConnectionMode, type Edge, type EdgeMouseEvent, MarkerType, type Node, type NodeDragEvent, type NodeMouseEvent, VueFlow, useVueFlow } from '@vue-flow/core';
import { Background } from '@vue-flow/background';
import { Controls } from '@vue-flow/controls';
import '@vue-flow/core/dist/style.css';
import '@vue-flow/core/dist/theme-default.css';
import '@vue-flow/controls/dist/style.css';
import { type AiExpert, fetchExperts } from '@/service/api/ai-expert';
import type { AiToolDefinition, AiToolRunStep, AiToolsMeta, AiWfEdge, AiWfNodeType, AiWorkflow } from '@/service/api/ai-tools';
import WfNode from './wf-node.vue';
import NodeSettings from './node-settings.vue';
import { WF_EDITOR_KEY } from './context';
import {
  WF_ADDABLE_TYPES,
  WF_DEFAULT_LIMITS,
  WF_NODE_METAS,
  type WfProblem,
  addNode,
  autoLayout,
  connectProblem,
  edgeId,
  findNode,
  nodeTitle,
  removeNode,
  validateWorkflow,
  wfContext,
} from './model';

/**
 * 工作流画布：左边加节点、看还差什么；中间拖节点、拉线；右边是选中节点的设置。
 * 直接改 definition.logic.workflow（父组件持有 reactive 对象）；画布组件只负责显示和交互，数据以这份为准。
 */

defineOptions({ name: 'WorkflowEditor' });

const props = defineProps<{
  definition: AiToolDefinition;
  meta: AiToolsMeta | null;
  /** 上一次测试的执行记录：节点上标出结果，走过的线变色 */
  lastSteps: AiToolRunStep[] | null;
}>();

const emit = defineEmits<{
  (e: 'goto-params'): void;
}>();

const EMPTY: AiWorkflow = { nodes: [], edges: [] };

const wf = computed<AiWorkflow>(() => props.definition.logic.workflow ?? EMPTY);
const ctx = computed(() => wfContext(props.definition, props.meta));
const limits = computed(() => props.meta?.workflow?.limits ?? WF_DEFAULT_LIMITS);

const selectedId = ref<string | null>(null);
const selectedEdge = ref<string | null>(null);
const selectedNode = computed(() => findNode(wf.value, selectedId.value));

// ---- 体检 ----
const problems = computed<WfProblem[]>(() => validateWorkflow(ctx.value, limits.value));
const problemsByNode = computed(() => {
  const map = new Map<string, WfProblem[]>();
  problems.value.forEach((p) => {
    if (p.nodeId) map.set(p.nodeId, [...(map.get(p.nodeId) ?? []), p]);
  });
  return map;
});

/** 左侧清单：整体问题逐条列，节点上的问题按节点合并成一行 */
const problemList = computed(() => {
  const list: { key: string; nodeId: string | null; title: string; text: string }[] = [];
  problems.value
    .filter((p) => !p.nodeId)
    .forEach((p, i) => {
      list.push({ key: `g${i}`, nodeId: null, title: '', text: p.text });
    });
  wf.value.nodes.forEach((n) => {
    const own = problemsByNode.value.get(n.id);
    if (own?.length) list.push({ key: n.id, nodeId: n.id, title: nodeTitle(n), text: own.length > 1 ? `${own[0].text}，等 ${own.length} 处` : own[0].text });
  });
  return list;
});

// ---- 上一次测试 ----
const stepsByNode = computed(() => new Map((props.lastSteps ?? []).map((s) => [s.node_id, s])));

function edgeRan(e: AiWfEdge): boolean {
  if (!props.lastSteps?.length) return false;
  const from = findNode(wf.value, e.from);
  const fromStep = stepsByNode.value.get(e.from);
  if (from?.type !== 'start' && fromStep?.status !== 'succeeded') return false;
  if (from?.type === 'condition' && fromStep?.outputs?.branch !== e.port) return false;
  const toStep = stepsByNode.value.get(e.to);
  return findNode(wf.value, e.to)?.type === 'end' || (toStep !== undefined && toStep.status !== 'skipped');
}

function canConnect(c: Connection): boolean {
  return connectProblem(wf.value, { from: c.source, to: c.target, port: c.sourceHandle ?? null }) === null;
}

provide(WF_EDITOR_KEY, { ctx, problems: problemsByNode, steps: stepsByNode, selectedId, canConnect });

// ---- 画布 ----
const flowId = `ai-tool-wf-${Math.random().toString(36).slice(2, 8)}`;
const { areNodesInitialized, dimensions, findNode: findFlowNode, getNodes, getViewport, setViewport, viewportHelper } = useVueFlow(flowId);

const flowNodes = computed<Node[]>(() => wf.value.nodes.map((n) => ({ id: n.id, type: 'wf', position: { x: n.pos[0], y: n.pos[1] }, deletable: false })));

const EDGE_COLOR = '#9aa5b5';
const EDGE_RAN = '#22a559';

const flowEdges = computed<Edge[]>(() =>
  wf.value.edges.map((e) => {
    const id = edgeId(e);
    const ran = edgeRan(e);
    const picked = selectedEdge.value === id;
    let color = ran ? EDGE_RAN : EDGE_COLOR;
    if (picked) color = 'var(--el-color-primary)';
    return {
      id,
      source: e.from,
      target: e.to,
      sourceHandle: e.port ?? null,
      deletable: false,
      class: [ran ? 'is-ran' : '', picked ? 'is-picked' : ''].join(' ').trim(),
      markerEnd: { type: MarkerType.ArrowClosed, color, width: 14, height: 14 },
    };
  }),
);

/** 再小字就看不清了：整条流程放不下时不继续缩，从「开始」那头排起，后面的拖动画布看 */
const FIT_MIN_ZOOM = 0.65;
const FIT_PAD = 36;

/** 把流程摆进画布：放得下就居中，放不下就靠左上（「开始」节点一定看得见） */
function fit(duration = 200) {
  const { width, height } = dimensions.value;
  const nodes = getNodes.value;
  if (!nodes.length || !width || !height) return;
  let minX = Infinity;
  let minY = Infinity;
  let maxX = -Infinity;
  let maxY = -Infinity;
  nodes.forEach((n) => {
    const { x, y } = n.computedPosition;
    minX = Math.min(minX, x);
    minY = Math.min(minY, y);
    maxX = Math.max(maxX, x + (n.dimensions.width || 232));
    maxY = Math.max(maxY, y + (n.dimensions.height || 110));
  });
  const bw = maxX - minX;
  const bh = maxY - minY;
  const roomX = width - FIT_PAD * 2;
  const roomY = height - FIT_PAD * 2;
  const zoom = Math.min(1, Math.max(FIT_MIN_ZOOM, Math.min(roomX / bw, roomY / bh)));
  const x = bw * zoom <= roomX ? (width - bw * zoom) / 2 - minX * zoom : FIT_PAD - minX * zoom;
  const y = bh * zoom <= roomY ? (height - bh * zoom) / 2 - minY * zoom : FIT_PAD - minY * zoom;
  setViewport({ x, y, zoom }, { duration });
}

/** 选中的节点不在画布看得见的范围里（右边的设置栏一打开画布就变窄了）就把它挪进来，挪得尽量少 */
function reveal(nodeId: string) {
  const n = findFlowNode(nodeId);
  const { width, height } = dimensions.value;
  if (!n || !width || !height) return;
  const { x, y, zoom } = getViewport();
  const left = n.computedPosition.x * zoom + x;
  const top = n.computedPosition.y * zoom + y;
  const right = left + (n.dimensions.width || 232) * zoom;
  const bottom = top + (n.dimensions.height || 110) * zoom;
  let dx = 0;
  let dy = 0;
  if (right > width - FIT_PAD) dx = width - FIT_PAD - right;
  if (left + dx < FIT_PAD) dx = FIT_PAD - left;
  if (bottom > height - FIT_PAD) dy = height - FIT_PAD - bottom;
  if (top + dy < FIT_PAD) dy = FIT_PAD - top;
  // 平移用直线过渡：默认的过渡会先缩小再放大，挪一小段也跟着晃一下
  if (dx !== 0 || dy !== 0) setViewport({ x: x + dx, y: y + dy, zoom }, { duration: 200, interpolate: 'linear' });
}

// 画布能动了、节点也都量出尺寸了，摆一次；之后加节点、改设置都不再自动动画布
let fitted = false;
watch(
  [() => viewportHelper.value.viewportInitialized, areNodesInitialized],
  async ([ready, measured]) => {
    if (fitted || !ready || !measured) return;
    fitted = true;
    await nextTick();
    fit(0);
  },
  { immediate: true },
);

function select(nodeId: string | null) {
  selectedId.value = nodeId && findNode(wf.value, nodeId) ? nodeId : null;
  selectedEdge.value = null;
}

// 选中节点、或者画布宽度变了（设置栏开合），保证选中的节点还在眼前
watch([selectedId, () => dimensions.value.width], ([id]) => {
  if (id) reveal(id);
});

function onNodeClick(e: NodeMouseEvent) {
  select(e.node.id);
}

function onEdgeClick(e: EdgeMouseEvent) {
  selectedEdge.value = e.edge.id;
  selectedId.value = null;
}

function onPaneClick() {
  selectedId.value = null;
  selectedEdge.value = null;
}

function onDragStop(e: NodeDragEvent) {
  e.nodes.forEach((gn) => {
    const node = findNode(wf.value, gn.id);
    if (node) node.pos = [Math.round(gn.position.x), Math.round(gn.position.y)];
  });
}

function onConnect(c: Connection) {
  const port = c.sourceHandle ?? null;
  const problem = connectProblem(wf.value, { from: c.source, to: c.target, port });
  if (problem) {
    ElMessage.warning(problem);
    return;
  }
  wf.value.edges.push(port ? { from: c.source, to: c.target, port } : { from: c.source, to: c.target });
}

// ---- 增删 ----
function add(type: AiWfNodeType) {
  if (wf.value.nodes.length >= limits.value.nodes) {
    ElMessage.warning(`一条工作流最多 ${limits.value.nodes} 个节点`);
    return;
  }
  if (type === 'llm' && wf.value.nodes.filter((n) => n.type === 'llm').length >= limits.value.llm) {
    ElMessage.warning(`一条工作流最多 ${limits.value.llm} 个大模型节点`);
    return;
  }
  const node = addNode(ctx.value, type, selectedId.value);
  select(node.id);
}

function removeEdge() {
  const id = selectedEdge.value;
  if (!id) return;
  const idx = wf.value.edges.findIndex((e) => edgeId(e) === id);
  if (idx >= 0) wf.value.edges.splice(idx, 1);
  selectedEdge.value = null;
}

async function removeSelectedNode() {
  const node = selectedNode.value;
  if (!node || node.type === 'start' || node.type === 'end') return;
  try {
    await ElMessageBox.confirm(`删除节点「${nodeTitle(node)}」？它的设置会一起删掉，后面用到它结果的地方要重新选。`, '删除节点', { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' });
  } catch {
    return;
  }
  // 直接换掉 nodes / edges 两个数组（wf 是 reactive 的）
  if (removeNode(wf.value, node.id)) selectedId.value = null;
}

function onKeydown(e: KeyboardEvent) {
  const el = e.target as HTMLElement | null;
  if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable)) return;
  if (e.key !== 'Delete' && e.key !== 'Backspace') return;
  if (selectedEdge.value) {
    e.preventDefault();
    removeEdge();
  } else if (selectedNode.value) {
    e.preventDefault();
    removeSelectedNode();
  }
}

async function layout() {
  autoLayout(wf.value);
  await nextTick();
  fit();
}

// 选中的节点被删了（比如切回单步又切回来、恢复版本）就取消选中
watch(
  () => wf.value.nodes.map((n) => n.id).join(','),
  () => {
    if (selectedId.value && !findNode(wf.value, selectedId.value)) selectedId.value = null;
    if (selectedEdge.value && !wf.value.edges.some((e) => edgeId(e) === selectedEdge.value)) selectedEdge.value = null;
  },
);

// ---- 专家库（知识检索节点用） ----
const experts = ref<AiExpert[]>([]);
const expertsLoading = ref(false);

onMounted(async () => {
  expertsLoading.value = true;
  try {
    experts.value = await fetchExperts(true);
  } catch {
    experts.value = [];
  } finally {
    expertsLoading.value = false;
  }
});

defineExpose({ select, fit });
</script>

<template>
  <div class="wfe" :class="{ 'has-panel': selectedNode }">
    <!-- 左：加节点 + 还差什么 -->
    <aside class="wfe-side atx-panel">
      <h3 class="wfe-side__title">添加节点</h3>
      <p class="atx-hint wfe-side__hint">先点选画布上的一个节点，新节点会接在它后面。</p>
      <div class="wfe-palette">
        <button v-for="t in WF_ADDABLE_TYPES" :key="t" type="button" class="wfe-add" :title="WF_NODE_METAS[t].hint" @click="add(t)">
          <span class="wfe-add__icon" :class="`is-${t}`" aria-hidden="true">
            <ElIcon><component :is="WF_NODE_METAS[t].icon" /></ElIcon>
          </span>
          <span class="wfe-add__text">
            <span class="wfe-add__name">{{ WF_NODE_METAS[t].label }}</span>
            <span class="wfe-add__hint">{{ WF_NODE_METAS[t].hint }}</span>
          </span>
        </button>
      </div>

      <h3 class="wfe-side__title wfe-side__title--gap">检查</h3>
      <p v-if="!problemList.length" class="wfe-ok">
        <ElIcon><CircleCheckFilled /></ElIcon>
        流程是通的，可以去测试
      </p>
      <ul v-else class="wfe-problems">
        <li v-for="p in problemList" :key="p.key">
          <button v-if="p.nodeId" type="button" class="wfe-problem" @click="select(p.nodeId)">
            <ElIcon><WarningFilled /></ElIcon>
            <span>
              <b>{{ p.title }}</b>
              {{ p.text }}
            </span>
          </button>
          <span v-else class="wfe-problem is-static">
            <ElIcon><WarningFilled /></ElIcon>
            <span>{{ p.text }}</span>
          </span>
        </li>
      </ul>
    </aside>

    <!-- 中：画布 -->
    <section class="wfe-canvas atx-panel" tabindex="0" aria-label="工作流画布" @keydown="onKeydown">
      <VueFlow
        :id="flowId"
        :nodes="flowNodes"
        :edges="flowEdges"
        :min-zoom="0.3"
        :max-zoom="1.5"
        :delete-key-code="null"
        :connection-mode="ConnectionMode.Strict"
        :connection-radius="28"
        :snap-to-grid="true"
        :snap-grid="[10, 10]"
        :zoom-on-double-click="false"
        @connect="onConnect"
        @node-click="onNodeClick"
        @edge-click="onEdgeClick"
        @pane-click="onPaneClick"
        @node-drag-stop="onDragStop"
      >
        <Background :gap="20" :size="1.4" color="#c9d0db" />
        <Controls :show-interactive="false" position="bottom-left" />
        <template #node-wf="nodeProps">
          <WfNode :id="nodeProps.id" />
        </template>
      </VueFlow>

      <div class="wfe-tools">
        <button v-if="selectedEdge" type="button" class="atx-seg__item atx-seg__item--sm wfe-tools__danger" @click="removeEdge">
          <ElIcon><Delete /></ElIcon>
          删除这条连线
        </button>
        <button type="button" class="atx-seg__item atx-seg__item--sm" @click="layout">
          <ElIcon><Rank /></ElIcon>
          自动排列
        </button>
        <ElPopover placement="bottom-end" trigger="click" :width="340" :teleported="false" :show-arrow="false">
          <template #reference>
            <button type="button" class="atx-seg__item atx-seg__item--sm">
              <ElIcon><QuestionFilled /></ElIcon>
              流程怎么走
            </button>
          </template>
          <div class="wfe-guide">
            <ol>
              <li>从「开始」出发，沿着连线一步一步走到「结束」。</li>
              <li>一个节点后面拉出几条线，这几条路都会走；要分情况只走一条，用「条件判断」。</li>
              <li>没走到的节点会跳过，它的结果算空。在「结束」里可以给一个输出排几个备用来源。</li>
              <li>「大模型」「标准证照识别」按次花额度；「条件判断」「变量处理」「知识检索」不花。</li>
            </ol>
            <p class="atx-hint">最多 {{ limits.nodes }} 个节点、{{ limits.llm }} 个大模型节点，整条流程限时 {{ limits.seconds }} 秒。</p>
          </div>
        </ElPopover>
      </div>
      <p class="wfe-tip">点节点改它的设置；从节点右边的圆点拉线到下一个节点；点一下连线再按 Delete 可以删掉它</p>
    </section>

    <!-- 右：节点设置（选中节点才出现，平时把地方让给画布） -->
    <aside v-if="selectedNode" class="wfe-panel atx-panel">
      <NodeSettings
        :key="selectedNode.id"
        :node="selectedNode"
        :ctx="ctx"
        :definition="definition"
        :meta="meta"
        :problems="problemsByNode.get(selectedNode.id) ?? []"
        :experts="experts"
        :experts-loading="expertsLoading"
        :last-step="stepsByNode.get(selectedNode.id)"
        @remove="removeSelectedNode"
        @goto-params="emit('goto-params')"
      />
    </aside>
  </div>
</template>

<style lang="scss">
/* 节点设置里几个分区共用的排版（settings-*.vue 都用），不带 scoped，限定在搭建器里 */
.tool-builder .wfe {
  .ns-sections {
    display: flex;
    flex-direction: column;
    gap: 16px;
  }

  .ns-sec__title {
    display: flex;
    gap: 8px;
    align-items: center;
    margin: 0 0 8px;
    font-size: 14px;
    font-weight: 600;
    color: var(--at-ink);

    .atx-hint {
      font-weight: 400;
    }

    &--sub {
      margin-top: 12px;
    }
  }

  .ns-sec__link {
    margin-left: auto;
    font-weight: 400;
  }

  .ns-p {
    margin: 6px 0 0;
  }

  /* 画布组件自带的样式按后台的规范收一收 */
  .vue-flow__edge-path {
    stroke: #9aa5b5;
    stroke-width: 1.6;
  }

  .vue-flow__edge:hover .vue-flow__edge-path {
    stroke: #6b7483;
  }

  .vue-flow__edge.is-ran .vue-flow__edge-path {
    stroke: #22a559;
    stroke-width: 2;
  }

  .vue-flow__edge.is-picked .vue-flow__edge-path,
  .vue-flow__edge.selected .vue-flow__edge-path {
    stroke: var(--el-color-primary);
    stroke-width: 2.4;
  }

  .vue-flow__connection-path {
    stroke: var(--el-color-primary);
    stroke-width: 2;
  }

  .vue-flow__node-wf {
    cursor: grab;
    border-radius: 12px;

    &.dragging {
      cursor: grabbing;
    }

    &:focus-visible {
      outline: 2px solid var(--el-color-primary);
      outline-offset: 3px;
    }
  }

  .vue-flow__controls {
    overflow: hidden;
    border: 1px solid var(--at-line);
    border-radius: 8px;
    box-shadow: var(--at-shadow);
  }

  .vue-flow__controls-button {
    width: 28px;
    height: 28px;
    color: var(--at-muted);
    background: var(--at-surface);
    border-bottom: 1px solid var(--at-line-soft);

    &:hover {
      color: var(--at-ink);
      background: var(--at-fill);
    }

    svg {
      max-width: 13px;
      max-height: 13px;
    }
  }
}
</style>

<style scoped lang="scss">
.wfe {
  display: grid;
  grid-template-columns: 216px minmax(0, 1fr);
  gap: 16px;
  height: 100%;
  min-height: 0;

  &.has-panel {
    grid-template-columns: 216px minmax(0, 1fr) 380px;
  }
}

.wfe-side {
  min-height: 0;
  padding: 16px 12px;
  overflow: auto;
}

.wfe-side__title {
  padding: 0 4px;
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: var(--at-ink);

  &--gap {
    padding-top: 16px;
    margin: 16px 0 8px;
    border-top: 1px solid var(--at-line-soft);
  }
}

.wfe-side__hint {
  padding: 0 4px;
  margin: 2px 0 10px;
}

.wfe-palette {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.wfe-add {
  display: flex;
  gap: 10px;
  align-items: center;
  width: 100%;
  padding: 8px;
  font: inherit;
  color: inherit;
  text-align: left;
  cursor: pointer;
  background: none;
  border: 1px solid transparent;
  border-radius: var(--at-radius-sm);
  transition:
    background-color 0.15s,
    border-color 0.15s;

  &:hover {
    background: var(--at-fill);
    border-color: var(--at-line);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: 1px;
  }
}

.wfe-add__icon {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  font-size: 17px;
  color: var(--at-blue-ink);
  background: var(--at-blue-soft);
  border-radius: 8px;

  &.is-condition,
  &.is-transform {
    color: var(--at-amber);
    background: var(--at-amber-soft);
  }
}

.wfe-add__text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.wfe-add__name {
  font-size: 14px;
  font-weight: 500;
  line-height: 1.4;
  color: var(--at-ink);
}

.wfe-add__hint {
  display: -webkit-box;
  overflow: hidden;
  -webkit-line-clamp: 2;
  font-size: 12px;
  line-height: 1.5;
  color: var(--at-faint);
  -webkit-box-orient: vertical;
}

.wfe-ok {
  display: flex;
  gap: 6px;
  align-items: center;
  padding: 0 4px;
  margin: 0;
  font-size: 13px;
  color: var(--at-green);

  .el-icon {
    font-size: 15px;
    color: var(--at-green-dot);
  }
}

.wfe-problems {
  padding: 0;
  margin: 0;
  list-style: none;
}

.wfe-problem {
  display: flex;
  gap: 6px;
  align-items: baseline;
  width: 100%;
  padding: 6px 4px;
  font: inherit;
  font-size: 13px;
  line-height: 1.55;
  color: var(--at-text);
  text-align: left;
  background: none;
  border: none;
  border-radius: 6px;

  .el-icon {
    flex: 0 0 auto;
    color: #d98a1f;
    transform: translateY(2px);
  }

  b {
    display: block;
    font-weight: 500;
    color: var(--at-ink);
  }

  &:is(button) {
    cursor: pointer;

    &:hover {
      background: var(--at-fill);
    }

    &:focus-visible {
      outline: 2px solid var(--at-blue);
      outline-offset: -2px;
    }
  }
}

.wfe-canvas {
  position: relative;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  background: #f8f9fc;

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: -2px;
  }
}

.wfe-tools {
  position: absolute;
  top: 12px;
  right: 12px;
  z-index: 5;
  display: flex;
  gap: 8px;

  .atx-seg__item {
    box-shadow: var(--at-shadow);
  }
}

.wfe-tools__danger {
  color: var(--at-red);
}

.wfe-tip {
  position: absolute;
  right: 12px;
  bottom: 10px;
  z-index: 5;
  margin: 0;
  font-size: 12px;
  color: var(--at-faint);
  pointer-events: none;
}

.wfe-panel {
  min-width: 0;
  min-height: 0;
  overflow: hidden;
}

.wfe-guide {
  padding: 4px 6px;

  ol {
    padding-left: 18px;
    margin: 0 0 12px;
    font-size: 13px;
    line-height: 1.75;
    color: var(--at-text);
  }

  li + li {
    margin-top: 6px;
  }

  .atx-hint {
    margin: 0;
  }
}

@media (max-width: 1280px) {
  .wfe {
    grid-template-columns: 188px minmax(0, 1fr);

    &.has-panel {
      grid-template-columns: 188px minmax(0, 1fr) 340px;
    }
  }
}
</style>
