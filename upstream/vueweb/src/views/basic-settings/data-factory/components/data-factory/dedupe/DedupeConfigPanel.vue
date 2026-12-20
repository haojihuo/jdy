<!-- 去重节点配置：按上游字段选择去重键，保留每组首条记录。 -->
<script setup lang="ts">
import { computed } from 'vue';
import type { DedupeConfig, DedupeField } from '../../../utils/dedupePreview';

export interface DedupeFieldOption {
  code: string;
  name: string;
  type: string;
}

const props = defineProps<{
  modelValue: DedupeConfig;
  upstreamFields: DedupeFieldOption[];
}>();

const emit = defineEmits<{
  'update:modelValue': [v: DedupeConfig];
}>();

const fields = computed({
  get: () => props.modelValue.fields,
  set: (v: DedupeField[]) => emit('update:modelValue', { fields: v }),
});

const usedCodes = computed(() => new Set(fields.value.map((f) => f.fieldCode)));

function newField(): DedupeField {
  const first =
    props.upstreamFields.find((o) => !usedCodes.value.has(o.code)) ?? props.upstreamFields[0];
  return {
    fieldCode: first?.code ?? '',
    fieldName: first?.name ?? '',
    fieldType: first?.type ?? 'string',
  };
}

function addField(): void {
  if (props.upstreamFields.length === 0) return;
  fields.value = [...fields.value, newField()];
}

function updateRow(index: number, code: string): void {
  const opt = props.upstreamFields.find((o) => o.code === code);
  const next = [...fields.value];
  next[index] = {
    fieldCode: code,
    fieldName: opt?.name ?? code,
    fieldType: opt?.type ?? 'string',
  };
  fields.value = next;
}

function removeRow(index: number): void {
  fields.value = fields.value.filter((_, i) => i !== index);
}
</script>

<template>
  <div class="df-dedupe-panel">
    <p class="df-dedupe-panel__intro">
      根据所选字段组合判断重复行，保留每组第一条记录，删除其余重复记录。字段列表来自上游节点输出列。
    </p>
    <p v-if="fields.length === 0" class="df-dedupe-panel__empty">尚未添加去重字段</p>
    <div v-for="(row, idx) in fields" :key="idx" class="df-dedupe-panel__row">
      <ElSelect
        :model-value="row.fieldCode"
        filterable
        placeholder="选择去重字段"
        size="small"
        class="df-dedupe-panel__select"
        @update:model-value="updateRow(idx, String($event ?? ''))"
      >
        <ElOption
          v-for="opt in upstreamFields"
          :key="opt.code"
          :label="opt.name"
          :value="opt.code"
          :disabled="opt.code !== row.fieldCode && usedCodes.has(opt.code)"
        />
      </ElSelect>
      <ElButton type="danger" link size="small" @click="removeRow(idx)">移除</ElButton>
    </div>
    <ElButton
      type="primary"
      plain
      size="small"
      class="df-dedupe-panel__add"
      :disabled="upstreamFields.length === 0"
      @click="addField"
    >
      + 添加去重字段
    </ElButton>
  </div>
</template>

<style scoped>
.df-dedupe-panel {
  padding: 4px 0 12px;
}
.df-dedupe-panel__intro {
  margin: 0 0 12px;
  font-size: 13px;
  color: #64748b;
  line-height: 1.5;
}
.df-dedupe-panel__empty {
  margin: 0 0 12px;
  font-size: 13px;
  color: #94a3b8;
}
.df-dedupe-panel__row {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}
.df-dedupe-panel__select {
  flex: 1;
  min-width: 0;
}
.df-dedupe-panel__add {
  margin-top: 4px;
}
</style>
