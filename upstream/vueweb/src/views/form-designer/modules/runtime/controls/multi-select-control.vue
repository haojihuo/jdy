<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import type { FormRuntimeMode } from '../types';
import {
  getRuntimeOptions,
  isRuntimeOptionColorEnabled,
  resolveRuntimeOptionLabelStyle,
  resolveRuntimeOptionLabelStyleByValue,
} from '../utils/options';

defineOptions({ name: 'MultiSelectControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<unknown[] | undefined>();

const options = computed(() => getRuntimeOptions(props.field));

const placeholder = computed(() => {
  const raw = props.field.specialSettings?.placeholder;
  return typeof raw === 'string' && raw.trim() ? raw : '请选择';
});

const optionColorEnabled = computed(() => isRuntimeOptionColorEnabled(props.field));

const isReadonlyDisplay = computed(() => Boolean(props.readonly || props.disabled));

const readonlySelectedValues = computed(() => {
  const raw = model.value;
  if (!Array.isArray(raw)) return [];
  return raw.map((item) => String(item ?? '')).filter(Boolean);
});

function resolveOptionDisplayLabel(value: unknown): string {
  const valueKey = String(value ?? '');
  if (!valueKey) return '';
  return options.value.find((option) => option.value === valueKey)?.label ?? valueKey;
}

function resolveTagLabel(item: { value?: unknown; currentLabel?: unknown }): string {
  const fromSelect = String(item.currentLabel ?? '').trim();
  if (fromSelect) return fromSelect;
  return resolveOptionDisplayLabel(item.value);
}
</script>

<template>
  <div
    class="form-runtime-multi-select-control"
    :class="{
      'form-runtime-multi-select-control--option-color': optionColorEnabled,
      'form-runtime-multi-select-control--readonly': isReadonlyDisplay,
    }"
    :data-mode="mode"
  >
    <div v-if="isReadonlyDisplay" class="form-runtime-multi-select-control__readonly-tags">
      <span
        v-for="value in readonlySelectedValues"
        :key="value"
        class="form-runtime-multi-select-control__readonly-tag"
        :class="{ 'form-runtime-multi-select-control__readonly-tag--color': optionColorEnabled }"
        :style="resolveRuntimeOptionLabelStyleByValue(field, value)"
      >
        {{ resolveOptionDisplayLabel(value) }}
      </span>
      <span
        v-if="!readonlySelectedValues.length"
        class="form-runtime-multi-select-control__readonly-empty"
      >
        {{ placeholder }}
      </span>
    </div>
    <ElSelect
      v-else
      v-model="model"
      class="form-runtime-multi-select-control__select"
      multiple
      collapse-tags
      collapse-tags-tooltip
      :placeholder="placeholder"
      clearable
    >
      <template v-if="optionColorEnabled" #tag="{ data, deleteTag, selectDisabled }">
        <ElTag
          v-for="item in data"
          :key="String(item.value)"
          class="form-runtime-multi-select-control__tag"
          :closable="!selectDisabled && !item.isDisabled"
          disable-transitions
          @close="deleteTag($event, item)"
        >
          <span
            class="form-runtime-multi-select-control__tag-label"
            :class="{ 'form-runtime-multi-select-control__tag-label--color': optionColorEnabled }"
            :style="resolveRuntimeOptionLabelStyleByValue(field, item.value)"
          >
            {{ resolveTagLabel(item) }}
          </span>
        </ElTag>
      </template>
      <template v-if="optionColorEnabled">
        <ElOption
          v-for="(option, index) in options"
          :key="option.value"
          :label="option.label"
          :value="option.value"
        >
          <span
            class="form-runtime-multi-select-control__option-label"
            :style="resolveRuntimeOptionLabelStyle(field, index)"
          >
            {{ option.label }}
          </span>
        </ElOption>
      </template>
      <template v-else>
        <ElOption
          v-for="option in options"
          :key="option.value"
          :label="option.label"
          :value="option.value"
        />
      </template>
    </ElSelect>
  </div>
</template>

<style scoped lang="scss">
.form-runtime-multi-select-control {
  width: 100%;
}

.form-runtime-multi-select-control__select {
  width: 100%;

  :deep(.el-select__wrapper) {
    height: auto;
    min-height: 38px;
    padding-top: 4px;
    padding-bottom: 4px;
  }

  :deep(.el-select__selection) {
    flex-wrap: wrap;
    gap: 4px;
  }

  :deep(.form-runtime-multi-select-control__tag) {
    max-width: 100%;
  }

  :deep(.form-runtime-multi-select-control__tag-label) {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    vertical-align: middle;
  }
}

.form-runtime-multi-select-control--readonly {
  .form-runtime-multi-select-control__readonly-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    min-height: 32px;
    align-items: center;
    padding: 4px 11px;
    border-radius: var(--el-border-radius-base, 4px);
    background: var(--el-fill-color-blank, #fff);
    box-shadow: var(--cube-form-control-inset-shadow, 0 0 0 1px #e5e7eb inset);
  }

  .form-runtime-multi-select-control__readonly-tag {
    display: inline-flex;
    align-items: center;
    min-height: 22px;
    padding: 0 8px;
    border-radius: 4px;
    font-size: 12px;
    line-height: 1.4;
    color: var(--el-text-color-regular, #606266);
    background-color: #f0f6ff;
    border: 1px solid #d9e2f2;
  }

  .form-runtime-multi-select-control__readonly-empty {
    font-size: 13px;
    line-height: 1.4;
    color: #8a93a8;
  }

  &.form-runtime-multi-select-control--option-color {
    .form-runtime-multi-select-control__readonly-tag {
      background-color: transparent;
      border-color: transparent;
      padding-inline: 0;
    }

    .form-runtime-multi-select-control__readonly-tag--color {
      opacity: 0.72;
    }
  }
}
</style>
