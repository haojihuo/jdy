<script setup lang="ts">
import type { FormulaFunctionDef } from '../../../constants/formulaFunctionCatalog';

defineProps<{
  selected: FormulaFunctionDef | null;
}>();
</script>

<template>
  <div class="fd">
    <div class="fd__head">函数说明</div>
    <div v-if="!selected" class="fd__empty">
      将鼠标悬停在「函数」列表某一项上，或点击插入后，此处将显示说明、用法与示例
    </div>
    <div v-else class="fd__content">
      <h3 class="fd__title">{{ selected.name }}</h3>
      <p v-if="selected.label?.trim()" class="fd__label">{{ selected.label.trim() }}</p>
      <p class="fd__desc">{{ selected.description }}</p>
      <dl class="fd__dl">
        <dt>用法</dt>
        <dd>
          <code class="fd__code">{{ selected.usage }}</code>
        </dd>
        <dt>示例</dt>
        <dd>
          <code class="fd__code">{{ selected.example }}</code>
        </dd>
      </dl>
    </div>
  </div>
</template>

<style scoped>
.fd {
  display: flex;
  flex-direction: column;
  min-height: 0;
  height: 100%;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  overflow: hidden;
}
.fd__head {
  padding: 11px 14px;
  font-size: 12px;
  font-weight: 600;
  color: #334155;
  letter-spacing: 0.02em;
  border-bottom: 1px solid #eef2f7;
  flex-shrink: 0;
  background: linear-gradient(180deg, #fafbfc, #fff);
}
.fd__empty {
  flex: 1;
  min-height: 0;
  padding: 24px 16px;
  font-size: 12px;
  color: #94a3b8;
  line-height: 1.65;
  display: flex;
  align-items: center;
  justify-content: center;
  text-align: center;
}
.fd__content {
  padding: 14px 16px 16px;
  overflow-y: auto;
  flex: 1;
  min-height: 0;
}
.fd__title {
  margin: 0 0 6px;
  font-size: 16px;
  font-weight: 700;
  color: #0f172a;
  font-family: ui-monospace, Menlo, Consolas, monospace;
}
.fd__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #0369a1;
}
.fd__desc {
  margin: 0 0 12px;
  font-size: 13px;
  color: #475569;
  line-height: 1.55;
}
.fd__dl {
  margin: 0;
  font-size: 12px;
  color: #64748b;
}
.fd__dl dt {
  font-weight: 600;
  color: #334155;
  margin-top: 10px;
}
.fd__dl dt:first-child {
  margin-top: 0;
}
.fd__dl dd {
  margin: 4px 0 0;
}
.fd__code {
  display: block;
  padding: 8px 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  font-size: 12px;
  color: #0f172a;
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
