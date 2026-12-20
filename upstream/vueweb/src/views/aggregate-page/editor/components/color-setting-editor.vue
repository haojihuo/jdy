<script setup lang="ts">
import { Close } from '@element-plus/icons-vue';
import {
  AGGREGATE_CELL_COLORS,
  AGGREGATE_COLOR_RULE_MODE_OPTIONS,
  applyScopeOptionsFor,
  normalizeOperatorForFieldType,
  operatorNeedsValue,
  operatorOptionsForFieldType,
} from '../../constants/color-setting';
import type {
  AggregateColorApplyScope,
  AggregateColorRule,
  AggregateColorRuleMode,
  AggregateColumnRef,
  AggregateConditionOperator,
  AggregateFieldType,
} from '../../types/schema';
import { createColorCondition, createColorRule } from '../../utils/color-rules';

/**
 * 数据颜色设置。
 *
 * 由多张数据范围卡组成，只给命中的数据填背景色，不会过滤掉任何行。
 * 每张卡自带条件生效方式、应用范围与颜色：
 * 条件共同生效时整行同时命中全部条件才上色，只能按行应用；
 * 条件各自生效时每条条件单独判定，可以按行上色，也可以只给条件自身那一列上色。
 *
 * 运算符按字段类型给子集：数值只给数值比较，日期只给时间先后，文本才有包含。
 */
defineOptions({ name: 'AggregateColorSettingEditor' });

const props = defineProps<{
  columns: AggregateColumnRef[];
  modelValue: AggregateColorRule[];
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: AggregateColorRule[]): void;
}>();

function fieldTypeOf(field: string): AggregateFieldType {
  return props.columns.find((column) => column.name === field)?.type ?? 'string';
}

function operatorOptions(field: string) {
  return operatorOptionsForFieldType(fieldTypeOf(field));
}

/** 数值与日期按类型比较，提示里给出该类型认得的写法 */
function valuePlaceholder(field: string, operator: AggregateConditionOperator): string {
  if (!operatorNeedsValue(operator)) return '无需填写';

  switch (fieldTypeOf(field)) {
    case 'integer':
    case 'number':
      return '数值';
    case 'date':
      return '如 2026-09-14';
    case 'datetime':
      return '如 2026-09-14 10:00:00';
    case 'time':
      return '如 10:00:00';
    case 'boolean':
      return '1 或 0';
    default:
      return '条件值';
  }
}

/** 统一走深拷贝后再 emit，不直接改 props */
function update(mutate: (rules: AggregateColorRule[]) => void): void {
  const next = JSON.parse(JSON.stringify(props.modelValue)) as AggregateColorRule[];
  mutate(next);
  emit('update:modelValue', next);
}

function onAddRule(): void {
  update((rules) => {
    rules.push(createColorRule(props.columns[0]));
  });
}

function onRemoveRule(ruleIndex: number): void {
  update((rules) => {
    rules.splice(ruleIndex, 1);
  });
}

function onModeChange(ruleIndex: number, mode: AggregateColorRuleMode): void {
  update((rules) => {
    const rule = rules[ruleIndex];
    if (!rule) return;
    rule.mode = mode;
    // 共同生效是整行判定，列应用无意义
    if (mode === 'joint') rule.applyScope = 'row';
  });
}

function onApplyScopeChange(ruleIndex: number, scope: AggregateColorApplyScope): void {
  update((rules) => {
    const rule = rules[ruleIndex];
    if (rule) rule.applyScope = scope;
  });
}

function onColorChange(ruleIndex: number, color: string): void {
  update((rules) => {
    const rule = rules[ruleIndex];
    if (!rule) return;
    rule.color = color;
    rule.colorEnabled = Boolean(color);
  });
}

function onAddCondition(ruleIndex: number): void {
  update((rules) => {
    rules[ruleIndex]?.conditions.push(createColorCondition(props.columns[0]));
  });
}

function onRemoveCondition(ruleIndex: number, index: number): void {
  update((rules) => {
    rules[ruleIndex]?.conditions.splice(index, 1);
  });
}

function onFieldChange(ruleIndex: number, index: number, field: string): void {
  const column = props.columns.find((item) => item.name === field);
  update((rules) => {
    const condition = rules[ruleIndex]?.conditions[index];
    if (!condition) return;
    condition.field = field;
    condition.fieldCode = column?.code ?? '';
    // 换字段后沿用原运算符，新类型不支持才退回该类型的第一项
    const operator = normalizeOperatorForFieldType(column?.type ?? 'string', condition.operator);
    condition.operator = operator;
    if (!operatorNeedsValue(operator)) condition.value = '';
  });
}

function onOperatorChange(
  ruleIndex: number,
  index: number,
  operator: AggregateConditionOperator,
): void {
  update((rules) => {
    const condition = rules[ruleIndex]?.conditions[index];
    if (!condition) return;
    condition.operator = operator;
    if (!operatorNeedsValue(operator)) condition.value = '';
  });
}

function onValueChange(ruleIndex: number, index: number, value: string): void {
  update((rules) => {
    const condition = rules[ruleIndex]?.conditions[index];
    if (condition) condition.value = value;
  });
}
</script>

<template>
  <div class="flex flex-col gap-10px">
    <p class="m-0 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
      给命中的数据填充背景色，不会隐藏任何数据。
    </p>

    <div
      v-for="(rule, ruleIndex) in modelValue"
      :key="rule.id"
      class="flex flex-col gap-8px border border-[var(--el-border-color-lighter)] rounded-8px border-solid bg-[var(--el-fill-color-lighter)] p-10px"
    >
      <div class="flex items-center gap-6px">
        <span class="shrink-0 text-13px font-600">数据范围{{ ruleIndex + 1 }}</span>
        <ElSelect
          :model-value="rule.mode"
          size="small"
          class="min-w-0 flex-1"
          @change="onModeChange(ruleIndex, $event)"
        >
          <ElOption
            v-for="option in AGGREGATE_COLOR_RULE_MODE_OPTIONS"
            :key="option.value"
            :label="option.label"
            :value="option.value"
          />
        </ElSelect>
        <ElButton size="small" text :icon="Close" @click="onRemoveRule(ruleIndex)" />
      </div>

      <div
        v-for="(condition, index) in rule.conditions"
        :key="condition.id"
        class="flex flex-col gap-6px"
      >
        <div class="flex items-center gap-6px">
          <ElSelect
            :model-value="condition.field"
            size="small"
            class="min-w-0 flex-1"
            @change="onFieldChange(ruleIndex, index, $event)"
          >
            <ElOption
              v-for="column in columns"
              :key="column.code || column.name"
              :label="column.name"
              :value="column.name"
            />
          </ElSelect>
          <ElSelect
            :model-value="condition.operator"
            size="small"
            class="w-96px shrink-0"
            @change="onOperatorChange(ruleIndex, index, $event)"
          >
            <ElOption
              v-for="operator in operatorOptions(condition.field)"
              :key="operator.value"
              :label="operator.label"
              :value="operator.value"
            />
          </ElSelect>
          <ElButton size="small" text :icon="Close" @click="onRemoveCondition(ruleIndex, index)" />
        </div>

        <ElInput
          :model-value="condition.value"
          size="small"
          :disabled="!operatorNeedsValue(condition.operator)"
          :placeholder="valuePlaceholder(condition.field, condition.operator)"
          @update:model-value="onValueChange(ruleIndex, index, $event)"
        />
      </div>

      <ElButton size="small" class="w-full" @click="onAddCondition(ruleIndex)">增加条件</ElButton>

      <div
        class="flex items-center gap-6px border-t border-[var(--el-border-color-lighter)] border-solid pt-8px"
      >
        <ElSelect
          :model-value="rule.applyScope"
          size="small"
          class="min-w-0 flex-1"
          @change="onApplyScopeChange(ruleIndex, $event)"
        >
          <ElOption
            v-for="option in applyScopeOptionsFor(rule.mode)"
            :key="option.value"
            :label="option.label"
            :value="option.value"
          />
        </ElSelect>

        <ElPopover :width="280" placement="bottom-end" trigger="click">
          <template #reference>
            <ElButton size="small" class="shrink-0">
              <span
                class="aggregate-color-dot mr-6px"
                :class="{ 'is-empty': !rule.colorEnabled || !rule.color }"
                :style="
                  rule.colorEnabled && rule.color ? { backgroundColor: rule.color } : undefined
                "
              />
              颜色
            </ElButton>
          </template>

          <div class="flex flex-col gap-8px">
            <ElButton size="small" class="w-full" @click="onColorChange(ruleIndex, '')">
              无填充
            </ElButton>
            <div class="aggregate-color-grid">
              <button
                v-for="color in AGGREGATE_CELL_COLORS"
                :key="color"
                type="button"
                class="aggregate-color-swatch"
                :class="{ 'is-active': rule.colorEnabled && rule.color === color }"
                :style="{ backgroundColor: color }"
                @click="onColorChange(ruleIndex, color)"
              />
            </div>
          </div>
        </ElPopover>
      </div>
    </div>

    <ElButton class="w-full" size="small" :disabled="!columns.length" @click="onAddRule">
      增加数据范围
    </ElButton>

    <ElEmpty v-if="!columns.length" description="请先选择数据源并勾选字段" :image-size="60" />
  </div>
</template>

<style scoped lang="scss">
.aggregate-color-dot {
  display: inline-block;
  width: 12px;
  height: 12px;
  border: 1px solid var(--el-border-color);
  border-radius: 3px;
  vertical-align: middle;

  &.is-empty {
    background:
      linear-gradient(
        135deg,
        transparent 44%,
        var(--el-color-danger) 45%,
        var(--el-color-danger) 55%,
        transparent 56%
      ),
      var(--el-bg-color);
  }
}

.aggregate-color-grid {
  display: grid;
  grid-template-columns: repeat(10, 1fr);
  gap: 4px;
}

.aggregate-color-swatch {
  height: 20px;
  min-width: 0;
  padding: 0;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 3px;
  cursor: pointer;

  &.is-active {
    outline: 2px solid var(--el-color-primary);
    outline-offset: 1px;
  }
}
</style>
