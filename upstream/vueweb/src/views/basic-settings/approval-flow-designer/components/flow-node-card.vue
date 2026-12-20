<script setup lang="ts">
import { computed } from 'vue';
import { Close, User } from '@element-plus/icons-vue';
import { useFlowDesigner } from '../use-flow-designer';
import type { ApprovalNode, FlowNode } from '../types';
import EditableText from './editable-text.vue';
import {
  downwardSummary as jdy2DownwardSummary,
  kindOf as jdy2KindOf,
  kindText as jdy2KindText,
} from '../utils/node-kind'; // jdy2-r4: card import

const props = defineProps<{ node: ApprovalNode; chain: FlowNode[] }>();

const ctx = useFlowDesigner();

/** 通过 computed 别名读写节点对象，避免直接改 prop（满足 vue/no-mutating-props） */
const nodeRef = computed(() => props.node);

const selected = computed(() => ctx.selectedId.value === props.node.id);

/** 卡片副标题：概述审批人配置 */
const summary = computed(() => {
  const cfg = props.node.approver;
  if (cfg.mode === 'member') {
    return cfg.members.length ? cfg.members.map((m) => m.name).join('、') : '请选择';
  }
  if (cfg.mode === 'role') {
    return cfg.roles.length ? cfg.roles.map((r) => r.name).join('、') : '请选择';
  }
  if (cfg.mode === 'memberField') return `成员字段：${cfg.memberFieldLabel || '未选择'}`;
  if (cfg.mode === 'initiator') return '发起人本人';
  if (cfg.mode === 'deptLeader') {
    return cfg.deptLeaderLevel === 1
      ? '部门负责人（发起人所在部门）'
      : `部门负责人（向上第${cfg.deptLeaderLevel}级部门）`;
  }
  const jdy2Down = jdy2DownwardSummary(cfg); // jdy2-r4: card summary
  if (jdy2Down) return jdy2Down;
  return '请选择';
});

function onSelect(): void {
  ctx.selectNode(props.node);
}

function onRemove(e: MouseEvent): void {
  e.stopPropagation();
  ctx.removeNode(props.chain, props.node);
}
</script>

<template>
  <div class="node-card" :data-ai-node="node.id" :class="[{ 'is-selected': selected }, `kind-${jdy2KindOf(node)}`]" data-jdy2="jdy2-r4: card kind class" @click="onSelect">
    <div class="node-card__header">
      <ElIcon class="node-card__icon"><User /></ElIcon>
      <EditableText
        class="node-card__type"
        :model-value="nodeRef.name"
        placeholder="审核节点"
        @update:model-value="(v) => (nodeRef.name = v)"
      />
      <button
        v-if="!ctx.readonly.value"
        class="node-card__del"
        data-ai="approval.node-del"
        type="button"
        title="删除节点"
        @click="onRemove"
      >
        <ElIcon><Close /></ElIcon>
      </button>
    </div>
    <div class="node-card__body">
      <span class="node-card__summary" data-ai="approval.node-body">{{ jdy2KindText(node).tag ? `${jdy2KindText(node).tag} · ` : '' }}{{ summary }}</span><!-- jdy2-r4: card people -->
    </div>
  </div>
</template>

<style scoped lang="scss">
.node-card {
  position: relative;
  width: 220px;
  border-radius: 8px;
  overflow: hidden;
  background: #fff;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
  border: 2px solid transparent;
  cursor: pointer;
  transition:
    box-shadow 0.15s,
    border-color 0.15s;

  &:hover {
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14);
  }

  &:hover .node-card__del {
    opacity: 1;
  }

  &.is-selected {
    border-color: var(--el-color-primary);
    box-shadow: 0 4px 14px rgba(64, 128, 255, 0.28);
  }
}

.node-card__header {
  display: flex;
  align-items: center;
  gap: 6px;
  height: 30px;
  padding: 0 10px;
  color: #fff;
  font-size: 13px;
  font-weight: 600;
  background: linear-gradient(90deg, #ff9a4d, #ff7d33);
}

.node-card__icon {
  font-size: 14px;
}

// jdy2-r4: card colors —— 告知确认青色、下发办理蓝色，和「+」菜单里的色块一致
.node-card.kind-notify .node-card__header {
  background: linear-gradient(90deg, #36cfc9, #13a8a8);
}

.node-card.kind-handle .node-card__header {
  background: linear-gradient(90deg, #69b1ff, #2f88ff);
}

.node-card__type {
  flex: 1;
}

.node-card__del {
  display: flex;
  align-items: center;
  border: none;
  padding: 2px;
  border-radius: 4px;
  color: #fff;
  background: transparent;
  cursor: pointer;
  opacity: 0;
  transition:
    opacity 0.15s,
    background 0.15s;

  &:hover {
    background: rgba(255, 255, 255, 0.25);
  }
}

.node-card__body {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 12px 14px;
}

.node-card__name {
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.node-card__summary {
  font-size: 13px;
  color: var(--el-text-color-secondary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
