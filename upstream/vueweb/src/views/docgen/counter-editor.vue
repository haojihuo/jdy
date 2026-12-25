<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { Delete, Plus } from '@element-plus/icons-vue';
import { CounterError, type CounterMeta, type CounterRule, saveCounterRule } from '@/service/api/counters';
import { fetchFormShares } from '@/service/api/jdy2-form-share';
import { OP_TEXT, isNumericField, opNeedsValue, opsForType } from './automation-text';
import {
  type ConditionForm,
  type CounterForm,
  type LineForm,
  canTell,
  checkAmounts,
  checkLimits,
  checkTargets,
  checkWhere,
  configOf,
  emptyLimit,
  emptyLine,
  formFromRule,
  formSentence,
  limitFrom,
  limitsOf,
  lineText,
  numberKey,
  numberOf,
  refsOf,
  scopeOf,
  tableKey,
  targetOf,
  usedNumbers,
} from './counter-form';
import { counterExample, voidChoice } from './counter-text';
import './counter.scss';

defineOptions({ name: 'DocgenCounterEditor' });

/** 一条自动加减规则：什么时候 → 加还是减 → 改哪个数 → 不够时怎么办。右侧随时复述，并举带数字的例子。 */
const props = defineProps<{
  systemId: number;
  columnId: number;
  columnName: string;
  rule: CounterRule | null;
  meta: CounterMeta;
}>();

const emit = defineEmits<{ saved: [rule: CounterRule]; enable: [rule: CounterRule] }>();

const STEPS = ['什么时候', '加还是减', '改哪个数', '不够时'];
const LAST = STEPS.length - 1;
const step = ref(0);
const reached = ref(props.rule ? LAST : 0);
const errors = ref<string[]>([]);
const saving = ref(false);
/** 能用的外部分享链接有几个；外面的人填这张表单会被拦 */
const shares = ref(0);
const voidDismissed = ref(false);

function initial(): CounterForm {
  if (props.rule) return formFromRule(props.rule, props.meta);
  // 有明细、明细里又有「选择数据」的，多半是按行算
  const each = props.meta.scopes.find((s) => s.each !== 'root' && s.refs.length && s.amounts.length)?.each ?? 'root';
  return { name: '', named: false, each, where: [], lines: [emptyLine()], limits: {}, tell: false };
}
const form = reactive<CounterForm>(initial());

const scope = computed(() => scopeOf(props.meta, form.each));
const refs = computed(() => refsOf(props.meta, form.each));
const targets = computed(() => props.meta.targets.filter((t) => refs.value.some((r) => tableKey(r) === tableKey(t))));
const numbers = computed(() => usedNumbers(form, props.meta));
const sentence = computed(() => formSentence(form, props.meta, props.columnName));
const examples = computed(() =>
  form.lines.map((l) => {
    const limit = form.limits[numberKey(l)];
    return counterExample(lineText(props.meta, form.each, l), limit ? { min: limit.min, exceed: limit.exceed, tell: form.tell } : null);
  }),
);
const voided = computed(() => voidChoice(props.meta.conditions));
const askVoid = computed(() => Boolean(voided.value) && !voidDismissed.value && !form.where.some((w) => w.field === voided.value?.field.id));

fetchFormShares(props.systemId, props.columnId)
  .then((items) => {
    shares.value = items.filter((i) => i.status === 'active').length;
  })
  .catch(() => undefined);

// ---------- 联动：能替人选的先选上 ----------

/** 只有一张表能选就选它；按行算时，行里自己指着的那张优先 */
function defaultTarget(): string {
  const own = new Set((scope.value?.refs ?? []).map(tableKey));
  const fit = targets.value.map(tableKey);
  const first = fit.length === 1 ? fit : fit.filter((k) => own.has(k));
  return first.length === 1 ? first[0] : '';
}

function fillLine(line: LineForm) {
  const amounts = scope.value?.amounts ?? [];
  if (!amounts.some((a) => a.id === line.amountField)) line.amountField = amounts.length === 1 ? amounts[0].id : '';
  if (!targets.value.some((t) => tableKey(t) === line.target)) line.target = defaultTarget();
  fillTarget(line);
}

function fillTarget(line: LineForm) {
  const fit = refs.value.filter((r) => tableKey(r) === line.target);
  if (!fit.some((r) => r.field === line.ref)) line.ref = fit[0]?.field ?? '';
  const usable = (targetOf(props.meta, line.target)?.numbers ?? []).filter((n) => !n.blocked);
  if (!numberOf(props.meta, line)) line.number = usable.length === 1 ? usable[0].id : '';
  fillLimit(line);
}

/** 这个数已经有规则在管的，沿用它现在的上下限 */
function fillLimit(line: LineForm) {
  const number = numberOf(props.meta, line);
  if (number && !form.limits[numberKey(line)]) form.limits[numberKey(line)] = number.limit ? limitFrom(number.limit) : emptyLimit();
}

function onEachChange() {
  form.lines.forEach((l) => {
    l.ref = '';
    fillLine(l);
  });
}

function addLine() {
  // 多半是「这边减、那边加」：方向反过来，数量沿用
  const last = form.lines[form.lines.length - 1];
  const line: LineForm = { ...emptyLine(), sign: last.sign === '-' ? '+' : '-', amountKind: last.amountKind, amountField: last.amountField, amountConst: last.amountConst };
  form.lines.push(line);
  fillLine(line);
  // 同一张表有几个「选择数据」能找：先选前面没用过的，免得这边减、那边加落到同一条上
  const spare = refs.value.find((r) => tableKey(r) === line.target && !form.lines.some((l) => l !== line && l.ref === r.field));
  if (spare) line.ref = spare.field;
}

function excludeVoid() {
  if (voided.value) form.where.push({ field: voided.value.field.id, op: 'ne', value: voided.value.option });
}

/** 单子上的数量和要改的数并排给人看：系统不认单位，也不换算 */
function unitPair(line: LineForm): { from: string; to: string } | null {
  const { amountLabel, number, target } = lineText(props.meta, form.each, line);
  return amountLabel && number ? { from: amountLabel, to: `${target} · ${number}` } : null;
}

const fieldOf = (id: string) => props.meta.conditions.find((f) => f.id === id);

function onConditionField(row: ConditionForm) {
  const ops = opsForType(fieldOf(row.field)?.type ?? '');
  if (!row.op || !ops.includes(row.op)) row.op = ops[0];
  row.value = '';
}

const autoName = computed(() => {
  const l = lineText(props.meta, form.each, form.lines[0]);
  return `${props.columnName}${l.sign === '-' ? '减' : '加'}${l.target}${l.number}`.slice(0, 60);
});
watch(
  autoName,
  (name) => {
    if (!form.named) form.name = name;
  },
  { immediate: true },
);

if (!props.rule) form.lines.forEach(fillLine);

// ---------- 走步 ----------

const CHECKS = [checkWhere, checkAmounts, checkTargets, checkLimits];

function go(to: number) {
  if (to > step.value) {
    for (let i = step.value; i < to; i += 1) {
      const found = CHECKS[i](form, props.meta);
      if (found.length) {
        step.value = i;
        errors.value = found;
        return;
      }
    }
  }
  errors.value = [];
  step.value = to;
  reached.value = Math.max(reached.value, to);
}

async function agreeShare(): Promise<boolean> {
  if (!shares.value) return true;
  try {
    await ElMessageBox.confirm(
      `「${props.columnName}」有 ${shares.value} 个还能用的分享链接。规则启用后，外面的人通过链接填的单子会提交不了。要收外部填写的，请另建一张表单。`,
      '外部填写会被拦住',
      { type: 'warning', confirmButtonText: '知道了，继续', cancelButtonText: '先不保存' },
    );
    return true;
  } catch {
    return false;
  }
}

async function save(then?: 'enable') {
  if (saving.value) return;
  for (let i = 0; i < CHECKS.length; i += 1) {
    const found = CHECKS[i](form, props.meta);
    if (found.length) {
      step.value = i;
      errors.value = found;
      return;
    }
  }
  if (!(await agreeShare())) return;
  saving.value = true;
  errors.value = [];
  try {
    const { rule } = await saveCounterRule(props.rule?.id ?? null, {
      system_id: props.systemId,
      column_id: props.columnId,
      name: form.name.trim(),
      config: configOf(form, props.meta),
      limits: limitsOf(form, props.meta),
      ...(props.rule ? { version: props.rule.version } : {}),
    });
    // 换了要改的数：新的数还没有起点，后端会让规则先停在未启用
    const stopped = props.rule?.status === 'enabled' && rule.status !== 'enabled';
    if (stopped) ElMessage({ type: 'warning', message: '已保存。换了要改的数，规则先停在「未启用」，新提交的单子不计数。请确认从哪个数开始，再启用。', duration: 8000, showClose: true });
    else ElMessage.success(rule.status === 'enabled' ? '已保存，新提交的单子按新规则算；以前算过的不重算' : '已保存');
    if (then === 'enable' || stopped) emit('enable', rule);
    else emit('saved', rule);
  } catch (e) {
    errors.value = e instanceof CounterError && e.details.length ? e.details : [e instanceof Error ? e.message : '没有保存，请稍后再试'];
  } finally {
    saving.value = false;
  }
}

defineExpose({ step, last: LAST, saving, save, next: () => go(step.value + 1), prev: () => go(step.value - 1) });
</script>

<template>
  <div class="dg-editor dc-editor">
    <div class="dc-editor__main">
      <ol class="dg-steps" aria-label="设置步骤">
        <li v-for="(name, i) in STEPS" :key="name">
          <button type="button" class="dg-steps__item" :class="{ 'is-now': i === step, 'is-done': i < step }" :disabled="i > reached" :aria-current="i === step ? 'step' : undefined" @click="go(i)">
            <span class="dg-steps__no">{{ i + 1 }}</span>
            {{ name }}
          </button>
        </li>
      </ol>
      <ElAlert v-if="errors.length" type="error" show-icon :closable="false" class="dg-block" title="还差一点">
        <ul class="dg-list">
          <li v-for="(msg, i) in errors" :key="i">{{ msg }}</li>
        </ul>
      </ElAlert>

      <!-- 1 什么时候 -->
      <section v-show="step === 0" class="dg-step">
        <h3 class="dg-step__title">「{{ columnName }}」提交时，按什么算？</h3>
        <p class="dg-step__hint">草稿不算。单子改了、删了，系统自己补差额、退回去，不用另外设置。</p>
        <ElAlert v-if="shares" type="warning" show-icon :closable="false" class="dg-block" :title="`这张表单有 ${shares} 个还能用的分享链接`" description="规则启用后，外面的人通过链接填的单子会提交不了。" />
        <ElRadioGroup v-model="form.each" class="dg-choices" @change="onEachChange">
          <ElRadio v-for="s in meta.scopes" :key="s.each" :value="s.each" border class="dg-choice" :class="{ 'is-on': form.each === s.each }">
            <span class="dg-choice__title">{{ s.each === 'root' ? '整张单算一次' : `「${s.label}」每一行算一次` }}</span>
            <span class="dg-choice__note">{{ s.each === 'root' ? '一张单只改一条' : '一张单里有几行，就改几条' }}</span>
          </ElRadio>
        </ElRadioGroup>
        <h4 class="dc-sub">每一张都算，还是满足条件才算？</h4>
        <ElAlert v-if="askVoid && voided" type="warning" show-icon :closable="false" class="dg-block" :title="`「${voided.field.label}」里有「${voided.option}」，要不要排除？`">
          排除以后，单子改成「{{ voided.option }}」就自动退回；不排除的话，仍然算数。
          <div>
            <ElButton size="small" type="primary" @click="excludeVoid">排除「{{ voided.option }}」的单子</ElButton>
            <ElButton size="small" @click="voidDismissed = true">不用，都算</ElButton>
          </div>
        </ElAlert>
        <div v-if="form.where.length" class="dg-conditions">
          <div v-for="(row, i) in form.where" :key="i" class="dg-conditions__row">
            <ElSelect v-model="row.field" filterable placeholder="选一个字段" class="dg-conditions__field" @change="onConditionField(row)">
              <ElOption v-for="f in meta.conditions" :key="f.id" :value="f.id" :label="f.label" />
            </ElSelect>
            <ElSelect v-model="row.op" placeholder="怎么比" class="dg-conditions__op" :disabled="!row.field">
              <ElOption v-for="op in opsForType(fieldOf(row.field)?.type ?? '')" :key="op" :value="op" :label="OP_TEXT[op]" />
            </ElSelect>
            <ElSelect v-if="opNeedsValue(row.op) && fieldOf(row.field)?.options?.length" v-model="row.value" placeholder="选一个选项" class="dg-conditions__value">
              <ElOption v-for="o in fieldOf(row.field)!.options!" :key="o" :value="o" :label="o" />
            </ElSelect>
            <ElInput v-else-if="opNeedsValue(row.op)" v-model="row.value" maxlength="200" :placeholder="isNumericField(fieldOf(row.field)?.type ?? '') ? '填一个数字' : '要比的内容'" class="dg-conditions__value" />
            <span v-else class="dg-conditions__value" />
            <ElButton link :icon="Delete" aria-label="删除这个条件" title="删除这个条件" @click="form.where.splice(i, 1)" />
          </div>
        </div>
        <p v-else class="dg-empty-line">现在没有条件：每一张都算。</p>
        <ElButton :icon="Plus" :disabled="form.where.length >= 10" class="dg-add" @click="form.where.push({ field: '', op: '', value: '' })">加一个条件</ElButton>
      </section>

      <!-- 2 加还是减 -->
      <section v-show="step === 1" class="dg-step">
        <h3 class="dg-step__title">提交后，那个数是减少还是增加？</h3>
        <div v-for="(line, i) in form.lines" :key="i" class="dc-line">
          <div v-if="form.lines.length > 1" class="dc-line__head">
            <strong>第 {{ i + 1 }} 处</strong>
            <ElButton link type="danger" @click="form.lines.splice(i, 1)">去掉这一处</ElButton>
          </div>
          <ElRadioGroup v-model="line.sign" class="dc-signs">
            <ElRadioButton value="-">减少</ElRadioButton>
            <ElRadioButton value="+">增加</ElRadioButton>
          </ElRadioGroup>
          <div class="dc-row">
            <ElSelect v-model="line.amountKind" class="dc-row__kind" aria-label="数量从哪里来">
              <ElOption value="field" label="按单子上填的" />
              <ElOption value="const" label="固定的数" />
            </ElSelect>
            <ElSelect v-if="line.amountKind === 'field'" v-model="line.amountField" filterable placeholder="选数量字段" class="dc-row__value">
              <ElOption v-for="a in scope?.amounts ?? []" :key="a.id" :value="a.id" :label="a.label" />
            </ElSelect>
            <ElInput v-else v-model="line.amountConst" inputmode="decimal" class="dc-row__value" aria-label="固定的数" />
          </div>
          <p v-if="line.amountKind === 'field' && !scope?.amounts.length" class="dg-warn-text">这里没有能用的数字字段。请先在表单里加一个「数字」字段，或者改用固定的数。</p>
        </div>
        <ElButton v-if="form.lines.length < meta.max_lines" :icon="Plus" class="dg-add" @click="addLine">再改一处</ElButton>
        <p class="dg-field-note">比如从一处挪到另一处：这边减、那边加，两处一起成功或者一起不算。</p>
      </section>

      <!-- 3 改哪个数 -->
      <section v-show="step === 2" class="dg-step">
        <h3 class="dg-step__title">改哪张表的哪个数？怎么找到那一条？</h3>
        <ElAlert
          v-if="!targets.length"
          type="warning"
          show-icon
          :closable="false"
          class="dg-block"
          title="现在还找不到要改的那一条"
          :description="`请先给「${columnName}」加一个只能选一条的「选择数据」字段，让填表的人选要改的是哪一条，发布以后再回来。能多选的不能用。`"
        />
        <div v-for="(line, i) in targets.length ? form.lines : []" :key="i" class="dc-line">
          <strong v-if="form.lines.length > 1" class="dc-line__head">第 {{ i + 1 }} 处：{{ line.sign === '-' ? '减少' : '增加' }}</strong>
          <ElForm label-width="96px" label-position="left" class="dg-form" @submit.prevent>
            <ElFormItem label="哪张表">
              <ElSelect v-model="line.target" filterable placeholder="选要改的表" class="dg-select-wide" @change="fillTarget(line)">
                <ElOption v-for="t in targets" :key="tableKey(t)" :value="tableKey(t)" :label="t.name" />
              </ElSelect>
            </ElFormItem>
            <ElFormItem label="哪个数">
              <ElSelect v-model="line.number" filterable placeholder="选要改的数" class="dg-select-wide" :disabled="!line.target" @change="fillLimit(line)">
                <ElOption v-for="n in targetOf(meta, line.target)?.numbers ?? []" :key="n.id" :value="n.id" :label="n.label" :disabled="!!n.blocked">
                  <span>{{ n.label }}</span>
                  <span v-if="n.blocked" class="dg-option-note">{{ n.blocked }}</span>
                </ElOption>
              </ElSelect>
              <p v-if="unitPair(line)" class="dc-unit">
                <span>单子上：<strong>{{ unitPair(line)!.from }}</strong></span>
                <span>要改的数：<strong>{{ unitPair(line)!.to }}</strong></span>
                <span class="dg-warn-text">请确认两边单位一样，系统不换算。单位不同的，先在单子上加一个「折合数量」公式字段，再选它。</span>
              </p>
              <p v-if="numberOf(meta, line)" class="dg-field-note">启用后，这个数只由规则来改，不能再手工填；要改请用「校正」，会留记录。</p>
            </ElFormItem>
            <ElFormItem label="怎么找到">
              <ElSelect v-model="line.ref" placeholder="选靠哪个字段" class="dg-select-wide" :disabled="!line.target">
                <ElOption v-for="r in refs.filter((x) => tableKey(x) === line.target)" :key="r.field" :value="r.field" :label="r.label" />
              </ElSelect>
              <p class="dg-field-note">填单的人在这个字段里选了哪一条，就改哪一条。</p>
            </ElFormItem>
          </ElForm>
        </div>
      </section>

      <!-- 4 不够时 -->
      <section v-show="step === 3" class="dg-step">
        <h3 class="dg-step__title">不够、或者超了，怎么办？</h3>
        <div v-for="n in numbers" :key="n.key" class="dc-line">
          <strong class="dc-line__head">「{{ n.table }}」的「{{ n.label }}」</strong>
          <p v-if="n.number.limit" class="dg-warn-text">这个数已经有规则在管，上下限是共用的：在这里改，那些规则也跟着变。</p>
          <template v-if="form.limits[n.key]">
            <ElRadioGroup v-model="form.limits[n.key].exceed" class="dg-choices">
              <ElRadio value="block" border class="dg-choice" :class="{ 'is-on': form.limits[n.key].exceed === 'block' }">
                <span class="dg-choice__title">不让提交</span>
                <span class="dg-choice__note">告诉填表人哪一项不够，填的内容不丢</span>
              </ElRadio>
              <ElRadio value="warn" border class="dg-choice" :class="{ 'is-on': form.limits[n.key].exceed === 'warn' }">
                <span class="dg-choice__title">照常提交，提醒管理员</span>
                <span class="dg-choice__note">数可以变成负的，记录里会标出来</span>
              </ElRadio>
              <ElRadio value="none" border class="dg-choice" :class="{ 'is-on': form.limits[n.key].exceed === 'none' }">
                <span class="dg-choice__title">不管</span>
                <span class="dg-choice__note">没有上下限，只是累计</span>
              </ElRadio>
            </ElRadioGroup>
            <div v-if="form.limits[n.key].exceed !== 'none'" class="dc-limits">
              <label>最低不能低于<ElInput v-model="form.limits[n.key].min" inputmode="decimal" placeholder="不限" /></label>
              <label>最高不能超过<ElInput v-model="form.limits[n.key].max" inputmode="decimal" placeholder="不限" /></label>
            </div>
          </template>
        </div>
        <div v-if="canTell(form, meta)" class="dc-line dc-tell">
          <label class="dc-tell__head">告诉填表人还剩多少<ElSwitch v-model="form.tell" aria-label="告诉填表人还剩多少" /></label>
          <p class="dg-field-note">填表人可能没有这张表的查看权限。关着时只说哪一项不够；打开后，会说填表人选的那一条还剩多少、差多少，别的不说。</p>
        </div>
        <ElForm label-width="96px" label-position="left" class="dg-form" @submit.prevent>
          <ElFormItem label="规则名称">
            <ElInput v-model="form.name" maxlength="60" class="dg-select-wide" @input="form.named = true" />
          </ElFormItem>
        </ElForm>
      </section>
    </div>

    <aside class="dc-preview" aria-live="polite">
      <h4 class="dc-preview__title">这条规则的意思</h4>
      <p class="dg-recap">{{ sentence }}</p>
      <template v-if="examples.some((e) => e.length)">
        <h4 class="dc-preview__title">举个例子</h4>
        <template v-for="(list, i) in examples" :key="i">
          <p v-if="examples.length > 1 && list.length" class="dg-field-note">第 {{ i + 1 }} 处</p>
          <ul class="dc-preview__list">
            <li v-for="(t, k) in list" :key="k">{{ t }}</li>
          </ul>
        </template>
      </template>
    </aside>
  </div>
</template>
