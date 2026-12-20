<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '../../../types/schema';
import PropertySwitch from '../shared/property-switch.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropSubformSpecial' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const addable = computed({
  get: () => Boolean(props.field.specialSettings.addable),
  set: (v: boolean) => props.updateValue('specialSettings.addable', v),
});

const deletable = computed({
  get: () => Boolean(props.field.specialSettings.deletable),
  set: (v: boolean) => props.updateValue('specialSettings.deletable', v),
});

const addButtonText = computed({
  get: () => String(props.field.specialSettings.addButtonText ?? '新增一行'),
  set: (v: string) => props.updateValue('specialSettings.addButtonText', v),
});

const emptyText = computed({
  get: () => String(props.field.specialSettings.emptyText ?? '拖拽左侧控件到这里，新增子表字段'),
  set: (v: string) => props.updateValue('specialSettings.emptyText', v),
});
</script>

<template>
  <div class="subform-special">
    <!-- 与 表单设计器.html subform 类型专属一致：两行开关 + 新增按钮文案 + 空状态提示 -->
    <div class="subform-special__block">
      <div class="subform-special__switch-row">
        <span class="subform-special__label">允许新增行</span>
        <PropertySwitch v-model="addable" />
      </div>
      <div class="subform-special__switch-row">
        <span class="subform-special__label">允许删除行</span>
        <PropertySwitch v-model="deletable" />
      </div>
    </div>

    <div class="subform-special__block subform-special__block--field">
      <div class="subform-special__label2">新增按钮文案</div>
      <PropertyTextInput v-model="addButtonText" placeholder="新增一行" />
    </div>

    <div class="subform-special__block subform-special__block--field">
      <div class="subform-special__label2">空状态提示</div>
      <PropertyTextInput v-model="emptyText" placeholder="拖拽左侧控件到这里，新增子表字段" />
    </div>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.subform-special {
  display: flex;
  flex-direction: column;
  gap: 16px;
  width: 100%;
  margin-bottom: 4px;
}

.subform-special__block {
  border: 1px solid $props-border;
  border-radius: 8px;
  background: #fff;
  overflow: hidden;
}

.subform-special__block--field {
  padding: 12px;
}

.subform-special__switch-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border-bottom: 1px solid $props-border;

  &:last-child {
    border-bottom: none;
  }
}

.subform-special__label {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.subform-special__label2 {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}
</style>
