<script setup lang="ts">
import type { KitIssue } from '@/service/api/site-kit';

/** 检查结果列表：前 warnFrom 条是错误，之后是提醒；点一条跳到对应文件。文本一律插值显示（不 v-html）。 */
withDefaults(defineProps<{ issues: KitIssue[]; warnFrom?: number; compact?: boolean }>(), { warnFrom: undefined, compact: false });
defineEmits<{ jump: [issue: KitIssue] }>();
</script>

<template>
  <ul class="issues" :class="{ compact }">
    <li
      v-for="(it, i) in issues"
      :key="i"
      :class="warnFrom !== undefined && i >= warnFrom ? 'warn' : 'err'"
      @click="$emit('jump', it)"
    >
      <span class="loc">{{ it.file || it.path || '包' }}{{ it.line ? `:${it.line}` : '' }}</span>
      <code>{{ it.code }}</code>
      <span class="msg">{{ it.message }}</span>
    </li>
  </ul>
</template>

<style scoped>
.issues { margin: 0; padding: 0; list-style: none; font-size: 13px; }
.issues.compact { max-height: 160px; overflow: auto; border-top: 1px solid var(--el-border-color-lighter); }
.issues li { padding: 5px 10px; border-left: 3px solid var(--el-color-danger); margin: 4px 0; cursor: pointer; background: var(--el-fill-color-blank); }
.issues li.warn { border-left-color: var(--el-color-warning); }
.issues li:hover { background: var(--el-fill-color-light); }
.loc { color: var(--el-text-color-secondary); margin-right: 6px; }
code { margin-right: 6px; font-size: 12px; color: var(--el-color-danger); }
li.warn code { color: var(--el-color-warning); }
</style>
