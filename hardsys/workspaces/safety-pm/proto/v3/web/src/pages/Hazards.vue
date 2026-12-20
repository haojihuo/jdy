<template>
  <HsPage title="隐患台账" description="安管员主工作台：隐患全流程跟踪与督办">
    <template #actions>
      <el-button v-can="'hazard.report'" type="primary" @click="goReport">
        <el-icon style="margin-right: 4px"><IconPlus /></el-icon>上报隐患
      </el-button>
      <el-button v-can="'hazard.export'" @click="doExport">导出Excel</el-button>
    </template>

    <el-card shadow="never" style="margin-bottom: 12px">
      <el-form inline @submit.prevent="applyFilters">
        <el-form-item label="状态">
          <el-select
            v-model="filterForm.status"
            multiple
            collapse-tags
            collapse-tags-tooltip
            clearable
            placeholder="全部状态"
            style="width: 220px"
          >
            <el-option
              v-for="o in statusOptions"
              :key="o.value"
              :label="o.label"
              :value="o.value"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="等级">
          <el-select v-model="filterForm.level" clearable placeholder="全部等级" style="width: 140px">
            <el-option v-for="o in levelOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="filterForm.category" clearable placeholder="全部分类" style="width: 140px">
            <el-option v-for="o in categoryOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="责任部门">
          <el-select v-model="filterForm.resp_dept" clearable filterable placeholder="全部部门" style="width: 170px">
            <el-option v-for="d in deptOptions" :key="d.id" :label="d.name" :value="d.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="区域">
          <el-tree-select
            v-model="filterForm.area"
            :data="areaNodes"
            check-strictly
            clearable
            placeholder="全部区域"
            style="width: 170px"
          />
        </el-form-item>
        <el-form-item label="上报时间">
          <el-date-picker
            v-model="filterForm.report_range"
            type="daterange"
            value-format="YYYY-MM-DD"
            range-separator="至"
            start-placeholder="开始日期"
            end-placeholder="结束日期"
            style="width: 260px"
          />
        </el-form-item>
        <el-form-item label="是否逾期">
          <el-select v-model="filterForm.overdue" clearable placeholder="全部" style="width: 120px">
            <el-option label="已逾期" value="1" />
            <el-option label="未逾期" value="0" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilters">查询</el-button>
          <el-button @click="resetFilters">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never">
      <HsTable ref="table" :fetch="fetch" :params="applied" @row-click="goDetail">
        <el-table-column width="48" align="center">
          <template #default="{ row }">
            <el-tooltip v-if="row.level === 'major'" content="重大隐患·督办" placement="top">
              <el-icon style="color: var(--el-color-danger); font-size: 18px"><IconFlag /></el-icon>
            </el-tooltip>
          </template>
        </el-table-column>
        <el-table-column label="单号" prop="no" width="140" />
        <el-table-column label="隐患描述" min-width="260" show-overflow-tooltip>
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click.stop="goDetail(row)">{{ row.title }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="等级" width="110">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'level', row.level)">{{ levelLabel(row.level) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'status', row.status)">{{ statusLabel(row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="责任部门" width="130">
          <template #default="{ row }">{{ deptText(row.resp_dept) }}</template>
        </el-table-column>
        <el-table-column label="整改责任人" width="120">
          <template #default="{ row }">{{ userText(row.resp_user) }}</template>
        </el-table-column>
        <el-table-column label="整改期限" width="120">
          <template #default="{ row }">
            <span :style="row.overdue ? 'color: var(--el-color-danger); font-weight: 600' : ''">
              {{ fmtDate(row.deadline) }}
            </span>
          </template>
        </el-table-column>
        <el-table-column label="是否逾期" width="100">
          <template #default="{ row }">
            <el-tag :type="row.overdue ? 'danger' : 'info'" effect="light">
              {{ row.overdue ? '已逾期' : '未逾期' }}
            </el-tag>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>
  </HsPage>
</template>

<script setup lang="ts">
import { ref, reactive } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, pageOf, options, label, tagType, userName, deptName, depts } from '@/proto/data'
import type { Row } from '@/proto/data'
import { fmtDate } from '@/hs'

const router = useRouter()
const table = ref<{ reload: () => void } | null>(null)

const statusOptions = options('hazard', 'status')
const levelOptions = options('hazard', 'level')
const categoryOptions = options('hazard', 'category')

interface DeptNode { id: number; name: string; children?: DeptNode[] }
const deptOptions: { id: number; name: string }[] = []
const walkDepts = (list: DeptNode[]) => {
  list.forEach((d) => {
    deptOptions.push({ id: d.id, name: d.name })
    if (d.children) walkDepts(d.children)
  })
}
walkDepts(depts as DeptNode[])

// 区域筛选项：取隐患数据中区域部位的第一级（·之前）去重
const areaNodes = (() => {
  const set = new Set<string>()
  rows('hazard').forEach((r) => {
    if (r.area) set.add(String(r.area).split('·')[0])
  })
  return [...set].map((s) => ({ value: s, label: s }))
})()

// 兼容数据中部门/人员既可能是 id 也可能是名称的情况
const deptText = (v: unknown) => (typeof v === 'number' ? deptName(v) : v ? String(v) : '')
const userText = (v: unknown) => (typeof v === 'number' ? userName(v) : v ? String(v) : '')

const shiftDate = (dateStr: string, days: number): string => {
  const d = new Date(dateStr + 'T00:00:00Z')
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}

// 以服务器当前日期统一计算是否逾期：已闭环/已作废不逾期，其余期限早于今天即逾期
const isOverdue = (r: Row, todayStr: string): boolean => {
  if (r.status === 'closed' || r.status === 'voided') return false
  return typeof r.deadline === 'string' && r.deadline !== '' && r.deadline < todayStr
}

// 上报时间：优先取数据中的上报/创建时间，缺失时按整改期限向前推导，保证筛选可用
const reportTimeOf = (r: Row): string => {
  const rt = r.report_time ?? r.created_at
  if (typeof rt === 'string' && rt) return rt.slice(0, 10)
  const dl = typeof r.deadline === 'string' ? r.deadline : '1970-01-01'
  return shiftDate(dl, -((r.id % 15) + 3))
}

const filterForm = reactive({
  status: [] as string[],
  level: '',
  category: '',
  resp_dept: null as number | null,
  area: '',
  report_range: null as [string, string] | null,
  overdue: ''
})
const applied = ref<Record<string, unknown>>({})

const fetch = async (q: Record<string, unknown>) => {
  const todayStr = new Date().toISOString().slice(0, 10)
  let list: Row[] = rows('hazard').map((r) => ({
    ...r,
    overdue: isOverdue(r, todayStr),
    _report: reportTimeOf(r)
  }))
  const status = q.status
  if (Array.isArray(status) && status.length > 0) {
    list = list.filter((r) => status.includes(r.status))
  }
  if (typeof q.level === 'string' && q.level) list = list.filter((r) => r.level === q.level)
  if (typeof q.category === 'string' && q.category) list = list.filter((r) => r.category === q.category)
  if (typeof q.resp_dept === 'number') {
    const deptId: number = q.resp_dept
    list = list.filter(
      (r) => r.resp_dept === deptId || deptText(r.resp_dept) === deptName(deptId)
    )
  }
  if (typeof q.area === 'string' && q.area) {
    list = list.filter((r) => String(r.area ?? '').startsWith(q.area as string))
  }
  if (Array.isArray(q.report_range) && q.report_range.length === 2) {
    const [start, end] = q.report_range as string[]
    list = list.filter((r) => r._report >= start && r._report <= end)
  }
  if (q.overdue === '1') list = list.filter((r) => r.overdue)
  else if (q.overdue === '0') list = list.filter((r) => !r.overdue)
  return pageOf(list, { page: q.page, page_size: q.page_size })
}

const applyFilters = () => {
  applied.value = { ...filterForm }
  table.value?.reload()
}

const resetFilters = () => {
  filterForm.status = []
  filterForm.level = ''
  filterForm.category = ''
  filterForm.resp_dept = null
  filterForm.area = ''
  filterForm.report_range = null
  filterForm.overdue = ''
  applied.value = { ...filterForm }
  table.value?.reload()
}

const goDetail = (row: Row) => {
  router.push(`/hazards/${row.id}`)
}

const goReport = () => {
  router.push('/hazard-report')
}

const doExport = () => {
  ElMessage.success('已按当前筛选条件生成 Excel 文件并开始下载')
}

const levelLabel = (v: unknown) => label('hazard', 'level', v)
const statusLabel = (v: unknown) => label('hazard', 'status', v)
</script>

<style scoped>
:deep(.el-table__row) {
  cursor: pointer;
}
</style>
