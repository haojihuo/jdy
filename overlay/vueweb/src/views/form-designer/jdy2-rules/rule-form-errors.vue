<script setup lang="ts">
import { computed, inject, onMounted } from 'vue';
import { RUNTIME_FIELDS_KEY, RUNTIME_SCOPE_KEY } from '@/views/form-designer/modules/runtime/context';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { clearFormRuleViolations, ruleScopeKey, ruleViolationsFor } from './violation-store';

/**
 * 表单校验规则（Z2）：表单顶部显示「不属于某个字段」的规则错误（如记录已锁定），
 * 以及指向当前没有渲染出来的字段（隐藏 / 已删）的错误。表单每次重新挂载（打开弹窗）时清空上一次的错误。
 */
defineOptions({ name: 'Jdy2RuleFormErrors' });

const scope = inject(RUNTIME_SCOPE_KEY, undefined);
const runtimeFields = inject(RUNTIME_FIELDS_KEY, null);
const key = computed(() => ruleScopeKey(scope?.systemId, scope?.columnId));

const renderedCodes = computed(() => {
  const out = new Set<string>();
  const walk = (list: FieldSchema[] | undefined) => {
    for (const f of list ?? []) {
      if (f.code && f.visible !== false) out.add(f.code);
      if (Array.isArray(f.children)) walk(f.children);
    }
  };
  walk(runtimeFields?.value);
  return out;
});

const messages = computed(() =>
  ruleViolationsFor(key.value)
    .filter(e => !e.field || !renderedCodes.value.has(e.field))
    .map(e => e.message),
);

onMounted(() => clearFormRuleViolations());
</script>

<template>
  <ElAlert v-if="messages.length" type="error" :closable="false" show-icon class="jdy2-rule-form-errors">
    <template #title>
      <div v-for="(m, i) in messages" :key="i">{{ m }}</div>
    </template>
  </ElAlert>
</template>

<style scoped>
.jdy2-rule-form-errors {
  margin-bottom: 12px;
}
</style>
