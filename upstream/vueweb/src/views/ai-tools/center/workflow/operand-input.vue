<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElInput, ElInputNumber, ElOption, ElSelect } from 'element-plus';
import type { AiParamSpec, AiWfOperand } from '@/service/api/ai-tools';
import VarSelect from './var-select.vue';
import { type WfVarGroup, constText, isConstOperand, isRefOperand, isTodayOperand, parseConstText } from './model';

/**
 * 「值从哪来」：上游变量 / 固定值 / 今天加减几天，三选一。
 * 固定值像数的存成数，其余存文字；asList 时按顿号、逗号拆成多个（给「属于 / 不属于」用）。
 */

defineOptions({ name: 'WfOperandInput' });

type Kind = 'ref' | 'const' | 'today';

const props = withDefaults(
  defineProps<{
    modelValue: AiWfOperand | null | undefined;
    groups: WfVarGroup[];
    kinds?: Kind[];
    asList?: boolean;
    /** 固定值的候选（左边是选项类变量时，把它的选项列出来直接挑） */
    options?: string[];
    accept?: (spec: AiParamSpec) => boolean;
    placeholder?: string;
    ariaLabel?: string;
  }>(),
  { kinds: () => ['ref', 'const', 'today'], asList: false, options: undefined, accept: undefined, placeholder: '填写固定值', ariaLabel: '值' },
);

const emit = defineEmits<{
  (e: 'update:modelValue', v: AiWfOperand | null): void;
}>();

const KIND_LABELS: Record<Kind, string> = { ref: '变量', const: '固定值', today: '今天' };

function kindOf(op: AiWfOperand | null | undefined): Kind | null {
  if (isRefOperand(op)) return 'ref';
  if (isTodayOperand(op)) return 'today';
  return isConstOperand(op) ? 'const' : null;
}

// 还没填的时候停在哪一种上：记在组件里，不往数据里写空壳
const picked = ref<Kind>(kindOf(props.modelValue) ?? props.kinds[0]);
const kind = computed<Kind>(() => kindOf(props.modelValue) ?? picked.value);

function setKind(k: Kind) {
  picked.value = k;
  if (k === 'today') emit('update:modelValue', { today: 0 });
  else emit('update:modelValue', null);
}

// ---- 固定值 ----
const constValue = computed(() => (isConstOperand(props.modelValue) ? props.modelValue.const : undefined));
const text = ref(constText(constValue.value));

// 外面换了值才回填输入框；自己正在打的字（比如「1.50」）不被规整后的值顶掉
watch(constValue, (v) => {
  if (JSON.stringify(parseConstText(text.value, props.asList)) !== JSON.stringify(v ?? (props.asList ? [] : ''))) text.value = constText(v);
});

function onText(v: string) {
  text.value = v;
  const parsed = parseConstText(v, props.asList);
  const blank = parsed === '' || (Array.isArray(parsed) && !parsed.length);
  emit('update:modelValue', blank ? null : { const: parsed });
}

const choice = computed<string | string[]>(() => {
  const v = constValue.value;
  if (props.asList) return Array.isArray(v) ? v.map(String) : [];
  return v === null || v === undefined ? '' : String(v);
});

function onChoice(v: string | string[] | undefined) {
  const blank = v === undefined || v === '' || (Array.isArray(v) && !v.length);
  emit('update:modelValue', blank ? null : { const: v });
}

// ---- 今天 ± N 天 ----
const offset = computed(() => (isTodayOperand(props.modelValue) ? props.modelValue.today : 0));

function onOffset(v: number | undefined | null) {
  emit('update:modelValue', { today: Math.round(v ?? 0) });
}
</script>

<template>
  <div class="wf-op">
    <ElSelect v-if="kinds.length > 1" :model-value="kind" class="wf-op__kind" :aria-label="`${ariaLabel}的来源类型`" @update:model-value="setKind">
      <ElOption v-for="k in kinds" :key="k" :value="k" :label="KIND_LABELS[k]" />
    </ElSelect>

    <VarSelect
      v-if="kind === 'ref'"
      :model-value="isRefOperand(modelValue) ? modelValue : ''"
      :groups="groups"
      :accept="accept"
      :aria-label="ariaLabel"
      class="wf-op__value"
      @update:model-value="(v: string) => emit('update:modelValue', v || null)"
    />

    <template v-else-if="kind === 'const'">
      <ElSelect
        v-if="options?.length"
        :model-value="choice"
        :multiple="asList"
        filterable
        allow-create
        default-first-option
        clearable
        :placeholder="asList ? '选一个或多个' : '选择或输入'"
        :aria-label="ariaLabel"
        class="wf-op__value"
        @update:model-value="onChoice"
      >
        <ElOption v-for="o in options" :key="o" :value="o" :label="o" />
      </ElSelect>
      <ElInput v-else :model-value="text" :placeholder="asList ? '多个值用顿号隔开' : placeholder" :aria-label="ariaLabel" class="wf-op__value" @update:model-value="onText" />
    </template>

    <div v-else class="wf-op__today">
      <span>加</span>
      <ElInputNumber :model-value="offset" :min="-36500" :max="36500" :step="1" controls-position="right" :aria-label="`${ariaLabel}：今天加几天`" @update:model-value="onOffset" />
      <span>天</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.wf-op {
  display: flex;
  gap: 8px;
  align-items: center;
  min-width: 0;
}

.wf-op__kind {
  flex: 0 0 92px;
  width: 92px;
}

.wf-op__value {
  flex: 1;
  min-width: 0;
}

.wf-op__today {
  display: flex;
  flex: 1;
  gap: 8px;
  align-items: center;
  min-width: 0;
  font-size: 13px;
  color: var(--at-muted);

  .el-input-number {
    flex: 1;
    min-width: 0;
    max-width: 132px;
  }
}
</style>
