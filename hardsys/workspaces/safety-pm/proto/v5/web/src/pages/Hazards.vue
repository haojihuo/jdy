<template>
  <HsPage title="隐患台账" description="安管员主工作台：多条件筛选、风险四色标识、逾期预警">
    <template #actions>
      <el-button v-can="'hazard.report'" type="primary" @click="router.push('/hazard-report')">上报隐患</el-button>
      <el-button v-can="'hazard.export'" @click="onExport">导出Excel</el-button>
    </template>

    <el-card shadow="never" style="margin-bottom: 12px">
      <el-form inline @submit.prevent>
        <el-form-item label="关键词">
          <el-input v-model="form.keyword" placeholder="单号 / 隐患描述" clearable style="width: 200px" @keyup.enter="search" @clear="search" />
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="form.status" multiple collapse-tags placeholder="全部" clearable style="width: 170px">
            <el-option v-for="o in opts('status')" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="隐患等级">
          <el-select v-model="form.level" placeholder="全部" clearable style="width: 140px">
            <el-option v-for="o in opts('level')" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="风险等级">
          <el-select v-model="form.risk_level" multiple collapse-tags placeholder="全部" clearable style="width: 190px">
            <el-option v-for="o in opts('risk_level')" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="form.category" placeholder="全部" clearable style="width: 140px">
            <el-option v-for="o in opts('category')" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="责任部门">
          <DeptPicker v-model="form.resp_dept" style="width: 160px" />
        </el-form-item>
        <el-form-item label="是否逾期">
          <el-select v-model="form.overdue" placeholder="全部" clearable style="width: 110px">
            <el-option value="1" label="已逾期" />
            <el-option value="0" label="未逾期" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="search">查询</el-button>
          <el-button @click="reset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never">
      <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 10px">
        <span style="color: var(--el-text-color-secondary); font-size: 13px">风险等级图例（点击快筛）：</span>
        <el-space :size="10">
          <span v-for="o in opts('risk_level')" :key="o.value" style="cursor: pointer; display: inline-flex; align-items: center; gap: 4px" @click="quickRisk(o.value)">
            <el-tag :type="tagType('hazard', 'risk_level', o.value)" size="small" effect="light">{{ o.label }}</el-tag>
          </span>
        </el-space>
        <el-button v-if="applied.risk_level?.length" link type="primary" size="small" @click="clearRisk">清除快筛</el-button>
      </div>

      <HsTable ref="table" :fetch="loadData" :params="applied">
        <el-table-column prop="no" label="单号" width="140">
          <template #default="{ row }">
            <el-link type="primary" @click="goDetail(row)">{{ row.no }}</el-link>
          </template>
        </el-table-column>
        <el-table-column prop="title" label="隐患描述" min-width="240" show-overflow-tooltip />
        <el-table-column label="风险等级" width="110" align="center">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'risk_level', row.risk_level)" effect="light">{{ label('hazard', 'risk_level', row.risk_level) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="隐患等级" width="100" align="center">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'level', row.level)" effect="light">{{ label('hazard', 'level', row.level) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="90" align="center">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'status', row.status)" effect="light">{{ label('hazard', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="责任部门" width="120">
          <template #default="{ row }">{{ deptName(row.resp_dept) }}</template>
        </el-table-column>
        <el-table-column label="整改责任人" width="100">
          <template #default="{ row }">{{ userName(row.resp_user) }}</template>
        </el-table-column>
        <el-table-column label="整改期限" width="110">
          <template #default="{ row }">
            <span :style="row.overdue ? 'color: var(--el-color-danger)' : ''">{{ row.deadline }}</span>
          </template>
        </el-table-column>
        <el-table-column label="是否逾期" width="90" align="center">
          <template #default="{ row }">
            <el-tag :type="row.overdue ? 'danger' : 'success'" size="small" effect="plain">{{ row.overdue ? '已逾期' : '未逾期' }}</el-tag>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>
  </HsPage>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, options, label, tagType, userName, deptName, pageOf } from '@/proto/data'
import type { Row } from '@/proto/data'

const router = useRouter()
const table = ref<{ reload: () => void } | null>(null)

const opts = (f: string) => options('hazard', f)

interface Form {
  keyword: string
  status: string[]
  level: string
  risk_level: string[]
  category: string
  resp_dept: number | null
  overdue: string
}
const emptyForm = (): Form => ({ keyword: '', status: [], level: '', risk_level: [], category: '', resp_dept: null, overdue: '' })
const form = reactive<Form>(emptyForm())
const applied = reactive<Record<string, unknown>>({ ...emptyForm() })

function search() {
  Object.assign(applied, form)
  table.value?.reload()
}
function reset() {
  Object.assign(form, emptyForm())
  search()
}
function quickRisk(v: string) {
  if (!form.risk_level.includes(v)) form.risk_level.push(v)
  search()
}
function clearRisk() {
  form.risk_level = []
  search()
}
function goDetail(row: Row) {
  router.push(`/hazards/${row.id}`)
}
function onExport() {
  const n = rows('hazard').filter(matchRow).length
  ElMessage.success(`已按当前筛选条件导出 ${n} 条隐患记录`)
}

function matchRow(r: Row): boolean {
  const kw = String(applied.keyword ?? '').trim()
  if (kw && !(r.no.includes(kw) || r.title.includes(kw))) return false
  if (Array.isArray(applied.status) && applied.status.length && !applied.status.includes(r.status)) return false
  if (applied.level && r.level !== applied.level) return false
  if (Array.isArray(applied.risk_level) && applied.risk_level.length && !applied.risk_level.includes(r.risk_level)) return false
  if (applied.category && r.category !== applied.category) return false
  if (applied.resp_dept != null && r.resp_dept !== applied.resp_dept) return false
  if (applied.overdue === '1' && !r.overdue) return false
  if (applied.overdue === '0' && r.overdue) return false
  return true
}

async function loadData(q: Record<string, unknown>) {
  const list = rows('hazard').filter(matchRow)
  return pageOf(list, { page: q.page, page_size: q.page_size })
}
</script>
