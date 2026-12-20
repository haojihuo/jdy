<script setup lang="ts">
import type { FlowNodeType } from '../../../types/flow';

defineProps<{
  placementNodeType: FlowNodeType | null;
  showCleanNode: boolean;
  outputDisabled: boolean;
}>();

defineEmits<{
  dragStart: [ev: DragEvent, type: FlowNodeType];
  nodeClick: [type: FlowNodeType];
}>();
</script>

<template>
  <aside class="palette designer-sidebar">
    <div class="palette__section">
      <h2 class="palette__heading">输入</h2>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'input' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'input')"
        @click="$emit('nodeClick', 'input')"
      >
        <span class="palette__node-icon palette__node-icon--input">I</span>
        输入
      </button>
    </div>
    <div class="palette__section">
      <h2 class="palette__heading">数据处理</h2>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'join' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'join')"
        @click="$emit('nodeClick', 'join')"
      >
        <span class="palette__node-icon palette__node-icon--join">J</span>
        关联
      </button>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'multi_join' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'multi_join')"
        @click="$emit('nodeClick', 'multi_join')"
      >
        <span class="palette__node-icon palette__node-icon--multi-join">多</span>
        多表联查
      </button>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'union' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'union')"
        @click="$emit('nodeClick', 'union')"
      >
        <span class="palette__node-icon palette__node-icon--union">U</span>
        合并
      </button>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'aggregate' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'aggregate')"
        @click="$emit('nodeClick', 'aggregate')"
      >
        <span class="palette__node-icon palette__node-icon--aggregate">A</span>
        分组
      </button>
      <button
        v-if="showCleanNode"
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'filter' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'filter')"
        @click="$emit('nodeClick', 'filter')"
      >
        <span class="palette__node-icon palette__node-icon--filter">F</span>
        清洗
      </button>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'field' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'field')"
        @click="$emit('nodeClick', 'field')"
      >
        <span class="palette__node-icon palette__node-icon--field">列</span>
        列设置
      </button>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'row_filter' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'row_filter')"
        @click="$emit('nodeClick', 'row_filter')"
      >
        <span class="palette__node-icon palette__node-icon--row-filter">▼</span>
        筛选
      </button>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'dedupe' }"
        draggable="true"
        @dragstart="$emit('dragStart', $event, 'dedupe')"
        @click="$emit('nodeClick', 'dedupe')"
      >
        <span class="palette__node-icon palette__node-icon--dedupe">D</span>
        去重
      </button>
    </div>
    <div class="palette__section">
      <h2 class="palette__heading">输出</h2>
      <button
        type="button"
        class="palette__node-item"
        :class="{ 'is-active': placementNodeType === 'output', 'is-disabled': outputDisabled }"
        draggable="true"
        :disabled="outputDisabled"
        @dragstart="$emit('dragStart', $event, 'output')"
        @click="$emit('nodeClick', 'output')"
      >
        <span class="palette__node-icon palette__node-icon--output">O</span>
        输出
      </button>
    </div>
  </aside>
</template>

<style scoped src="../../../styles/flow-designer.css"></style>
