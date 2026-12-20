<script setup lang="ts">
import { computed } from 'vue';
import { ElIcon, ElOption, ElSelect } from 'element-plus';
import { Close, Plus } from '@element-plus/icons-vue';
import type { AiParamSpec, AiWfCondition, AiWfGroup, AiWfOperand } from '@/service/api/ai-tools';
import VarSelect from './var-select.vue';
import OperandInput from './operand-input.vue';
import { WF_COMPARE_OPS, type WfVarGroup, isRefOperand, newCondition } from './model';

/**
 * 一组条件：每条是「变量 + 比较方式 + 值」，两条以上时选「全部满足」还是「满足任一」。
 * 条件判断的分支、变量处理里「按条件取值」的每种情况都用它。直接改传进来的 group（父组件持有）。
 */

defineOptions({ name: 'WfConditionRows' });

const props = defineProps<{
  group: AiWfGroup;
  groups: WfVarGroup[];
  /** 读屏用：这组条件属于谁 */
  label: string;
}>();

const g = computed(() => props.group);

const specs = computed(() => {
  const map = new Map<string, AiParamSpec>();
  props.groups.forEach((x) => x.vars.forEach((v) => map.set(v.ref, v.spec)));
  return map;
});

function leftSpec(c: AiWfCondition): AiParamSpec | undefined {
  return isRefOperand(c.left) ? specs.value.get(c.left) : undefined;
}

/** 左边是选项类 / 是否类变量时，右边的固定值直接从它的选项里挑 */
function rightOptions(c: AiWfCondition): string[] | undefined {
  const spec = leftSpec(c);
  if (!spec) return undefined;
  if (spec.type === 'enum' || spec.type === 'multi_enum') return spec.enum;
  return spec.type === 'boolean' ? ['是', '否'] : undefined;
}

function isUnary(c: AiWfCondition): boolean {
  return Boolean(WF_COMPARE_OPS.find((o) => o.value === c.op)?.unary);
}

function isListOp(c: AiWfCondition): boolean {
  return c.op === 'in' || c.op === 'not_in';
}

function setLeft(c: AiWfCondition, v: string) {
  c.left = v || null;
}

function setOp(c: AiWfCondition, op: AiWfCondition['op']) {
  const wasList = isListOp(c);
  c.op = op;
  // 「属于」的右边是一组值，其它是一个值：换过去时别把形状带错
  if (wasList !== isListOp(c) && typeof c.right === 'object') c.right = null;
  if (isUnary(c)) Reflect.deleteProperty(c, 'right');
}

function setRight(c: AiWfCondition, v: AiWfOperand | null) {
  c.right = v;
}

function add() {
  g.value.conditions.push(newCondition());
}

function remove(i: number) {
  g.value.conditions.splice(i, 1);
}
</script>

<template>
  <div class="wf-cond">
    <div v-if="g.conditions.length > 1" class="wf-cond__match atx-seg" role="group" :aria-label="`${label}的条件怎么算成立`">
      <button type="button" class="atx-seg__item atx-seg__item--sm" :class="{ 'is-active': g.match !== 'any' }" :aria-pressed="g.match !== 'any'" @click="g.match = 'all'">全部满足</button>
      <button type="button" class="atx-seg__item atx-seg__item--sm" :class="{ 'is-active': g.match === 'any' }" :aria-pressed="g.match === 'any'" @click="g.match = 'any'">满足任一</button>
    </div>

    <div v-for="(c, i) in g.conditions" :key="i" class="wf-cond__row">
      <VarSelect :model-value="isRefOperand(c.left) ? c.left : ''" :groups="groups" placeholder="选择要判断的变量" :aria-label="`${label}第 ${i + 1} 个条件的变量`" @update:model-value="(v: string) => setLeft(c, v)" />
      <div class="wf-cond__line">
        <ElSelect :model-value="c.op" class="wf-cond__op" :aria-label="`${label}第 ${i + 1} 个条件的比较方式`" @update:model-value="(v: AiWfCondition['op']) => setOp(c, v)">
          <ElOption v-for="o in WF_COMPARE_OPS" :key="o.value" :value="o.value" :label="o.label" />
        </ElSelect>
        <OperandInput
          v-if="!isUnary(c)"
          :model-value="c.right"
          :groups="groups"
          :kinds="isListOp(c) ? ['const', 'ref'] : ['const', 'ref', 'today']"
          :as-list="isListOp(c)"
          :options="rightOptions(c)"
          :aria-label="`${label}第 ${i + 1} 个条件的值`"
          class="wf-cond__right"
          @update:model-value="(v: AiWfOperand | null) => setRight(c, v)"
        />
        <span v-else class="wf-cond__right" />
        <button type="button" class="atx-icon-btn is-danger" :disabled="g.conditions.length <= 1" :aria-label="`删除${label}的第 ${i + 1} 个条件`" @click="remove(i)">
          <ElIcon><Close /></ElIcon>
        </button>
      </div>
    </div>

    <button type="button" class="atx-link" :disabled="g.conditions.length >= 8" @click="add">
      <ElIcon><Plus /></ElIcon>
      再加一个条件
    </button>
  </div>
</template>

<style scoped lang="scss">
.wf-cond {
  display: flex;
  flex-direction: column;
  gap: 10px;
  align-items: flex-start;
}

.wf-cond__match {
  gap: 4px;
}

.wf-cond__row {
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;
  min-width: 0;

  & + & {
    padding-top: 10px;
    border-top: 1px dashed var(--at-line);
  }
}

.wf-cond__line {
  display: flex;
  gap: 6px;
  align-items: center;
  min-width: 0;
}

.wf-cond__op {
  flex: 0 0 104px;
  width: 104px;
}

.wf-cond__right {
  flex: 1;
  min-width: 0;
}
</style>
