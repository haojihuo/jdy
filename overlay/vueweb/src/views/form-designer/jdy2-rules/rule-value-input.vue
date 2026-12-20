<script setup lang="ts">
import { computed } from 'vue';
import type { FormRuleField, FormRuleOp } from '@/service/api/jdy2-form-rules';

/** 表单校验规则（Z2）：条件里的比较值。选项字段给下拉，in / not_in 多选；为空 / 不为空时不需要值 */
defineOptions({ name: 'Jdy2RuleValueInput' });

type Val = string | number | Array<string | number> | null | undefined;

const props = defineProps<{ field?: FormRuleField; op?: FormRuleOp | string; options?: Array<{ label: string; value: string }> }>();
const model = defineModel<Val>();

const multiple = computed(() => props.op === 'in' || props.op === 'not_in');
const hidden = computed(() => props.op === 'empty' || props.op === 'not_empty');
const opts = computed(() => props.options ?? props.field?.options ?? []);

const listValue = computed<Array<string | number>>({
  get: () => (Array.isArray(model.value) ? model.value : model.value === null || model.value === undefined || model.value === '' ? [] : [model.value]),
  set: v => {
    model.value = v;
  },
});

const scalarValue = computed<string>({
  get: () => (Array.isArray(model.value) ? String(model.value[0] ?? '') : model.value === null || model.value === undefined ? '' : String(model.value)),
  set: v => {
    model.value = v;
  },
});
</script>

<template>
  <template v-if="!hidden">
    <ElSelect
      v-if="multiple"
      v-model="listValue"
      multiple
      filterable
      allow-create
      default-first-option
      :reserve-keyword="false"
      placeholder="输入或选择，可多个"
      class="w-full"
    >
      <ElOption v-for="o in opts" :key="o.value" :label="o.label" :value="o.value" />
    </ElSelect>
    <ElSelect v-else-if="opts.length" v-model="scalarValue" filterable allow-create default-first-option placeholder="选择或输入" class="w-full">
      <ElOption v-for="o in opts" :key="o.value" :label="o.label" :value="o.value" />
    </ElSelect>
    <ElInput v-else v-model="scalarValue" maxlength="500" placeholder="比较值" />
  </template>
</template>
