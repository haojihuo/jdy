<template>
  <HsPage title="作业票管理" description="动火/高处/受限空间三类作业票的申请与审批列表。">
    <template #actions>
      <el-button v-can="'workticket.apply'" type="primary" @click="openApply">
        <IconPlus />申请作业票
      </el-button>
    </template>

    <el-card shadow="never" style="margin-bottom: 16px">
      <el-form inline @submit.prevent>
        <el-form-item label="作业类型">
          <el-select v-model="filters.type" clearable placeholder="全部" style="width: 160px">
            <el-option v-for="o in typeOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="filters.status" clearable placeholder="全部" style="width: 160px">
            <el-option v-for="o in statusOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="申请部门">
          <el-select v-model="filters.dept" clearable placeholder="全部" style="width: 180px">
            <el-option v-for="d in deptOpts" :key="d.id" :label="d.name" :value="d.id" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="search">查询</el-button>
          <el-button @click="reset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never">
      <HsTable ref="table" :fetch="loadRows" :params="applied">
        <el-table-column label="票号" min-width="140">
          <template #default="{ row }">
            <el-link type="primary" @click="openDetail(row)">{{ row.no }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="作业类型" width="110">
          <template #default="{ row }">
            <el-tag :type="tagType('workticket', 'type', row.type)">{{ label('workticket', 'type', row.type) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="location" label="作业地点" min-width="170" show-overflow-tooltip />
        <el-table-column label="申请人" width="100">
          <template #default="{ row }">{{ userName(row.applicant) }}</template>
        </el-table-column>
        <el-table-column label="计划开始" width="150">
          <template #default="{ row }">{{ fmtDateTime(row.plan_start) }}</template>
        </el-table-column>
        <el-table-column label="计划结束" width="150">
          <template #default="{ row }">{{ fmtDateTime(row.plan_end) }}</template>
        </el-table-column>
        <el-table-column label="审批人" width="100">
          <template #default="{ row }">{{ userName(row.approver) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('workticket', 'status', row.status)">{{ label('workticket', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" fixed="right">
          <template #default="{ row }">
            <el-button
              v-if="row.status === 'approving'"
              v-can="'workticket.approve'"
              type="primary"
              link
              @click="openApprove(row)"
            >审批</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-drawer v-model="detailVisible" title="作业票详情" size="480px">
      <template v-if="detail">
        <el-descriptions :column="1" border>
          <el-descriptions-item label="票号">{{ detail.no }}</el-descriptions-item>
          <el-descriptions-item label="作业类型">
            <el-tag :type="tagType('workticket', 'type', detail.type)">{{ label('workticket', 'type', detail.type) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="状态">
            <el-tag :type="tagType('workticket', 'status', detail.status)">{{ label('workticket', 'status', detail.status) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="申请人">{{ userName(detail.applicant) }}</el-descriptions-item>
          <el-descriptions-item label="申请部门">{{ deptName(detail.dept) }}</el-descriptions-item>
          <el-descriptions-item label="作业地点">{{ detail.location }}</el-descriptions-item>
          <el-descriptions-item label="计划起止">{{ fmtDateTime(detail.plan_start) }} ~ {{ fmtDateTime(detail.plan_end) }}</el-descriptions-item>
          <el-descriptions-item label="审批人">{{ userName(detail.approver) }}</el-descriptions-item>
          <el-descriptions-item label="安全措施">{{ detail.measures || '—' }}</el-descriptions-item>
          <el-descriptions-item label="附件">{{ detail.attachments || '无' }}</el-descriptions-item>
        </el-descriptions>
      </template>
    </el-drawer>

    <el-dialog v-model="applyVisible" title="申请作业票" width="560px">
      <el-form ref="applyFormRef" :model="applyForm" :rules="applyRules" label-width="120px">
        <el-form-item label="作业类型" prop="type">
          <el-select v-model="applyForm.type" placeholder="请选择作业类型" style="width: 100%">
            <el-option v-for="o in typeOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="作业地点" prop="location">
          <el-input v-model="applyForm.location" placeholder="如：一号厂房·管廊焊接点" />
        </el-form-item>
        <el-form-item label="计划时间" prop="plan">
          <el-date-picker
            v-model="applyForm.plan"
            type="datetimerange"
            start-placeholder="计划开始"
            end-placeholder="计划结束"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item label="安全措施" prop="measures">
          <el-input v-model="applyForm.measures" type="textarea" :rows="4" placeholder="请填写本次作业的安全措施" />
        </el-form-item>
        <el-form-item label="附件">
          <el-upload v-model:file-list="applyForm.attachments" :auto-upload="false" multiple>
            <el-button><IconPlus />添加附件</el-button>
          </el-upload>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="applyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApply">提交申请</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="approveVisible" title="作业票审批" width="520px">
      <el-descriptions :column="2" border style="margin-bottom: 16px">
        <el-descriptions-item label="票号">{{ current?.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">{{ label('workticket', 'type', current?.type) }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ userName(current?.applicant) }}</el-descriptions-item>
        <el-descriptions-item label="作业地点">{{ current?.location }}</el-descriptions-item>
      </el-descriptions>
      <el-form ref="approveFormRef" :model="approveForm" :rules="approveRules" label-width="120px">
        <el-form-item label="审批结果" prop="result">
          <el-radio-group v-model="approveForm.result">
            <el-radio value="approved">批准</el-radio>
            <el-radio value="rejected">驳回</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审批意见" prop="opinion">
          <el-input v-model="approveForm.opinion" type="textarea" :rows="3" placeholder="请填写审批意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="approveVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApprove">提交</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import type { FormInstance, FormRules, UploadUserFile } from 'element-plus'
import { ElMessage } from 'element-plus'
import {
  rows,
  pageOf,
  options,
  label,
  tagType,
  userName,
  deptName,
  insert,
  update,
  depts,
  type Row,
} from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

const store = useHsStore()
const table = ref<{ reload: () => void } | null>(null)

type Opt = { value: string; label: string; type?: string }
const typeOpts = options('workticket', 'type') as Opt[]
const statusOpts = options('workticket', 'status') as Opt[]

type DeptNode = { id: number; name: string; children?: DeptNode[] }
const deptOpts = ref<{ id: number; name: string }[]>([])
function walk(list: DeptNode[]) {
  list.forEach((d) => {
    deptOpts.value.push({ id: d.id, name: d.name })
    if (d.children) walk(d.children)
  })
}
walk(depts as DeptNode[])

const filters = reactive<{ type: string; status: string; dept: number | null }>({
  type: '',
  status: '',
  dept: null,
})
const applied = ref<Record<string, unknown>>({})

function search() {
  const p: Record<string, unknown> = {}
  if (filters.type) p.type = filters.type
  if (filters.status) p.status = filters.status
  if (filters.dept) p.dept = filters.dept
  applied.value = p
  table.value?.reload()
}

function reset() {
  filters.type = ''
  filters.status = ''
  filters.dept = null
  search()
}

async function loadRows(q: Record<string, unknown>) {
  const params = { ...q }
  const dept = params.dept
  delete params.dept
  let list = rows('workticket')
  if (dept) list = list.filter((r) => String(r.dept) === String(dept))
  return pageOf(list, params)
}

const detailVisible = ref(false)
const detail = ref<Row | null>(null)
function openDetail(row: Row) {
  detail.value = row
  detailVisible.value = true
}

const applyVisible = ref(false)
const applyFormRef = ref<FormInstance | null>(null)
const applyForm = reactive<{
  type: string
  location: string
  plan: [string, string] | null
  measures: string
  attachments: UploadUserFile[]
}>({ type: '', location: '', plan: null, measures: '', attachments: [] })

const applyRules: FormRules = {
  type: [{ required: true, message: '请选择作业类型', trigger: 'change' }],
  location: [{ required: true, message: '请填写作业地点', trigger: 'blur' }],
  plan: [{ required: true, message: '请选择计划起止时间', trigger: 'change' }],
  measures: [{ required: true, message: '请填写安全措施', trigger: 'blur' }],
}

const noPrefix: Record<string, string> = {
  hot_work: 'DHZ',
  work_height: 'GCZ',
  confined_space: 'SXK',
}

function openApply() {
  applyForm.type = ''
  applyForm.location = ''
  applyForm.plan = null
  applyForm.measures = ''
  applyForm.attachments = []
  applyVisible.value = true
}

function submitApply() {
  applyFormRef.value?.validate((valid) => {
    if (!valid) return
    const seq = String(rows('workticket').length + 1).padStart(3, '0')
    insert('workticket', {
      no: `${noPrefix[applyForm.type] ?? 'ZYP'}-2026-${seq}`,
      type: applyForm.type,
      applicant: store.user?.user_id ?? null,
      dept: store.user?.primary_dept_id ?? null,
      location: applyForm.location,
      plan_start: applyForm.plan?.[0] ?? '',
      plan_end: applyForm.plan?.[1] ?? '',
      status: 'approving',
      approver: null,
      measures: applyForm.measures,
      attachments: applyForm.attachments.map((f) => f.name).join('，'),
    })
    ElMessage.success('作业票已提交，等待审批')
    applyVisible.value = false
    table.value?.reload()
  })
}

const approveVisible = ref(false)
const approveFormRef = ref<FormInstance | null>(null)
const current = ref<Row | null>(null)
const approveForm = reactive<{ result: string; opinion: string }>({ result: 'approved', opinion: '' })
const approveRules: FormRules = {
  result: [{ required: true, message: '请选择审批结果', trigger: 'change' }],
  opinion: [{ required: true, message: '请填写审批意见', trigger: 'blur' }],
}

function openApprove(row: Row) {
  current.value = row
  approveForm.result = 'approved'
  approveForm.opinion = ''
  approveVisible.value = true
}

function submitApprove() {
  approveFormRef.value?.validate((valid) => {
    if (!valid || !current.value) return
    update('workticket', current.value.id, {
      status: approveForm.result,
      approver: store.user?.user_id ?? null,
    })
    ElMessage.success(approveForm.result === 'approved' ? '已批准该作业票' : '已驳回该作业票')
    approveVisible.value = false
    table.value?.reload()
  })
}
</script>
