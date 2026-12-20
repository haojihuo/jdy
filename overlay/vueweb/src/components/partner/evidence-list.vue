<script setup lang="ts">
import { computed } from 'vue';
import { openAuthFile } from './auth-file';

/**
 * 投诉单里的附件。单子上存的是文件编号（上传的文件）或一段文字 / 链接（早期手填的）：
 * 编号走文件代理打开（按查看人判权），https 链接新窗口打开，其余原样显示。
 */
defineOptions({ name: 'PartnerEvidenceList' });
const props = defineProps<{ items?: string[] | null }>();

const list = computed(() => {
  let n = 0;
  return (props.items ?? []).map((raw) => {
    const v = String(raw);
    if (/^\d+$/.test(v)) return { v, kind: 'file' as const, text: `附件 ${(n += 1)}` };
    return { v, kind: /^https:\/\//i.test(v) ? ('link' as const) : ('text' as const), text: v };
  });
});
</script>

<template>
  <span v-if="list.length" class="evidence-list">
    <template v-for="e in list" :key="e.v">
      <button v-if="e.kind === 'file'" type="button" class="file" :title="`文件编号 ${e.v}`" @click.stop="openAuthFile(`/api/v1/partner/files/${e.v}`)">{{ e.text }}</button>
      <a v-else-if="e.kind === 'link'" :href="e.v" target="_blank" rel="noopener noreferrer">{{ e.text }}</a>
      <span v-else>{{ e.text }}</span>
    </template>
  </span>
</template>

<style scoped>
.evidence-list {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  font-size: 13px;
  word-break: break-all;
}
.file {
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  cursor: pointer;
}
.file:hover,
.evidence-list a:hover {
  text-decoration: underline;
}
.evidence-list a {
  color: var(--el-color-primary);
}
</style>
