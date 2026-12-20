<template>
  <HsPage title="隐患台账" description="安管员主工作台：多条件筛选、逾期预警与重大隐患督办">
    <template #actions>
      <el-button v-can="'hazard.report'" type="primary" @click="onReport">
        <IconPlus style="margin-right: 4px" />上报隐患
      </el-button>
      <el-button v-can="'hazard.export'" @click="onExport">导出Excel</el-button>
    </template>

    <el-card shadow="never">
      <el-form inline :model="form" @submit.prevent>
        <el-form-item label="状态">
          <el-select v-model="form.status" multiple collapse-tags clearable placeholder="全部状态" style="width: 220px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="等级">
          <el-select v-model="form.level" clearable placeholder="全部等级" style="width: 140px">
            <el-option v-for="o in levelOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="form.category" clearable placeholder="全部分类" style="width: 140px">
            <el-option v-for="o in categoryOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="责任部门">
          <DeptPicker v-model="form.resp_dept" placeholder="全部门" clearable style="width: 160px" />
        </el-form-item>
        <el-form-item label="是否逾期">
          <el-select v-model="form.overdue" clearable placeholder="不限" style="width: 120px">
            <el-option label="已逾期" value="yes" />
            <el-option label="未逾期" value="no" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="onSearch">查询</el-button>
          <el-button @click="onReset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never" style="margin-top: 12px">
      <HsTable ref="table" :fetch="fetch" :params="applied" @row-click="onRowClick">
        <el-table-column label="单号" min-width="210">
          <template #default="{ row }">
            <el-tag v-if="row.level === 'major'" type="danger" size="small" effect="dark" style="margin-right: 6px">
              <IconFlag style="vertical-align: -2px" /> 督办
            </el-tag>
            <span class="link-text">{{ row.no }}</span>
          </template>
        </el-table-column>
        <el-table-column prop="title" label="隐患描述" min-width="280" show-overflow-tooltip />
        <el-table-column label="等级" width="100" align="center">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'level', row.level)">{{ label('hazard', 'level', row.level) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100" align="center">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="责任部门" width="130">
          <template #default="{ row }">{{ deptName(row.resp_dept) }}</template>
        </el-table-column>
        <el-table-column label="整改责任人" width="110">
          <template #default="{ row }">{{ userName(row.resp_user) }}</template>
        </el-table-column>
        <el-table-column label="整改期限" width="130">
          <template #default="{ row }">
            <span :style="row.overdue ? 'color: var(--el-color-danger); font-weight: 600' : ''">{{ row.deadline }}</span>
          </template>
        </el-table-column>
        <el-table-column label="是否逾期" width="100" align="center">
          <template #default="{ row }">
            <el-tag :type="row.overdue ? 'danger' : 'success'" size="small">
              {{ row.overdue ? '已逾期' : '未逾期' }}
            </el-tag>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>
  </HsPage>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { rows, pageOf, options, label, tagType, userName, deptName } from '@/proto/data'
import { ElMessage } from 'element-plus'

const router = useRouter()

const statusOptions = options('hazard', 'status')
const levelOptions = options('hazard', 'level')
const categoryOptions = options('hazard', 'category')

interface FilterForm {
  status: string[]
  level: string
  category: string
  resp_dept: string | number
  overdue: string
}

const defaultForm = (): FilterForm => ({
  status: [],
  level: '',
  category: '',
  resp_dept: '',
  overdue: ''
})

const form = reactive<FilterForm>(defaultForm())
const applied = ref<Record<string, unknown>>({ ...defaultForm() })
const table = ref()

const fetch = (q: Record<string, unknown>) => {
  let list = rows('hazard')
  const p = applied.value as {
    status?: string[]
    level?: string
    category?: string
    resp_dept?: string | number
    overdue?: string
  }
  if (p.status && p.status.length) {
    list = list.filter((r) => p.status!.includes(r.status))
  }
  if (p.level) list = list.filter((r) => r.level === p.level)
  if (p.category) list = list.filter((r) => r.category === p.category)
  if (p.resp_dept) {
    list = list.filter(
      (r) => r.resp_dept === p.resp_dept || String(deptName(r.resp_dept)) === String(p.resp_dept)
    )
  }
  if (p.overdue) {
    const want = p.overdue === 'yes'
    list = list.filter((r) => r.overdue === want)
  }
  return pageOf(list, { page: q.page, page_size: q.page_size })
}

const onSearch = () => {
  applied.value = {
    status: [...form.status],
    level: form.level,
    category: form.category,
    resp_dept: form.resp_dept,
    overdue: form.overdue
  }
  table.value?.reload?.()
}

const onReset = () => {
  Object.assign(form, defaultForm())
  onSearch()
}

const onReport = () => {
  router.push('/hazard-report')
}

const onExport = () => {
  const count = rows('hazard').length
  ElMessage.success(`已按当前筛选条件导出 ${count} 条隐患数据（Excel 生成中）`)
}

const onRowClick = (row: { id: number }) => {
  router.push(`/hazards/${row.id}`)
}
</script>

<style scoped>
.link-text {
  color: var(--el-color-primary);
  cursor: pointer;
}
:deep(.el-table__row) {
  cursor: pointer;
}
</style>
