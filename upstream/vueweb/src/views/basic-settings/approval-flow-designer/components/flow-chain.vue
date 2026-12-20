<script setup lang="ts">
import type { FlowNode } from '../types';
import AddNodeButton from './add-node-button.vue';
import FlowNodeCard from './flow-node-card.vue';
import ConditionNode from './condition-node.vue';

defineProps<{ chain: FlowNode[] }>();
</script>

<template>
  <div class="flow-chain">
    <!--
      必须包成单一根节点再 key。template v-for 是 fragment，
      删条件节点时前面那个 + 容易卸不掉，主链上就会叠两个 +。
    -->
    <div v-for="(node, i) in chain" :key="node.id" class="flow-chain__seg">
      <AddNodeButton :chain="chain" :index="i" :data-ai-add="i" />
      <ConditionNode v-if="node.type === 'condition'" :node="node" :chain="chain" />
      <FlowNodeCard v-else :node="node" :chain="chain" />
    </div>
    <AddNodeButton key="chain-tail" :chain="chain" :index="chain.length" :data-ai-add="chain.length" />
  </div>
</template>

<style scoped lang="scss">
.flow-chain {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;

  > * {
    position: relative;
    z-index: 1;
  }
}

.flow-chain__seg {
  display: flex;
  flex-direction: column;
  align-items: center;
}
</style>
