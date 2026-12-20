<template>
  <HsPage title="隐患台账" description="安管员主工作台：多条件筛选隐患、跟踪整改闭环，重大隐患行首显示督办旗标">
    <template #actions>
      <el-button v-can="'hazard.report'" type="primary" @click="goReport">
        <IconPlus style="margin-right:4px" />上报隐患
      </el-button>
      <el-button v-can="'hazard.export'" @click="exportExcel">
        <IconDownload style="margin-right:4px" />导出Excel
      </el-button>
    </template>

    <el-card shadow="never" style="margin-bottom:12px">
      <el-form inline :model="form" @submit.prevent>
        <el-form-item label="状态">
          <el-select v-model="form.status" multiple collapse-tags collapse-tags-tooltip clearable placeholder="全部状态" style="width:210px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="等级">
          <el-select v-model="form.level" clearable placeholder="全部等级" style="width:140px">
            <el-option v-for="o in levelOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="form.category" clearable placeholder="全部分类" style="width:140px">
            <el-option v-for="o in categoryOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="责任部门">
          <el-select v-model="form.resp_dept" clearable filterable placeholder="全部部门" style="width:160px">
            <el-option v-for="d in deptOptions" :key="d" :label="d" :value="d" />
          </el-select>
        </el-form-item>
        <el-form-item label="是否逾期">
          <el-select v-model="form.overdue" clearable placeholder="不限" style="width:110px">
            <el-option label="逾期" :value="true" />
            <el-option label="正常" :value="false" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilters"><IconSearch style="margin-right:4px" />查询</el-button>
          <el-button @click="resetFilters">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never">
      <HsTable ref="table" :fetch="loadRows" :params="applied" @row-click="openDetail">
        <el-table-column width="44" align="center" label="">
          <template #default="{ row }">
            <el-tooltip v-if="row.level === 'major'" content="重大隐患·督办" placement="top">
              <IconFlag style="color:var(--el-color-danger);vertical-align:middle" />
            </el-tooltip>
          </template>
        </el-table-column>
        <el-table-column prop="no" label="单号" width="140" />
        <el-table-column prop="title" label="隐患描述" min-width="280" show-overflow-tooltip />
        <el-table-column label="等级" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'level', row.level)" size="small">{{ label('hazard', 'level', row.level) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'status', row.status)" size="small">{{ label('hazard', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="resp_dept" label="责任部门" width="120" />
        <el-table-column prop="resp_user" label="整改责任人" width="110" />
        <el-table-column label="整改期限" width="120">
          <template #default="{ row }">
            <span :style="row.overdue ? 'color:var(--el-color-danger);font-weight:600' : ''">{{ row.deadline }}</span>
          </template>
        </el-table-column>
        <el-table-column label="是否逾期" width="100">
          <template #default="{ row }">
            <el-tag :type="row.overdue ? 'danger' : 'success'" size="small" effect="plain">
              {{ row.overdue ? '逾期' : '正常' }}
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
import { rows, options, label, tagType } from '@/proto/data'
import { useHsStore } from '@/hs'

const router = useRouter()
const store = useHsStore()

const statusOptions = options('hazard', 'status')
const levelOptions = options('hazard', 'level')
const categoryOptions = options('hazard', 'category')
const deptOptions = Array.from(new Set(rows('hazard').map((r: any) => r.resp_dept)))

interface FilterForm {
  status: string[]
  level: string
  category: string
  resp_dept: string
  overdue: boolean | ''
}

const defaultForm = (): FilterForm => ({ status: [], level: '', category: '', resp_dept: '', overdue: '' })
const form = reactive<FilterForm>(defaultForm())
const applied = ref<Record<string, any>>({})
const table = ref()

// 员工级账号（data_scope=self）只看自己上报或负责的隐患
const isSelfScope = !!store.user && store.user.level === 'employee'

function filterRows(): any[] {
  const p = applied.value
  let list = rows('hazard').slice()
  if (Array.isArray(p.status) && p.status.length) list = list.filter((r: any) => p.status.includes(r.status))
  if (p.level) list = list.filter((r: any) => r.level === p.level)
  if (p.category) list = list.filter((r: any) => r.category === p.category)
  if (p.resp_dept) list = list.filter((r: any) => r.resp_dept === p.resp_dept)
  if (p.overdue === true || p.overdue === false) list = list.filter((r: any) => r.overdue === p.overdue)
  if (isSelfScope) {
    const name = store.user?.name
    list = list.filter((r: any) => r.reporter === name || r.resp_user === name)
  }
  return list
}

function loadRows(q: { page: number; page_size: number }) {
  const page = Number(q.page) || 1
  const pageSize = Number(q.page_size) || 10
  const list = filterRows()
  return { items: list.slice((page - 1) * pageSize, page * pageSize), total: list.length }
}

function applyFilters() {
  applied.value = {
    status: form.status.slice(),
    level: form.level,
    category: form.category,
    resp_dept: form.resp_dept,
    overdue: form.overdue,
  }
  table.value?.reload?.()
}

function resetFilters() {
  Object.assign(form, defaultForm())
  applied.value = {}
  table.value?.reload?.()
  ElMessage.success('筛选条件已重置')
}

function openDetail(row: any) {
  router.push(`/hazards/${row.id}`)
}

function goReport() {
  router.push('/hazard-report')
}

function exportExcel() {
  const list = filterRows()
  if (!list.length) {
    ElMessage.warning('当前筛选条件下没有可导出的隐患记录')
    return
  }
  const head = ['单号', '隐患描述', '区域部位', '等级', '状态', '责任部门', '整改责任人', '整改期限', '是否逾期']
  const lines = list.map((r: any) =>
    [r.no, r.title, r.area, label('hazard', 'level', r.level), label('hazard', 'status', r.status), r.resp_dept, r.resp_user, r.deadline, r.overdue ? '逾期' : '正常']
      .map((v) => `"${String(v ?? '').replace(/"/g, '""')}"`)
      .join(',')
  )
  const csv = '\ufeff' + head.join(',') + '\n' + lines.join('\n')
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `隐患台账_${new Date().toISOString().slice(0, 10)}.csv`
  a.click()
  URL.revokeObjectURL(url)
  ElMessage.success(`已按当前筛选条件导出 ${list.length} 条隐患记录`)
}
</script>
