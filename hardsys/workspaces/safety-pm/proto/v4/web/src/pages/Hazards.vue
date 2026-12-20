<template>
  <HsPage title="隐患台账" description="安管员主工作台：多条件筛选隐患单，跟踪整改进度与闭环情况">
    <template #actions>
      <el-button v-can="'hazard.export'" @click="doExport">导出Excel</el-button>
      <el-button v-can="'hazard.report'" type="primary" @click="router.push('/hazard-report')">
        <IconPlus style="margin-right: 4px" />上报隐患
      </el-button>
    </template>

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="关键词">
          <el-input v-model="applied.keyword" placeholder="单号 / 隐患描述" clearable style="width: 200px" @keyup.enter="search" />
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="applied.status" multiple collapse-tags clearable placeholder="全部" style="width: 190px">
            <el-option v-for="o in statusOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="隐患等级">
          <el-select v-model="applied.level" clearable placeholder="全部" style="width: 130px">
            <el-option v-for="o in levelOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="风险等级">
          <el-select v-model="applied.risk_level" multiple collapse-tags clearable placeholder="全部" style="width: 190px">
            <el-option v-for="o in riskOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="applied.category" clearable placeholder="全部" style="width: 130px">
            <el-option v-for="o in categoryOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="责任部门">
          <el-select v-model="applied.resp_dept" clearable placeholder="全部" style="width: 150px">
            <el-option v-for="d in deptNames" :key="d" :label="d" :value="d" />
          </el-select>
        </el-form-item>
        <el-form-item label="上报时间">
          <el-date-picker v-model="applied.range" type="daterange" value-format="YYYY-MM-DD"
            start-placeholder="开始日期" end-placeholder="结束日期" style="width: 240px" />
        </el-form-item>
        <el-form-item label="是否逾期">
          <el-select v-model="applied.overdue" clearable placeholder="全部" style="width: 110px">
            <el-option label="已逾期" value="yes" />
            <el-option label="未逾期" value="no" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="search">查询</el-button>
          <el-button @click="reset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never" style="margin-top: 12px">
      <div class="legend">
        <span>风险快筛：</span>
        <span v-for="rl in riskLegend" :key="rl.value" class="legend-item"
          :class="{ active: quickRisk === rl.value }" @click="toggleRisk(rl.value)">
          <i class="dot" :style="{ background: rl.color }"></i>{{ rl.short }}
        </span>
        <span v-if="quickRisk" class="legend-clear" @click="toggleRisk(quickRisk)">清除快筛</span>
      </div>
      <HsTable ref="table" :fetch="loadTable" :params="applied" @row-click="goDetail">
        <el-table-column prop="no" label="单号" width="140" />
        <el-table-column prop="title" label="隐患描述" min-width="260" show-overflow-tooltip>
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click.stop="goDetail(row)">{{ row.title }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="风险等级" width="140">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'risk_level', row.risk_level)" effect="light" size="small">
              {{ label('hazard', 'risk_level', row.risk_level) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="隐患等级" width="110">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'level', row.level)" size="small">
              {{ label('hazard', 'level', row.level) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'status', row.status)" size="small">
              {{ label('hazard', 'status', row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="责任部门" width="130">
          <template #default="{ row }">{{ deptText(row.resp_dept) }}</template>
        </el-table-column>
        <el-table-column label="整改责任人" width="110">
          <template #default="{ row }">{{ userText(row.resp_user) }}</template>
        </el-table-column>
        <el-table-column label="整改期限" width="120">
          <template #default="{ row }">
            <span :class="{ 'danger-text': row.overdue }">{{ fmtDate(row.deadline) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="是否逾期" width="100">
          <template #default="{ row }">
            <el-tag v-if="row.overdue" type="danger" size="small">已逾期</el-tag>
            <el-tag v-else type="info" size="small">未逾期</el-tag>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>
  </HsPage>
</template>

<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, pageOf, label, tagType, options, depts } from '@/proto/data'
import { fmtDate } from '@/hs'

type Row = Record<string, any> & { id: number }

const router = useRouter()
const table = ref<{ reload: () => void } | null>(null)
const quickRisk = ref<string | null>(null)

const statusOpts = options('hazard', 'status')
const levelOpts = options('hazard', 'level')
const riskOpts = options('hazard', 'risk_level')
const categoryOpts = options('hazard', 'category')
const deptNames = depts.map((d) => d.name)

const riskLegend = [
  { value: 'red', short: '重大风险', color: 'var(--el-color-danger)' },
  { value: 'orange', short: '较大风险', color: 'var(--el-color-warning)' },
  { value: 'yellow', short: '一般风险', color: 'var(--el-color-warning-light-3)' },
  { value: 'blue', short: '低风险', color: 'var(--el-color-primary)' },
]

const applied = reactive<Record<string, any>>({
  keyword: '',
  status: [],
  level: null,
  risk_level: [],
  category: null,
  resp_dept: null,
  range: null,
  overdue: null,
})

function deptText(v: unknown): string {
  return typeof v === 'string' ? v : String(v ?? '')
}
function userText(v: unknown): string {
  return typeof v === 'string' ? v : String(v ?? '')
}

function filterList(quick: string | null): Row[] {
  return rows('hazard').filter((r: Row) => {
    if (Array.isArray(applied.status) && applied.status.length && !applied.status.includes(r.status)) return false
    if (Array.isArray(applied.risk_level) && applied.risk_level.length && !applied.risk_level.includes(r.risk_level)) return false
    if (quick && r.risk_level !== quick) return false
    if (applied.level && r.level !== applied.level) return false
    if (applied.category && r.category !== applied.category) return false
    if (applied.resp_dept && deptText(r.resp_dept) !== applied.resp_dept) return false
    if (applied.overdue === 'yes' && !r.overdue) return false
    if (applied.overdue === 'no' && r.overdue) return false
    if (applied.keyword) {
      const kw = String(applied.keyword)
      if (!String(r.no).includes(kw) && !String(r.title).includes(kw)) return false
    }
    if (Array.isArray(applied.range) && applied.range.length === 2) {
      const t = r.report_time as string | undefined
      if (t && (t < applied.range[0] || t > `${applied.range[1]}T23:59:59`)) return false
    }
    return true
  })
}

async function loadTable(q: Record<string, unknown>) {
  const list = filterList(quickRisk.value)
  return pageOf(list, { page: q.page, page_size: q.page_size })
}

function search() {
  table.value?.reload()
}

function reset() {
  applied.keyword = ''
  applied.status = []
  applied.level = null
  applied.risk_level = []
  applied.category = null
  applied.resp_dept = null
  applied.range = null
  applied.overdue = null
  quickRisk.value = null
  table.value?.reload()
}

function toggleRisk(v: string) {
  quickRisk.value = quickRisk.value === v ? null : v
}

watch(quickRisk, () => {
  table.value?.reload()
})

function goDetail(row: Row) {
  router.push(`/hazards/${row.id}`)
}

function doExport() {
  const list = filterList(quickRisk.value)
  const header = ['单号', '隐患描述', '风险等级', '隐患等级', '状态', '责任部门', '整改责任人', '整改期限', '是否逾期']
  const lines = list.map((r) =>
    [r.no, r.title, label('hazard', 'risk_level', r.risk_level), label('hazard', 'level', r.level),
      label('hazard', 'status', r.status), deptText(r.resp_dept), userText(r.resp_user),
      r.deadline, r.overdue ? '已逾期' : '未逾期'].map((c) => `"${String(c).replace(/"/g, '""')}"`).join(','),
  )
  const blob = new Blob(['\uFEFF' + [header.join(','), ...lines].join('\n')], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `隐患台账导出_${new Date().toISOString().slice(0, 10)}.csv`
  a.click()
  URL.revokeObjectURL(url)
  ElMessage.success(`已按当前筛选条件导出 ${list.length} 条隐患记录`)
}
</script>

<style scoped>
.legend {
  display: flex;
  align-items: center;
  gap: 14px;
  margin-bottom: 12px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
.legend-item {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  cursor: pointer;
  user-select: none;
}
.legend-item:hover {
  color: var(--el-color-primary);
}
.legend-item.active {
  color: var(--el-color-primary);
  font-weight: 600;
}
.legend-clear {
  cursor: pointer;
  color: var(--el-color-danger);
}
.dot {
  display: inline-block;
  width: 10px;
  height: 10px;
  border-radius: 2px;
}
.danger-text {
  color: var(--el-color-danger);
  font-weight: 600;
}
</style>
