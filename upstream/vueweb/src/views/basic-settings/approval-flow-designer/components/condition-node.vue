<script setup lang="ts">
import { Close, Plus } from '@element-plus/icons-vue';
import { useFlowDesigner } from '../use-flow-designer';
import type { ConditionBranch, ConditionNode, FlowNode } from '../types';
import { formatConditionExpect } from '../utils/condition-ops';
import FlowChain from './flow-chain.vue';
import EditableText from './editable-text.vue';

const props = defineProps<{ node: ConditionNode; chain: FlowNode[] }>();

const ctx = useFlowDesigner();

/** 分支在同层中的位置，决定连接线首/中/尾/独立的画法 */
function branchPos(index: number, total: number): string {
  if (total <= 1) return 'is-only';
  if (index === 0) return 'is-first';
  if (index === total - 1) return 'is-last';
  return 'is-mid';
}

const OP_MAP: Record<string, string> = {
  eq: '=',
  ne: '≠',
  in: '等于任意一个',
  notIn: '不等于任意一个',
  contains: '包含',
  notContains: '不包含',
  containsAny: '包含任意一个',
  containsAll: '同时包含',
  gt: '>',
  lt: '<',
  gte: '≥',
  lte: '≤',
  between: '范围',
  empty: '为空',
  notEmpty: '不为空',
};

function ruleSummary(branch: ConditionBranch): string {
  if (branch.isDefault) return '以上都不符合时走这里';
  const rules = branch.condition?.rules?.filter((r) => r.fieldId) ?? [];
  if (!rules.length) return '请设置条件';
  const conj = branch.condition.logic === 'all' ? ' 且 ' : ' 或 ';
  return rules
    .map((r) => {
      if (r.operator === 'empty' || r.operator === 'notEmpty') {
        return `${r.fieldLabel} ${OP_MAP[r.operator]}`;
      }
      return `${r.fieldLabel} ${OP_MAP[r.operator]} ${formatConditionExpect(r)}`;
    })
    .join(conj);
}

function removeSelf(): void {
  ctx.removeNode(props.chain, props.node);
}
</script>

<template>
  <div class="cond" :data-ai-condition="node.id">
    <div v-if="!ctx.readonly.value" class="cond__toolbar">
      <button type="button" class="cond__add" data-ai="approval.branch-add" @click="ctx.addBranch(node)">
        <ElIcon><Plus /></ElIcon>
        添加条件
      </button>
      <button
        v-if="!node.branches.some((b) => b.isDefault)"
        type="button"
        class="cond__add cond__add--otherwise"
        data-ai="approval.branch-default-add"
        title="哪一条都不符合的单据走这里"
        @click="ctx.addDefaultBranch(node)"
      >
        <ElIcon><Plus /></ElIcon>
        补上其他情况
      </button>
      <button type="button" class="cond__del" title="删除整个条件分支" @click="removeSelf">
        <ElIcon><Close /></ElIcon>
      </button>
    </div>

    <!-- 由工具条竖直下到顶部汇集条 -->
    <div class="cond__enter" />

    <div class="cond__branches">
      <div v-for="(branch, i) in node.branches ?? []" :key="branch.id" class="cond__col">
        <!-- 顶部：横向汇集条 + 竖直落到本分支 -->
        <div class="branch-conn branch-conn--top" :class="branchPos(i, node.branches.length)">
          <span class="bc-h bc-h--l" />
          <span class="bc-h bc-h--r" />
          <span class="bc-v" />
        </div>

        <div
          class="branch-head"
          :data-ai-branch="branch.id"
          :class="{
            'is-selected': ctx.selectedId.value === branch.id,
            'is-default': branch.isDefault,
          }"
          @click="ctx.selectBranch(branch)"
        >
          <div class="branch-head__top">
            <EditableText
              class="branch-head__name"
              :model-value="branch.name"
              @update:model-value="(v) => (branch.name = v)"
            />
            <span class="branch-head__priority">{{ branch.isDefault ? '最后' : `优先级${branch.priority}` }}</span>
            <button
              v-if="!ctx.readonly.value && !branch.isDefault && node.branches.length > 2"
              type="button"
              class="branch-head__del"
              title="删除该分支"
              @click.stop="ctx.removeBranch(node, branch)"
            >
              <ElIcon><Close /></ElIcon>
            </button>
          </div>
          <div class="branch-head__expr" data-ai="approval.branch-expr">{{ ruleSummary(branch) }}</div>
        </div>

        <FlowChain :chain="branch.children" :data-ai-chain="branch.id" />

        <!-- 补齐竖线，使各分支底部对齐到同一高度 -->
        <div class="cond__fill" />

        <!-- 底部：竖直上到横向汇合条 -->
        <div class="branch-conn branch-conn--bottom" :class="branchPos(i, node.branches.length)">
          <span class="bc-h bc-h--l" />
          <span class="bc-h bc-h--r" />
          <span class="bc-v" />
        </div>
      </div>
    </div>

    <!-- 由底部汇合条竖直向下继续 -->
    <div class="cond__exit" />
  </div>
</template>

<style scoped lang="scss">
$line: #c9cdd4;

.cond {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.cond__toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
}

.cond__add {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 4px 14px;
  border: 1px dashed var(--el-color-primary);
  border-radius: 14px;
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  font-size: 12px;
  cursor: pointer;
}

.cond__add--otherwise {
  border-color: var(--el-color-warning);
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning);
}

.cond__del {
  display: flex;
  align-items: center;
  padding: 4px;
  border: 1px solid var(--el-border-color);
  border-radius: 50%;
  background: #fff;
  color: var(--el-text-color-secondary);
  cursor: pointer;

  &:hover {
    color: var(--el-color-danger);
    border-color: var(--el-color-danger);
  }
}

// 进入 / 退出的竖线
.cond__enter,
.cond__exit {
  flex-shrink: 0;
  width: 2px;
  height: 14px;
  background: $line;
}

.cond__branches {
  display: flex;
  align-items: stretch; // 各分支等高，短分支用 fill 补齐 → 底部对齐可汇合
}

.cond__col {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 0 24px;
}

// 补齐竖线：吸收各分支高度差，使底部连接线对齐
.cond__fill {
  flex: 1;
  width: 2px;
  background: $line;
}

// 分支连接线：两段横线 + 居中竖线
// 铺满整列（含列的左右 padding），使相邻列横线在边界严丝合缝相接，避免缺口
.branch-conn {
  position: relative;
  flex-shrink: 0;
  width: calc(100% + 48px);
  margin: 0 -24px;
  height: 20px;
}

.bc-h {
  position: absolute;
  width: 50%;
  height: 2px;
  background: $line;
}

.bc-h--l {
  left: 0;
}

.bc-h--r {
  left: 50%;
}

.bc-v {
  position: absolute;
  left: 50%;
  width: 2px;
  height: 100%;
  background: $line;
  transform: translateX(-50%);
}

.branch-conn--top {
  .bc-h,
  .bc-v {
    top: 0;
  }
}

.branch-conn--bottom {
  .bc-h,
  .bc-v {
    bottom: 0;
  }
}

// 首分支无左延伸，尾分支无右延伸，独立分支无横线
.branch-conn.is-first .bc-h--l,
.branch-conn.is-last .bc-h--r,
.branch-conn.is-only .bc-h--l,
.branch-conn.is-only .bc-h--r {
  display: none;
}

.branch-head {
  width: 200px;
  padding: 10px 12px;
  border-radius: 8px;
  background: #fff;
  border: 2px solid transparent;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
  cursor: pointer;

  &:hover {
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14);
  }

  &.is-selected {
    border-color: var(--el-color-primary);
  }

  &.is-default {
    background: var(--el-fill-color-light);
  }
}

.branch-head__top {
  display: flex;
  align-items: center;
  gap: 6px;
}

.branch-head__name {
  flex: 1;
  font-size: 13px;
  font-weight: 600;
  color: #52c41a;
}

.branch-head__priority {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.branch-head__del {
  display: flex;
  align-items: center;
  border: none;
  background: transparent;
  color: var(--el-text-color-secondary);
  cursor: pointer;

  &:hover {
    color: var(--el-color-danger);
  }
}

.branch-head__expr {
  margin-top: 6px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
