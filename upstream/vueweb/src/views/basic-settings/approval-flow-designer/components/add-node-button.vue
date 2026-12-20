<script setup lang="ts">
import { ref } from 'vue';
import { Plus } from '@element-plus/icons-vue';
import { useFlowDesigner } from '../use-flow-designer';
import type { FlowNode, FlowNodeType } from '../types';

const props = defineProps<{ chain: FlowNode[]; index: number }>();

const ctx = useFlowDesigner();
const popoverVisible = ref(false);

const options: { type: FlowNodeType; label: string; cls: string }[] = [
  { type: 'approval', label: '审批', cls: 'is-approval' },
  { type: 'notify', label: '告知确认', cls: 'is-notify' }, // jdy2-r4: node kinds menu
  { type: 'handle', label: '下发办理（办完回到发起人）', cls: 'is-handle' },
  { type: 'condition', label: '条件分支', cls: 'is-condition' },
];

function pick(type: FlowNodeType): void {
  ctx.insertNode(props.chain, props.index, type);
  popoverVisible.value = false;
}
</script>

<template>
  <div class="add-node" :class="{ 'is-readonly': ctx.readonly.value }">
    <ElPopover
      v-if="!ctx.readonly.value"
      v-model:visible="popoverVisible"
      trigger="click"
      :width="220" data-jdy2="jdy2-r4: menu width"
      placement="bottom"
      popper-class="add-node-popover"
    >
      <template #reference>
        <button class="add-node__btn" type="button" title="添加节点">
          <ElIcon><Plus /></ElIcon>
        </button>
      </template>
      <div class="add-node__menu">
        <button
          v-for="opt in options"
          :key="opt.type"
          type="button"
          class="add-node__item"
          :data-ai="`approval.pick.${opt.type}`"
          :class="opt.cls"
          @click="pick(opt.type)"
        >
          <span class="add-node__dot" />
          {{ opt.label }}
        </button>
      </div>
    </ElPopover>
  </div>
</template>

<style scoped lang="scss">
.add-node {
  position: relative;
  display: flex;
  justify-content: center;
  padding: 8px 0;

  // 只读态隐藏按钮，但保留同等长度的连线段
  &.is-readonly {
    min-height: 40px;
  }

  // 竖向连接线（穿过按钮，连接上下节点）
  &::before {
    content: '';
    position: absolute;
    top: 0;
    bottom: 0;
    left: 50%;
    width: 2px;
    background: #c9cdd4;
    transform: translateX(-50%);
    z-index: 0;
  }
}

.add-node__btn {
  position: relative;
  z-index: 1;
  width: 24px;
  height: 24px;
  display: flex;
  align-items: center;
  justify-content: center;
  border: none;
  border-radius: 50%;
  cursor: pointer;
  color: #fff;
  background: var(--el-color-primary);
  transition: transform 0.15s;

  &:hover {
    transform: scale(1.12);
  }
}

.add-node__menu {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.add-node__item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border: none;
  border-radius: 6px;
  background: transparent;
  cursor: pointer;
  font-size: 14px;
  text-align: left;
  color: var(--el-text-color-primary);

  &:hover {
    background: var(--el-fill-color-light);
  }
}

.add-node__dot {
  width: 8px;
  height: 8px;
  border-radius: 2px;
}

.is-approval .add-node__dot {
  background: #ff8b3d;
}

.is-cc .add-node__dot {
  background: #3d7fff;
}

.is-condition .add-node__dot {
  background: #8a6bff;
}

// jdy2-r4: node kinds dot
.is-notify .add-node__dot {
  background: #13a8a8;
}

.is-handle .add-node__dot {
  background: #2f88ff;
}
</style>
