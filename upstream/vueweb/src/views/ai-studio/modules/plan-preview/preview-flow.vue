<script setup lang="ts">
import type { AiStudioPlanFlow } from '@/service/api/ai-studio';
import { fieldBadge, fieldTone } from './plan-model';

/**
 * 单据页里的流程栏：发起 → 审批步骤 → 结束，变了的步骤上色，步骤下列出这一步能填 / 只能看哪几项的变化；
 * 跨单据的「流程走完以后」用虚线框接在「结束」后面。
 */
defineOptions({ name: 'AiStudioPreviewFlow' });

defineProps<{
  flow: AiStudioPlanFlow;
  /** 栏目 key → 单据名，跨单据步骤指向哪张单 */
  names: Record<string, string>;
}>();

const VISIBILITY: Record<string, string> = {
  editable: '能填',
  edit: '能填',
  readonly: '只能看',
  read: '只能看',
  hidden: '看不到',
};

function visibilityText(v: string) {
  return VISIBILITY[v] ?? v;
}
</script>

<template>
  <div class="pflow">
    <div class="pflow__row">
      <div class="pflow__edge">发起</div>
      <template v-for="node in flow.nodes" :key="node.id">
        <div class="pflow__arrow" aria-hidden="true">→</div>
        <div class="pflow__node" :class="`is-${fieldTone(node.status)}`">
          <span v-if="fieldBadge(node.status)" class="pflow__badge">{{ fieldBadge(node.status) }}</span>
          <b>{{ node.name }}</b>
          <span>{{ node.who }} 来做</span>
          <ul v-if="node.field_perms.length" class="pflow__perms">
            <li v-for="perm in node.field_perms" :key="perm.item" :class="`tx-${fieldTone(perm.status)}`">
              「{{ perm.label }}」{{ visibilityText(perm.visibility) }}<template v-if="fieldBadge(perm.status)"> · {{ fieldBadge(perm.status) }}</template>
            </li>
          </ul>
        </div>
      </template>
      <div class="pflow__arrow" aria-hidden="true">→</div>
      <div class="pflow__edge">结束</div>

      <template v-for="(step, i) in flow.after ?? []" :key="i">
        <div class="pflow__arrow" aria-hidden="true">⇢</div>
        <div class="pflow__node is-cross" :class="`is-${fieldTone(step.status)}`">
          <span v-if="fieldBadge(step.status)" class="pflow__badge">{{ fieldBadge(step.status) }}</span>
          <b>{{ step.text }}</b>
          <span>跨单据<template v-if="step.target && names[step.target]">：到「{{ names[step.target] }}」</template></span>
          <div v-if="step.carry?.length" class="pflow__carry">带过去：{{ step.carry.join('、') }}</div>
        </div>
      </template>
    </div>
    <p v-if="flow.running?.text" class="pflow__running">{{ flow.running.text }}</p>
  </div>
</template>

<style scoped lang="scss">
.pflow__row {
  display: flex;
  flex-wrap: wrap;
  align-items: stretch;
  row-gap: 10px;
}

.pflow__edge {
  display: grid;
  min-width: 60px;
  place-items: center;
  padding: 0 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 20px;
  background: #f5f7fa;
  font-size: 12px;
  font-weight: 600;
}

.pflow__arrow {
  display: grid;
  width: 28px;
  place-items: center;
  color: #c0c4cc;
  font-size: 18px;
}

.pflow__node {
  position: relative;
  display: flex;
  width: 200px;
  flex-direction: column;
  padding: 9px 11px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: #fff;
  font-size: 12px;
  color: var(--el-text-color-regular);

  b {
    padding-right: 44px;
    font-size: 13px;
    color: var(--el-text-color-primary);
  }

  &.is-cross {
    border-style: dashed;
  }

  &.is-add {
    border: 2px solid var(--plan-add);
    background: var(--plan-add-soft);
  }

  &.is-mod {
    border: 2px solid var(--plan-mod);
    background: var(--plan-mod-soft);
  }

  &.is-del {
    border: 2px solid var(--plan-del);
    background: var(--plan-del-soft);
  }

  &.is-pend {
    border: 2px dashed var(--plan-pend);
    background: var(--plan-pend-soft);
  }

  &.is-cross.is-add,
  &.is-cross.is-mod,
  &.is-cross.is-del {
    border-style: dashed;
  }
}

.pflow__badge {
  position: absolute;
  top: 8px;
  right: 7px;
  padding: 0 6px;
  border-radius: 3px;
  background: var(--plan-mod);
  color: #fff;
  font-size: 11px;
  font-weight: 600;
  line-height: 18px;

  .is-add > & {
    background: var(--plan-add);
  }

  .is-del > & {
    background: var(--plan-del);
  }

  .is-pend > & {
    background: var(--plan-pend);
  }
}

.pflow__perms {
  margin: 6px 0 0;
  padding-left: 16px;
  list-style: disc;
  line-height: 1.6;
}

.pflow__carry {
  margin-top: 4px;
  color: var(--plan-add-text);
}

.pflow__running {
  margin: 10px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.tx-add {
  color: var(--plan-add-text);
}

.tx-mod {
  color: var(--plan-mod-text);
}

.tx-del {
  color: var(--plan-del-text);
}
</style>
