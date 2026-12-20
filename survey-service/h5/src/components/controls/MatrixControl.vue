<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/**
 * 矩阵题：手机上不画表格，而是「每行一个小卡片 + 横向可滚动的选项胶囊」，拇指好点。
 * 值：matrix_radio → {rowId: colId}，matrix_checkbox → {rowId: colId[]}
 */
const props = defineProps<{ q: Question; modelValue: Record<string, string | string[]> | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: Record<string, string | string[]> | undefined): void }>();

const multi = computed(() => props.q.type === 'matrix_checkbox');
const val = computed(() => props.modelValue ?? {});

function isOn(rowId: string, colId: string) {
  const v = val.value[rowId];
  return multi.value ? Array.isArray(v) && v.includes(colId) : v === colId;
}
function toggle(rowId: string, colId: string) {
  const next: Record<string, string | string[]> = { ...val.value };
  if (multi.value) {
    const cur = Array.isArray(next[rowId]) ? [...(next[rowId] as string[])] : [];
    const i = cur.indexOf(colId);
    if (i >= 0) cur.splice(i, 1);
    else cur.push(colId);
    if (cur.length) next[rowId] = cur;
    else delete next[rowId];
  } else if (next[rowId] === colId) delete next[rowId];
  else next[rowId] = colId;
  emit('update:modelValue', Object.keys(next).length ? next : undefined);
}
function done(rowId: string) {
  const v = val.value[rowId];
  return multi.value ? Array.isArray(v) && v.length > 0 : typeof v === 'string' && v !== '';
}
</script>

<template>
  <div class="mtx">
    <div v-for="r in q.rows" :key="r.id" class="mtx__row" :class="{ 'is-done': done(r.id) }">
      <div class="mtx__row-title">
        <span class="mtx__dot" />
        {{ r.label }}
      </div>
      <div class="mtx__cols">
        <button v-for="o in q.options" :key="o.id" type="button" class="mtx__pill" :class="{ 'is-on': isOn(r.id, o.id) }" @click="toggle(r.id, o.id)">
          {{ o.label }}
        </button>
      </div>
    </div>
    <div v-if="multi" class="muted" style="font-size: 12.5px">每行可多选</div>
  </div>
</template>

<style scoped>
.mtx {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.mtx__row {
  padding: 10px 12px 12px;
  border: 1.5px solid var(--line);
  border-radius: var(--radius-sm);
  background: var(--card);
  transition: border-color 0.15s;
}
.mtx__row.is-done {
  border-color: color-mix(in srgb, var(--c) 45%, var(--line));
}
.mtx__row-title {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
  font-size: 14.5px;
  font-weight: 500;
}
.mtx__dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--line-2);
}
.is-done .mtx__dot {
  background: var(--c);
}
.mtx__cols {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.mtx__pill {
  padding: 8px 14px;
  border: 1.5px solid var(--line);
  border-radius: 999px;
  background: var(--bg);
  font-size: 14px;
  color: var(--text-2);
  transition: all 0.12s;
}
.mtx__pill.is-on {
  border-color: var(--c);
  background: var(--c);
  color: #fff;
}
</style>
