<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { Close } from '@element-plus/icons-vue';
import {
  type FormDesignerDisplayFieldItem,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import { createConditionRule, useFlowDesigner } from '../use-flow-designer';
import type {
  ConditionBranch,
  ConditionOperator,
  ConditionRule,
  ConditionValueRef,
} from '../types';
import {
  CONDITION_OP_LABEL,
  conditionDeptPickerExtras,
  conditionMemberPickerExtras,
  conditionValuePickMultiple,
  formatConditionExpect,
  isDateFieldType,
  isDepartmentFieldType,
  isMemberFieldType,
  isNumberFieldType,
  operatorNeedsList,
  operatorNeedsRange,
  operatorNeedsValue,
  opsForFieldType,
} from '../utils/condition-ops';
import ConditionMemberSelect from './condition-member-select.vue';
import ConditionDeptSelect from './condition-dept-select.vue';

const props = defineProps<{ branch: ConditionBranch }>();

const ctx = useFlowDesigner();
/** computed 别名，避免直接改 prop（满足 vue/no-mutating-props） */
const branchRef = computed(() => props.branch);
const group = computed(() => branchRef.value.condition);

const loading = ref(false);
const loadError = ref('');
const fields = ref<FormDesignerDisplayFieldItem[]>([]);

function isSubfield(item: FormDesignerDisplayFieldItem): boolean {
  return item.depth > 0 || item.subform_field_id !== null;
}

/** 不可作为条件字段的组件类型：查询类（查询 / 选择数据）与时间范围 */
const NON_CONDITION_TYPES = new Set(['query', 'select_data', 'date_range']);

function addRule(): void {
  group.value.rules.push(createConditionRule());
}

function removeRule(id: string): void {
  const idx = group.value.rules.findIndex((r) => r.id === id);
  if (idx >= 0) group.value.rules.splice(idx, 1);
}

function onFieldChange(rule: ConditionRule, fieldId: string): void {
  const f = fields.value.find((x) => x.field_id === fieldId);
  rule.fieldLabel = f?.display_path ?? '';
  rule.fieldType = f?.type ?? '';
  rule.isSubfield = f ? isSubfield(f) : false;
  rule.value = '';
  rule.value2 = '';
  rule.valueRefs = [];
  rule.includeEmpty = false;
  rule.includeSubDepts = false;
  // 若当前运算符不适用于新字段类型，重置为首个可用项
  const ops = opsForFieldType(rule.fieldType);
  if (!ops.includes(rule.operator)) rule.operator = ops[0];
}

function valuePlaceholder(op: ConditionOperator): string {
  return operatorNeedsList(op) ? '多个值用逗号分隔' : '请输入内容';
}

function showSingleText(rule: ConditionRule): boolean {
  return (
    operatorNeedsValue(rule.operator) &&
    !operatorNeedsRange(rule.operator) &&
    !isDateFieldType(rule.fieldType) &&
    !isMemberFieldType(rule.fieldType) &&
    !isDepartmentFieldType(rule.fieldType)
  );
}

function showMemberPick(rule: ConditionRule): boolean {
  return isMemberFieldType(rule.fieldType) && operatorNeedsValue(rule.operator);
}

function showDeptPick(rule: ConditionRule): boolean {
  return isDepartmentFieldType(rule.fieldType) && operatorNeedsValue(rule.operator);
}

function ruleRefs(rule: ConditionRule): ConditionValueRef[] {
  return rule.valueRefs ?? [];
}

function onRefsChange(rule: ConditionRule, refs: ConditionValueRef[]): void {
  rule.valueRefs = refs;
  rule.value = refs.map((item) => item.id).join(',');
}

function onOperatorChange(rule: ConditionRule): void {
  if (!conditionValuePickMultiple(rule.fieldType, rule.operator)) {
    const refs = rule.valueRefs ?? [];
    if (refs.length > 1) onRefsChange(rule, refs.slice(0, 1));
  }
  const deptExtras = conditionDeptPickerExtras(rule.fieldType, rule.operator);
  const memberExtras = conditionMemberPickerExtras(rule.fieldType, rule.operator);
  if (!deptExtras.unfilled && !memberExtras.unfilled) rule.includeEmpty = false;
  if (!deptExtras.includeSubDepts) rule.includeSubDepts = false;
}

function showSingleDate(rule: ConditionRule): boolean {
  return (
    isDateFieldType(rule.fieldType) &&
    operatorNeedsValue(rule.operator) &&
    !operatorNeedsRange(rule.operator)
  );
}

function showNumberRange(rule: ConditionRule): boolean {
  return isNumberFieldType(rule.fieldType) && operatorNeedsRange(rule.operator);
}

function showDateRange(rule: ConditionRule): boolean {
  return isDateFieldType(rule.fieldType) && operatorNeedsRange(rule.operator);
}

/** 条件表达式预览 */
const preview = computed(() => {
  const rules = group.value.rules.filter((r) => r.fieldId);
  if (!rules.length) return '（未设置条件）';
  const conj = group.value.logic === 'all' ? ' 且 ' : ' 或 ';
  return rules
    .map((r) => {
      const label = CONDITION_OP_LABEL[r.operator];
      if (!operatorNeedsValue(r.operator)) return `${r.fieldLabel} ${label}`;
      return `${r.fieldLabel} ${label} ${formatConditionExpect(r)}`;
    })
    .join(conj);
});

async function load(): Promise<void> {
  const systemId = ctx.flow.systemAppId;
  const columnId = ctx.flow.columnId;
  if (!systemId || !columnId) return;
  loading.value = true;
  loadError.value = '';
  try {
    const res = await getFormDesignerDisplayFields({ system_id: systemId, column_id: columnId });
    // 排除查询类 / 时间范围组件，这类字段不适合作为条件判断
    fields.value = (res.items || []).filter(
      (it) => it.selectable && !NON_CONDITION_TYPES.has(it.type),
    );
  } catch (e) {
    loadError.value = e instanceof Error ? e.message : '加载字段失败';
    fields.value = [];
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="cond-settings">
    <div class="cond-settings__logic" data-ai="approval.logic">
      <span>符合以下</span>
      <ElSelect v-model="group.logic" size="small" class="cond-settings__logic-select">
        <ElOption label="所有" value="all" />
        <ElOption label="任一" value="any" />
      </ElSelect>
      <span>条件的数据进入此分支</span>
    </div>

    <ElButton type="primary" size="small" data-ai="approval.rule-add" @click="addRule">+ 添加条件</ElButton>

    <ElAlert v-if="loadError" type="warning" :closable="false" :title="loadError" />

    <div class="cond-settings__rules">
      <div v-for="rule in group.rules" :key="rule.id" class="rule" :data-ai-rule="rule.id">
        <div class="rule__head">
          <button class="rule__del" data-ai="approval.rule.del" type="button" title="删除条件" @click="removeRule(rule.id)">
            <ElIcon><Close /></ElIcon>
          </button>
        </div>
        <ElSelect
          :model-value="rule.fieldId"
          filterable
          size="small"
          placeholder="选择字段"
          class="rule__field" data-ai="approval.rule.field"
          @update:model-value="
            (v) => {
              rule.fieldId = v;
              onFieldChange(rule, v);
            }
          "
        >
          <ElOption
            v-for="f in fields"
            :key="f.field_id"
            :data-ai-option="f.field_id"
            :label="f.display_path"
            :value="f.field_id"
          />
        </ElSelect>
        <p v-if="rule.isSubfield" class="rule__sub-hint">子表字段：按「存在满足条件的行」判断</p>
        <div class="rule__line" data-ai="approval.rule.line">
          <ElSelect
            v-model="rule.operator"
            size="small"
            class="rule__op" data-ai="approval.rule.op"
            @change="onOperatorChange(rule)"
          >
            <ElOption
              v-for="op in opsForFieldType(rule.fieldType)"
              :key="op"
              :label="CONDITION_OP_LABEL[op]"
              :value="op"
            />
          </ElSelect>
          <ElInput
            v-if="showSingleText(rule)"
            data-ai="approval.rule.value"
            v-model="rule.value"
            size="small"
            :placeholder="valuePlaceholder(rule.operator)"
            class="rule__val"
          />
          <ElDatePicker
            v-else-if="showSingleDate(rule)"
            v-model="rule.value"
            size="small"
            type="date"
            value-format="YYYY-MM-DD"
            placeholder="选择日期"
            class="rule__val"
          />
        </div>

        <ConditionMemberSelect
          v-if="showMemberPick(rule)"
          :model-value="ruleRefs(rule)"
          :multiple="conditionValuePickMultiple(rule.fieldType, rule.operator)"
          :show-unfilled="conditionMemberPickerExtras(rule.fieldType, rule.operator).unfilled"
          :include-empty="Boolean(rule.includeEmpty)"
          @update:model-value="onRefsChange(rule, $event)"
          @update:include-empty="(v) => (rule.includeEmpty = Boolean(v))"
        />
        <ConditionDeptSelect
          v-else-if="showDeptPick(rule)"
          :model-value="ruleRefs(rule)"
          :multiple="conditionValuePickMultiple(rule.fieldType, rule.operator)"
          :show-unfilled="conditionDeptPickerExtras(rule.fieldType, rule.operator).unfilled"
          :show-include-sub-depts="
            conditionDeptPickerExtras(rule.fieldType, rule.operator).includeSubDepts
          "
          :include-empty="Boolean(rule.includeEmpty)"
          :include-sub-depts="Boolean(rule.includeSubDepts)"
          @update:model-value="onRefsChange(rule, $event)"
          @update:include-empty="(v) => (rule.includeEmpty = Boolean(v))"
          @update:include-sub-depts="(v) => (rule.includeSubDepts = Boolean(v))"
        />

        <div v-if="showNumberRange(rule)" class="rule__range rule__range--number">
          <ElInput v-model="rule.value" size="small" placeholder="最小值" data-ai="approval.rule.value1" />
          <span class="rule__tilde">~</span>
          <ElInput v-model="rule.value2" size="small" placeholder="最大值" data-ai="approval.rule.value2" />
        </div>

        <div v-if="showDateRange(rule)" class="rule__range">
          <ElDatePicker
            :model-value="rule.value && rule.value2 ? [rule.value, rule.value2] : null"
            size="small"
            type="daterange"
            value-format="YYYY-MM-DD"
            range-separator="~"
            start-placeholder="开始时间"
            end-placeholder="结束时间"
            @update:model-value="
              (val) => {
                rule.value = val?.[0] ?? '';
                rule.value2 = val?.[1] ?? '';
              }
            "
          />
        </div>
      </div>

      <p v-if="!group.rules.length" class="cond-settings__empty">
        点击「添加条件」，设置进入此分支的条件
      </p>
    </div>

    <div class="cond-settings__preview">
      <span class="cond-settings__preview-label">当前条件表达式：</span>
      <span class="cond-settings__preview-text">{{ preview }}</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.cond-settings {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.cond-settings__logic {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: var(--el-text-color-regular);
}

.cond-settings__logic-select {
  width: 84px;
}

.cond-settings__rules {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.rule {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-fill-color-blank);

  &__head {
    display: flex;
    align-items: center;
    justify-content: flex-end;
  }

  &__del {
    display: flex;
    align-items: center;
    border: none;
    background: transparent;
    color: var(--el-text-color-secondary);
    cursor: pointer;

    &:hover {
      color: var(--el-color-danger);
    }
  }

  &__field {
    width: 100%;
  }

  &__sub-hint {
    margin: 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__line {
    display: flex;
    gap: 8px;
  }

  &__op {
    width: 148px;
    flex-shrink: 0;
  }

  &__val {
    flex: 1;
    min-width: 0;
    width: 100%;
  }

  &__tilde {
    flex-shrink: 0;
    color: var(--el-text-color-secondary);
  }

  &__flags {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
  }

  &__range {
    width: 100%;

    &--number {
      display: flex;
      align-items: center;
      gap: 8px;
    }

    :deep(.el-date-editor) {
      width: 100%;
    }

    :deep(.el-range-input) {
      flex: 1;
      min-width: 0;
    }
  }
}

.cond-settings__empty {
  margin: 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.cond-settings__preview {
  padding: 10px 12px;
  font-size: 13px;
  line-height: 1.6;
  background: var(--el-fill-color-light);
  border-radius: 6px;
}

.cond-settings__preview-label {
  color: var(--el-text-color-secondary);
}

.cond-settings__preview-text {
  color: var(--el-text-color-primary);
  word-break: break-word;
}
</style>
