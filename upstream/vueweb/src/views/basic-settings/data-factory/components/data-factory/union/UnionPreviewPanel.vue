<script setup lang="ts">
withDefaults(
  defineProps<{
    columns: string[];
    rows: Array<Record<string, unknown>>;
    caption?: string;
    emptyHint?: string;
    /** 与 columns 对齐的表头展示名；缺省与 columns 相同 */
    columnLabels?: string[];
  }>(),
  {
    caption: '合并结果预览（上下拼接）',
    emptyHint: '请至少连接 2 条入线并配置字段映射，或等待上游预览加载完成。',
    columnLabels: undefined,
  },
);
</script>

<template>
  <div v-if="columns.length > 0" class="inspector-merge inspector-merge--union-preview">
    <section class="inspector-merge__right inspector-merge__right--stack">
      <p v-if="caption" class="inspector-merge__source">{{ caption }}</p>
      <div class="inspector-table-wrap inspector-table-wrap--union">
        <table class="inspector-table inspector-table--union">
          <thead>
            <tr>
              <th v-for="(col, i) in columns" :key="col">{{ columnLabels?.[i]?.trim() || col }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, idx) in rows" :key="idx">
              <td v-for="col in columns" :key="col">
                {{ row[col] }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
  <p v-else class="inspector__placeholder">{{ emptyHint }}</p>
</template>

<style scoped src="../../../styles/flow-designer.css"></style>
