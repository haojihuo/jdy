<script setup lang="ts">
import { computed } from 'vue';
import { type ExportExclude, excludeLines } from './release-export-model';

/** 这份导出不包含哪些（契约 product/67 §18.11）：直接显示，不折叠；名单和说明只用接口给的 */
defineOptions({ name: 'ReleaseExportExcludes' });
const props = defineProps<{ list: ExportExclude[] | null; missing: string }>();
const lines = computed(() => excludeLines(props.list ?? []));
</script>

<template>
  <div v-if="!list || list.length" class="release-excludes" role="note">
    <p v-if="!list">{{ missing }}</p>
    <template v-else>
      <p><strong>这次导出不包含：</strong></p>
      <p v-for="x in lines" :key="x.note"><strong>{{ x.labels }}</strong>：{{ x.note }}。</p>
    </template>
  </div>
</template>

<style scoped>
.release-excludes {
  margin: 0 0 12px;
  padding: 10px 14px;
  border: 1px solid var(--el-color-warning-light-5);
  border-left: 4px solid var(--el-color-warning);
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  color: var(--el-text-color-primary);
  font-size: 14px;
  line-height: 1.7;
  overflow-wrap: anywhere;
}

.release-excludes p {
  margin: 0;
}

.release-excludes p + p {
  margin-top: 4px;
}
</style>
