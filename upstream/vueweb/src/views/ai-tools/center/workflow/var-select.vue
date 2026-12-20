<script setup lang="ts">
import { computed } from 'vue';
import { ElOption, ElOptionGroup, ElSelect } from 'element-plus';
import type { AiParamSpec } from '@/service/api/ai-tools';
import { PARAM_TYPE_META_MAP } from '../param-types';
import type { WfVarGroup } from './model';

/**
 * 选一个上游变量。选项按节点分组（「工具的输入」在最前）；存的是「节点id.变量名」。
 * 当前值在选项里找不到（节点删了、变量改名了）时照样显示出来并标红，让人知道要重选。
 */

defineOptions({ name: 'WfVarSelect' });

const props = withDefaults(
  defineProps<{
    modelValue: string | null | undefined;
    groups: WfVarGroup[];
    placeholder?: string;
    /** 只列出满足条件的变量（例如只要图片、只要明细表） */
    accept?: (spec: AiParamSpec) => boolean;
    clearable?: boolean;
    ariaLabel?: string;
  }>(),
  { placeholder: '选择变量', accept: undefined, clearable: false, ariaLabel: undefined },
);

const emit = defineEmits<{
  (e: 'update:modelValue', v: string): void;
  (e: 'pick', v: string, spec: AiParamSpec): void;
}>();

const shown = computed(() => {
  const { accept } = props;
  return props.groups.map((g) => ({ ...g, vars: accept ? g.vars.filter((v) => accept(v.spec)) : g.vars })).filter((g) => g.vars.length);
});

const value = computed(() => props.modelValue ?? '');
const stale = computed(() => value.value !== '' && !props.groups.some((g) => g.vars.some((v) => v.ref === value.value)));

function optionLabel(g: WfVarGroup, spec: AiParamSpec): string {
  const label = spec.label || spec.key;
  return g.type === 'start' ? label : `${g.title} · ${label}`;
}

function onChange(v: string | undefined) {
  const ref = v ?? '';
  emit('update:modelValue', ref);
  const hit = props.groups.flatMap((g) => g.vars).find((x) => x.ref === ref);
  if (hit) emit('pick', ref, hit.spec);
}
</script>

<template>
  <ElSelect
    :model-value="value"
    filterable
    :clearable="clearable"
    :placeholder="placeholder"
    :aria-label="ariaLabel ?? placeholder"
    class="wf-var"
    :class="{ 'is-stale': stale }"
    no-data-text="上游还没有可用的变量"
    no-match-text="没有匹配的变量"
    @update:model-value="onChange"
  >
    <ElOption v-if="stale" :value="value" :label="`已失效：${value}`" disabled />
    <ElOptionGroup v-for="g in shown" :key="`${g.nodeId}:${g.title}`" :label="g.title">
      <ElOption v-for="v in g.vars" :key="v.ref" :value="v.ref" :label="optionLabel(g, v.spec)">
        <span class="wf-var__opt">
          <span class="wf-var__name">{{ v.spec.label || v.spec.key }}</span>
          <span class="wf-var__type">{{ PARAM_TYPE_META_MAP[v.spec.type]?.label ?? v.spec.type }}</span>
        </span>
      </ElOption>
    </ElOptionGroup>
  </ElSelect>
</template>

<style scoped lang="scss">
.wf-var {
  width: 100%;

  &.is-stale :deep(.el-select__wrapper) {
    box-shadow: 0 0 0 1px var(--el-color-danger) inset;
  }

  &.is-stale :deep(.el-select__selected-item) {
    color: var(--el-color-danger);
  }
}

/* 下拉层挂在 body 上，拿不到小工具后台的变量，这里直接写颜色 */
.wf-var__opt {
  display: flex;
  gap: 16px;
  align-items: center;
  justify-content: space-between;
}

.wf-var__name {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
}

.wf-var__type {
  flex: 0 0 auto;
  font-size: 12px;
  color: #6b7483;
}
</style>
