<script setup lang="ts">
/** 三个列表页共用的隐患表格 + 筛选条。 */
import { reactive, ref } from 'vue';
import { api, fmtDateTime, type Page } from '@/hs';
import HsTable from '@/hs/components/HsTable.vue';
import { LEVELS, STATUSES, levelType, statusType, type Hazard } from './types';

const props = withDefaults(defineProps<{ endpoint: string; showStatusFilter?: boolean; showOverdue?: boolean; actionText?: string }>(), {
  showStatusFilter: true,
  showOverdue: true,
  actionText: '查看',
});
const emit = defineEmits<{ (e: 'open', id: number): void }>();

const filters = reactive<{ keyword: string; status: string[]; level: string[]; overdue: boolean }>({ keyword: '', status: [], level: [], overdue: false });
const applied = ref<Record<string, unknown>>({});
const table = ref<{ reload: () => void } | null>(null);

function apply(): void {
  applied.value = {
    keyword: filters.keyword || undefined,
    status: filters.status.length ? filters.status.join(',') : undefined,
    level: filters.level.length ? filters.level.join(',') : undefined,
    overdue: filters.overdue ? 1 : undefined,
  };
}
function resetFilters(): void {
  Object.assign(filters, { keyword: '', status: [], level: [], overdue: false });
  apply();
}
const fetch = (q: Record<string, unknown>) => api.get<Page<Hazard>>(props.endpoint, q);

defineExpose({ reload: () => table.value?.reload() });
</script>

<template>
  <div>
    <el-form inline class="filters" @submit.prevent="apply">
      <el-form-item><el-input v-model="filters.keyword" placeholder="单号 / 标题 / 位置" clearable style="width: 220px" @keyup.enter="apply" @clear="apply" /></el-form-item>
      <el-form-item v-if="showStatusFilter">
        <el-select v-model="filters.status" multiple collapse-tags placeholder="状态" clearable style="width: 180px" @change="apply">
          <el-option v-for="s in STATUSES" :key="s.value" :value="s.value" :label="s.label" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.level" multiple collapse-tags placeholder="等级" clearable style="width: 140px" @change="apply">
          <el-option v-for="l in LEVELS" :key="l.value" :value="l.value" :label="l.label" />
        </el-select>
      </el-form-item>
      <el-form-item v-if="showOverdue"><el-checkbox v-model="filters.overdue" label="只看逾期" @change="apply" /></el-form-item>
      <el-form-item>
        <el-button type="primary" @click="apply">查询</el-button>
        <el-button @click="resetFilters">重置</el-button>
      </el-form-item>
    </el-form>

    <HsTable ref="table" :fetch="fetch" :params="applied">
      <el-table-column prop="no" label="单号" width="150" class-name="hs-nowrap" />
      <el-table-column label="隐患" min-width="220">
        <template #default="{ row }">
          <el-link type="primary" :underline="false" @click="emit('open', row.id)">{{ row.title }}</el-link>
          <div class="hs-muted" style="font-size: 12px">{{ row.location || '' }}</div>
        </template>
      </el-table-column>
      <el-table-column label="等级" width="80" align="center">
        <template #default="{ row }"><el-tag :type="levelType(row.level)" size="small" effect="plain">{{ row.level_text }}</el-tag></template>
      </el-table-column>
      <el-table-column label="状态" width="130">
        <template #default="{ row }">
          <el-tag :type="statusType(row.status)" size="small">{{ row.status_text }}</el-tag>
          <el-tag v-if="row.overdue" type="danger" size="small" effect="dark" style="margin-left: 4px">逾期</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="整改责任人" width="120"><template #default="{ row }">{{ row.rectifier_name || '—' }}</template></el-table-column>
      <el-table-column prop="rectify_deadline" label="整改期限" width="110" />
      <el-table-column label="上报" width="170"><template #default="{ row }">{{ row.reporter_name }} <span class="hs-muted">{{ fmtDateTime(row.created_at) }}</span></template></el-table-column>
      <el-table-column label="操作" width="90" fixed="right" align="center">
        <template #default="{ row }"><el-button link type="primary" @click="emit('open', row.id)">{{ actionText }}</el-button></template>
      </el-table-column>
    </HsTable>
  </div>
</template>

<style scoped>
.filters :deep(.el-form-item) { margin-bottom: 12px; margin-right: 10px; }
</style>
