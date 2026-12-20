<script setup lang="ts">
import { ref } from 'vue';
import { Delete } from '@element-plus/icons-vue';
import { useFlowDesignerStore } from '../../../stores/flowDesigner';
import type { FlowNode, FlowNodeType } from '../../../types/flow';
import { buildFlowOrthogonalPath } from '../../../utils/flowAutoLayout';

export type DesignerCanvasEdgeLine = {
  id: string;
  x1: number;
  y1: number;
  x2: number;
  y2: number;
  fromId: string;
  toId: string;
};

const props = defineProps<{
  isPanning: boolean;
  placementNodeType: FlowNodeType | null;
  viewportTransform: { transform: string };
  edgeLayerBox: { left: number; top: number; width: number; height: number };
  persistedEdgeLines: DesignerCanvasEdgeLine[];
  transientEdgeLine: { path: string } | null;
  selectedEdgeId: string | null;
  dragLinkFromId: string | null;
  dragLinkToId: string | null;
  zoom: number;
  displayNodeTitle: (node: FlowNode) => string;
  nodeCanvasSubtitle: (node: FlowNode) => string;
  canNodeHaveTarget: (nodeType: string) => boolean;
  canNodeHaveSource: (nodeType: string) => boolean;
  canStartLink: (nodeId: string) => boolean;
}>();

const hoveredEdgeId = defineModel<string | null>('hoveredEdgeId', { required: true });

defineEmits<{
  panStart: [ev: MouseEvent];
  wheel: [ev: WheelEvent];
  drop: [ev: DragEvent];
  dragOver: [ev: DragEvent];
  edgeClick: [ev: MouseEvent, edgeId: string];
  nodeMousedown: [ev: MouseEvent, nodeId: string];
  nodeClick: [nodeId: string];
  nodeMouseenter: [nodeId: string];
  nodeMouseleave: [nodeId: string];
  deleteNode: [nodeId: string];
  startLinkDrag: [ev: MouseEvent, nodeId: string];
  zoomIn: [];
  zoomOut: [];
  fitView: [];
  centerView: [];
}>();

const store = useFlowDesignerStore();
const rootRef = ref<HTMLElement | null>(null);

function isEdgeActive(edge: { fromId: string; toId: string }): boolean {
  return store.selectedNodeId === edge.fromId || store.selectedNodeId === edge.toId;
}

function isEdgeLineSelected(line: { id: string }): boolean {
  return props.selectedEdgeId === line.id;
}

function edgeLineMarkerEnd(line: { id: string; fromId: string; toId: string }): string {
  if (isEdgeLineSelected(line)) return 'url(#df-arrow-selected)';
  if (hoveredEdgeId.value === line.id || isEdgeActive(line)) return 'url(#df-arrow-active)';
  return 'url(#df-arrow)';
}

defineExpose({
  getEl: () => rootRef.value,
});
</script>

<template>
  <div
    ref="rootRef"
    class="canvas canvas-area"
    :class="{ 'canvas--panning': isPanning, 'canvas--placement': placementNodeType !== null }"
    @mousedown.left="$emit('panStart', $event)"
    @wheel="$emit('wheel', $event)"
    @drop="$emit('drop', $event)"
    @dragover="$emit('dragOver', $event)"
  >
    <div class="canvas__stage" :style="viewportTransform">
      <svg
        class="canvas__edges"
        aria-hidden="true"
        :style="{
          left: `${edgeLayerBox.left}px`,
          top: `${edgeLayerBox.top}px`,
          width: `${edgeLayerBox.width}px`,
          height: `${edgeLayerBox.height}px`,
        }"
      >
        <defs>
          <marker id="df-arrow" markerWidth="10" markerHeight="10" refX="7" refY="4" orient="auto">
            <path d="M0,0 L8,4 L0,8 Z" fill="var(--df-text-tertiary)" />
          </marker>
          <marker
            id="df-arrow-active"
            markerWidth="10"
            markerHeight="10"
            refX="7"
            refY="4"
            orient="auto"
          >
            <path d="M0,0 L8,4 L0,8 Z" fill="var(--df-primary-color)" />
          </marker>
          <marker
            id="df-arrow-selected"
            markerWidth="10"
            markerHeight="10"
            refX="7"
            refY="4"
            orient="auto"
          >
            <path d="M0,0 L8,4 L0,8 Z" fill="#f56c6c" />
          </marker>
        </defs>
        <path
          v-for="line in persistedEdgeLines"
          :key="line.id"
          :d="buildFlowOrthogonalPath(line.x1, line.y1, line.x2, line.y2)"
          class="canvas__edge-line"
          :class="{
            'canvas__edge-line--hover': hoveredEdgeId === line.id && selectedEdgeId !== line.id,
            'canvas__edge-line--active': !isEdgeLineSelected(line) && isEdgeActive(line),
            'canvas__edge-line--selected': isEdgeLineSelected(line),
          }"
          :marker-end="edgeLineMarkerEnd(line)"
          @mousedown.stop
          @mouseenter="hoveredEdgeId = line.id"
          @mouseleave="hoveredEdgeId = null"
          @click.stop="$emit('edgeClick', $event, line.id)"
        />
        <path
          v-if="transientEdgeLine"
          :d="transientEdgeLine.path"
          class="canvas__edge-line canvas__edge-line--temp"
          marker-end="url(#df-arrow-active)"
        />
      </svg>

      <div
        v-for="node in store.nodes"
        :key="node.id"
        class="node"
        :class="[
          `node--${node.type}`,
          `node--status-${node.status ?? 'normal'}`,
          {
            'node--selected': store.selectedNodeId === node.id,
            'node--linking': dragLinkFromId === node.id,
            'node--drop-target': dragLinkToId === node.id,
          },
        ]"
        :data-node-id="node.id"
        :style="{ left: `${node.x}px`, top: `${node.y}px` }"
        @mousedown="$emit('nodeMousedown', $event, node.id)"
        @click.stop="$emit('nodeClick', node.id)"
        @mouseenter="$emit('nodeMouseenter', node.id)"
        @mouseleave="$emit('nodeMouseleave', node.id)"
      >
        <div class="node__name">{{ displayNodeTitle(node) }}</div>
        <div class="node__sub" :title="nodeCanvasSubtitle(node)">
          {{ nodeCanvasSubtitle(node) }}
        </div>
        <button
          v-if="store.selectedNodeId === node.id"
          type="button"
          class="node__delete-btn"
          title="删除节点"
          @click.stop="$emit('deleteNode', node.id)"
        >
          <ElIcon :size="14"><Delete /></ElIcon>
        </button>
        <button
          v-if="canNodeHaveTarget(node.type)"
          type="button"
          class="node__handle node__handle--target"
          :title="node.type === 'output' ? '结果节点输入点' : '上游输入点'"
          tabindex="-1"
        />
        <button
          v-if="canNodeHaveSource(node.type)"
          type="button"
          class="node__handle node__handle--source"
          :class="{
            'node__handle--draggable': store.selectedNodeId === node.id && canStartLink(node.id),
          }"
          title="拖拽以连接下游节点"
          @mousedown.stop="
            store.selectedNodeId === node.id && canStartLink(node.id)
              ? $emit('startLinkDrag', $event, node.id)
              : null
          "
        />
      </div>
    </div>
    <div class="canvas__tools">
      <button type="button" class="tool-btn" @click="$emit('zoomOut')">-</button>
      <div class="tool-zoom">{{ Math.round(zoom * 100) }}%</div>
      <button type="button" class="tool-btn" @click="$emit('zoomIn')">+</button>
      <button type="button" class="tool-btn tool-btn--wide" @click="$emit('fitView')">适配</button>
      <button type="button" class="tool-btn tool-btn--wide" @click="$emit('centerView')">
        居中
      </button>
    </div>

    <!--
<div class="minimap">
          <svg :viewBox="`0 0 ${minimap.W} ${minimap.H}`">
            <rect x="0" y="0" :width="minimap.W" :height="minimap.H" class="minimap__bg" />
            <rect
              v-for="n in minimapNodes"
              :key="n.id"
              :x="n.x"
              :y="n.y"
              :width="n.w"
              :height="n.h"
              class="minimap__node"
              :class="{ 'minimap__node--selected': n.selected }"
            />
            <rect :x="minimapViewport.x" :y="minimapViewport.y" :width="minimapViewport.w" :height="minimapViewport.h" class="minimap__viewport" />
          </svg>
        </div>
-->
  </div>
</template>

<style scoped src="../../../styles/flow-designer.css"></style>
