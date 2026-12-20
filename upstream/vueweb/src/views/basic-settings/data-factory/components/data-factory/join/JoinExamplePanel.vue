<script setup lang="ts">
import { computed } from 'vue';
import { getJoinExample } from './joinExamples';
import type { JoinDemoTable, JoinTypeKey } from './joinExamples';

const props = defineProps<{
  joinType: JoinTypeKey;
}>();

const bundle = computed(() => getJoinExample(props.joinType));

function cellText(v: string | null): string {
  if (v === null || v === '') return '—';
  return v;
}

function themeClass(t: JoinDemoTable['theme']): string {
  if (t === 'left') return 'jep__tbl--left';
  if (t === 'right') return 'jep__tbl--right';
  return 'jep__tbl--result';
}
</script>

<template>
  <aside class="jep" aria-label="关联类型说明与示例">
    <div class="jep__card">
      <h3 class="jep__title">{{ bundle.title }}</h3>
      <p class="jep__desc">{{ bundle.description }}</p>

      <div class="jep__diagram">
        <div class="jep__pair">
          <div class="jep__mini">
            <p class="jep__mini-label">{{ bundle.leftTable.label }}</p>
            <table class="jep__tbl" :class="themeClass(bundle.leftTable.theme)">
              <thead>
                <tr>
                  <th v-for="c in bundle.leftTable.columns" :key="c">{{ c }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, ri) in bundle.leftTable.rows" :key="'l' + ri">
                  <td v-for="(cell, ci) in r" :key="ci">{{ cellText(cell) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="jep__mini">
            <p class="jep__mini-label">{{ bundle.rightTable.label }}</p>
            <table class="jep__tbl" :class="themeClass(bundle.rightTable.theme)">
              <thead>
                <tr>
                  <th v-for="c in bundle.rightTable.columns" :key="c">{{ c }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, ri) in bundle.rightTable.rows" :key="'r' + ri">
                  <td v-for="(cell, ci) in r" :key="ci">{{ cellText(cell) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <div class="jep__cond">
          <span class="jep__cond-badge">关联条件</span>
          <code class="jep__cond-code">{{ bundle.conditionLine }}</code>
        </div>

        <div class="jep__mini jep__mini--full">
          <p class="jep__mini-label">{{ bundle.resultTable.label }}</p>
          <div class="jep__scroll">
            <table class="jep__tbl" :class="themeClass(bundle.resultTable.theme)">
              <thead>
                <tr>
                  <th v-for="c in bundle.resultTable.columns" :key="c">{{ c }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, ri) in bundle.resultTable.rows" :key="'o' + ri">
                  <td
                    v-for="(cell, ci) in r"
                    :key="ci"
                    :class="{ 'jep__cell--empty': cell === null || cell === '' }"
                  >
                    {{ cellText(cell) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <p class="jep__foot">
        左侧配置区的连接字段与预览/保存逻辑不变；本区仅为示意，数据与您的实际表单无关。
      </p>
    </div>
  </aside>
</template>

<style scoped>
.jep {
  width: 100%;
  max-width: 520px;
}
.jep__card {
  background: #fff;
  border: 1px solid var(--df-border-subtle, #e8ecf1);
  border-radius: 12px;
  padding: 16px 16px 14px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
}
.jep__title {
  margin: 0 0 8px;
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
}
.jep__desc {
  margin: 0 0 14px;
  font-size: 13px;
  line-height: 1.55;
  color: #64748b;
}
.jep__diagram {
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.jep__pair {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}
.jep__mini-label {
  margin: 0 0 6px;
  font-size: 12px;
  font-weight: 600;
  color: #475569;
}
.jep__tbl {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
  border-radius: 8px;
  overflow: hidden;
}
.jep__tbl th,
.jep__tbl td {
  padding: 6px 8px;
  text-align: left;
  border: 1px solid rgba(255, 255, 255, 0.35);
}
.jep__tbl th {
  font-weight: 600;
}
.jep__tbl--left {
  background: #fff7ed;
}
.jep__tbl--left th {
  background: #ffedd5;
  color: #9a3412;
}
.jep__tbl--left td {
  color: #431407;
}
.jep__tbl--right {
  background: #eff6ff;
}
.jep__tbl--right th {
  background: #dbeafe;
  color: #1e40af;
}
.jep__tbl--right td {
  color: #1e3a8a;
}
.jep__tbl--result {
  background: #f8fafc;
}
.jep__tbl--result th {
  background: #e2e8f0;
  color: #0f172a;
}
.jep__tbl--result td {
  color: #334155;
}
.jep__cell--empty {
  color: #94a3b8;
  font-style: italic;
}
.jep__cond {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 10px 12px;
  background: linear-gradient(90deg, #fff7ed 0%, #eff6ff 100%);
  border-radius: 8px;
  border: 1px dashed #cbd5e1;
}
.jep__cond-badge {
  font-size: 11px;
  font-weight: 700;
  color: #475569;
  letter-spacing: 0.02em;
}
.jep__cond-code {
  font-size: 12px;
  color: #0f172a;
  background: rgba(255, 255, 255, 0.85);
  padding: 2px 8px;
  border-radius: 4px;
}
.jep__mini--full {
  min-width: 0;
}
.jep__scroll {
  overflow-x: auto;
  border-radius: 8px;
}
.jep__foot {
  margin: 14px 0 0;
  font-size: 11px;
  line-height: 1.45;
  color: #94a3b8;
}
</style>
