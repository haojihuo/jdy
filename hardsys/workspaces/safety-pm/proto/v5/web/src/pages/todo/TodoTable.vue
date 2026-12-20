<template>
  <HsTable ref="table" :fetch="fetch" :params="params">
    <el-table-column prop="no" label="单号" width="140" />
    <el-table-column v-if="tab === 'approve'" label="类型" width="130">
      <template #default="{ row }">
        <el-tag size="small" :type="String(row.no ?? '').startsWith('YQ-') ? 'warning' : 'danger'">
          {{ String(row.no ?? '').startsWith('YQ-') ? '延期申请' : '治理方案' }}
        </el-tag>
      </template>
    </el-table-column>
    <el-table-column label="隐患描述" min-width="240">
      <template #default="{ row }">
        <el-link type="primary" :underline="false" @click="emit('detail', row)">{{ row.title }}</el-link>
      </template>
    </el-table-column>
    <el-table-column label="风险等级" width="120">
      <template #default="{ row }">
        <span class="risk-dot" :style="{ background: riskColor(row.risk_level) }" />
        <span class="risk-text">{{ label('hazard', 'risk_level', row.risk_level) }}</span>
      </template>
    </el-table-column>
    <el-table-column label="整改责任人" width="110">
      <template #default="{ row }">{{ userName(row.resp_user) }}</template>
    </el-table-column>
    <el-table-column label="整改期限" width="170">
      <template #default="{ row }">
        <div>{{ fmtDate(row.deadline) }}</div>
        <div class="sub" :class="{ overdue: isOverdue(row) }">{{ remainText(row) }}</div>
      </template>
    </el-table-column>
    <el-table-column label="逾期" width="80">
      <template #default="{ row }">
        <el-tag v-if="row.overdue" type="danger" size="small">逾期</el-tag>
        <span v-else class="sub">—</span>
      </template>
    </el-table-column>
    <el-table-column label="状态" width="100">
      <template #default="{ row }">
        <el-tag :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
      </template>
    </el-table-column>
    <el-table-column v-if="tab !== 'mine'" label="操作" width="120" fixed="right">
      <template #default="{ row }">
        <el-button v-if="tab === 'rectify'" v-can="'hazard.rectify'" type="primary" link @click="emit('act', row, 'rectify')">整改提交</el-button>
        <el-button v-if="tab === 'review'" v-can="'hazard.review'" link @click="emit('act', row, 'review')">复查/退回</el-button>
        <el-button v-if="tab === 'approve'" v-can="'hazard.delay_approve'" link @click="emit('act', row, 'approve')">延期审批</el-button>
      </template>
    </el-table-column>
  </HsTable>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { label, tagType, userName } from '@/proto/data'
import type { Row } from '@/proto/data'
import { fmtDate } from '@/hs'

const props = defineProps<{
  fetch: (q: Record<string, unknown>) => Promise<{ items: Row[]; total: number }>
  params: Record<string, unknown>
  tab: 'rectify' | 'review' | 'approve' | 'mine'
}>()
const emit = defineEmits<{ (e: 'detail', row: Row): void; (e: 'act', row: Row, kind: 'rectify' | 'review' | 'approve'): void }>()

const table = ref<{ reload: () => void } | null>(null)
defineExpose({ reload: () => table.value?.reload() })

const riskColorMap: Record<string, string> = {
  major_risk: 'var(--el-color-danger)',
  larger_risk: 'var(--el-color-warning)',
  general_risk: 'var(--el-color-warning-light-3)',
  low_risk: 'var(--el-color-primary)'
}
const riskColor = (v: unknown) => riskColorMap[String(v)] ?? 'var(--el-text-color-disabled)'

function daysLeft(row: Row): number {
  const t = new Date(String(row.deadline ?? '')).getTime()
  if (isNaN(t)) return 0
  return Math.ceil((t - Date.now()) / 86400000)
}
const isOverdue = (row: Row) => !!row.overdue || daysLeft(row) < 0
function remainText(row: Row): string {
  if (isOverdue(row)) return '已逾期'
  const d = daysLeft(row)
  return d === 0 ? '今日到期' : `剩余 ${d} 天`
}
</script>

<style scoped>
.risk-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  vertical-align: middle;
}
.risk-text {
  margin-left: 6px;
  vertical-align: middle;
}
.sub {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.sub.overdue {
  color: var(--el-color-danger);
}
</style>
