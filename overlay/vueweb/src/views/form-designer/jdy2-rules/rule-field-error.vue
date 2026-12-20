<script setup lang="ts">
import { computed, inject, watch } from 'vue';
import { RUNTIME_SCOPE_KEY } from '@/views/form-designer/modules/runtime/context';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { clearFieldRuleViolation, ruleScopeKey, ruleViolationsFor } from './violation-store';

/** 表单校验规则（Z2）：字段下方显示服务端规则错误；字段值一改就清掉这条提示 */
defineOptions({ name: 'Jdy2RuleFieldError' });

const props = defineProps<{ field: FieldSchema; value?: unknown }>();

const scope = inject(RUNTIME_SCOPE_KEY, undefined);
const key = computed(() => ruleScopeKey(scope?.systemId, scope?.columnId));
const messages = computed(() => {
  const code = props.field.code;
  if (!code) return [];
  return ruleViolationsFor(key.value)
    .filter(e => e.field === code)
    .map(e => e.message);
});

watch(
  () => props.value,
  () => {
    if (messages.value.length && props.field.code) clearFieldRuleViolation(props.field.code);
  },
  { deep: true },
);
</script>

<template>
  <div v-if="messages.length" class="jdy2-rule-field-error" role="alert">
    <div v-for="(m, i) in messages" :key="i">{{ m }}</div>
  </div>
</template>

<style scoped>
.jdy2-rule-field-error {
  width: 100%;
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-color-danger);
}
</style>
