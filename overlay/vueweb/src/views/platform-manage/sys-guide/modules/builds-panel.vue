<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElMessageBox, ElTable, ElTableColumn } from 'element-plus';
import {
  type GuideBuildRow,
  type GuideBuildStats,
  fetchGuideBuilds,
  rebuildGuide,
} from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { buildSummary, buildWarning, formatTime } from './guide-view';

/** 重建：把随系统发布的资料更新进来。后台改过的不覆盖 */
const emit = defineEmits<{ changed: []; conflicts: [] }>();

const rows = ref<GuideBuildRow[]>([]);
const loading = ref(false);
const building = ref(false);
const error = ref('');
const result = ref<GuideBuildStats | null>(null);

async function load() {
  loading.value = true;
  try {
    rows.value = await fetchGuideBuilds();
  } catch (e) {
    error.value = jdy2ErrorMessage(e, '重建记录没有加载出来');
  } finally {
    loading.value = false;
  }
}

async function rebuild() {
  try {
    await ElMessageBox.confirm(
      '会把最新发布的资料更新进来，只动有变化的条目；后台改过的不会被覆盖。大约需要一两分钟。',
      '重建资料库',
      { confirmButtonText: '开始重建', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  building.value = true;
  error.value = '';
  result.value = null;
  try {
    result.value = await rebuildGuide();
    emit('changed');
  } catch (e) {
    error.value = jdy2ErrorMessage(e, '重建没有成功，请稍后重试');
  } finally {
    building.value = false;
    load();
  }
}

onMounted(load);
</script>

<template>
  <div>
    <div class="builds__head">
      <ElButton type="primary" :loading="building" @click="rebuild">
        {{ building ? '正在重建…' : '重建资料库' }}
      </ElButton>
      <span>系统发布新版本后点一次，把新的教程资料更新进来。</span>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElAlert v-if="result" type="success" :closable="false" class="mb-3">
      <template #title>
        重建完成：{{ buildSummary(result) }}
        <ElButton v-if="result.conflicts" link type="primary" @click="emit('conflicts')">
          去选版本
        </ElButton>
      </template>
    </ElAlert>
    <ElAlert
      v-if="buildWarning(result)"
      type="warning"
      :title="buildWarning(result)"
      :closable="false"
      class="mb-3"
    />
    <ElTable v-loading="loading" :data="rows" empty-text="还没有重建过">
      <ElTableColumn label="时间" width="150">
        <template #default="{ row }: { row: GuideBuildRow }">
          {{ formatTime(row.created_at) }}
        </template>
      </ElTableColumn>
      <ElTableColumn label="结果" min-width="300">
        <template #default="{ row }: { row: GuideBuildRow }">
          {{ buildSummary(row.stats) }}
          <div class="builds__warn">{{ buildWarning(row.stats) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作人" width="140">
        <template #default="{ row }: { row: GuideBuildRow }">
          {{ row.stats.actor_name || (row.actor_id ? `用户 ${row.actor_id}` : '系统自动') }}
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
.builds__head {
  display: flex;
  align-items: center;
  gap: 14px;
  margin-bottom: 12px;

  span {
    color: var(--el-text-color-secondary);
    font-size: 13px;
  }
}

.builds__warn {
  color: var(--el-color-warning);
  font-size: 12px;
}
</style>
