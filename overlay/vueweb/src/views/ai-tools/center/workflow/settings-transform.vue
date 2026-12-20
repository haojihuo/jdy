<script setup lang="ts">
import { computed, watch } from 'vue';
import { ElIcon, ElInput, ElInputNumber, ElOption, ElSelect } from 'element-plus';
import { Close, Plus } from '@element-plus/icons-vue';
import type { AiParamSpec, AiWfAssign, AiWfAssignOp, AiWfNode, AiWfOperand } from '@/service/api/ai-tools';
import ConditionRows from './condition-rows.vue';
import OperandInput from './operand-input.vue';
import VarSelect from './var-select.vue';
import { WF_ASSIGN_OPS, type WfContext, newAssign, newCondition, resetAssignOp, varGroups } from './model';

/**
 * 变量处理节点：一组按规则算出来的变量（算日期、算数、拼文字、按条件取值……）。
 * 全是确定性的规则，不调模型、不花额度；后面的变量可以用前面算出来的。
 */

defineOptions({ name: 'WfSettingsTransform' });

const props = defineProps<{
  node: AiWfNode;
  ctx: WfContext;
  maxAssigns: number;
  maxSources: number;
  maxCases: number;
}>();

watch(
  () => props.node,
  (node) => {
    if (!node.assigns) node.assigns = [];
  },
  { immediate: true },
);

const n = computed(() => props.node);
const assigns = computed<AiWfAssign[]>(() => n.value.assigns ?? []);

/** 第 i 个变量能用的：上游节点的变量 + 本节点里排在它前面的 */
const groupsAt = computed(() => assigns.value.map((_, i) => varGroups(props.ctx, props.node.id, i)));

const TYPE_OPTIONS: { value: NonNullable<AiWfAssign['type']> | ''; label: string }[] = [
  { value: '', label: '自动' },
  { value: 'text', label: '文本' },
  { value: 'long_text', label: '多行文本' },
  { value: 'number', label: '数字' },
  { value: 'date', label: '日期' },
  { value: 'datetime', label: '日期时间' },
  { value: 'boolean', label: '是 / 否' },
];

const OPERATORS: { value: NonNullable<AiWfAssign['operator']>; label: string }[] = [
  { value: '+', label: '加' },
  { value: '-', label: '减' },
  { value: '*', label: '乘' },
  { value: '/', label: '除以' },
];

function hint(op: AiWfAssignOp): string {
  return WF_ASSIGN_OPS.find((o) => o.value === op)?.hint ?? '';
}

function setOp(a: AiWfAssign, op: AiWfAssignOp) {
  if (a.op !== op) resetAssignOp(a, op);
}

function setType(a: AiWfAssign, t: string) {
  a.type = (t || null) as AiWfAssign['type'];
}

function set<K extends keyof AiWfAssign>(a: AiWfAssign, key: K, v: AiWfAssign[K]) {
  a[key] = v;
}

function isList(spec: AiParamSpec): boolean {
  return spec.type === 'table' || spec.type === 'multi_enum' || spec.type === 'images' || spec.type === 'files';
}

function isDate(spec: AiParamSpec): boolean {
  return spec.type === 'date' || spec.type === 'datetime' || spec.type === 'text';
}

function add() {
  assigns.value.push(newAssign(assigns.value));
}

function remove(idx: number) {
  assigns.value.splice(idx, 1);
}

// ---- 文本拼接：把变量插到模板末尾 ----
const OPEN = '{{';
const CLOSE = '}}';

function appendRef(a: AiWfAssign, refId: string) {
  if (refId) a.template = `${a.template ?? ''}${OPEN}${refId}${CLOSE}`;
}

// ---- 取第一个有值的 ----
function setSource(a: AiWfAssign, i: number, v: AiWfOperand | null) {
  const list = a.values ?? [];
  list[i] = v;
  a.values = list;
}

function addSource(a: AiWfAssign) {
  a.values = [...(a.values ?? []), null];
}

function removeSource(a: AiWfAssign, i: number) {
  a.values?.splice(i, 1);
}

// ---- 按条件取值 ----
function addCase(a: AiWfAssign) {
  a.cases = [...(a.cases ?? []), { match: 'all', conditions: [newCondition()], then: null }];
}

function removeCase(a: AiWfAssign, i: number) {
  a.cases?.splice(i, 1);
}
</script>

<template>
  <div class="ns-sections">
    <p class="atx-hint ns-p">按规则算，不调模型、不花额度。后面的变量可以用前面算出来的。</p>

    <section v-for="(a, idx) in assigns" :key="a.key" class="ns-sec wt-item">
      <div class="wt-item__head">
        <ElInput v-model="a.label" maxlength="40" placeholder="变量名称，如：整改期限" :aria-label="`第 ${idx + 1} 个变量的名称`" />
        <button type="button" class="atx-icon-btn is-danger" :aria-label="`删除变量「${a.label || a.key}」`" @click="remove(idx)">
          <ElIcon><Close /></ElIcon>
        </button>
      </div>

      <div class="wt-row">
        <span class="wt-row__label">怎么算</span>
        <ElSelect :model-value="a.op" :aria-label="`「${a.label}」怎么算`" @update:model-value="(v: AiWfAssignOp) => setOp(a, v)">
          <ElOption v-for="o in WF_ASSIGN_OPS" :key="o.value" :value="o.value" :label="o.label" />
        </ElSelect>
      </div>
      <p class="atx-hint wt-hint">{{ hint(a.op) }}</p>

      <!-- 取值 -->
      <OperandInput v-if="a.op === 'value'" :model-value="a.value" :groups="groupsAt[idx]" :aria-label="`「${a.label}」的来源`" @update:model-value="(v) => set(a, 'value', v)" />

      <!-- 文本拼接 -->
      <template v-else-if="a.op === 'text'">
        <ElInput v-model="a.template" type="textarea" :autosize="{ minRows: 2, maxRows: 8 }" maxlength="2000" placeholder="写一段话，变量从下面选了插进来" :aria-label="`「${a.label}」的拼接内容`" />
        <VarSelect model-value="" :groups="groupsAt[idx]" placeholder="插入一个变量" @update:model-value="(v: string) => appendRef(a, v)" />
      </template>

      <!-- 数值计算 -->
      <template v-else-if="a.op === 'math'">
        <OperandInput :model-value="a.left" :groups="groupsAt[idx]" :kinds="['ref', 'const']" placeholder="数字" :aria-label="`「${a.label}」的第一个数`" @update:model-value="(v) => set(a, 'left', v)" />
        <div class="wt-row">
          <ElSelect :model-value="a.operator ?? '+'" class="wt-narrow" :aria-label="`「${a.label}」的运算`" @update:model-value="(v: NonNullable<AiWfAssign['operator']>) => set(a, 'operator', v)">
            <ElOption v-for="o in OPERATORS" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
          <OperandInput :model-value="a.right" :groups="groupsAt[idx]" :kinds="['const', 'ref']" placeholder="数字" class="wt-grow" :aria-label="`「${a.label}」的第二个数`" @update:model-value="(v) => set(a, 'right', v)" />
        </div>
        <div class="wt-row">
          <span class="wt-row__label">保留小数</span>
          <ElInputNumber :model-value="a.digits ?? undefined" :min="0" :max="6" :step="1" controls-position="right" placeholder="不限" class="wt-narrow" :aria-label="`「${a.label}」保留几位小数`" @update:model-value="(v) => set(a, 'digits', v ?? null)" />
        </div>
      </template>

      <!-- 日期加减 -->
      <template v-else-if="a.op === 'date_add'">
        <div class="wt-row wt-row--top">
          <span class="wt-row__label">日期</span>
          <OperandInput :model-value="a.date" :groups="groupsAt[idx]" :kinds="['today', 'ref']" :accept="isDate" class="wt-grow" :aria-label="`「${a.label}」的日期`" @update:model-value="(v) => set(a, 'date', v)" />
        </div>
        <div class="wt-row wt-row--top">
          <span class="wt-row__label">加几天</span>
          <OperandInput :model-value="a.days" :groups="groupsAt[idx]" :kinds="['const', 'ref']" placeholder="天数，负数是往前" class="wt-grow" :aria-label="`「${a.label}」加几天`" @update:model-value="(v) => set(a, 'days', v)" />
        </div>
      </template>

      <!-- 相差天数 -->
      <template v-else-if="a.op === 'date_diff'">
        <div class="wt-row wt-row--top">
          <span class="wt-row__label">从</span>
          <OperandInput :model-value="a.from" :groups="groupsAt[idx]" :kinds="['today', 'ref']" :accept="isDate" class="wt-grow" :aria-label="`「${a.label}」的开始日期`" @update:model-value="(v) => set(a, 'from', v)" />
        </div>
        <div class="wt-row wt-row--top">
          <span class="wt-row__label">到</span>
          <OperandInput :model-value="a.to" :groups="groupsAt[idx]" :kinds="['ref', 'today']" :accept="isDate" class="wt-grow" :aria-label="`「${a.label}」的结束日期`" @update:model-value="(v) => set(a, 'to', v)" />
        </div>
        <p class="atx-hint wt-hint">「到」比「从」晚是正数，早是负数。例如 从 今天 到 有效期至 = 还剩几天。</p>
      </template>

      <!-- 列表计数 / 取第几项 -->
      <template v-else-if="a.op === 'count' || a.op === 'pick'">
        <OperandInput :model-value="a.list" :groups="groupsAt[idx]" :kinds="['ref']" :accept="isList" :aria-label="`「${a.label}」的列表`" @update:model-value="(v) => set(a, 'list', v)" />
        <template v-if="a.op === 'pick'">
          <div class="wt-row">
            <span class="wt-row__label">第几项</span>
            <ElInputNumber :model-value="a.index ?? 1" :min="-99" :max="99" :step="1" controls-position="right" class="wt-narrow" :aria-label="`「${a.label}」取第几项`" @update:model-value="(v) => set(a, 'index', v || 1)" />
            <span class="atx-hint">−1 是最后一项</span>
          </div>
          <div class="wt-row">
            <span class="wt-row__label">取哪一列</span>
            <ElInput :model-value="a.field ?? ''" placeholder="明细表才用填：列的标识" class="wt-grow" :aria-label="`「${a.label}」取哪一列`" @update:model-value="(v: string) => set(a, 'field', v.trim() || null)" />
          </div>
        </template>
      </template>

      <!-- 取第一个有值的 -->
      <template v-else-if="a.op === 'coalesce'">
        <div v-for="(s, i) in a.values ?? []" :key="i" class="wt-row wt-row--top">
          <span class="wt-row__label">{{ i === 0 ? '先看' : '没有再看' }}</span>
          <OperandInput :model-value="s" :groups="groupsAt[idx]" :kinds="['ref', 'const']" class="wt-grow" :aria-label="`「${a.label}」的第 ${i + 1} 个来源`" @update:model-value="(v) => setSource(a, i, v)" />
          <button type="button" class="atx-icon-btn is-danger" :disabled="(a.values ?? []).length <= 1" :aria-label="`删除「${a.label}」的第 ${i + 1} 个来源`" @click="removeSource(a, i)">
            <ElIcon><Close /></ElIcon>
          </button>
        </div>
        <button type="button" class="atx-link" :disabled="(a.values ?? []).length >= maxSources" @click="addSource(a)">
          <ElIcon><Plus /></ElIcon>
          再加一个来源
        </button>
      </template>

      <!-- 按条件取值 -->
      <template v-else-if="a.op === 'case'">
        <div v-for="(c, i) in a.cases ?? []" :key="i" class="wt-case">
          <div class="wt-case__head">
            <span>{{ i === 0 ? '如果' : '否则如果' }}</span>
            <button type="button" class="atx-icon-btn is-danger" :disabled="(a.cases ?? []).length <= 1" :aria-label="`删除「${a.label}」的第 ${i + 1} 种情况`" @click="removeCase(a, i)">
              <ElIcon><Close /></ElIcon>
            </button>
          </div>
          <ConditionRows :group="c" :groups="groupsAt[idx]" :label="`「${a.label}」的第 ${i + 1} 种情况`" />
          <div class="wt-row wt-row--top wt-case__then">
            <span class="wt-row__label">就取</span>
            <OperandInput :model-value="c.then" :groups="groupsAt[idx]" :kinds="['const', 'ref', 'today']" class="wt-grow" :aria-label="`「${a.label}」第 ${i + 1} 种情况的结果`" @update:model-value="(v) => (c.then = v)" />
          </div>
        </div>
        <button type="button" class="atx-link" :disabled="(a.cases ?? []).length >= maxCases" @click="addCase(a)">
          <ElIcon><Plus /></ElIcon>
          再加一种情况
        </button>
        <div class="wt-row wt-row--top">
          <span class="wt-row__label">其它情况取</span>
          <OperandInput :model-value="a.else" :groups="groupsAt[idx]" :kinds="['const', 'ref', 'today']" placeholder="不填就是空" class="wt-grow" :aria-label="`「${a.label}」其它情况的结果`" @update:model-value="(v) => set(a, 'else', v)" />
        </div>
      </template>

      <div class="wt-row wt-row--type">
        <span class="wt-row__label">结果类型</span>
        <ElSelect :model-value="a.type ?? ''" class="wt-narrow" :aria-label="`「${a.label}」的结果类型`" @update:model-value="(v: string) => setType(a, v)">
          <ElOption v-for="t in TYPE_OPTIONS" :key="t.value" :value="t.value" :label="t.label" />
        </ElSelect>
      </div>
    </section>

    <button type="button" class="atx-link" :disabled="assigns.length >= maxAssigns" @click="add">
      <ElIcon><Plus /></ElIcon>
      再加一个变量
    </button>
  </div>
</template>

<style scoped lang="scss">
.wt-item {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 12px;
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);

  .el-select {
    width: 100%;
  }
}

.wt-item__head {
  display: flex;
  gap: 8px;
  align-items: center;
}

.wt-row {
  display: flex;
  gap: 8px;
  align-items: center;
  min-width: 0;

  &--type {
    padding-top: 8px;
    border-top: 1px dashed var(--at-line);
  }
}

.wt-row__label {
  flex: 0 0 auto;
  min-width: 56px;
  font-size: 13px;
  color: var(--at-text);
}

.wt-hint {
  margin: -4px 0 0;
}

.wt-narrow {
  flex: 0 0 120px;
  width: 120px !important;
}

.wt-grow {
  flex: 1;
  min-width: 0;
}

.wt-case {
  padding: 10px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
}

.wt-case__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
  font-size: 13px;
  font-weight: 600;
  color: var(--at-ink);
}

.wt-case__then {
  padding-top: 10px;
  margin-top: 10px;
  border-top: 1px dashed var(--at-line);
}
</style>
