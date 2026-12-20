<template>
  <HsPage title="作业票管理" description="动火/高处/受限空间三类作业票的申请与审批列表。">
    <template #actions>
      <el-button type="primary" v-can="'workticket.apply'" @click="openApply">
        <IconPlus style="margin-right:6px" />申请作业票
      </el-button>
    </template>

    <el-form inline class="filter-bar">
      <el-form-item label="作业类型">
        <el-select v-model="applied.type" clearable placeholder="全部类型" style="width:160px" @change="reload">
          <el-option v-for="o in typeOptions" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </el-form-item>
      <el-form-item label="状态">
        <el-select v-model="applied.status" clearable placeholder="全部状态" style="width:160px" @change="reload">
          <el-option v-for="s in statusOptions" :key="s.value" :label="s.label" :value="s.value" />
        </el-select>
      </el-form-item>
      <el-form-item label="申请部门">
        <el-select v-model="applied.dept" clearable placeholder="全部部门" style="width:180px" @change="reload">
          <el-option v-for="d in deptOptions" :key="d" :label="d" :value="d" />
        </el-select>
      </el-form-item>
    </el-form>

    <HsTable :fetch="fetch" :params="applied" ref="table">
      <el-table-column label="票号" min-width="130">
        <template #default="{ row }">
          <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.no }}</el-link>
        </template>
      </el-table-column>
      <el-table-column label="作业类型" width="110">
        <template #default="{ row }">
          <el-tag :type="tagType('workticket', 'type', row.type)">{{ label('workticket', 'type', row.type) }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="location" label="作业地点" min-width="180" show-overflow-tooltip />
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
        <template #default="{ row }">{{ row.approver ? userName(row.approver) : '—' }}</template>
      </el-table-column>
      <el-table-column label="状态" width="100">
        <template #default="{ row }">
          <el-tag :type="tagType('workticket', 'status', row.status)">{{ label('workticket', 'status', row.status) }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="操作" width="100" fixed="right">
        <template #default="{ row }">
          <el-button
            v-if="row.status === 'approving'"
            v-can="'workticket.approve'"
            type="primary"
            link
            @click="openApprove(row)"
          >审批</el-button>
          <span v-else style="color:var(--el-text-color-secondary)">—</span>
        </template>
      </el-table-column>
    </HsTable>

    <!-- 详情抽屉 -->
    <el-drawer v-model="detailVisible" title="作业票详情" size="420px">
      <el-descriptions v-if="current" :column="1" border>
        <el-descriptions-item label="票号">{{ current.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">{{ label('workticket', 'type', current.type) }}</el-descriptions-item>
        <el-descriptions-item label="作业地点">{{ current.location }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ userName(current.applicant) }}</el-descriptions-item>
        <el-descriptions-item label="申请部门">{{ current.dept }}</el-descriptions-item>
        <el-descriptions-item label="计划开始">{{ fmtDateTime(current.plan_start) }}</el-descriptions-item>
        <el-descriptions-item label="计划结束">{{ fmtDateTime(current.plan_end) }}</el-descriptions-item>
        <el-descriptions-item label="审批人">{{ current.approver ? userName(current.approver) : '—' }}</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="tagType('workticket', 'status', current.status)">{{ label('workticket', 'status', current.status) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="安全措施">{{ current.measures || '—' }}</el-descriptions-item>
        <el-descriptions-item label="附件">{{ current.attachments || '—' }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>

    <!-- 申请作业票 -->
    <el-dialog v-model="applyVisible" title="申请作业票" width="560px" destroy-on-close>
      <el-form ref="applyFormRef" :model="applyForm" :rules="applyRules" label-width="120px">
        <el-form-item label="作业类型" prop="type">
          <el-select v-model="applyForm.type" placeholder="请选择作业类型" style="width:100%">
            <el-option v-for="o in typeOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="作业地点" prop="location">
          <el-input v-model="applyForm.location" placeholder="如：一号厂房·管廊焊接点" />
        </el-form-item>
        <el-form-item label="计划开始" prop="plan_start">
          <el-date-picker
            v-model="applyForm.plan_start"
            type="datetime"
            placeholder="选择计划开始时间"
            value-format="YYYY-MM-DD HH:mm"
            style="width:100%"
          />
        </el-form-item>
        <el-form-item label="计划结束" prop="plan_end">
          <el-date-picker
            v-model="applyForm.plan_end"
            type="datetime"
            placeholder="选择计划结束时间"
            value-format="YYYY-MM-DD HH:mm"
            style="width:100%"
          />
        </el-form-item>
        <el-form-item label="安全措施" prop="measures">
          <el-input v-model="applyForm.measures" type="textarea" :rows="3" placeholder="请填写作业安全措施" />
        </el-form-item>
        <el-form-item label="附件">
          <el-input v-model="applyForm.attachments" placeholder="附件名称，多个用逗号分隔（如：动火方案.pdf）" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="applyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApply">提交申请</el-button>
      </template>
    </el-dialog>

    <!-- 审批 -->
    <el-dialog v-model="approveVisible" title="作业票审批" width="520px" destroy-on-close>
      <el-descriptions v-if="current" :column="1" border size="small">
        <el-descriptions-item label="票号">{{ current.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">{{ label('workticket', 'type', current.type) }}</el-descriptions-item>
        <el-descriptions-item label="作业地点">{{ current.location }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ userName(current.applicant) }}</el-descriptions-item>
        <el-descriptions-item label="计划起止">{{ fmtDateTime(current.plan_start) }} ~ {{ fmtDateTime(current.plan_end) }}</el-descriptions-item>
        <el-descriptions-item label="安全措施">{{ current.measures || '—' }}</el-descriptions-item>
      </el-descriptions>
      <el-form style="margin-top:16px" label-width="120px">
        <el-form-item label="审批意见" required>
          <el-input v-model="opinion" type="textarea" :rows="3" placeholder="请填写审批意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button type="danger" plain @click="doApprove(false)">驳回</el-button>
        <el-button type="primary" @click="doApprove(true)">批准</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { reactive, ref, computed } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { rows, pageOf, options, label, tagType, userName, insert, update } from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

const store = useHsStore()

const typeOptions = options('workticket', 'type') as Array<{ value: string; label: string }>
const statusOptions = options('workticket', 'status') as Array<{ value: string; label: string }>

const applied = reactive<Record<string, string>>({ type: '', status: '', dept: '' })
const table = ref<{ reload: () => void } | null>(null)

const fetch = async (q: { page: number; page_size: number } & Record<string, unknown>) =>
  pageOf(rows('workticket'), q)

const reload = () => table.value?.reload()

const deptOptions = computed(() =>
  Array.from(new Set(rows('workticket').map((r: Record<string, any>) => String(r.dept))))
)

// ---------- 详情 ----------
const detailVisible = ref(false)
const current = ref<Record<string, any> | null>(null)
const openDetail = (row: Record<string, any>) => {
  current.value = row
  detailVisible.value = true
}

// ---------- 申请 ----------
const applyVisible = ref(false)
const applyFormRef = ref<FormInstance | null>(null)
const applyForm = reactive({
  type: '',
  location: '',
  plan_start: '',
  plan_end: '',
  measures: '',
  attachments: ''
})
const applyRules: FormRules = {
  type: [{ required: true, message: '请选择作业类型', trigger: 'change' }],
  location: [{ required: true, message: '请填写作业地点', trigger: 'blur' }],
  plan_start: [{ required: true, message: '请选择计划开始时间', trigger: 'change' }],
  plan_end: [{ required: true, message: '请选择计划结束时间', trigger: 'change' }],
  measures: [{ required: true, message: '请填写安全措施', trigger: 'blur' }]
}

const NO_PREFIX: Record<string, string> = {
  hot_work: 'DHZ',
  work_height: 'GCZ',
  confined_space: 'SXK'
}

const openApply = () => {
  applyForm.type = ''
  applyForm.location = ''
  applyForm.plan_start = ''
  applyForm.plan_end = ''
  applyForm.measures = ''
  applyForm.attachments = ''
  applyVisible.value = true
}

const submitApply = async () => {
  const valid = await applyFormRef.value?.validate().catch(() => false)
  if (!valid) return
  const u: any = store.user
  const applicantName = typeof u === 'string' ? u : u?.name ?? ''
  const deptName = typeof u === 'string' ? '' : u?.dept ?? ''
  const year = String(applyForm.plan_start).slice(0, 4) || '2026'
  const seq = String(rows('workticket').length + 1).padStart(3, '0')
  insert('workticket', {
    no: `${NO_PREFIX[applyForm.type] || 'ZYP'}-${year}-${seq}`,
    type: applyForm.type,
    applicant: applicantName,
    dept: deptName,
    location: applyForm.location,
    plan_start: applyForm.plan_start,
    plan_end: applyForm.plan_end,
    status: 'approving',
    approver: '',
    measures: applyForm.measures,
    attachments: applyForm.attachments
  })
  applyVisible.value = false
  ElMessage.success('作业票申请已提交，等待审批')
  reload()
}

// ---------- 审批 ----------
const approveVisible = ref(false)
const opinion = ref('')

const openApprove = (row: Record<string, any>) => {
  current.value = row
  opinion.value = ''
  approveVisible.value = true
}

const doApprove = (pass: boolean) => {
  if (!opinion.value.trim()) {
    ElMessage.warning('请填写审批意见')
    return
  }
  if (!current.value) return
  const u: any = store.user
  const approverName = typeof u === 'string' ? u : u?.name ?? ''
  update('workticket', current.value.id, {
    status: pass ? 'approved' : 'rejected',
    approver: approverName
  })
  approveVisible.value = false
  ElMessage.success(pass ? `已批准 ${current.value.no}` : `已驳回 ${current.value.no}`)
  reload()
}
</script>

<style scoped>
.filter-bar {
  margin-bottom: 8px;
}
</style>
