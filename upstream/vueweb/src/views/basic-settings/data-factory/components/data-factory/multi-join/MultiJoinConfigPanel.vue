<script setup lang="ts">
import type {
  MultiJoinDimension,
  MultiJoinMeasure,
  MultiJoinStrategy,
} from '../../../utils/multiJoinNodeConfig';

export type MultiJoinSourceRow = {
  name: string;
  tableName: string;
  fieldCount: number;
  sourceType: string;
  columns: string[];
  /** column name -> raw field type, drives the badge on the left of each select */
  columnTypes: Record<string, string>;
  /** column key -> 展示名（带子表时为中文） */
  columnLabels?: Record<string, string>;
};

export type MultiJoinUiLabels = {
  wait2: string;
  unknownType: string;
  dimMap: string;
  dimHint: string;
  filterEmpty: string;
  sourceMeta: string;
  none: string;
  del: string;
  addDim: string;
  measures: string;
  measureHint: string;
  addMeasure: string;
  edit: string;
  unnamed: string;
  drag: string;
};

const props = defineProps<{
  incomingCount: number;
  sources: MultiJoinSourceRow[];
  errors: string[];
  warnings: string[];
  labels: MultiJoinUiLabels;
  /** raw field type -> badge kind (abc / 123 / calendar / arr) */
  typeBadge: (rawType: string) => string;
}>();

defineModel<MultiJoinStrategy>('strategy', { required: true });
const dimensions = defineModel<MultiJoinDimension[]>('dimensions', { required: true });
const measures = defineModel<MultiJoinMeasure[]>('measures', { required: true });
const filterEmpty = defineModel<boolean>('filterEmpty', { required: true });

defineEmits<{
  addDimension: [];
  removeDimension: [id: string];
  addMeasure: [];
  editMeasure: [id: string];
  removeMeasure: [id: string];
}>();

const dragFrom = { index: -1 };

function columnLabel(src: MultiJoinSourceRow, col: string): string {
  const hit = src.columnLabels?.[col];
  return typeof hit === 'string' && hit.trim() !== '' ? hit.trim() : col;
}

function onMeasureDragStart(index: number, ev: DragEvent): void {
  dragFrom.index = index;
  ev.dataTransfer?.setData('text/plain', String(index));
  if (ev.dataTransfer) ev.dataTransfer.effectAllowed = 'move';
}

function onMeasureDrop(index: number, ev: DragEvent): void {
  ev.preventDefault();
  const from = dragFrom.index;
  dragFrom.index = -1;
  if (from < 0 || from === index) return;
  const next = [...measures.value];
  const [item] = next.splice(from, 1);
  if (!item) return;
  next.splice(index, 0, item);
  measures.value = next;
}

/** Output name is derived by deriveMultiJoinDimensionNames; here we only write the mapping */
function patchDimField(id: string, index: number, value: string): void {
  dimensions.value = dimensions.value.map((d) => {
    if (d.id !== id) return d;
    const fields = [...d.fields];
    while (fields.length < index) fields.push('');
    fields[index] = value;
    return { ...d, fields };
  });
}

/** Source chip tooltip: table name / field count / source type */
function chipTitle(src: MultiJoinSourceRow): string {
  return props.labels.sourceMeta
    .replace('{name}', src.name)
    .replace('{table}', src.tableName || '-')
    .replace('{count}', String(src.fieldCount))
    .replace('{type}', src.sourceType || props.labels.unknownType);
}

function cellBadge(src: MultiJoinSourceRow, field: string): string {
  const key = String(field ?? '').trim();
  if (!key) return '';
  return props.typeBadge(src.columnTypes?.[key] ?? '');
}
</script>

<template>
  <div class="mj-panel">
    <p v-if="incomingCount < 2" class="inspector__placeholder">{{ labels.wait2 }}</p>
    <template v-else>
      <section class="mj-section">
        <div class="mj-section__head">
          <h3 class="mj-section__title">{{ labels.dimMap }}</h3>
          <label class="mj-filter">
            <input v-model="filterEmpty" type="checkbox" />
            {{ labels.filterEmpty }}
          </label>
        </div>
        <p class="mj-section__hint">{{ labels.dimHint }}</p>
        <div class="mj-grid">
          <div class="mj-grid__inner">
            <div class="mj-grid__row mj-grid__row--head">
              <template v-for="(src, idx) in sources" :key="'h' + idx">
                <span v-if="idx > 0" class="mj-eq" aria-hidden="true"></span>
                <span class="mj-chip" :title="chipTitle(src)">
                  <i class="mj-chip__icon" aria-hidden="true"></i>
                  <span class="mj-chip__text">{{ src.name }}</span>
                </span>
              </template>
              <span class="mj-grid__tail"></span>
            </div>
            <div v-for="d in dimensions" :key="d.id" class="mj-grid__row">
              <template v-for="(src, idx) in sources" :key="'c' + idx">
                <span v-if="idx > 0" class="mj-eq">=</span>
                <span class="mj-cell" :data-kind="cellBadge(src, d.fields[idx] ?? '')">
                  <i class="mj-badge" aria-hidden="true"></i>
                  <select
                    class="mj-cell__select"
                    :value="d.fields[idx] ?? ''"
                    :title="d.fields[idx] || labels.none"
                    @change="patchDimField(d.id, idx, ($event.target as HTMLSelectElement).value)"
                  >
                    <option value="">{{ labels.none }}</option>
                    <option
                      v-if="
                        (d.fields[idx] ?? '') !== '' && !src.columns.includes(d.fields[idx] ?? '')
                      "
                      :value="d.fields[idx]"
                    >
                      {{ d.fields[idx] }}
                    </option>
                    <option v-for="col in src.columns" :key="col" :value="col">
                      {{ columnLabel(src, col) }}
                    </option>
                  </select>
                </span>
              </template>
              <button
                type="button"
                class="mj-trash mj-grid__tail"
                :title="labels.del"
                :aria-label="labels.del"
                @click="$emit('removeDimension', d.id)"
              >
                <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true">
                  <path
                    fill="currentColor"
                    d="M6 1h4l1 1h3v1H2V2h3l1-1zm-2 4h8l-.7 9H4.7L4 5zm2 1v7h1V6H6zm3 0v7h1V6H9z"
                  />
                </svg>
              </button>
            </div>
          </div>
        </div>
        <button type="button" class="mj-add" @click="$emit('addDimension')">
          + {{ labels.addDim }}
        </button>
      </section>
      <section class="mj-section">
        <div class="mj-section__head">
          <h3 class="mj-section__title">{{ labels.measures }}</h3>
        </div>
        <p class="mj-section__hint">{{ labels.measureHint }}</p>
        <ul class="mj-mlist">
          <li
            v-for="(m, idx) in measures"
            :key="m.id"
            class="mj-mrow"
            draggable="true"
            @dragstart="onMeasureDragStart(idx, $event)"
            @dragover.prevent
            @drop="onMeasureDrop(idx, $event)"
          >
            <span class="mj-mrow__grip" :title="labels.drag" aria-hidden="true">::</span>
            <button
              type="button"
              class="mj-mrow__name"
              :title="labels.edit"
              @click="$emit('editMeasure', m.id)"
            >
              {{ m.output_field || labels.unnamed }}
            </button>
            <button
              type="button"
              class="mj-mrow__icon"
              :title="labels.edit"
              :aria-label="labels.edit"
              @click="$emit('editMeasure', m.id)"
            >
              <svg viewBox="0 0 16 16" width="13" height="13" aria-hidden="true">
                <path
                  fill="currentColor"
                  d="M2 11.5V14h2.5l7.2-7.2-2.5-2.5L2 11.5zm10.7-7.2 1.1-1.1a1 1 0 0 0 0-1.4l-1.6-1.6a1 1 0 0 0-1.4 0l-1.1 1.1 2.5 2.5z"
                />
              </svg>
            </button>
            <button
              type="button"
              class="mj-mrow__icon mj-mrow__icon--del"
              :title="labels.del"
              :aria-label="labels.del"
              @click="$emit('removeMeasure', m.id)"
            >
              <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true">
                <path
                  fill="currentColor"
                  d="M6 1h4l1 1h3v1H2V2h3l1-1zm-2 4h8l-.7 9H4.7L4 5zm2 1v7h1V6H6zm3 0v7h1V6H9z"
                />
              </svg>
            </button>
          </li>
        </ul>
        <button type="button" class="mj-add" @click="$emit('addMeasure')">
          + {{ labels.addMeasure }}
        </button>
      </section>
      <ul v-if="errors.length > 0" class="mj-msgs mj-msgs--err">
        <li v-for="(msg, i) in errors" :key="'e' + i">{{ msg }}</li>
      </ul>
      <ul v-if="warnings.length > 0" class="mj-msgs mj-msgs--warn">
        <li v-for="(msg, i) in warnings" :key="'w' + i">{{ msg }}</li>
      </ul>
    </template>
  </div>
</template>

<style scoped src="../../../styles/flow-designer.css"></style>

<style scoped>
.mj-panel {
  padding: 8px 12px 16px;
  overflow: auto;
  max-height: 100%;
}
.mj-section {
  margin-bottom: 14px;
}
.mj-section__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 8px;
}
.mj-section__title {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
}
.mj-section__hint {
  margin: -4px 0 8px;
  color: #94a3b8;
  font-size: 11px;
  line-height: 1.5;
}
.mj-filter {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: #475569;
  cursor: pointer;
  user-select: none;
  white-space: nowrap;
}

/* Dimension grid: head and body share one horizontal scroller so columns stay aligned */
.mj-grid {
  overflow-x: auto;
  max-width: 100%;
  padding-bottom: 4px;
}
.mj-grid__inner {
  display: inline-flex;
  flex-direction: column;
  gap: 6px;
  min-width: 100%;
}
.mj-grid__row {
  display: flex;
  align-items: center;
  gap: 6px;
}
.mj-grid__row--head {
  margin-bottom: 2px;
}
.mj-grid__tail {
  flex: 0 0 28px;
  width: 28px;
  text-align: center;
}
.mj-eq {
  flex: 0 0 14px;
  width: 14px;
  text-align: center;
  color: #94a3b8;
  font-size: 12px;
}

.mj-chip {
  box-sizing: border-box;
  flex: 0 0 168px;
  width: 168px;
  height: 28px;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 0 8px;
  border: 1px solid #dbe3ee;
  border-radius: 4px;
  background: #f3f6fa;
  color: #475569;
  font-size: 12px;
  font-weight: 600;
  cursor: default;
}
.mj-chip__icon {
  flex: 0 0 12px;
  width: 12px;
  height: 10px;
  border: 1px solid #94a3b8;
  border-top-width: 3px;
  border-radius: 2px;
}
.mj-chip__text {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.mj-cell {
  position: relative;
  flex: 0 0 168px;
  width: 168px;
  display: inline-block;
}
.mj-cell__select {
  box-sizing: border-box;
  width: 100%;
  height: 28px;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  padding: 0 6px 0 34px;
  font-size: 12px;
  background: #fff;
}
.mj-badge {
  position: absolute;
  top: 4px;
  left: 4px;
  width: 26px;
  height: 20px;
  border-radius: 3px;
  background: #f3f6fa;
  color: #8a94a6;
  font-size: 10px;
  font-style: normal;
  font-weight: 600;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  pointer-events: none;
  user-select: none;
}
.mj-cell[data-kind='abc'] .mj-badge::before {
  content: 'abc';
}
.mj-cell[data-kind='123'] .mj-badge::before {
  content: '123';
}
.mj-cell[data-kind='calendar'] .mj-badge::before {
  content: 'date';
  font-size: 9px;
}
.mj-cell[data-kind='arr'] .mj-badge::before {
  content: '[ ]';
}
.mj-add {
  border: 0;
  background: none;
  color: #16a34a;
  cursor: pointer;
  font-size: 12px;
  font-weight: 600;
  padding: 6px 0 2px;
}
.mj-trash {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: 0;
  background: none;
  color: #94a3b8;
  cursor: pointer;
  padding: 4px 0;
}
.mj-trash:hover {
  color: #ef4444;
}
.mj-mlist {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.mj-mrow {
  display: flex;
  align-items: center;
  gap: 6px;
  height: 32px;
  padding: 0 6px 0 4px;
  border: 1px solid #e2e8f0;
  border-radius: 4px;
  background: #fff;
}
.mj-mrow__grip {
  flex: 0 0 16px;
  color: #cbd5e1;
  cursor: grab;
  letter-spacing: -1px;
  font-size: 12px;
  user-select: none;
}
.mj-mrow__name {
  flex: 1;
  min-width: 0;
  border: 0;
  background: none;
  text-align: left;
  font-size: 12px;
  color: #0f172a;
  cursor: pointer;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  padding: 0;
}
.mj-mrow__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  border: 0;
  background: none;
  color: #94a3b8;
  cursor: pointer;
  padding: 0;
}
.mj-mrow__icon:hover {
  color: #2563eb;
}
.mj-mrow__icon--del:hover {
  color: #ef4444;
}
.mj-msgs {
  margin: 8px 0 0;
  padding-left: 18px;
  font-size: 12px;
}
.mj-msgs--err {
  color: #b91c1c;
}
.mj-msgs--warn {
  color: #b45309;
}
</style>
