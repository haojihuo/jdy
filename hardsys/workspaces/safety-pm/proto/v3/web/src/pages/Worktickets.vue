<template>
  <HsPage title="作业票管理" description="动火 / 高处 / 受限空间三类作业票的申请与审批列表">
    <template #actions>
      <el-button type="primary" v-can="'workticket.apply'" @click="openApply">
        <el-icon style="margin-right: 4px"><IconPlus /></el-icon>申请作业票
      </el-button>
    </template>

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="作业类型">
          <el-select v-model="filters.type" placeholder="全部类型" clearable style="width: 160px">
            <el-option v-for="o in typeOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="filters.status" placeholder="全部状态" clearable style="width: 160px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="申请部门">
          <DeptPicker v-model="filters.dept" style="width: 200px" />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilters">查询</el-button>
          <el-button @click="resetFilters">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable :fetch="loadData" :params="applied" ref="table">
        <el-table-column type="index" label="序号" width="60" />
        <el-table-column prop="no" label="票号" min-width="140">
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.no }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="作业类型" width="110">
          <template #default="{ row }">
            <el-tag :type="typeTag(row.type)">{{ label('workticket', 'type', row.type) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="location" label="作业地点" min-width="180" show-overflow-tooltip />
        <el-table-column label="申请人" width="100">
          <template #default="{ row }">{{ userDisplay(row.applicant) }}</template>
        </el-table-column>
        <el-table-column label="计划开始" width="150">
          <template #default="{ row }">{{ fmtDateTime(row.plan_start) }}</template>
        </el-table-column>
        <el-table-column label="计划结束" width="150">
          <template #default="{ row }">{{ fmtDateTime(row.plan_end) }}</template>
        </el-table-column>
        <el-table-column label="审批人" width="100">
          <template #default="{ row }">{{ approverDisplay(row) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="statusTag(row.status)" :effect="row.status === 'finished' ? 'plain' : 'light'">
              {{ label('workticket', 'status', row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="160" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">详情</el-button>
            <el-button
              v-if="row.status === 'draft'"
              v-can="'workticket.apply'"
              link
              type="primary"
              @click="openEdit(row)"
            >编辑提交</el-button>
            <el-button
              v-if="row.status === 'approving'"
              v-can="'workticket.approve'"
              link
              type="primary"
              @click="openApprove(row)"
            >审批</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <!-- 详情抽屉 -->
    <el-drawer v-model="detailVisible" title="作业票详情" size="480px">
      <el-descriptions v-if="current" :column="1" border>
        <el-descriptions-item label="票号">{{ current.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">
          <el-tag :type="typeTag(current.type)">{{ label('workticket', 'type', current.type) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="作业地点">{{ current.location }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ userDisplay(current.applicant) }}</el-descriptions-item>
        <el-descriptions-item label="申请部门">{{ deptName(current.dept) }}</el-descriptions-item>
        <el-descriptions-item label="计划开始">{{ fmtDateTime(current.plan_start) }}</el-descriptions-item>
        <el-descriptions-item label="计划结束">{{ fmtDateTime(current.plan_end) }}</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="statusTag(current.status)" :effect="current.status === 'finished' ? 'plain' : 'light'">
            {{ label('workticket', 'status', current.status) }}
          </el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="审批人">{{ approverDisplay(current) || '—' }}</el-descriptions-item>
        <el-descriptions-item label="安全措施">{{ current.measures || '—' }}</el-descriptions-item>
        <el-descriptions-item label="附件">{{ current.attachments || '无' }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>

    <!-- 申请 / 编辑提交作业票 -->
    <el-dialog v-model="applyVisible" :title="editingId ? '编辑作业票' : '申请作业票'" width="560px" destroy-on-close>
      <el-form ref="applyFormRef" :model="applyForm" :rules="applyRules" label-width="120px">
        <el-form-item label="作业类型" prop="type">
          <el-radio-group v-model="applyForm.type">
            <el-radio-button v-for="o in typeOptions" :key="o.value" :value="o.value">{{ o.label }}</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="作业地点" prop="location">
          <el-input v-model="applyForm.location" placeholder="如：一号厂房·管廊焊接点" />
        </el-form-item>
        <el-form-item label="计划开始" prop="plan_start">
          <el-date-picker
            v-model="applyForm.plan_start"
            type="datetime"
            placeholder="选择日期时间"
            value-format="YYYY-MM-DD HH:mm"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item label="计划结束" prop="plan_end">
          <el-date-picker
            v-model="applyForm.plan_end"
            type="datetime"
            placeholder="选择日期时间"
            value-format="YYYY-MM-DD HH:mm"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item label="安全措施" prop="measures">
          <el-input v-model="applyForm.measures" type="textarea" :rows="3" placeholder="填写现场安全防护与监护措施" />
        </el-form-item>
        <el-form-item label="附件">
          <el-input v-model="applyForm.attachments" placeholder="附件名称，多个用逗号分隔（如：动火方案.pdf）" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="applyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApply">{{ editingId ? '提交审批' : '提交申请' }}</el-button>
      </template>
    </el-dialog>

    <!-- 审批 -->
    <el-dialog v-model="approveVisible" title="作业票审批" width="480px" destroy-on-close>
      <el-descriptions v-if="current" :column="1" size="small" style="margin-bottom: 16px">
        <el-descriptions-item label="票号">{{ current.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">{{ label('workticket', 'type', current.type) }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ userDisplay(current.applicant) }}</el-descriptions-item>
      </el-descriptions>
      <el-form ref="approveFormRef" :model="approveForm" :rules="approveRules" label-width="80px">
        <el-form-item label="审批结论" prop="result">
          <el-radio-group v-model="approveForm.result">
            <el-radio-button value="approved">批准</el-radio-button>
            <el-radio-button value="rejected">驳回</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审批意见" prop="opinion">
          <el-input v-model="approveForm.opinion" type="textarea" :rows="3" placeholder="填写审批意见（必填）" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="approveVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApprove">确认提交</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import {
  rows, pageOf, options, label, tagType, userName, deptName, insert, update,
  type Row,
} from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

const store = useHsStore()
const table = ref<{ reload: () => void } | null>(null)

type Option = { value: string; label: string }
const typeOptions = options('workticket', 'type') as Option[]
const statusOptions = options('workticket', 'status') as Option[]

const filters = reactive<{ type: string; status: string; dept: number | null }>({
  type: '', status: '', dept: null,
})
const applied = reactive<Record<string, unknown>>({})

async function loadData(q: Record<string, unknown>) {
  return pageOf(rows('workticket'), q)
}

function applyFilters() {
  applied.type = filters.type || undefined
  applied.status = filters.status || undefined
  applied.dept = filters.dept ?? undefined
  table.value?.reload()
}

function resetFilters() {
  filters.type = ''
  filters.status = ''
  filters.dept = null
  applyFilters()
}

/* ---------- 展示辅助 ---------- */
function userDisplay(v: unknown): string {
  if (v === null || v === undefined || v === '') return ''
  const name = userName(v as number)
  return name || String(v)
}

function approverDisplay(row: Row): string {
  if (row.approver !== null && row.approver !== undefined && row.approver !== '') {
    return userDisplay(row.approver)
  }
  if (row.status === 'approving') return store.user?.name ?? ''
  return ''
}

/* 受限空间用 primary 浅蓝，与动火 danger 区分 */
function typeTag(v: unknown) {
  if (v === 'confined_space') return 'primary' as const
  return tagType('workticket', 'type', v)
}

/* 已完工用 success 浅绿描边，与待提交 info 区分 */
function statusTag(v: unknown) {
  if (v === 'finished') return 'success' as const
  return tagType('workticket', 'status', v)
}

/* ---------- 详情 ---------- */
const detailVisible = ref(false)
const current = ref<Row | null>(null)

function openDetail(row: Row) {
  current.value = row
  detailVisible.value = true
}

/* ---------- 申请 / 编辑作业票 ---------- */
const applyVisible = ref(false)
const applyFormRef = ref<FormInstance | null>(null)
const editingId = ref<number | null>(null)
const applyForm = reactive({
  type: 'hot_work',
  location: '',
  plan_start: '',
  plan_end: '',
  measures: '',
  attachments: '',
})

const applyRules: FormRules = {
  type: [{ required: true, message: '请选择作业类型', trigger: 'change' }],
  location: [{ required: true, message: '请填写作业地点', trigger: 'blur' }],
  plan_start: [{ required: true, message: '请选择计划开始时间', trigger: 'change' }],
  plan_end: [{ required: true, message: '请选择计划结束时间', trigger: 'change' }],
  measures: [{ required: true, message: '请填写安全措施', trigger: 'blur' }],
}

const noPrefix: Record<string, string> = {
  hot_work: 'DHZ',
  work_height: 'GCZ',
  confined_space: 'SXK',
}

function genNo(type: string): string {
  const year = new Date().toISOString().slice(0, 4)
  const seq = String(rows('workticket').length + 1).padStart(3, '0')
  return `${noPrefix[type] ?? 'ZY'}-${year}-${seq}`
}

function openApply() {
  editingId.value = null
  applyForm.type = 'hot_work'
  applyForm.location = ''
  applyForm.plan_start = ''
  applyForm.plan_end = ''
  applyForm.measures = ''
  applyForm.attachments = ''
  applyVisible.value = true
}

function openEdit(row: Row) {
  editingId.value = row.id
  applyForm.type = row.type
  applyForm.location = row.location
  applyForm.plan_start = row.plan_start
  applyForm.plan_end = row.plan_end
  applyForm.measures = row.measures || ''
  applyForm.attachments = row.attachments || ''
  applyVisible.value = true
}

async function submitApply() {
  const form = applyFormRef.value
  if (!form) return
  await form.validate()
  const payload = {
    type: applyForm.type,
    location: applyForm.location,
    plan_start: applyForm.plan_start,
    plan_end: applyForm.plan_end,
    measures: applyForm.measures,
    attachments: applyForm.attachments,
    status: 'approving',
  }
  if (editingId.value) {
    update('workticket', editingId.value, payload)
    ElMessage.success('作业票已提交审批')
  } else {
    insert('workticket', {
      no: genNo(applyForm.type),
      applicant: store.user?.user_id ?? null,
      dept: store.user?.primary_dept_id ?? null,
      approver: null,
      ...payload,
    })
    ElMessage.success('作业票申请已提交，等待审批')
  }
  applyVisible.value = false
  table.value?.reload()
}

/* ---------- 审批 ---------- */
const approveVisible = ref(false)
const approveFormRef = ref<FormInstance | null>(null)
const approveForm = reactive({ result: 'approved', opinion: '' })

const approveRules: FormRules = {
  result: [{ required: true, message: '请选择审批结论', trigger: 'change' }],
  opinion: [{ required: true, message: '请填写审批意见', trigger: 'blur' }],
}

function openApprove(row: Row) {
  current.value = row
  approveForm.result = 'approved'
  approveForm.opinion = ''
  approveVisible.value = true
}

async function submitApprove() {
  const form = approveFormRef.value
  if (!form || !current.value) return
  await form.validate()
  const approved = approveForm.result === 'approved'
  const measures = current.value.measures
    ? `${current.value.measures}；审批意见：${approveForm.opinion}`
    : `审批意见：${approveForm.opinion}`
  update('workticket', current.value.id, {
    status: approveForm.result,
    approver: store.user?.user_id ?? null,
    measures,
  })
  ElMessage.success(approved ? '已批准该作业票' : '已驳回该作业票')
  approveVisible.value = false
  table.value?.reload()
}
</script>

<style scoped>
/* 分页规范：总条数居左，每页条数 / 翻页 / 前往页码居右 */
:deep(.el-pagination) {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  width: 100%;
}
:deep(.el-pagination .el-pagination__total) {
  margin-right: auto;
}
</style>
