<script setup lang="ts">
import { computed } from 'vue';
import { ComponentPropertiesPanel, FormPropertiesPanel } from '../modules/properties';
import type { CreateFieldAfterFn } from '../modules/properties/property-types';
import type { FieldSchema, FieldSpan, FormSchema } from '../types/schema';

defineOptions({ name: 'DesignerRightPanelShell' });

const props = defineProps<{
  activeTab: 'component' | 'form';
  selectedField: FieldSchema | null;
  isInsideSubform: boolean;
  spanOptions: FieldSpan[];
  allFields: FieldSchema[];
  updateField: (fieldId: string, path: string, value: unknown) => void;
  createFieldAfter?: CreateFieldAfterFn;
  formSchema: FormSchema['formSchema'];
  designerSystemId?: number;
  designerColumnId?: number;
}>();

const emit = defineEmits<{
  'update:activeTab': [value: 'component' | 'form'];
  openFormula: [];
  formTitleBlur: [];
}>();

const activeTabModel = computed({
  get: () => props.activeTab,
  set: (value: 'component' | 'form') => emit('update:activeTab', value),
});
</script>

<template>
  <aside class="form-designer__right">
    <ElTabs v-model="activeTabModel" class="props-tabs fd-designer-tabs" stretch>
      <ElTabPane name="component" label="组件属性">
        <div class="props-form">
          <ComponentPropertiesPanel
            :selected-field="props.selectedField"
            :is-inside-subform="props.isInsideSubform"
            :span-options="props.spanOptions"
            :all-fields="props.allFields"
            :update-field="props.updateField"
            :create-field-after="props.createFieldAfter"
            :designer-system-id="props.designerSystemId"
            :designer-column-id="props.designerColumnId"
            @open-formula="emit('openFormula')"
          />
        </div>
      </ElTabPane>

      <ElTabPane name="form" label="表单属性">
        <div class="props-form">
          <FormPropertiesPanel
            :form-schema="props.formSchema"
            @title-blur="emit('formTitleBlur')"
          />
        </div>
      </ElTabPane>
    </ElTabs>
  </aside>
</template>

<style scoped lang="scss">
.form-designer__right {
  width: 300px;
  min-height: 0;
  height: 100%;
  flex-shrink: 0;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--fd-border);
  border-radius: var(--fd-radius-md);
  background: var(--fd-bg-canvas);
  padding: var(--fd-space-lg) 14px 20px;
}

.props-tabs {
  margin-top: 0;
  min-height: 0;
  flex: 1;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.props-tabs :deep(.el-tabs__header) {
  flex-shrink: 0;
  position: sticky;
  top: 0;
  z-index: 1;
  margin-bottom: var(--fd-space-md, 12px);
  background: var(--fd-bg-canvas);
}

.props-tabs :deep(.el-tabs__content) {
  min-height: 0;
  flex: 1;
  overflow-y: auto;
  overflow-x: hidden;
  padding-right: 4px;
  scrollbar-width: thin;
  scrollbar-color: var(--fd-scrollbar-thumb) var(--fd-scrollbar-track);
}

.props-form {
  padding-top: 2px;
}
</style>
