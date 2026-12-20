<script setup lang="ts">
import { Delete } from '@element-plus/icons-vue';
import type { SelectedDbField } from '../../../api/connections';

defineProps<{
  fields: SelectedDbField[];
}>();

const emit = defineEmits<{
  (e: 'update-field', index: number, patch: Partial<SelectedDbField>): void;
  (e: 'remove', index: number): void;
}>();

const typeOptions = [
  { value: 'string', label: '文本' },
  { value: 'integer', label: '整数' },
  { value: 'decimal', label: '小数' },
  { value: 'date', label: '日期' },
  { value: 'datetime', label: '日期时间' },
  { value: 'boolean', label: '布尔' },
];
</script>

<template>
  <div class="selected-table">
    <p v-if="fields.length === 0" class="hint">请在中间栏勾选字段</p>
    <table v-else class="field-table">
      <colgroup>
        <col class="col-source" />
        <col class="col-alias" />
        <col class="col-type" />
        <col class="col-action" />
      </colgroup>
      <thead>
        <tr>
          <th>源列名</th>
          <th>别名</th>
          <th>类型</th>
          <th class="th-action" />
        </tr>
      </thead>
      <tbody>
        <tr v-for="(f, idx) in fields" :key="f.source_column_name">
          <td class="mono" :title="f.source_column_name">{{ f.source_column_name }}</td>
          <td>
            <input
              :value="f.field_name"
              type="text"
              class="cell-input"
              :title="f.field_name"
              @input="
                emit('update-field', idx, { field_name: ($event.target as HTMLInputElement).value })
              "
            />
          </td>
          <td>
            <select
              :value="f.field_type"
              class="cell-select"
              @change="
                emit('update-field', idx, {
                  field_type: ($event.target as HTMLSelectElement).value,
                })
              "
            >
              <option v-for="opt in typeOptions" :key="opt.value" :value="opt.value">
                {{ opt.label }}
              </option>
            </select>
          </td>
          <td class="td-action">
            <button
              type="button"
              class="row-del"
              title="移除"
              aria-label="移除字段"
              @click="emit('remove', idx)"
            >
              <ElIcon :size="16"><Delete /></ElIcon>
            </button>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.selected-table {
  flex: 1;
  min-height: 0;
  overflow: auto;
  overflow-x: hidden;
}
.field-table {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
  font-size: 12px;
}
.col-source {
  width: 26%;
}
.col-alias {
  width: 44%;
}
.col-type {
  width: 22%;
}
.col-action {
  width: 40px;
}
th,
td {
  border-bottom: 1px solid #eef1f5;
  padding: 8px 6px;
  text-align: left;
  vertical-align: middle;
}
th {
  color: #64748b;
  font-weight: 600;
  position: sticky;
  top: 0;
  background: #f8fafc;
  z-index: 1;
}
.th-action,
.td-action {
  text-align: center;
  padding-left: 0;
  padding-right: 4px;
}
.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  color: #475569;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.cell-input,
.cell-select {
  width: 100%;
  min-width: 0;
  height: 32px;
  border: 1px solid #dbe2ea;
  border-radius: 6px;
  padding: 0 8px;
  box-sizing: border-box;
  font-size: 12px;
}
.cell-input:focus,
.cell-select:focus {
  outline: none;
  border-color: #1677ff;
  box-shadow: 0 0 0 2px rgba(22, 119, 255, 0.12);
}
.row-del {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  padding: 0;
  border: none;
  border-radius: 6px;
  background: transparent;
  color: #dc2626;
  cursor: pointer;
  transition: background 0.15s ease;
}
.row-del:hover {
  background: #fef2f2;
}
.hint {
  margin: 0;
  padding: 24px 8px;
  text-align: center;
  color: #94a3b8;
  font-size: 13px;
}
</style>
