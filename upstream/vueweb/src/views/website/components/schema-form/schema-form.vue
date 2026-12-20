<script setup lang="ts">
import { computed } from 'vue';
import type { JsonSchema } from '@/service/api/website';
import type { PageTreeNode } from '../website-view';
import SchemaField from './schema-field.vue';
import { orderedKeys, resolveSchema } from './schema-utils';

/**
 * 企业官网 S3：区块参数表单 —— 完全由区块 schema.json 生成，不为任何区块手写表单（契约 S3）。
 * value 是编辑器里区块 props 的响应式草稿，字段直接改它；任何改动 emit('change')。
 * errors：{ 'items.0.title': '必填' }（前端预校验 + 服务端 422 映射过来的都放这里）。
 */
defineOptions({ name: 'WebsiteSchemaForm' });

const props = defineProps<{
  schema: JsonSchema;
  value: Record<string, unknown>;
  pages: PageTreeNode[];
  errors: Record<string, string>;
}>();

const emit = defineEmits<{ change: [] }>();

const root = computed(() => resolveSchema(props.schema, props.schema));
const keys = computed(() => orderedKeys(root.value));
const unmapped = computed(() => Object.keys(props.errors).filter((p) => !p.includes('.') && !keys.value.includes(p)));
</script>

<template>
  <div class="wsf">
    <p v-if="keys.length === 0" class="wsf-empty">这个区块没有可调的参数</p>
    <SchemaField
      v-for="k in keys"
      :key="k"
      :schema="root.properties![k]"
      :root="root"
      :owner="props.value"
      :name="k"
      :path="k"
      :pages="props.pages"
      :errors="props.errors"
      :required="(root.required || []).includes(k)"
      @change="emit('change')"
    />
    <p v-for="p in unmapped" :key="p" class="wsf-error">{{ p }}：{{ props.errors[p] }}</p>
  </div>
</template>

<style scoped lang="scss">
.wsf-empty {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.wsf-error {
  font-size: 12px;
  color: var(--el-color-danger);
}
</style>
