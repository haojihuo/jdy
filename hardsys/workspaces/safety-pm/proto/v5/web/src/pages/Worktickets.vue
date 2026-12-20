<script setup lang="ts">
import { reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { rows, pageOf, label, tagType, userName, deptName, insert, update } from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

const store = useHsStore()

const table = ref<{ reload: () => void } | null>(null)
const applied = reactive<Record<string, unknown>>({})
const filterForm = reactive<{ type: string; status: string; dept: number | null }>({
  type: '',
  status: '',
  dept: null,
})

const fetch = async (q: Record<string, unknown>) => {
  return pageOf(rows('workticket'), q)
}

const doSearch = () => {
  applied.type = filterForm.type || undefined
  applied.status = filterForm.status || undefined
  applied.dept = filterForm.dept ?? undefined
  table.value?.reload()
}

const doReset = () => {
  filterForm.type = ''
  filterForm.status = ''
  filterForm.dept = null
  doSearch()
}

/* ---------- 详情抽屉 ---------- */
const detail = ref<Record<string, any> | null>(null)
const detailVisible = ref(false)
const openDetail = (row: Record<string, any>) => {
  detail.value = row
  detailVisible.value = true
}

/* ---------- 申请作业票 ---------- */
const applyVisible = ref(false)
const applyRef = ref()
const applyForm = reactive({
  type: '',
  location: '',
  range: [] as string[],
  measures: '',
  attachments: '',
})
const applyRules = {
  type: [{ required: true, message: '请选择作业类型', trigger: 'change' }],
  location: [{ required: true, message: '请填写作业地点', trigger: 'blur' }],
  range: [{ required: true, type: 'array' as const, message: '请选择计划起止时间', trigger: 'change' }],
  measures: [{ required: true, message: '请填写安全措施', trigger: 'blur' }],
}

const openApply = () => {
  applyForm.type = ''
  applyForm.location = ''
  applyForm.range = []
  applyForm.measures = ''
  applyForm.attachments = ''
  applyVisible.value = true
}

const submitApply = () => {
  applyRef.value?.validate((ok: boolean) => {
    if (!ok) return
    const seq = String(rows('workticket').length + 1).padStart(3, '0')
    const prefix = applyForm.type === 'hot_work' ? 'DHZ' : applyForm.type === 'work_height' ? 'GCZ' : 'SXK'
    insert('workticket', {
      no: `${prefix}-2026-${seq}`,
      type: applyForm.type,
      applicant: store.user?.user_id ?? null,
      dept: store.user?.primary_dept_id ?? null,
      location: applyForm.location,
      plan_start: applyForm.range[0] ?? '',
      plan_end: applyForm.range[1] ?? '',
      status: 'approving',
      approver: null,
      measures: applyForm.measures,
      attachments: applyForm.attachments || '无附件',
    })
    applyVisible.value = false
    ElMessage.success('作业票已提交，等待安全管理员审批')
    table.value?.reload()
  })
}

/* ---------- 审批 ---------- */
const approveVisible = ref(false)
const approveRef = ref()
const approveTarget = ref<Record<string, any> | null>(null)
const approveForm = reactive({ result: 'approved', opinion: '' })
const approveRules = {
  opinion: [{ required: true, message: '请填写审批意见', trigger: 'blur' }],
}

const openApprove = (row: Record<string, any>) => {
  approveTarget.value = row
  approveForm.result = 'approved'
  approveForm.opinion = ''
  approveVisible.value = true
}

const submitApprove = () => {
  approveRef.value?.validate((ok: boolean) => {
    if (!ok || !approveTarget.value) return
    const id = approveTarget.value.id
    update('workticket', id, {
      status: approveForm.result,
      approver: store.user?.user_id ?? null,
    })
    approveVisible.value = false
    ElMessage.success(approveForm.result === 'approved' ? '已批准该作业票' : '已驳回该作业票')
    table.value?.reload()
  })
}
</script>

<template>
  <HsPage
    title="作业票管理"
    description="动火/高处/受限空间三类作业票的申请与审批列表。"
  >
    <template #actions>
      <el-button type="primary" v-can="'workticket.apply'" @click="openApply">
        <IconPlus style="margin-right: 6px" />申请作业票
      </el-button>
    </template>

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="作业类型">
          <el-select v-model="filterForm.type" placeholder="全部" clearable style="width: 160px">
            <el-option
              v-for="o in (
                [
                  { value: 'hot_work', label: '动火作业' },
                  { value: 'work_height', label: '高处作业' },
                  { value: 'confined_space', label: '受限空间' },
                ]
              )"
              :key="o.value"
              :value="o.value"
              :label="o.label"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="filterForm.status" placeholder="全部" clearable style="width: 160px">
            <el-option value="draft" label="待提交" />
            <el-option value="approving" label="待审批" />
            <el-option value="approved" label="已批准" />
            <el-option value="working" label="作业中" />
            <el-option value="finished" label="已完工" />
            <el-option value="rejected" label="已驳回" />
          </el-select>
        </el-form-item>
        <el-form-item label="申请部门">
          <DeptPicker v-model="filterForm.dept" style="width: 200px" />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="doSearch">查询</el-button>
          <el-button @click="doReset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never">
      <HsTable ref="table" :fetch="fetch" :params="applied">
        <el-table-column prop="no" label="票号" min-width="140">
          <template #default="{ row }">
            <el-link type="primary" @click="openDetail(row)">{{ row.no }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="作业类型" min-width="110">
          <template #default="{ row }">
            <el-tag :type="tagType('workticket', 'type', row.type)">{{
              label('workticket', 'type', row.type)
            }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="location" label="作业地点" min-width="180" show-overflow-tooltip />
        <el-table-column label="申请人" min-width="100">
          <template #default="{ row }">{{ userName(row.applicant) }}</template>
        </el-table-column>
        <el-table-column label="计划起止" min-width="240">
          <template #default="{ row }">
            {{ fmtDateTime(row.plan_start) }} ~ {{ fmtDateTime(row.plan_end) }}
          </template>
        </el-table-column>
        <el-table-column label="审批人" min-width="100">
          <template #default="{ row }">{{ userName(row.approver) }}</template>
        </el-table-column>
        <el-table-column label="状态" min-width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('workticket', 'status', row.status)">{{
              label('workticket', 'status', row.status)
            }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="130" fixed="right">
          <template #default="{ row }">
            <el-button
              v-if="row.status === 'approving'"
              v-can="'workticket.approve'"
              type="primary"
              link
              @click="openApprove(row)"
            >审批</el-button>
            <el-button link @click="openDetail(row)">详情</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <!-- 申请作业票 -->
    <el-dialog v-model="applyVisible" title="申请作业票" width="560px">
      <el-form ref="applyRef" :model="applyForm" :rules="applyRules" label-width="120px">
        <el-form-item label="作业类型" prop="type">
          <el-radio-group v-model="applyForm.type">
            <el-radio value="hot_work">动火作业</el-radio>
            <el-radio value="work_height">高处作业</el-radio>
            <el-radio value="confined_space">受限空间</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="作业地点" prop="location">
          <el-input v-model="applyForm.location" placeholder="如：一号厂房·管廊焊接点" />
        </el-form-item>
        <el-form-item label="计划起止时间" prop="range">
          <el-date-picker
            v-model="applyForm.range"
            type="datetimerange"
            start-placeholder="开始时间"
            end-placeholder="结束时间"
            value-format="YYYY-MM-DD HH:mm"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item label="安全措施" prop="measures">
          <el-input v-model="applyForm.measures" type="textarea" :rows="3" placeholder="清除周边可燃物、配备灭火器、专人监护等" />
        </el-form-item>
        <el-form-item label="附件">
          <el-input v-model="applyForm.attachments" placeholder="附件名称，如：动火方案.pdf" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="applyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApply">提交申请</el-button>
      </template>
    </el-dialog>

    <!-- 审批 -->
    <el-dialog v-model="approveVisible" title="作业票审批" width="480px">
      <el-descriptions v-if="approveTarget" :column="1" border size="small" style="margin-bottom: 16px">
        <el-descriptions-item label="票号">{{ approveTarget.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">{{
          label('workticket', 'type', approveTarget.type)
        }}</el-descriptions-item>
        <el-descriptions-item label="作业地点">{{ approveTarget.location }}</el-descriptions-item>
      </el-descriptions>
      <el-form ref="approveRef" :model="approveForm" :rules="approveRules" label-width="120px">
        <el-form-item label="审批结果">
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
        <el-button type="primary" @click="submitApprove">确认</el-button>
      </template>
    </el-dialog>

    <!-- 详情抽屉 -->
    <el-drawer v-model="detailVisible" title="作业票详情" size="420px">
      <el-descriptions v-if="detail" :column="1" border>
        <el-descriptions-item label="票号">{{ detail.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">
          <el-tag :type="tagType('workticket', 'type', detail.type)">{{
            label('workticket', 'type', detail.type)
          }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="tagType('workticket', 'status', detail.status)">{{
            label('workticket', 'status', detail.status)
          }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="作业地点">{{ detail.location }}</el-descriptions-item>
        <el-descriptions-item label="申请部门">{{ deptName(detail.dept) }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ userName(detail.applicant) }}</el-descriptions-item>
        <el-descriptions-item label="计划开始">{{ fmtDateTime(detail.plan_start) }}</el-descriptions-item>
        <el-descriptions-item label="计划结束">{{ fmtDateTime(detail.plan_end) }}</el-descriptions-item>
        <el-descriptions-item label="审批人">{{ userName(detail.approver) }}</el-descriptions-item>
        <el-descriptions-item label="安全措施">{{ detail.measures }}</el-descriptions-item>
        <el-descriptions-item label="附件">{{ detail.attachments || '无附件' }}</el-descriptions-item>
      </el-descriptions>
      <template v-if="detail && detail.status === 'approving' && store.can('workticket.approve')">
        <el-divider />
        <el-button type="primary" @click="openApprove(detail)">审批</el-button>
      </template>
    </el-drawer>
  </HsPage>
</template>
