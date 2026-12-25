<script setup lang="ts">
import { useReleaseStore } from '@/store/modules/data-release';
import { isDelegateMode } from '@/components/delegation/delegate-session';
import { isSupportMode } from '@/components/support-view/support-session';
import ReleaseExportEntry from './release-export-entry.vue';

/** 费用中心里的一行入口。续费以后横幅没了，在做的、做好的导出从这里看 */
defineOptions({ name: 'ReleaseExportRow' });
const store = useReleaseStore();
const guest = isDelegateMode() || isSupportMode();
</script>

<template>
  <section v-if="store.exp && !guest" class="release-export-row">
    <span>{{ store.exp.can ? '可以把本企业的全部数据导出来留存。' : store.exp.has_items ? '有在做或做好的数据导出，过期前可以下载。' : '本企业的数据导出记录。' }}</span>
    <ReleaseExportEntry size="small" />
  </section>
</template>

<style scoped>
.release-export-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 12px;
  padding: 10px 14px;
  border: 1px solid var(--el-border-color-light);
  border-radius: 8px;
  background: var(--el-bg-color);
  font-size: 13px;
}
</style>
