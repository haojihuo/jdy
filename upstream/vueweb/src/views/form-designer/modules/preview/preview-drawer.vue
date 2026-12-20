<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import type { FormSchema } from '../../types/schema';
import { applyCustomDefaultsToModel } from '../../utils/default-value-runtime-utils';
import { applyDefaultFormulasToSchemaModel } from '../../utils/default-value-formula-runtime';
import { inflateFields } from '../../utils/schema-state';
import FormRuntime from '../runtime/form-runtime.vue';

const visible = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    schema: FormSchema;
    /** CUBE 运行态：与栏目预览一致，去掉字段块外壳 */
    runtimeBare?: boolean;
  }>(),
  {
    runtimeBare: false,
  },
);

const previewFields = computed(() => inflateFields(props.schema.fieldSchema || []));

const previewModel = reactive<Record<string, unknown>>({});

/** FormRuntime 按字段更新时会 emit 新对象；合并回同一 reactive。 */
const previewModelBinding = computed<Record<string, unknown>>({
  get: () => previewModel,
  set: (value) => {
    for (const key of Object.keys(previewModel)) {
      Reflect.deleteProperty(previewModel, key);
    }
    Object.assign(previewModel, value);
  },
});

watch(visible, (open) => {
  if (!open) return;
  for (const k of Object.keys({ ...previewModel })) Reflect.deleteProperty(previewModel, k);
  applyCustomDefaultsToModel(previewFields.value, previewModel);
  applyDefaultFormulasToSchemaModel(previewFields.value, previewModel);
});
</script>

<template>
  <ElDrawer v-model="visible" title="表单预览" size="45%">
    <div class="preview-drawer cube-form-preview-chrome">
      <ElEmpty v-if="!previewFields.length" description="暂无控件，无法预览" />
      <div v-else class="preview-canvas-shell cube-form-preview-shell">
        <div class="preview-canvas-wrap">
          <div class="preview-canvas cube-form-preview-canvas">
            <FormRuntime v-model="previewModelBinding" :schema="schema" mode="preview" />
          </div>
        </div>
      </div>
    </div>
  </ElDrawer>
</template>

<style scoped lang="scss">
.preview-drawer {
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 0;
  margin: -12px -16px 0;
  padding: 12px 16px 16px;
}

.preview-canvas-shell {
  flex: 1 1 auto;
  min-height: 0;
}

.preview-canvas-wrap {
  overflow: auto;
  max-height: calc(100vh - 240px);
}

.preview-canvas {
  min-width: 0;
}
</style>
