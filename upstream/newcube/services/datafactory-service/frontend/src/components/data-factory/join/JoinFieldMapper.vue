<script setup lang="ts">
import { Delete } from '@element-plus/icons-vue'

/** 与 FlowDesignerPage 中 joinConditionRows 单项结构一致 */
export interface JoinConditionRow {
  id: string
  leftField: string
  rightField: string
}

export interface JoinFieldOption {
  code: string
  name: string
  type: string
}

const props = defineProps<{
  rows: JoinConditionRow[]
  leftFieldOptions: JoinFieldOption[]
  rightFieldOptions: JoinFieldOption[]
  /** 上游节点名称，用于列头说明 */
  leftSourceName: string
  rightSourceName: string
}>()

const emit = defineEmits<{
  /** 修改某一行的左/右字段后由父组件写回 store 并 syncJoinConditionsToNode */
  patchRow: [payload: { id: string; leftField?: string; rightField?: string }]
  add: []
  remove: [id: string]
}>()

function onLeftChange(id: string, ev: Event): void {
  const v = (ev.target as HTMLSelectElement).value
  emit('patchRow', { id, leftField: v })
}

function onRightChange(id: string, ev: Event): void {
  const v = (ev.target as HTMLSelectElement).value
  emit('patchRow', { id, rightField: v })
}

function canRemove(): boolean {
  return props.rows.length > 1
}
</script>

<template>
  <section class="jfm" aria-label="连接字段">
    <h3 class="jfm__title">添加连接字段</h3>
    <div
      v-for="(row, idx) in rows"
      :key="row.id"
      class="jfm__row"
    >
      <div class="jfm__block">
        <p class="jfm__label" :class="{ 'jfm__label--hidden': idx > 0 }">
          左侧：<span>{{ leftSourceName }}</span>
        </p>
        <div class="jfm__controls">
          <select
            class="jfm__select"
            :value="row.leftField"
            @change="onLeftChange(row.id, $event)"
          >
            <option value="" disabled>请选择左侧字段</option>
            <option v-for="opt in leftFieldOptions" :key="opt.code" :value="opt.code">
              {{ opt.name }}（{{ opt.type }}）
            </option>
          </select>
        </div>
      </div>
      <span class="jfm__eq" aria-hidden="true">=</span>
      <div class="jfm__block">
        <p class="jfm__label" :class="{ 'jfm__label--hidden': idx > 0 }">
          右侧：<span>{{ rightSourceName }}</span>
        </p>
        <div class="jfm__controls">
          <select
            class="jfm__select"
            :value="row.rightField"
            @change="onRightChange(row.id, $event)"
          >
            <option value="" disabled>请选择右侧字段</option>
            <option v-for="opt in rightFieldOptions" :key="opt.code" :value="opt.code">
              {{ opt.name }}（{{ opt.type }}）
            </option>
          </select>
          <button
            type="button"
            class="jfm__del"
            :disabled="!canRemove()"
            title="删除本行连接条件"
            aria-label="删除本行连接条件"
            @click="emit('remove', row.id)"
          >
            <el-icon :size="16"><Delete /></el-icon>
          </button>
        </div>
      </div>
    </div>
    <button type="button" class="jfm__add" @click="emit('add')">+ 添加</button>
  </section>
</template>

<style scoped>
.jfm {
  width: 100%;
  border: 1px solid var(--border-subtle, #e8ecf1);
  border-radius: 10px;
  padding: 14px 14px 12px;
  background: #fff;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
}
.jfm__title {
  margin: 0 0 12px;
  font-size: 14px;
  font-weight: 600;
  color: var(--text-primary, #0f172a);
}
.jfm__row {
  display: grid;
  grid-template-columns: 1fr auto 1fr;
  gap: 12px;
  align-items: end;
}
.jfm__row + .jfm__row {
  margin-top: 12px;
}
.jfm__label {
  margin: 0 0 6px;
  font-size: 12px;
  color: var(--text-secondary, #64748b);
}
.jfm__label--hidden {
  visibility: hidden;
  min-height: 1.25em;
}
.jfm__label span {
  color: var(--primary-color, #1677ff);
  font-weight: 500;
}
.jfm__controls {
  display: flex;
  gap: 8px;
  align-items: center;
}
.jfm__select {
  flex: 1;
  min-width: 0;
  height: 34px;
  border: 1px solid var(--border-color, #d1d5db);
  border-radius: 8px;
  padding: 0 10px;
  background: #fff;
  color: var(--text-primary, #111827);
  font-size: 13px;
}
.jfm__eq {
  padding-bottom: 8px;
  color: var(--primary-color, #1677ff);
  font-weight: 700;
  font-size: 15px;
}
.jfm__del {
  flex-shrink: 0;
  width: 34px;
  height: 34px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: 1px solid var(--border-color, #e5e7eb);
  border-radius: 8px;
  background: #fff;
  color: #64748b;
  cursor: pointer;
  transition:
    color 0.15s ease,
    border-color 0.15s ease,
    background 0.15s ease;
}
.jfm__del:hover:not(:disabled) {
  color: #ef4444;
  border-color: #fecaca;
  background: #fef2f2;
}
.jfm__del:disabled {
  opacity: 0.35;
  cursor: not-allowed;
}
.jfm__add {
  margin-top: 12px;
  border: 0;
  background: transparent;
  color: #059669;
  font-size: 14px;
  font-weight: 500;
  cursor: pointer;
  padding: 4px 0;
}
.jfm__add:hover {
  text-decoration: underline;
}
</style>
