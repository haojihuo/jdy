<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElTabPane, ElTable, ElTableColumn, ElTabs, ElTag } from 'element-plus';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import { formFieldRows, normalizeFormSchema } from '../definition-normalize';

/**
 * 只读表单定义：复用上游 FormRuntime，mode="view"（全局只读，提交 / 暂存按钮不渲染：resolveFormRuntimeActions），
 * 不传 scope（不按客户企业去拉关联数据，也就不会碰客户的业务记录），model 为空对象（不展示任何记录正文）。
 * 另给一份字段表，FormRuntime 渲染不了的字段也能看清定义。
 */
defineOptions({ name: 'CustomerCenterReadonlyFormView' });

const props = defineProps<{ payload: unknown }>();

const schema = computed(() => normalizeFormSchema(props.payload));
const rows = computed(() => formFieldRows(schema.value));
const model = ref<Record<string, unknown>>({});
const tab = ref<'preview' | 'fields'>('preview');
</script>

<template>
  <ElTabs v-model="tab" class="cc-readonly-form">
    <ElTabPane label="表单预览（只读）" name="preview">
      <div class="cc-readonly-form__canvas" data-readonly-viewer="form">
        <FormRuntime v-if="schema.fieldSchema.length" v-model="model" :schema="schema" mode="view" />
        <div v-else class="cc-muted p-20px">该表单还没有字段</div>
      </div>
    </ElTabPane>
    <ElTabPane :label="`字段表（${rows.length}）`" name="fields">
      <ElTable :data="rows" border size="small" row-key="id">
        <ElTableColumn label="字段" min-width="180">
          <template #default="{ row }">
            <span :style="{ paddingLeft: `${row.depth * 18}px` }">{{ row.depth ? '└ ' : '' }}{{ row.label }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="类型" prop="typeLabel" width="110" />
        <ElTableColumn label="编码" prop="code" width="110" />
        <ElTableColumn label="属性" min-width="160">
          <template #default="{ row }">
            <ElTag v-if="row.required" size="small" type="danger" effect="plain" class="mr-4px">必填</ElTag>
            <ElTag v-if="row.readonly" size="small" type="info" effect="plain" class="mr-4px">只读</ElTag>
            <ElTag v-if="!row.visible" size="small" type="warning" effect="plain" class="mr-4px">隐藏</ElTag>
            <span v-if="row.optionCount !== null" class="cc-muted">{{ row.optionCount }} 个选项</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="所属" width="120">
          <template #default="{ row }">{{ row.parentLabel || '-' }}</template>
        </ElTableColumn>
      </ElTable>
    </ElTabPane>
  </ElTabs>
</template>

<style scoped lang="scss">
.cc-readonly-form__canvas {
  padding: 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}
</style>
