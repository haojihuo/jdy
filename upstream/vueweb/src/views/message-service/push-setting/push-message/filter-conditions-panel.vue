<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { Plus } from '@element-plus/icons-vue';
import type { FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import MemberFieldView from '@/views/form-designer/modules/canvas/member-field-view.vue';
import DepartmentFieldView from '@/views/form-designer/modules/canvas/department-field-view.vue';
import type { MemberFieldRef } from '@/views/form-designer/utils/member-field-utils';
import type { DepartmentFieldRef } from '@/views/form-designer/utils/department-field-utils';
import type { FilterCondition } from './push-message-form-types';
import TipCircle from './tip-circle.vue';
import {
  DEPARTMENT_PICKER_SETTINGS,
  FILTER_OPERATOR_LABEL_MAP,
  MEMBER_PICKER_SETTINGS,
  applyFilterFieldChange,
  applyFilterOperatorChange,
  buildFilterNumberStoredValue,
  createDefaultFilterCondition,
  ensureFilterConditionRefs,
  filterFieldOptionLabel,
  filterOperatorNeedsValue,
  findDuplicateFilterConditionIds,
  getFilterChoiceOptions,
  getFilterDateRangeValue,
  getFilterOperatorsForField,
  isFilterChoiceType,
  isFilterDateType,
  isFilterDepartmentPickerMultiple,
  isFilterDepartmentType,
  isFilterFixedField,
  isFilterMemberPickerMultiple,
  isFilterMemberType,
  isFilterNumberType,
  isFilterRangeOperator,
  normalizeFilterChoiceStoredValue,
  resolveFilterDateConditionHint,
  resolveFilterDateFormat,
  resolveFilterDatePickerType,
  resolveFilterDatePlaceholder,
  resolveFilterDateRangePickerType,
  resolveFilterNumberInputValue,
  resolveFilterNumberPlaceholder,
  resolveFilterNumberPrecision,
  setFilterDateRangeValue,
  summarizeFilterCondition,
} from './filter-condition-utils';

defineOptions({ name: 'FilterConditionsPanel' });

const FILTER_COLLAPSE_THRESHOLD = 2;

const conditions = defineModel<FilterCondition[]>('conditions', { required: true });
const panelExpanded = defineModel<boolean>('panelExpanded', { default: false });

const props = defineProps<{
  fields: FormDesignerDisplayFieldItem[];
  hasBusinessScenario: boolean;
  isCustomContent: boolean;
}>();

const emit = defineEmits<{
  selectScenario: [];
}>();

const editorExpanded = ref(true);
let conditionSeed = 0;

/** 自定义正文 + 已选业务场景即可配筛选；与是否选动态成员字段无关 */
const shouldShowPanel = computed(() => props.isCustomContent && props.hasBusinessScenario);

const showNeedScenarioHint = computed(() => props.isCustomContent && !props.hasBusinessScenario);

const normalizedConditions = computed(() => {
  conditions.value.forEach(ensureFilterConditionRefs);
  return conditions.value;
});

const duplicateConditionIds = computed(() => findDuplicateFilterConditionIds(conditions.value));

const showCollapsedSummary = computed(
  () => conditions.value.length >= FILTER_COLLAPSE_THRESHOLD && !editorExpanded.value,
);

function formatConditionValueLabel(condition: FilterCondition) {
  if (!filterOperatorNeedsValue(condition.operator)) {
    return FILTER_OPERATOR_LABEL_MAP[condition.operator] || condition.operator;
  }
  const summary = summarizeFilterCondition(condition);
  const prefix = `${condition.fieldLabel} ${FILTER_OPERATOR_LABEL_MAP[condition.operator] || condition.operator} `;
  if (summary.startsWith(prefix)) {
    return summary.slice(prefix.length) || '未填写';
  }
  return summary;
}

watch(
  () => conditions.value.length,
  (count, previous) => {
    if (count >= FILTER_COLLAPSE_THRESHOLD && previous < FILTER_COLLAPSE_THRESHOLD) {
      editorExpanded.value = false;
    }
    if (count === 0) {
      editorExpanded.value = true;
    }
  },
);

function expandEditor() {
  editorExpanded.value = true;
}

function collapseEditor() {
  if (conditions.value.length >= FILTER_COLLAPSE_THRESHOLD) {
    editorExpanded.value = false;
  }
}

function addCondition() {
  if (!props.isCustomContent) {
    ElMessage.warning('请先选择「自定义正文」后再添加筛选条件');
    return;
  }
  if (!props.hasBusinessScenario) {
    ElMessage.warning('请先选择业务场景后再添加筛选条件');
    return;
  }
  if (!props.fields.length) {
    ElMessage.warning('当前业务场景暂无可筛选字段');
    return;
  }

  conditionSeed += 1;
  conditions.value = [
    ...conditions.value,
    createDefaultFilterCondition(props.fields, conditionSeed),
  ];
  editorExpanded.value = true;
  panelExpanded.value = true;
}

function removeCondition(id: string) {
  conditions.value = conditions.value.filter((item) => item.id !== id);
}

function handleFieldChange(condition: FilterCondition, fieldKey: string) {
  applyFilterFieldChange(condition, props.fields, fieldKey);
}

function handleOperatorChange(condition: FilterCondition, operator: string) {
  applyFilterOperatorChange(condition, operator);
}

function getMemberModelValue(condition: FilterCondition) {
  const refs = condition.memberRefs ?? [];
  return isFilterMemberPickerMultiple(condition) ? refs : (refs[0] ?? null);
}

function setMemberValue(condition: FilterCondition, val: unknown) {
  if (Array.isArray(val)) {
    condition.memberRefs = val as MemberFieldRef[];
  } else if (val) {
    condition.memberRefs = [val as MemberFieldRef];
  } else {
    condition.memberRefs = [];
  }
}

function getDepartmentModelValue(condition: FilterCondition) {
  const refs = condition.departmentRefs ?? [];
  return isFilterDepartmentPickerMultiple(condition) ? refs : (refs[0] ?? null);
}

function setDepartmentValue(condition: FilterCondition, val: unknown) {
  if (Array.isArray(val)) {
    condition.departmentRefs = val as DepartmentFieldRef[];
  } else if (val) {
    condition.departmentRefs = [val as DepartmentFieldRef];
  } else {
    condition.departmentRefs = [];
  }
}

function isDateRangeCondition(condition: FilterCondition) {
  return isFilterDateType(condition.fieldType) && isFilterRangeOperator(condition.operator);
}

function canonicalizeChoiceValue(condition: FilterCondition) {
  if (!isFilterChoiceType(condition.fieldType) || !condition.value.trim()) return;
  condition.value = normalizeFilterChoiceStoredValue(condition.value, condition.specialSettings);
}
</script>

<template>
  <div v-if="showNeedScenarioHint" class="filter-panel__need-scenario">
    <div class="filter-panel__need-scenario-main">
      <p class="filter-panel__need-scenario-title">筛选条件需先选择业务场景</p>
      <p class="filter-panel__need-scenario-desc">
        已选「满足条件的数据」，请先选择系统 / 表单后，再按单据字段配置筛选。
      </p>
    </div>
    <ElButton type="primary" plain size="small" @click="emit('selectScenario')">
      去选择业务场景
    </ElButton>
  </div>

  <section v-else-if="shouldShowPanel" class="filter-panel">
    <header class="filter-panel__head">
      <div class="filter-panel__head-main">
        <h4 class="filter-panel__title">
          <span class="filter-panel__title-row">
            单据筛选条件
            <TipCircle content="按单据字段决定何时触发；与接收人配置相互独立。" />
          </span>
        </h4>
        <span v-if="conditions.length" class="filter-panel__badge">
          已配置 {{ conditions.length }} 条
        </span>
      </div>
      <div class="filter-panel__head-actions">
        <ElButton
          v-if="conditions.length >= FILTER_COLLAPSE_THRESHOLD && editorExpanded"
          size="small"
          @click="collapseEditor"
        >
          收起摘要
        </ElButton>
        <ElButton
          size="small"
          type="primary"
          plain
          :disabled="!hasBusinessScenario || !fields.length"
          @click="addCondition"
        >
          <ElIcon><Plus /></ElIcon>
          添加条件
        </ElButton>
      </div>
    </header>

    <div v-if="!hasBusinessScenario" class="filter-panel__empty">
      请先选择业务场景，再配置单据筛选条件。
    </div>

    <div v-else-if="!conditions.length" class="filter-panel__empty">
      未设置条件：所有单据均可触发。
    </div>

    <div v-else-if="showCollapsedSummary" class="filter-panel__summary">
      <ul class="filter-panel__summary-list">
        <li
          v-for="(condition, index) in normalizedConditions"
          :key="condition.id"
          class="filter-panel__summary-item"
          :class="{ 'is-duplicate': duplicateConditionIds.has(condition.id) }"
        >
          <span class="filter-panel__summary-index">条件 {{ index + 1 }}</span>
          <span class="filter-panel__summary-field">{{ condition.fieldLabel }}</span>
          <span class="filter-panel__summary-op">
            {{ FILTER_OPERATOR_LABEL_MAP[condition.operator] || condition.operator }}
          </span>
          <span class="filter-panel__summary-value">
            {{ formatConditionValueLabel(condition) }}
          </span>
        </li>
      </ul>
      <p v-if="duplicateConditionIds.size" class="filter-panel__duplicate-hint">
        存在重复条件，请展开编辑后调整。
      </p>
      <div class="filter-panel__summary-actions">
        <ElButton type="primary" link @click="expandEditor">展开编辑</ElButton>
      </div>
    </div>

    <div v-else class="filter-panel__editor">
      <article
        v-for="(condition, index) in normalizedConditions"
        :key="condition.id"
        class="filter-panel__card"
        :class="{
          'is-duplicate': duplicateConditionIds.has(condition.id),
          'is-date-range': isDateRangeCondition(condition),
        }"
      >
        <header class="filter-panel__card-head">
          <span class="filter-panel__card-title">条件 {{ index + 1 }}</span>
          <ElButton
            link
            type="danger"
            class="filter-panel__delete"
            @click="removeCondition(condition.id)"
          >
            删除
          </ElButton>
        </header>

        <div class="filter-panel__card-body">
          <div class="filter-panel__field-group">
            <span class="filter-panel__label">字段</span>
            <ElSelect
              class="filter-panel__control"
              :model-value="condition.fieldKey"
              placeholder="请选择字段"
              @change="(val) => handleFieldChange(condition, String(val))"
            >
              <ElOption
                v-for="field in fields"
                :key="field.field_id"
                :label="filterFieldOptionLabel(field)"
                :value="field.field_id"
              >
                <span
                  class="filter-panel__field-option"
                  :class="{ 'is-fixed': isFilterFixedField(field) }"
                >
                  {{ filterFieldOptionLabel(field) }}
                </span>
              </ElOption>
            </ElSelect>
          </div>

          <div class="filter-panel__field-group filter-panel__field-group--operator">
            <span class="filter-panel__label">运算符</span>
            <ElSelect
              class="filter-panel__control"
              :model-value="condition.operator"
              placeholder="运算符"
              @change="(val) => handleOperatorChange(condition, String(val))"
            >
              <ElOption
                v-for="opt in getFilterOperatorsForField(
                  fields,
                  condition.fieldKey,
                  condition.fieldType,
                )"
                :key="opt.value"
                :label="opt.label"
                :value="opt.value"
              />
            </ElSelect>
          </div>

          <div
            v-if="!isDateRangeCondition(condition)"
            class="filter-panel__field-group filter-panel__field-group--value"
          >
            <span class="filter-panel__label">筛选值</span>
            <div class="filter-panel__value-box">
              <template v-if="filterOperatorNeedsValue(condition.operator)">
                <MemberFieldView
                  v-if="isFilterMemberType(condition.fieldType)"
                  :model-value="getMemberModelValue(condition)"
                  :multiple="isFilterMemberPickerMultiple(condition)"
                  variant="runtime-bare"
                  :special-settings="MEMBER_PICKER_SETTINGS"
                  class="filter-panel__picker"
                  @update:model-value="(val) => setMemberValue(condition, val)"
                />
                <DepartmentFieldView
                  v-else-if="isFilterDepartmentType(condition.fieldType)"
                  :model-value="getDepartmentModelValue(condition)"
                  :multiple="isFilterDepartmentPickerMultiple(condition)"
                  variant="runtime-bare"
                  :special-settings="DEPARTMENT_PICKER_SETTINGS"
                  class="filter-panel__picker"
                  @update:model-value="(val) => setDepartmentValue(condition, val)"
                />
                <ElDatePicker
                  v-else-if="isFilterDateType(condition.fieldType)"
                  v-model="condition.value"
                  class="filter-panel__control filter-panel__control--date"
                  :type="resolveFilterDatePickerType(condition.specialSettings)"
                  :format="resolveFilterDateFormat(condition.specialSettings)"
                  :value-format="resolveFilterDateFormat(condition.specialSettings)"
                  :placeholder="resolveFilterDatePlaceholder(condition.specialSettings)"
                />
                <ElInputNumber
                  v-else-if="isFilterNumberType(condition.fieldType)"
                  class="filter-panel__control"
                  :model-value="
                    resolveFilterNumberInputValue(condition.value, condition.specialSettings)
                  "
                  :controls="false"
                  :precision="resolveFilterNumberPrecision(condition.specialSettings)"
                  :placeholder="resolveFilterNumberPlaceholder(condition.specialSettings)"
                  @update:model-value="
                    (val) =>
                      (condition.value = buildFilterNumberStoredValue(
                        val,
                        condition.specialSettings,
                      ))
                  "
                />
                <ElSelect
                  v-else-if="
                    isFilterChoiceType(condition.fieldType) &&
                    getFilterChoiceOptions(condition.specialSettings).length
                  "
                  v-model="condition.value"
                  class="filter-panel__control"
                  placeholder="请选择选项"
                  clearable
                  filterable
                >
                  <ElOption
                    v-for="option in getFilterChoiceOptions(condition.specialSettings)"
                    :key="option.value"
                    :label="option.label"
                    :value="option.value"
                  />
                </ElSelect>
                <ElInput
                  v-else
                  v-model="condition.value"
                  class="filter-panel__control"
                  :placeholder="
                    isFilterChoiceType(condition.fieldType) ? '请输入选项值或名称' : '请输入筛选值'
                  "
                  @blur="() => canonicalizeChoiceValue(condition)"
                />
              </template>
              <span v-else class="filter-panel__value-placeholder">无需填写</span>
            </div>
          </div>
        </div>

        <div v-if="isDateRangeCondition(condition)" class="filter-panel__range-row">
          <span class="filter-panel__label">筛选值</span>
          <ElDatePicker
            class="filter-panel__control filter-panel__control--date-range"
            :model-value="getFilterDateRangeValue(condition)"
            :type="resolveFilterDateRangePickerType(condition.specialSettings)"
            :format="resolveFilterDateFormat(condition.specialSettings)"
            :value-format="resolveFilterDateFormat(condition.specialSettings)"
            range-separator="至"
            start-placeholder="开始日期"
            end-placeholder="结束日期"
            @update:model-value="
              (val) => setFilterDateRangeValue(condition, val as [string, string] | null)
            "
          />
        </div>
        <p v-if="resolveFilterDateConditionHint(condition)" class="filter-panel__date-hint">
          {{ resolveFilterDateConditionHint(condition) }}
        </p>
      </article>

      <p v-if="duplicateConditionIds.size" class="filter-panel__duplicate-hint">
        存在重复的筛选条件，请调整字段、运算符或筛选值后再保存或发送。
      </p>
    </div>
  </section>
</template>

<style scoped lang="scss">
.filter-panel__need-scenario {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-top: 12px;
  padding: 12px 14px;
  border: 1px solid #d9ecff;
  border-radius: 8px;
  background: #f5faff;
}

.filter-panel__need-scenario-main {
  min-width: 0;
  flex: 1;
}

.filter-panel__need-scenario-title {
  margin: 0;
  color: #1f2329;
  font-size: 13px;
  font-weight: 600;
  line-height: 20px;
}

.filter-panel__need-scenario-desc {
  margin: 4px 0 0;
  color: #667085;
  font-size: 12px;
  line-height: 18px;
}

.filter-panel {
  margin-top: 14px;
  min-width: 0;
  max-width: 100%;
  padding: 14px;
  border: 1px solid #e8ebf0;
  border-radius: 8px;
  background: #fff;
}

.filter-panel__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 6px;
}

.filter-panel__head-main {
  display: flex;
  flex-wrap: nowrap;
  align-items: center;
  gap: 8px;
  min-width: 0;
}

.filter-panel__title {
  margin: 0;
  color: #1f2329;
  font-size: 14px;
  font-weight: 600;
  line-height: 22px;
  white-space: nowrap;
}

.filter-panel__title-row {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.filter-panel__badge {
  flex-shrink: 0;
  padding: 2px 8px;
  border-radius: 999px;
  background: #eef3ff;
  color: #3370ff;
  font-size: 11px;
  line-height: 18px;
  white-space: nowrap;
}

.filter-panel__head-actions {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 8px;
}

.filter-panel__empty {
  padding: 14px 16px;
  border: 1px dashed #e1e5eb;
  border-radius: 8px;
  background: #fafbfc;
  color: #98a2b3;
  font-size: 12px;
  line-height: 20px;
  text-align: center;
}

.filter-panel__summary {
  padding: 12px;
  border: 1px solid #eef0f4;
  border-radius: 8px;
  background: #fafbfc;
}

.filter-panel__summary-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.filter-panel__summary-item {
  display: grid;
  grid-template-columns: 56px minmax(72px, 1fr) 72px minmax(96px, 1.2fr);
  gap: 8px;
  align-items: center;
  padding: 10px 12px;
  border: 1px solid #e8ebf0;
  border-radius: 8px;
  background: #fff;
  font-size: 12px;
  line-height: 18px;

  &.is-duplicate {
    border-color: #fbc4c4;
    background: #fef0f0;
  }
}

.filter-panel__summary-index {
  color: #86909c;
  font-weight: 600;
}

.filter-panel__summary-field {
  color: #1f2329;
  font-weight: 600;
}

.filter-panel__summary-op {
  color: #3370ff;
}

.filter-panel__summary-value {
  min-width: 0;
  color: #606266;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.filter-panel__summary-actions {
  display: flex;
  justify-content: flex-end;
  margin-top: 10px;
}

.filter-panel__editor {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.filter-panel__card {
  min-width: 0;
  padding: 12px 14px;
  border: 1px solid #e8ebf0;
  border-radius: 8px;
  background: #fff;

  &.is-duplicate {
    border-color: #f56c6c;
    background: #fef0f0;
  }

  &.is-date-range .filter-panel__card-body {
    grid-template-columns: minmax(0, 1fr) 140px;
  }
}

.filter-panel__date-hint {
  margin: 8px 0 0;
  color: #8a919f;
  font-size: 12px;
  line-height: 18px;
}

.filter-panel__card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 10px;
}

.filter-panel__card-title {
  color: #1f2329;
  font-size: 13px;
  font-weight: 600;
  line-height: 20px;
}

.filter-panel__delete {
  flex-shrink: 0;
  padding: 0;
  white-space: nowrap;
}

.filter-panel__card-body {
  display: grid;
  grid-template-columns: minmax(0, 1.2fr) 120px minmax(0, 1.4fr);
  gap: 12px;
  align-items: end;
  min-width: 0;
}

.filter-panel__field-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
}

.filter-panel__field-group--operator {
  width: 100%;
}

.filter-panel__field-group--value {
  min-width: 0;
}

.filter-panel__label {
  color: #909399;
  font-size: 12px;
  line-height: 18px;
}

.filter-panel__value-box {
  min-width: 0;
  width: 100%;
}

.filter-panel__range-row {
  display: grid;
  grid-template-columns: 48px minmax(0, 1fr);
  gap: 10px;
  align-items: center;
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px dashed #eef0f4;
}

.filter-panel__control {
  display: block;
  width: 100%;
  max-width: 100%;
  min-width: 0;
}

.filter-panel__control :deep(.el-select),
.filter-panel__control :deep(.el-input),
.filter-panel__control :deep(.el-input-number),
.filter-panel__control :deep(.el-date-editor) {
  width: 100% !important;
  max-width: 100%;
  min-width: 0 !important;
}

.filter-panel__control :deep(.el-select__wrapper),
.filter-panel__control :deep(.el-input__wrapper) {
  width: 100%;
}

.filter-panel__control--date,
.filter-panel__control--date-range {
  :deep(.el-date-editor),
  &.el-date-editor {
    width: 100% !important;
    max-width: 100% !important;
    min-width: 0 !important;
    box-sizing: border-box;
  }
}

.filter-panel__control--date-range :deep(.el-range-input) {
  flex: 1 1 0;
  min-width: 0;
  width: auto;
}

.filter-panel__control--date-range :deep(.el-range-separator) {
  flex: 0 0 auto;
  padding: 0 6px;
}

.filter-panel__field-option.is-fixed {
  color: #3370ff;
}

.filter-panel__value-placeholder {
  display: flex;
  align-items: center;
  min-height: 32px;
  padding: 0 10px;
  border: 1px dashed #e4e7ed;
  border-radius: 4px;
  background: #fafbfc;
  color: #c0c4cc;
  font-size: 12px;
}

.filter-panel__duplicate-hint {
  margin: 0;
  color: #f56c6c;
  font-size: 12px;
  line-height: 20px;
}

.filter-panel__picker {
  width: 100%;
  max-width: 100%;

  :deep(.member-field-view__trigger),
  :deep(.department-field-view__trigger) {
    min-height: 32px;
    padding: 4px 8px;
    border: 1px solid #dcdfe6;
    border-radius: 4px;
    background: #fff;
    cursor: pointer;

    &:hover {
      border-color: #409eff;
    }
  }
}

@media (max-width: 900px) {
  .filter-panel__card-body,
  .filter-panel__card.is-date-range .filter-panel__card-body {
    grid-template-columns: 1fr;
  }

  .filter-panel__range-row {
    grid-template-columns: 1fr;
    gap: 6px;
  }

  .filter-panel__summary-item {
    grid-template-columns: 1fr;
    gap: 4px;
  }
}
</style>
