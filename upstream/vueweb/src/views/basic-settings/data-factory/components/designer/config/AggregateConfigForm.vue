<script setup lang="ts">
import { ref } from 'vue';
import FieldTypeBadge from '../../common/FieldTypeBadge.vue';
import type {
  AggregateFunc,
  AggregateGroupField,
  AggregateMetricField,
} from '../../../types/flowAggregate';

const props = defineProps<{
  upstreamFields: Array<{
    fieldCode: string;
    fieldName: string;
    fieldType: string;
    sourceNodeId?: string;
    originFieldCode?: string;
    displayName?: string;
  }>;
  modelValue: { groupFields: AggregateGroupField[]; metrics: AggregateMetricField[] };
}>();

const emit = defineEmits<{
  'update:modelValue': [v: { groupFields: AggregateGroupField[]; metrics: AggregateMetricField[] }];
}>();

const dragOverGroup = ref(false);
const dragOverMetric = ref(false);

/** 顺序参考图一（平均/最大/最小/计数/去重…）并保留「求和」 */
const FUNC_OPTIONS: { value: AggregateFunc; label: string }[] = [
  { value: 'avg', label: '平均值' },
  { value: 'max', label: '最大值' },
  { value: 'min', label: '最小值' },
  { value: 'count', label: '计数' },
  { value: 'count_distinct', label: '去重计数' },
  { value: 'sum', label: '求和' },
  { value: 'var_samp', label: '方差' },
  { value: 'stddev_samp', label: '标准差' },
  { value: 'median', label: '中位数' },
];

function labelFor(fn: AggregateFunc): string {
  return FUNC_OPTIONS.find((x) => x.value === fn)?.label ?? '';
}

function isNumericType(t: string): boolean {
  return ['int', 'integer', 'bigint', 'decimal', 'float', 'double', 'number', 'numeric'].includes(
    String(t ?? '').toLowerCase(),
  );
}

function defaultFuncForType(ft: string): AggregateFunc {
  const t = String(ft ?? '').toLowerCase();
  if (isNumericType(t)) return 'sum';
  if (t.includes('date') || t.includes('time')) return 'max';
  return 'count';
}

function nextSortOrder(list: { sortOrder: number }[]): number {
  const nums = list.map((x) => x.sortOrder);
  return (nums.length ? Math.max(...nums) : -1) + 1;
}

function displayFieldName(fieldName: string, fieldCode?: string): string {
  const hit = props.upstreamFields.find(
    (f) =>
      f.fieldName === fieldName ||
      f.fieldCode === fieldCode ||
      f.fieldCode === fieldName ||
      f.originFieldCode === fieldName,
  );
  const label = hit?.displayName?.trim();
  return label || fieldName;
}

function emitPatch(
  patch: Partial<{ groupFields: AggregateGroupField[]; metrics: AggregateMetricField[] }>,
): void {
  emit('update:modelValue', {
    groupFields: patch.groupFields ?? props.modelValue.groupFields,
    metrics: patch.metrics ?? props.modelValue.metrics,
  });
}

function parseDragField(e: DragEvent): {
  fieldCode: string;
  fieldName: string;
  fieldType: string;
  sourceNodeId?: string;
  originFieldCode?: string;
} | null {
  const raw = e.dataTransfer?.getData('application/df-aggregate-field') ?? '';
  if (!raw) return null;
  try {
    const o = JSON.parse(raw) as {
      fieldCode?: string;
      fieldName?: string;
      fieldType?: string;
      sourceNodeId?: string;
      originFieldCode?: string;
    };
    const fieldName = String(o.fieldName ?? '').trim();
    const fieldCode = String(o.fieldCode ?? '').trim();
    if (!fieldName && !fieldCode) return null;
    const originFieldCode =
      typeof o.originFieldCode === 'string' && o.originFieldCode.trim() !== ''
        ? o.originFieldCode.trim()
        : fieldName || fieldCode;
    return {
      fieldName: fieldName || fieldCode,
      fieldCode: fieldCode || fieldName,
      fieldType: String(o.fieldType ?? 'string'),
      sourceNodeId:
        typeof o.sourceNodeId === 'string' && o.sourceNodeId.trim() !== ''
          ? o.sourceNodeId.trim()
          : undefined,
      originFieldCode,
    };
  } catch {
    return null;
  }
}

function onDragStartField(
  ev: DragEvent,
  f: {
    fieldCode: string;
    fieldName: string;
    fieldType: string;
    sourceNodeId?: string;
    originFieldCode?: string;
  },
): void {
  ev.dataTransfer?.setData('application/df-aggregate-field', JSON.stringify(f));
  if (ev.dataTransfer) ev.dataTransfer.effectAllowed = 'copy';
}

function onDropGroup(ev: DragEvent): void {
  ev.preventDefault();
  dragOverGroup.value = false;
  const f = parseDragField(ev);
  if (!f) return;
  const exists = props.modelValue.groupFields.some(
    (g) => g.fieldName === f.fieldName || g.fieldCode === f.fieldCode,
  );
  if (exists) return;
  const row: AggregateGroupField = {
    fieldCode: f.fieldCode,
    fieldName: f.fieldName,
    fieldType: f.fieldType,
    sortOrder: nextSortOrder(props.modelValue.groupFields),
    ...(f.sourceNodeId ? { originNodeId: f.sourceNodeId } : {}),
    ...(f.originFieldCode ? { originFieldCode: f.originFieldCode } : {}),
  };
  emitPatch({ groupFields: [...props.modelValue.groupFields, row] });
}

function onDropMetric(ev: DragEvent): void {
  ev.preventDefault();
  dragOverMetric.value = false;
  const f = parseDragField(ev);
  if (!f) return;
  const fn = defaultFuncForType(f.fieldType);
  const idx = props.modelValue.metrics.length + 1;
  const row: AggregateMetricField = {
    fieldCode: f.fieldCode,
    fieldName: f.fieldName,
    fieldType: f.fieldType,
    aggregateFunc: fn,
    aliasCode: `metric_${idx}_${f.fieldCode}`.replace(/[^a-zA-Z0-9_]/g, '_').slice(0, 48),
    aliasName: `${displayFieldName(f.fieldName, f.fieldCode)}_${labelFor(fn)}`.slice(0, 128),
    sortOrder: nextSortOrder(props.modelValue.metrics),
    ...(f.sourceNodeId ? { originNodeId: f.sourceNodeId } : {}),
    ...(f.originFieldCode ? { originFieldCode: f.originFieldCode } : {}),
  };
  emitPatch({ metrics: [...props.modelValue.metrics, row] });
}

function removeGroup(i: number): void {
  const next = props.modelValue.groupFields
    .filter((_, j) => j !== i)
    .map((g, j) => ({ ...g, sortOrder: j }));
  emitPatch({ groupFields: next });
}

function removeMetric(i: number): void {
  const next = props.modelValue.metrics
    .filter((_, j) => j !== i)
    .map((m, j) => ({ ...m, sortOrder: j }));
  emitPatch({ metrics: next });
}

function updateMetric(i: number, patch: Partial<AggregateMetricField>): void {
  const next = props.modelValue.metrics.map((m, j) => (j === i ? { ...m, ...patch } : m));
  emitPatch({ metrics: next });
}

function allowedFuncsForRow(m: AggregateMetricField): AggregateFunc[] {
  const t = m.fieldType;
  if (isNumericType(t)) return FUNC_OPTIONS.map((x) => x.value);
  return ['count', 'max', 'min', 'count_distinct'];
}

function funcOptionsFor(m: AggregateMetricField): typeof FUNC_OPTIONS {
  const allow = new Set(allowedFuncsForRow(m));
  return FUNC_OPTIONS.filter((o) => allow.has(o.value));
}

function onMetricFuncChange(i: number, ev: Event): void {
  const el = ev.target as HTMLSelectElement;
  let v = String(el.value) as AggregateFunc;
  const m = props.modelValue.metrics[i];
  if (!allowedFuncsForRow(m).includes(v)) v = 'count';
  const oldLbl = labelFor(m.aggregateFunc);
  const newLbl = labelFor(v);
  const shown = displayFieldName(m.fieldName, m.fieldCode);
  const autoPrev = `${shown}_${oldLbl}`.slice(0, 128);
  const patch: Partial<AggregateMetricField> = { aggregateFunc: v };
  if (!m.aliasName || m.aliasName === autoPrev || m.aliasName === `${m.fieldName}_${oldLbl}`) {
    patch.aliasName = `${shown}_${newLbl}`.slice(0, 128);
  }
  updateMetric(i, patch);
}
</script>

<template>
  <div class="aggregate-config">
    <section class="aggregate-col aggregate-col--fields">
      <p class="panel-title">字段列表</p>
      <p class="panel-hint">拖拽到「分组字段」或「聚合字段」区域</p>
      <ul class="field-scroll">
        <li
          v-for="f in upstreamFields"
          :key="f.fieldCode + '_' + f.fieldName"
          class="field-item"
          draggable="true"
          @dragstart="onDragStartField($event, f)"
        >
          <FieldTypeBadge :field-type="f.fieldType" />
          <span class="field-item__name">{{ f.displayName || f.fieldName }}</span>
          <span class="field-item__code">{{ f.fieldCode }}</span>
        </li>
        <li v-if="upstreamFields.length === 0" class="panel-empty">
          请先连接上游并完成基础配置，以加载字段
        </li>
      </ul>
    </section>

    <section class="aggregate-col">
      <p class="panel-title">分组字段</p>
      <div
        class="drop-zone"
        :class="{ 'drop-zone--active': dragOverGroup }"
        @dragover.prevent="dragOverGroup = true"
        @dragleave="dragOverGroup = false"
        @drop="onDropGroup"
      >
        <template v-if="modelValue.groupFields.length">
          <div
            v-for="(g, i) in modelValue.groupFields"
            :key="'g_' + i + '_' + g.fieldName"
            class="config-row"
          >
            <FieldTypeBadge :field-type="g.fieldType" />
            <span class="grow">{{ displayFieldName(g.fieldName, g.fieldCode) }}</span>
            <button type="button" class="btn-mini" @click="removeGroup(i)">删除</button>
          </div>
        </template>
        <p v-else class="drop-placeholder">将字段拖放到此处</p>
      </div>
    </section>

    <section class="aggregate-col aggregate-col--metrics">
      <p class="panel-title">聚合字段</p>
      <div
        class="metric-drop-zone"
        :class="{ 'metric-drop-zone--active': dragOverMetric }"
        @dragover.prevent="dragOverMetric = true"
        @dragleave="dragOverMetric = false"
        @drop="onDropMetric"
      >
        <template v-if="modelValue.metrics.length">
          <div
            v-for="(m, i) in modelValue.metrics"
            :key="'m_' + i + '_' + m.aliasCode"
            class="metric-card"
          >
            <div class="metric-card__head">
              <FieldTypeBadge :field-type="m.fieldType" />
              <select
                class="metric-func-select"
                :value="m.aggregateFunc"
                @change="onMetricFuncChange(i, $event)"
              >
                <option v-for="opt in funcOptionsFor(m)" :key="opt.value" :value="opt.value">
                  {{ opt.label }}
                </option>
              </select>
              <span class="metric-src-name" :title="displayFieldName(m.fieldName, m.fieldCode)">
                {{ displayFieldName(m.fieldName, m.fieldCode) }}
              </span>
              <button type="button" class="btn-remove-metric" @click="removeMetric(i)">删除</button>
            </div>
            <div class="metric-card__body">
              <label class="metric-field">
                <span class="metric-label">显示名称</span>
                <input
                  class="metric-input"
                  type="text"
                  maxlength="128"
                  placeholder="输出列显示名"
                  :value="m.aliasName"
                  @input="updateMetric(i, { aliasName: ($event.target as HTMLInputElement).value })"
                />
              </label>
              <label class="metric-field">
                <span class="metric-label">字段标识</span>
                <input
                  class="metric-input metric-input--mono"
                  type="text"
                  maxlength="64"
                  placeholder="alias_code"
                  :value="m.aliasCode"
                  @input="updateMetric(i, { aliasCode: ($event.target as HTMLInputElement).value })"
                />
              </label>
            </div>
          </div>
        </template>
        <p v-else class="drop-placeholder">将字段拖放到此处作为聚合指标</p>
      </div>
    </section>
  </div>
</template>

<style scoped>
.aggregate-config {
  display: grid;
  grid-template-columns: 280px 1fr 1fr;
  gap: 24px;
  height: 100%;
  min-height: 0;
  align-items: stretch;
  background: #ffffff;
  padding: 16px;
  border-radius: 8px;
  border: 1px solid #eef1f5;
  box-sizing: border-box;
}

.aggregate-col {
  min-height: 0;
}

.aggregate-col--fields {
  border-right: 1px solid #eef1f5;
  padding-right: 12px;
  min-height: 0;
  display: flex;
  flex-direction: column;
}

.aggregate-col--metrics {
  min-width: 0;
  display: flex;
  flex-direction: column;
  min-height: 0;
}

.aggregate-col:not(.aggregate-col--fields):not(.aggregate-col--metrics) {
  display: flex;
  flex-direction: column;
  min-height: 0;
}

.panel-title {
  font-size: 14px;
  font-weight: 600;
  color: #1f2937;
  margin: 0 0 12px;
}

.panel-hint {
  margin: 0 0 10px;
  font-size: 12px;
  color: #64748b;
}

.panel-title,
.panel-hint {
  flex-shrink: 0;
}

.field-scroll {
  list-style: none;
  margin: 0;
  padding: 0;
  flex: 1;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
}

.field-item,
.config-row {
  min-height: 40px;
  display: flex;
  align-items: center;
  gap: 8px;
  border-bottom: 1px solid #eef1f5;
  padding: 0 10px;
}

.field-item {
  cursor: grab;
  background: #f8fafc;
}

.field-item:hover {
  background: #eef6ff;
  color: #1677ff;
}

.field-item__name {
  flex: 1;
  min-width: 0;
  font-size: 13px;
}

.field-item__code {
  font-size: 11px;
  color: #94a3b8;
}

.panel-empty {
  padding: 12px;
  font-size: 13px;
  color: #94a3b8;
}

.drop-zone {
  border: 1px dashed #cbd5e1;
  border-radius: 8px;
  flex: 1;
  min-height: 120px;
  overflow-y: auto;
  background: #fafafa;
  transition:
    border-color 0.15s,
    background 0.15s;
}

.drop-zone--active {
  border-color: #1677ff;
  background: #f0f7ff;
}

.metric-drop-zone {
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
  flex: 1;
  min-height: 160px;
  overflow-y: auto;
  padding: 10px;
  background: #f8fafc;
  transition:
    border-color 0.15s,
    background 0.15s;
}

.metric-drop-zone--active {
  border-color: #1677ff;
  background: #eff6ff;
}

.drop-placeholder {
  margin: 0;
  padding: 24px 12px;
  text-align: center;
  font-size: 13px;
  color: #94a3b8;
}

.config-row .grow {
  flex: 1;
  min-width: 0;
  font-size: 13px;
}

.btn-mini {
  font-size: 12px;
  padding: 4px 10px;
  border-radius: 6px;
  border: 1px solid #e2e8f0;
  background: #fff;
  cursor: pointer;
  color: #475569;
}

.btn-mini:hover {
  border-color: #fecaca;
  color: #b91c1c;
}

.metric-card {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 10px 12px;
  margin-bottom: 10px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
}

.metric-card:last-child {
  margin-bottom: 0;
}

.metric-card__head {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}

.metric-func-select {
  min-width: 108px;
  max-width: 120px;
  font-size: 13px;
  font-weight: 500;
  color: #0f766e;
  padding: 6px 8px;
  border-radius: 8px;
  border: 1px solid #99f6e4;
  background: #ecfdf5;
  cursor: pointer;
}

.metric-func-select:focus {
  outline: none;
  border-color: #14b8a6;
  box-shadow: 0 0 0 2px rgba(20, 184, 166, 0.2);
}

.metric-src-name {
  flex: 1;
  min-width: 0;
  font-size: 13px;
  font-weight: 500;
  color: #334155;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.btn-remove-metric {
  font-size: 12px;
  padding: 5px 12px;
  border-radius: 8px;
  border: 1px solid #e2e8f0;
  background: #fff;
  color: #64748b;
  cursor: pointer;
  flex-shrink: 0;
}

.btn-remove-metric:hover {
  border-color: #fecaca;
  background: #fef2f2;
  color: #b91c1c;
}

.metric-card__body {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}

@media (max-width: 1100px) {
  .metric-card__body {
    grid-template-columns: 1fr;
  }
}

.metric-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.metric-label {
  font-size: 11px;
  font-weight: 500;
  color: #64748b;
  letter-spacing: 0.02em;
}

.metric-input {
  width: 100%;
  font-size: 13px;
  padding: 7px 10px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #fafafa;
  color: #1e293b;
  box-sizing: border-box;
}

.metric-input:focus {
  outline: none;
  border-color: #94a3b8;
  background: #fff;
}

.metric-input--mono {
  font-family:
    ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', 'Courier New',
    monospace;
  font-size: 12px;
  color: #475569;
}
</style>
