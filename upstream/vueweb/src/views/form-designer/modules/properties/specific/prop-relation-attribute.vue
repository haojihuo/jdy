<script setup lang="ts">
import { computed } from 'vue';
import { ElCascader } from 'element-plus';
import type { FieldRelationConfig, FieldSchema } from '../../../types/schema';
import PropertyRow from '../shared/property-row.vue';
import {
  collectRadioRelationCandidates,
  isFieldRelationInvalid,
} from '../../../utils/relation-attribute-utils';

defineOptions({ name: 'PropRelationAttribute' });

const props = defineProps<{
  field: FieldSchema;
  allFields: FieldSchema[];
  updateValue: (path: string, value: unknown) => void;
}>();

const radios = computed(() =>
  collectRadioRelationCandidates(props.allFields || [], props.field.id),
);

/** 级联选项：一级为单选按钮组，二级为其选项 */
const cascaderOptions = computed(() =>
  radios.value.map((r) => ({
    value: r.fieldId,
    label: r.label,
    children: r.options.map((op) => ({ value: op.value, label: op.label })),
  })),
);

const selectedRadioMeta = computed(() =>
  radios.value.find((r) => r.fieldId === props.field.relationConfig?.sourceFieldId),
);
const relationInvalid = computed(() => isFieldRelationInvalid(props.field, props.allFields || []));

/** 级联当前值：[单选字段id, 选项值]，未配置齐全则为空 */
const cascaderValue = computed<string[]>(() => {
  if (relationInvalid.value) return [];
  const rc = props.field.relationConfig;
  if (rc?.sourceFieldId && rc.value) return [rc.sourceFieldId, rc.value];
  return [];
});

function buildConfig(
  sourceFieldId: string,
  sourceFieldKey: string,
  value: string,
): FieldRelationConfig {
  return {
    enabled: Boolean(sourceFieldId && value),
    sourceFieldId,
    sourceFieldKey: sourceFieldKey || sourceFieldId,
    value,
  };
}

function onCascaderChange(val: unknown): void {
  const path = Array.isArray(val) ? val.map((v) => String(v)) : [];
  if (path.length < 2) {
    props.updateValue('relationConfig', undefined);
    return;
  }
  const [sourceFieldId, value] = path;
  const picked = radios.value.find((r) => r.fieldId === sourceFieldId);
  if (!picked) {
    props.updateValue('relationConfig', undefined);
    return;
  }
  props.updateValue('relationConfig', buildConfig(picked.fieldId, picked.fieldKey, value));
}

const currentSummary = computed(() => {
  const radioTitle = selectedRadioMeta.value?.label || '未选择单选按钮组';
  const value = props.field.relationConfig?.value;
  const optLabel = value
    ? selectedRadioMeta.value?.options.find((o) => o.value === value)?.label || value
    : '未选择选项';
  return `${radioTitle} / ${optLabel}`;
});
</script>

<template>
  <div class="prop-relation">
    <div class="prop-relation__header">
      <span class="prop-relation__title">字段关联</span>
    </div>
    <div class="prop-relation__body">
      <p class="prop-relation__tip">
        将当前字段与单选按钮组选项关联，运行态选中对应选项时再显示该字段。
      </p>
      <p class="prop-relation__current">当前关联：{{ currentSummary }}</p>
      <p v-if="relationInvalid" class="prop-relation__warning" role="status">
        关联已失效：原单选字段或选项已删除。当前按字段自身的可见设置展示，请重新配置关联。
      </p>

      <PropertyRow label="关联单选选项" layout="stacked">
        <ElCascader
          class="prop-relation__cascader"
          :model-value="cascaderValue"
          :options="cascaderOptions"
          :props="{ expandTrigger: 'hover' }"
          clearable
          filterable
          placeholder="请选择单选按钮组 / 选项"
          @update:model-value="onCascaderChange"
        />
      </PropertyRow>
    </div>
  </div>
</template>

<style scoped lang="scss">
.prop-relation {
  padding: 12px 0;
  border-top: 1px dashed #dcdfe6;
  border-bottom: 1px dashed #dcdfe6;
}
.prop-relation__warning {
  color: var(--el-color-warning);
  font-size: 12px;
  line-height: 1.5;
}

.prop-relation__header {
  margin-bottom: 10px;
}

.prop-relation__title {
  font-size: 13px;
  font-weight: 600;
  color: #1f2937;
  line-height: 1.35;
}

.prop-relation__body {
  padding: 0;
}

.prop-relation__tip {
  margin: 0 0 8px;
  font-size: 12px;
  line-height: 1.5;
  color: #909399;
}

.prop-relation__current {
  margin: 0 0 12px;
  font-size: 12px;
  color: #606266;
}

.prop-relation__cascader {
  width: 100%;
}
</style>
