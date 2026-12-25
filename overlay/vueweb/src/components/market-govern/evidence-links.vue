<script setup lang="ts">
import type { Evidence } from '@/service/api/market-govern';

defineOptions({ name: 'EvidenceLinks' });
defineProps<{ items?: Evidence[] }>();

/** 只给网页地址做链接，别的写法只显示名字 */
const safe = (u?: string) => /^(https?:\/\/|\/(?!\/))/.test(String(u ?? ''));
</script>

<template>
  <ul v-if="items?.length" class="evl">
    <li v-for="(f, i) in items" :key="f.file_id ?? i">
      <a v-if="safe(f.url)" :href="f.url" target="_blank" rel="noopener noreferrer">{{ f.name || `附件 ${i + 1}` }}</a>
      <span v-else>{{ f.name || `附件 ${i + 1}` }}</span>
    </li>
  </ul>
</template>

<style scoped>
.evl {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 14px;
  margin: 0;
  padding: 0;
  list-style: none;
  font-size: 13px;
}

.evl a {
  color: var(--el-color-primary);
}

.evl li {
  max-width: 100%;
  overflow-wrap: anywhere;
}
</style>
