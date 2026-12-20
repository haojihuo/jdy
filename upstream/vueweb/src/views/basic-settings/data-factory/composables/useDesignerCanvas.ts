import { computed, onMounted, onUnmounted, ref, useTemplateRef } from 'vue';
import { ElMessage } from 'element-plus';
import { useFlowDesignerStore } from '../stores/flowDesigner';
import type { FlowNode, FlowNodeType } from '../types/flow';
import { isSupportedFlowNodeType } from '../types/flow';
import { isColumnSettingNodeType } from '../utils/columnSettingNodeType';
import { getDefaultNodeName } from '../utils/nodeDefaultNames';
import { canvasPointerStartsPan } from '../utils/canvasPointerStartsPan';
import { computeFlowAutoLayoutPositions } from '../utils/flowAutoLayout';

export function useDesignerCanvas(options: {
  onSaveFlow: () => void | Promise<void>;
  onInputSourceConfirmed?: (payload: { prevCode: string; nextCode: string }) => void;
}) {
  const store = useFlowDesignerStore();
  type DesignerCanvasExpose = { getEl: () => HTMLElement | null };
  const canvasShellRef = useTemplateRef<DesignerCanvasExpose>('canvasShell');
  const canvasRef = computed(() => canvasShellRef.value?.getEl() ?? null);
  const sourceModalVisible = ref(false);
  const pendingAddInputAt = ref<{ x: number; y: number } | null>(null);
  const pendingReplaceInputNodeId = ref<string | null>(null);
  const dragLinkFromId = ref<string | null>(null);
  const dragLinkToId = ref<string | null>(null);
  const dragLinkMouse = ref<{ x: number; y: number } | null>(null);
  const hoveredEdgeId = ref<string | null>(null);
  /** 当前选中的连接线 id（SVG 边；与节点选中互斥展示高亮） */
  const selectedEdgeId = ref<string | null>(null);
  const NODE_WIDTH = 160;
  const NODE_CENTER_Y = 26;
  const NODE_HEIGHT = 52;
  const MIN_ZOOM = 0.4;
  const MAX_ZOOM = 1.8;
  /** 从 canvas_json 恢复视图时允许的「放大」上限；超过则不采用保存的 zoom/pan，避免列表进画布即 180% 等观感 */
  const RESTORED_VIEW_ZOOM_MAX = 1;
  const zoom = ref(1);
  const pan = ref({ x: 80, y: 70 });
  const isPanning = ref(false);

  function displayNodeTitle(node: FlowNode): string {
    const t = (node.name ?? '').trim();
    return t === '' ? getDefaultNodeName(node.type) : node.name;
  }

  const nodeSubLabelMap: Record<FlowNodeType, string> = {
    input: '数据输入',
    join: '数据关联',
    multi_join: '多表联查',
    union: '数据合并',
    aggregate: '聚合计算',
    filter: '数据清洗',
    field: '列设置',
    row_filter: '数据筛选',
    dedupe: '数据去重',
    output: '结果输出',
  };

  /** 画布节点副标题：输出节点展示「输出数据集」名称（与下方配置同步），未填写时回退为类型说明 */
  function nodeCanvasSubtitle(node: FlowNode): string {
    if (!isSupportedFlowNodeType(node.type)) {
      return '未知节点类型';
    }
    if (node.type === 'output') {
      const c = node.config as Record<string, unknown> | null | undefined;
      let raw = '';
      if (c && typeof c === 'object') {
        if (Object.hasOwn(c, 'output_dataset_name') && typeof c.output_dataset_name === 'string') {
          raw = c.output_dataset_name;
        } else if (typeof c.outputDatasetName === 'string') {
          raw = c.outputDatasetName;
        }
      }
      const t = raw.trim();
      if (t !== '') return t;
    }
    return nodeSubLabelMap[node.type];
  }

  /** 左侧 palette 进入「点击画布放置」模式；与画布节点选中态分离，避免误触重复添加 */
  const placementNodeType = ref<FlowNodeType | null>(null);
  const PAN_CLICK_MOVE_THRESHOLD = 5;

  const viewportTransform = computed(() => ({
    transform: `translate(${pan.value.x}px, ${pan.value.y}px) scale(${zoom.value})`,
  }));

  function buildCurvePath(x1: number, y1: number, x2: number, y2: number): string {
    const dx = Math.max(40, Math.abs(x2 - x1) * 0.45);
    const c1x = x1 + dx;
    const c2x = x2 - dx;
    return `M ${x1} ${y1} C ${c1x} ${y1}, ${c2x} ${y2}, ${x2} ${y2}`;
  }

  const edgeLayerBox = computed(() => {
    const b = canvasBounds.value;
    return {
      left: b.minX,
      top: b.minY,
      width: b.width,
      height: b.height,
    };
  });

  const persistedEdgeLines = computed(
    () =>
      store.edges
        .map((e) => {
          const from = store.nodes.find((n) => n.id === e.from);
          const to = store.nodes.find((n) => n.id === e.to);
          if (!from || !to) return null;
          return {
            id: e.id,
            x1: from.x + NODE_WIDTH - edgeLayerBox.value.left,
            y1: from.y + NODE_CENTER_Y - edgeLayerBox.value.top,
            x2: to.x - edgeLayerBox.value.left,
            y2: to.y + NODE_CENTER_Y - edgeLayerBox.value.top,
            fromId: from.id,
            toId: to.id,
          };
        })
        .filter(Boolean) as Array<{
        id: string;
        x1: number;
        y1: number;
        x2: number;
        y2: number;
        fromId: string;
        toId: string;
      }>,
  );

  const transientEdgeLine = computed(() => {
    if (!dragLinkFromId.value || !dragLinkMouse.value) return null;
    const from = store.nodes.find((n) => n.id === dragLinkFromId.value);
    if (!from) return null;
    let x2 = dragLinkMouse.value.x;
    let y2 = dragLinkMouse.value.y;
    if (dragLinkToId.value) {
      const to = store.nodes.find((n) => n.id === dragLinkToId.value);
      if (to) {
        x2 = to.x;
        y2 = to.y + NODE_CENTER_Y;
      }
    }
    return {
      id: '__temp__',
      x1: from.x + NODE_WIDTH - edgeLayerBox.value.left,
      y1: from.y + NODE_CENTER_Y - edgeLayerBox.value.top,
      x2: x2 - edgeLayerBox.value.left,
      y2: y2 - edgeLayerBox.value.top,
      path: buildCurvePath(
        from.x + NODE_WIDTH - edgeLayerBox.value.left,
        from.y + NODE_CENTER_Y - edgeLayerBox.value.top,
        x2 - edgeLayerBox.value.left,
        y2 - edgeLayerBox.value.top,
      ),
    };
  });

  const canvasBounds = computed(() => {
    if (!store.nodes.length)
      return { minX: 0, minY: 0, maxX: 1000, maxY: 700, width: 1000, height: 700 };
    const xs = store.nodes.map((n) => n.x);
    const ys = store.nodes.map((n) => n.y);
    const minX = Math.min(...xs) - 80;
    const minY = Math.min(...ys) - 80;
    const maxX = Math.max(...xs) + NODE_WIDTH + 80;
    const maxY = Math.max(...ys) + NODE_HEIGHT + 80;
    return {
      minX,
      minY,
      maxX,
      maxY,
      width: Math.max(300, maxX - minX),
      height: Math.max(220, maxY - minY),
    };
  });

  const minimap = computed(() => {
    const W = 190;
    const H = 130;
    const b = canvasBounds.value;
    const scale = Math.min(W / b.width, H / b.height);
    const mapW = b.width * scale;
    const mapH = b.height * scale;
    const offsetX = (W - mapW) / 2;
    const offsetY = (H - mapH) / 2;
    return { W, H, b, scale, mapW, mapH, offsetX, offsetY };
  });

  const minimapNodes = computed(() => {
    const m = minimap.value;
    return store.nodes.map((n) => ({
      id: n.id,
      x: (n.x - m.b.minX) * m.scale + m.offsetX,
      y: (n.y - m.b.minY) * m.scale + m.offsetY,
      w: NODE_WIDTH * m.scale,
      h: NODE_HEIGHT * m.scale,
      type: n.type,
      selected: store.selectedNodeId === n.id,
    }));
  });

  const minimapViewport = computed(() => {
    const m = minimap.value;
    if (!canvasRef.value) return { x: 0, y: 0, w: 50, h: 40 };
    const viewW = canvasRef.value.clientWidth / zoom.value;
    const viewH = canvasRef.value.clientHeight / zoom.value;
    const left = -pan.value.x / zoom.value;
    const top = -pan.value.y / zoom.value;
    return {
      x: (left - m.b.minX) * m.scale + m.offsetX,
      y: (top - m.b.minY) * m.scale + m.offsetY,
      w: Math.max(18, viewW * m.scale),
      h: Math.max(12, viewH * m.scale),
    };
  });
  void minimapNodes.value;
  void minimapViewport.value;
  function clearPlacementMode(): void {
    placementNodeType.value = null;
  }

  function applyDefaultNodeConfig(node: FlowNode, type: FlowNodeType): void {
    if (type === 'output') {
      node.config = { ...node.config, output_dataset_name: '' };
    }
    if (type === 'aggregate') {
      node.config = { ...node.config, groupFields: [], metrics: [] };
    }
    if (type === 'multi_join') {
      node.config = {
        ...node.config,
        join_strategy: 'full_dimension',
        filter_empty_dims: false,
        dimensions: [],
        measures: [],
        source_labels: [],
      };
    }
    if (type === 'row_filter') {
      node.config = {
        ...node.config,
        row_filter_logic: 'AND',
        row_filter_conditions: [],
      };
    }
    if (type === 'dedupe') {
      node.config = { ...node.config, dedupe_fields: [] };
    }
    if (type === 'field') {
      node.config = {
        ...node.config,
        selected_fields: [],
        formula_fields: [],
        filters: { logic: 'AND', children: [] },
      };
    }
  }

  /** 在画布世界坐标处创建节点；输入节点改为打开选源弹窗 */
  function createNodeAt(type: FlowNodeType, worldX: number, worldY: number): FlowNode | null {
    if (type === 'output' && hasOutputNode()) {
      setConnectError('一个页面中只能存在一个输出组件');
      clearPlacementMode();
      return null;
    }
    const x = Math.max(20, worldX - 80);
    const y = Math.max(20, worldY - 20);
    if (type === 'input') {
      pendingAddInputAt.value = { x, y };
      sourceModalVisible.value = true;
      return null;
    }
    const node = store.addNode(type, getDefaultNodeName(type), x, y);
    applyDefaultNodeConfig(node, type);
    return node;
  }

  /** 左侧 palette：切换放置模式（再次点击同一项则取消） */
  function onPaletteNodeClick(type: FlowNodeType): void {
    if (type === 'output' && hasOutputNode()) {
      setConnectError('一个页面中只能存在一个输出组件');
      return;
    }
    if (placementNodeType.value === type) {
      clearPlacementMode();
      return;
    }
    placementNodeType.value = type;
    selectedEdgeId.value = null;
    store.selectNode(null);
  }

  function handleCanvasBlankClick(clientX: number, clientY: number): void {
    const type = placementNodeType.value;
    if (type) {
      const { x, y } = screenToWorld(clientX, clientY);
      createNodeAt(type, x, y);
      return;
    }
    store.selectNode(null);
  }

  function onDragStart(event: DragEvent, type: FlowNodeType): void {
    if (!event.dataTransfer) return;
    event.dataTransfer.setData('application/df-node-type', type);
  }

  function onCanvasDrop(event: DragEvent): void {
    event.preventDefault();
    const type = event.dataTransfer?.getData('application/df-node-type') as FlowNodeType | '';
    if (!type || !canvasRef.value) return;
    const { x, y } = screenToWorld(event.clientX, event.clientY);
    createNodeAt(type, x, y);
    clearPlacementMode();
  }

  function onCanvasDragOver(event: DragEvent): void {
    event.preventDefault();
  }

  function screenToWorld(clientX: number, clientY: number): { x: number; y: number } {
    if (!canvasRef.value) return { x: 0, y: 0 };
    const rect = canvasRef.value.getBoundingClientRect();
    const x = (clientX - rect.left - pan.value.x) / zoom.value;
    const y = (clientY - rect.top - pan.value.y) / zoom.value;
    return { x, y };
  }

  function setConnectError(message: string): void {
    if (message) ElMessage.warning({ message, grouping: true });
  }

  function canStartLink(nodeId: string): boolean {
    const node = store.nodes.find((n) => n.id === nodeId);
    if (!node) return false;
    return node.type !== 'output';
  }

  function hasOutputNode(): boolean {
    return store.nodes.some((n) => n.type === 'output');
  }

  function canNodeHaveSource(nodeType: string): boolean {
    return nodeType !== 'output';
  }

  function canNodeHaveTarget(nodeType: string): boolean {
    return nodeType !== 'input';
  }

  function canConnect(fromId: string, toId: string): { ok: boolean; message?: string } {
    if (fromId === toId) return { ok: false, message: '不能连接到自身节点' };
    const from = store.nodes.find((n) => n.id === fromId);
    const to = store.nodes.find((n) => n.id === toId);
    if (!from || !to) return { ok: false, message: '节点不存在，无法连线' };
    if (from.type === 'input' && to.type === 'input')
      return { ok: false, message: '禁止输入节点直接互连' };
    if (from.type === 'output') return { ok: false, message: '输出节点不能作为连线起点' };
    if (to.type === 'input') return { ok: false, message: '输入节点不能作为连线终点' };
    const existed = store.edges.some((e) => e.from === fromId && e.to === toId);
    if (existed) return { ok: false, message: '该连线已存在' };

    // join 节点一期最多允许两个上游来源
    if (to.type === 'join') {
      const incomingCount = store.edges.filter((e) => e.to === toId).length;
      if (incomingCount >= 2) {
        return { ok: false, message: '关联节点最多允许两个输入来源' };
      }
    }
    if (to.type === 'multi_join') {
      const incomingCount = store.edges.filter((e) => e.to === toId).length;
      if (incomingCount >= 10) {
        return { ok: false, message: '多表联查最多允许 10 个输入来源' };
      }
    }

    // output / 聚合 / 清洗 / 筛选：仅允许一条入线
    if (
      to.type === 'output' ||
      to.type === 'aggregate' ||
      isColumnSettingNodeType(to.type) ||
      to.type === 'row_filter' ||
      to.type === 'dedupe'
    ) {
      const incomingCount = store.edges.filter((e) => e.to === toId).length;
      if (incomingCount >= 1) {
        const label =
          to.type === 'output'
            ? '输出'
            : to.type === 'aggregate'
              ? '分组'
              : to.type === 'filter'
                ? '清洗'
                : to.type === 'field'
                  ? '列设置'
                  : to.type === 'row_filter'
                    ? '筛选'
                    : '去重';
        return { ok: false, message: `${label}节点只允许一个上游来源` };
      }
    }
    return { ok: true };
  }

  function onConfirmSource(payload: {
    sourceType: string;
    datasetCode: string;
    datasetName: string;
  }): void {
    const replacingId = pendingReplaceInputNodeId.value;
    const prevCode = replacingId
      ? String(
          store.nodes.find((n) => n.id === replacingId)?.config?.datasetCode ??
            store.nodes.find((n) => n.id === replacingId)?.config?.dataset_code ??
            '',
        ).trim()
      : '';
    if (pendingReplaceInputNodeId.value) {
      const node = store.nodes.find((n) => n.id === pendingReplaceInputNodeId.value);
      pendingReplaceInputNodeId.value = null;
      sourceModalVisible.value = false;
      if (!node) {
        options.onInputSourceConfirmed?.({ prevCode, nextCode: payload.datasetCode });
        return;
      }
      node.name = payload.datasetName;
      node.config = {
        sourceType: payload.sourceType,
        datasetCode: payload.datasetCode,
      };
      store.selectNode(node.id);
      options.onInputSourceConfirmed?.({ prevCode, nextCode: payload.datasetCode });
      return;
    }
    const point = pendingAddInputAt.value ?? { x: 260, y: 140 };
    const node = store.addNode('input', payload.datasetName, point.x, point.y);
    node.config = {
      sourceType: payload.sourceType,
      datasetCode: payload.datasetCode,
    };
    sourceModalVisible.value = false;
    clearPlacementMode();
    options.onInputSourceConfirmed?.({ prevCode, nextCode: payload.datasetCode });
  }

  function onChangeInputSource(): void {
    const node = store.selectedNode;
    if (!node || node.type !== 'input') return;
    pendingReplaceInputNodeId.value = node.id;
    sourceModalVisible.value = true;
  }

  function closeSourceModal(): void {
    pendingReplaceInputNodeId.value = null;
    pendingAddInputAt.value = null;
    sourceModalVisible.value = false;
    clearPlacementMode();
  }

  function startDragNode(event: MouseEvent, nodeId: string): void {
    const target = event.target as HTMLElement | null;
    if (target?.closest('.node__handle')) return;
    event.preventDefault();
    if (!canvasRef.value) return;
    const targetNode = store.nodes.find((n) => n.id === nodeId);
    if (!targetNode) return;
    const start = screenToWorld(event.clientX, event.clientY);
    const offsetX = start.x - targetNode.x;
    const offsetY = start.y - targetNode.y;

    const onMove = (moveEvent: MouseEvent) => {
      const point = screenToWorld(moveEvent.clientX, moveEvent.clientY);
      const x = Math.max(0, point.x - offsetX);
      const y = Math.max(0, point.y - offsetY);
      store.updateNodePosition(nodeId, x, y);
    };
    const onUp = () => {
      window.removeEventListener('mousemove', onMove);
      window.removeEventListener('mouseup', onUp);
    };
    window.addEventListener('mousemove', onMove);
    window.addEventListener('mouseup', onUp);
  }

  function onNodeClick(nodeId: string): void {
    selectedEdgeId.value = null;
    clearPlacementMode();
    store.selectNode(nodeId);
  }

  function startLinkDrag(event: MouseEvent, fromId: string): void {
    event.stopPropagation();
    event.preventDefault();
    if (!canvasRef.value) return;
    if (!canStartLink(fromId)) {
      setConnectError('该节点类型不允许作为起点');
      return;
    }
    const start = screenToWorld(event.clientX, event.clientY);
    dragLinkFromId.value = fromId;
    dragLinkToId.value = null;
    dragLinkMouse.value = {
      x: start.x,
      y: start.y,
    };

    const onMove = (moveEvent: MouseEvent) => {
      if (!dragLinkFromId.value) return;
      const point = screenToWorld(moveEvent.clientX, moveEvent.clientY);
      dragLinkMouse.value = {
        x: point.x,
        y: point.y,
      };
    };

    const onUp = (upEvent: MouseEvent) => {
      window.removeEventListener('mousemove', onMove);
      window.removeEventListener('mouseup', onUp);
      const from = dragLinkFromId.value;
      const target = resolveNodeFromPoint(upEvent.clientX, upEvent.clientY);
      resetLinkDragState();
      if (!from || !target) return;
      const result = canConnect(from, target);
      if (!result.ok) {
        setConnectError(result.message ?? '不合法的连线');
        return;
      }
      store.linkNodes(from, target);
    };

    window.addEventListener('mousemove', onMove);
    window.addEventListener('mouseup', onUp);
  }

  function resolveNodeFromPoint(clientX: number, clientY: number): string | null {
    const el = document.elementFromPoint(clientX, clientY);
    const nodeEl = el?.closest('.node') as HTMLElement | null;
    return nodeEl?.dataset.nodeId ?? null;
  }

  function resetLinkDragState(): void {
    dragLinkFromId.value = null;
    dragLinkToId.value = null;
    dragLinkMouse.value = null;
  }

  function onNodeMouseEnter(nodeId: string): void {
    if (!dragLinkFromId.value) return;
    const check = canConnect(dragLinkFromId.value, nodeId);
    if (check.ok) {
      dragLinkToId.value = nodeId;
    } else {
      dragLinkToId.value = null;
      if (check.message) setConnectError(check.message);
    }
  }

  function onNodeMouseLeave(nodeId: string): void {
    if (dragLinkToId.value === nodeId) {
      dragLinkToId.value = null;
    }
  }

  function onCanvasWheel(event: WheelEvent): void {
    if (!canvasRef.value) return;
    event.preventDefault();
    const delta = event.deltaY > 0 ? -0.08 : 0.08;
    const nextZoom = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, zoom.value + delta));
    if (nextZoom === zoom.value) return;
    const rect = canvasRef.value.getBoundingClientRect();
    const px = event.clientX - rect.left;
    const py = event.clientY - rect.top;
    const worldX = (px - pan.value.x) / zoom.value;
    const worldY = (py - pan.value.y) / zoom.value;
    zoom.value = nextZoom;
    pan.value.x = px - worldX * zoom.value;
    pan.value.y = py - worldY * zoom.value;
  }

  function startPan(event: MouseEvent): void {
    const t = event.target instanceof Element ? event.target : null;
    if (!canvasPointerStartsPan(t)) return;
    selectedEdgeId.value = null;
    const sx = event.clientX;
    const sy = event.clientY;
    const baseX = pan.value.x;
    const baseY = pan.value.y;
    let moved = false;
    const onMove = (moveEvent: MouseEvent) => {
      const dx = moveEvent.clientX - sx;
      const dy = moveEvent.clientY - sy;
      if (
        !moved &&
        (Math.abs(dx) > PAN_CLICK_MOVE_THRESHOLD || Math.abs(dy) > PAN_CLICK_MOVE_THRESHOLD)
      ) {
        moved = true;
        isPanning.value = true;
      }
      if (moved) {
        pan.value.x = baseX + dx;
        pan.value.y = baseY + dy;
      }
    };
    const onUp = (upEvent: MouseEvent) => {
      isPanning.value = false;
      window.removeEventListener('mousemove', onMove);
      window.removeEventListener('mouseup', onUp);
      if (!moved) {
        handleCanvasBlankClick(upEvent.clientX, upEvent.clientY);
      }
    };
    window.addEventListener('mousemove', onMove);
    window.addEventListener('mouseup', onUp);
  }

  function zoomIn(): void {
    zoom.value = Math.min(MAX_ZOOM, zoom.value + 0.1);
  }

  function zoomOut(): void {
    zoom.value = Math.max(MIN_ZOOM, zoom.value - 0.1);
  }

  function centerView(): void {
    if (!canvasRef.value) return;
    const centerX = canvasRef.value.clientWidth / 2;
    const centerY = canvasRef.value.clientHeight / 2;
    pan.value.x = centerX;
    pan.value.y = centerY;
  }

  /** 适配视口：可选限制「放大」上限（小图不必强行塞满视口导致 130%+），并微调垂直锚点。 */
  function fitView(options?: { maxZoom?: number; padding?: number; centerYRatio?: number }): void {
    if (!canvasRef.value || !store.nodes.length) return;
    const bounds = canvasBounds.value;
    const padding = options?.padding ?? 80;
    const scaleX = (canvasRef.value.clientWidth - padding) / bounds.width;
    const scaleY = (canvasRef.value.clientHeight - padding) / bounds.height;
    let z = Math.min(scaleX, scaleY);
    if (options?.maxZoom !== undefined) {
      z = Math.min(z, options.maxZoom);
    }
    zoom.value = Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, z));
    const cx = (bounds.minX + bounds.maxX) / 2;
    const cy = (bounds.minY + bounds.maxY) / 2;
    const cyRatio = options?.centerYRatio ?? 0.5;
    pan.value.x = canvasRef.value.clientWidth / 2 - cx * zoom.value;
    pan.value.y = canvasRef.value.clientHeight * cyRatio - cy * zoom.value;
  }

  function autoLayout(): void {
    if (!store.nodes.length) return;
    const positions = computeFlowAutoLayoutPositions(
      store.nodes.map((n) => ({ id: n.id, type: n.type })),
      store.edges.map((e) => ({ from: e.from, to: e.to })),
      { colGap: 240, rowGap: 96, originX: 80, originY: 80, nodeCenterYOffset: NODE_CENTER_Y },
    );
    for (const node of store.nodes) {
      const pos = positions.get(node.id);
      if (pos) store.updateNodePosition(node.id, pos.x, pos.y);
    }
    fitView({ maxZoom: 1, padding: 100, centerYRatio: 0.52 });
  }
  /** 点击连线：进入选中态并取消节点选中，避免与拖动画布冲突需在 path 上 stop */
  function onEdgeLineClick(event: MouseEvent, edgeId: string): void {
    event.stopPropagation();
    event.preventDefault();
    selectedEdgeId.value = edgeId;
    store.selectNode(null);
  }

  /** 删除当前选中的边并防抖自动保存 */
  let debouncedCanvasSaveTimer: number | null = null;

  function scheduleDebouncedCanvasSave(): void {
    if (debouncedCanvasSaveTimer !== null) {
      window.clearTimeout(debouncedCanvasSaveTimer);
    }
    debouncedCanvasSaveTimer = window.setTimeout(() => {
      debouncedCanvasSaveTimer = null;
      void options.onSaveFlow();
    }, 550);
  }

  function deleteSelectedEdge(): void {
    const id = selectedEdgeId.value;
    if (!id) return;
    store.removeEdgeById(id);
    selectedEdgeId.value = null;
    hoveredEdgeId.value = null;
    scheduleDebouncedCanvasSave();
    ElMessage.success('连接线已删除');
  }

  /**
   * 全局 Delete / Backspace：删除选中连线（输入框、可编辑区域不拦截）。
   */
  function handleDesignerKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Delete' && event.key !== 'Backspace') return;
    const el = event.target as HTMLElement | null;
    if (!el) return;
    const tag = el.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
    if (el.isContentEditable) return;
    if (el.closest('[contenteditable="true"]')) return;
    if (!selectedEdgeId.value) return;
    event.preventDefault();
    void deleteSelectedEdge();
  }
  function onDeleteNode(nodeId: string): void {
    const selEdge = selectedEdgeId.value;
    store.removeNode(nodeId);
    if (selEdge && !store.edges.some((e) => e.id === selEdge)) {
      selectedEdgeId.value = null;
    }
  }
  onMounted(() => {
    window.addEventListener('keydown', handleDesignerKeydown);
  });
  onUnmounted(() => {
    window.removeEventListener('keydown', handleDesignerKeydown);
    if (debouncedCanvasSaveTimer !== null) {
      window.clearTimeout(debouncedCanvasSaveTimer);
      debouncedCanvasSaveTimer = null;
    }
  });

  return {
    canvasRef,
    placementNodeType,
    isPanning,
    viewportTransform,
    edgeLayerBox,
    persistedEdgeLines,
    transientEdgeLine,
    selectedEdgeId,
    hoveredEdgeId,
    dragLinkFromId,
    dragLinkToId,
    zoom,
    pan,
    MIN_ZOOM,
    MAX_ZOOM,
    RESTORED_VIEW_ZOOM_MAX,
    displayNodeTitle,
    nodeCanvasSubtitle,
    canNodeHaveTarget,
    canNodeHaveSource,
    canStartLink,
    startPan,
    onCanvasWheel,
    onCanvasDrop,
    onCanvasDragOver,
    onEdgeLineClick,
    startDragNode,
    onNodeClick,
    onNodeMouseEnter,
    onNodeMouseLeave,
    onDeleteNode,
    startLinkDrag,
    zoomIn,
    zoomOut,
    fitView,
    centerView,
    autoLayout,
    onDragStart,
    onPaletteNodeClick,
    hasOutputNode,
    sourceModalVisible,
    closeSourceModal,
    onConfirmSource,
    onChangeInputSource,
  };
}
