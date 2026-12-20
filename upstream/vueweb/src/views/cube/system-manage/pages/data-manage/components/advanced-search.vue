<script setup lang="ts">
import type { AdvancedSearchFieldMeta } from '../../../types';

defineOptions({ name: 'SystemManageAdvancedSearch' });

const props = defineProps<{
  fields: AdvancedSearchFieldMeta[];
}>();

const model = defineModel<Record<string, unknown>>({ required: true });

function ensureKey(key: string): unknown {
  return model.value[key];
}

function setKey(key: string, value: unknown): void {
  model.value = { ...model.value, [key]: value };
}

function multiModel(key: string): string[] {
  const raw = model.value[key];
  if (Array.isArray(raw)) return raw.map((x) => String(x));
  return [];
}

function setMulti(key: string, value: string[]): void {
  setKey(key, value);
}

function rangeModel(key: string): string[] {
  const raw = model.value[key];
  if (Array.isArray(raw) && raw.length >= 2) return [String(raw[0] ?? ''), String(raw[1] ?? '')];
  return ['', ''];
}

function fieldPlaceholder(field: AdvancedSearchFieldMeta): string {
  if (field.type === 'number' && field.numberDisplay?.formatType === 'percent') {
    return `请输入${field.label}，按百分比数值`;
  }
  return `请输入${field.label}`;
}

function setRange(key: string, value: string[] | null | undefined): void {
  if (!value || value.length < 2) {
    setKey(key, []);
    return;
  }
  setKey(key, [value[0], value[1]]);
}
</script>

<template>
  <div class="advanced-search-form">
    <div v-for="field in props.fields" :key="field.key" class="advanced-search-field">
      <div class="advanced-search-field__label">{{ field.label }}</div>
      <div class="advanced-search-field__control">
        <ElInput
          v-if="field.control === 'input'"
          :model-value="String(ensureKey(field.key) ?? '')"
          clearable
          :placeholder="fieldPlaceholder(field)"
          @update:model-value="(v: string) => setKey(field.key, v)"
        />
        <ElDatePicker
          v-else-if="field.control === 'date' || field.control === 'datetime'"
          :model-value="(ensureKey(field.key) as string) || null"
          :type="field.control === 'datetime' ? 'datetime' : 'date'"
          :value-format="field.dateValueFormat"
          :format="field.dateFormat"
          clearable
          class="advanced-search-field__picker"
          :teleported="false"
          :placeholder="field.control === 'datetime' ? '选择日期时间' : '选择日期'"
          @update:model-value="(v: string | null) => setKey(field.key, v ?? '')"
        />
        <ElDatePicker
          v-else-if="field.control === 'daterange'"
          :model-value="
            rangeModel(field.key).every((x) => !String(x).trim())
              ? null
              : (rangeModel(field.key) as [string, string])
          "
          :type="field.dateRangePickerType === 'datetimerange' ? 'datetimerange' : 'daterange'"
          :value-format="field.dateValueFormat"
          :format="field.dateFormat"
          range-separator="~"
          start-placeholder="开始"
          end-placeholder="结束"
          clearable
          class="advanced-search-field__picker"
          :teleported="false"
          @update:model-value="(v: string[] | null | undefined) => setRange(field.key, v ?? null)"
        />
        <ElSelect
          v-else-if="field.control === 'select'"
          :model-value="(ensureKey(field.key) as string) || ''"
          class="advanced-search-field__select"
          clearable
          filterable
          placeholder="请选择"
          :teleported="false"
          popper-class="advanced-search-select-popper"
          @update:model-value="(v: string | undefined) => setKey(field.key, v ?? '')"
        >
          <ElOption
            v-for="opt in field.options"
            :key="`${field.key}_${opt.value}`"
            :label="opt.label"
            :value="opt.value"
          />
        </ElSelect>
        <ElSelect
          v-else-if="field.control === 'multiselect'"
          :model-value="multiModel(field.key)"
          class="advanced-search-field__select"
          multiple
          collapse-tags
          collapse-tags-tooltip
          clearable
          filterable
          placeholder="请选择"
          :teleported="false"
          popper-class="advanced-search-select-popper"
          @update:model-value="(v: string[] | undefined) => setMulti(field.key, v ?? [])"
        >
          <ElOption
            v-for="opt in field.options"
            :key="`${field.key}_${opt.value}`"
            :label="opt.label"
            :value="opt.value"
          />
        </ElSelect>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.advanced-search-form {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 14px 18px;
  max-height: min(60vh, 420px);
  padding-right: 2px;
  overflow: auto;
}

.advanced-search-field {
  display: flex;
  min-width: 0;
  flex-direction: column;
  gap: 6px;
}

.advanced-search-field__label {
  font-size: 12px;
  font-weight: 600;
  color: var(--el-text-color-regular);
}

.advanced-search-field__control {
  min-width: 0;
}

.advanced-search-field__control :deep(.el-input),
.advanced-search-field__control :deep(.el-select),
.advanced-search-field__picker {
  width: 100%;
}
</style>
