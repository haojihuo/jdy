<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { useHsStore, fmtDateTime } from '@/hs'
import { rows, pageOf, options, label, tagType, userName, insert, update, remove, type Row } from '@/proto/data'

const store = useHsStore()
const table = ref<{ reload: () => void } | null>(null)

type Options = ReturnType<typeof options>
const typeOptions: Options = options('permit', 'type')
const statusOptions: Options = options('permit', 'status')

const typeTab = ref('')
const statusFilter = ref('')
const keyword = ref('')

const applied = computed<Record<string, unknown>>(() => {
  const p: Record<string, unknown> = {}
  if (typeTab.value) p.type = typeTab.value
  if (statusFilter.value) p.status = statusFilter.value
  if (keyword.value) p.keyword = keyword.value
  return p
})

async function loadData(q: Record<string, unknown>) {
  return pageOf(rows('permit'), q)
}

function userText(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—'
  if (typeof v === 'number') return userName(v)
  return String(v)
}
function tagOf(field: string, v: unknown) {
  return tagType('permit', field, v) || 'info'
}

/* ---------- 详情抽屉 ---------- */
const detail = ref<Row | null>(null)
const drawer = ref(false)
function openDetail(row: Row) {
  detail.value = row
  drawer.value = true
}

/* ---------- 申请作业票 ---------- */
const applyVisible = ref(false)
const applyRef = ref<FormInstance | null>(null)
const applyForm = reactive({
  type: '',
  leader: null as number | null,
  guardian: null as number | null,
  start_time: '',
  measures: '',
})
const applyRules: FormRules = {
  type: [{ required: true, message: '请选择作业类型', trigger: 'change' }],
  leader: [{ required: true, message: '请选择作业负责人', trigger: 'change' }],
  guardian: [{ required: true, message: '请选择监护人', trigger: 'change' }],
  start_time: [{ required: true, message: '请选择计划开始时间', trigger: 'change' }],
  measures: [{ required: true, message: '请填写安全措施清单', trigger: 'blur' }],
}
function openApply() {
  applyForm.type = ''
  applyForm.leader = null
  applyForm.guardian = null
  applyForm.start_time = ''
  applyForm.measures = ''
  applyVisible.value = true
}
function nextNo(): string {
  const exist = new Set(rows('permit').map(r => String(r.no)))
  let i = rows('permit').length + 1
  let no = `ZYP-2026-${String(i).padStart(3, '0')}`
  while (exist.has(no)) {
    i++
    no = `ZYP-2026-${String(i).padStart(3, '0')}`
  }
  return no
}
async function submitApply() {
  const ok = await applyRef.value?.validate().catch(() => false)
  if (!ok) return
  insert('permit', {
    no: nextNo(),
    type: applyForm.type,
    applicant: store.user?.user_id ?? null,
    leader: applyForm.leader,
    guardian: applyForm.guardian,
    start_time: applyForm.start_time,
    measures: applyForm.measures,
    signer: null,
    status: 'applied',
  })
  applyVisible.value = false
  ElMessage.success('作业票申请已提交，等待签发')
  table.value?.reload()
}

/* ---------- 审批签发 ---------- */
const signVisible = ref(false)
const signRef = ref<FormInstance | null>(null)
const signRow = ref<Row | null>(null)
const signForm = reactive({ measures: '' })
const signRules: FormRules = {
  measures: [{ required: true, message: '请核实并填写安全措施清单', trigger: 'blur' }],
}
function openSign(row: Row) {
  signRow.value = row
  signForm.measures = String(row.measures ?? '')
  signVisible.value = true
}
async function submitSign() {
  const ok = await signRef.value?.validate().catch(() => false)
  if (!ok || !signRow.value) return
  update('permit', signRow.value.id, {
    measures: signForm.measures,
    signer: store.user?.user_id ?? null,
    status: 'working',
  })
  signVisible.value = false
  ElMessage.success(`作业票 ${signRow.value.no} 已签发，开始作业`)
  table.value?.reload()
}

/* ---------- 关闭 / 延期 ---------- */
const closeVisible = ref(false)
const closeRow = ref<Row | null>(null)
const closeForm = reactive({ action: 'close', start_time: '' })
function openClose(row: Row) {
  closeRow.value = row
  closeForm.action = 'close'
  closeForm.start_time = ''
  closeVisible.value = true
}
function submitClose() {
  if (!closeRow.value) return
  if (closeForm.action === 'extend') {
    if (!closeForm.start_time) {
      ElMessage.warning('请选择延期后的计划开始时间')
      return
    }
    update('permit', closeRow.value.id, { start_time: closeForm.start_time })
    ElMessage.success(`作业票 ${closeRow.value.no} 已延期`)
  } else {
    update('permit', closeRow.value.id, { status: 'closed' })
    ElMessage.success(`作业票 ${closeRow.value.no} 已关闭`)
  }
  closeVisible.value = false
  table.value?.reload()
}

/* ---------- 取消 ---------- */
async function cancelTicket(row: Row) {
  try {
    await ElMessageBox.confirm(`确认取消作业票 ${row.no} 吗？`, '取消作业票', { type: 'warning' })
  } catch {
    return
  }
  remove('permit', row.id)
  ElMessage.success(`作业票 ${row.no} 已取消`)
  table.value?.reload()
}

function canSign(row: Row) {
  return row.status === 'applied' || row.status === 'approved'
}
</script>

<template>
  <HsPage title="作业票" description="五类危险作业票的申请、签发、监护与关闭管理">
    <template #actions>
      <el-button type="primary" v-can="'permit.apply'" @click="openApply">
        <IconPlus style="margin-right: 6px" />申请作业票
      </el-button>
    </template>

    <el-card shadow="never">
      <el-tabs v-model="typeTab">
        <el-tab-pane label="全部" name="" />
        <el-tab-pane v-for="t in typeOptions" :key="t.value" :label="t.label" :name="t.value" />
      </el-tabs>

      <el-form inline>
        <el-form-item label="状态">
          <el-select v-model="statusFilter" clearable placeholder="全部状态" style="width: 160px">
            <el-option v-for="s in statusOptions" :key="s.value" :label="s.label" :value="s.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="关键字">
          <el-input
            v-model="keyword"
            clearable
            placeholder="票号 / 人员 / 措施"
            style="width: 220px"
            @keyup.enter="table?.reload()"
            @clear="table?.reload()"
          />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="table?.reload()">查询</el-button>
        </el-form-item>
      </el-form>

      <HsTable :fetch="loadData" :params="applied" ref="table">
        <el-table-column prop="no" label="票号" min-width="140">
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.no }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="作业类型" width="110">
          <template #default="{ row }">
            <el-tag :type="tagOf('type', row.type)">{{ label('permit', 'type', row.type) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="申请人" width="100">
          <template #default="{ row }">{{ userText(row.applicant) }}</template>
        </el-table-column>
        <el-table-column label="作业负责人" width="110">
          <template #default="{ row }">{{ userText(row.leader) }}</template>
        </el-table-column>
        <el-table-column label="监护人" width="100">
          <template #default="{ row }">{{ userText(row.guardian) }}</template>
        </el-table-column>
        <el-table-column label="计划开始" width="150">
          <template #default="{ row }">{{ fmtDateTime(row.start_time) }}</template>
        </el-table-column>
        <el-table-column label="签发人" width="100">
          <template #default="{ row }">{{ userText(row.signer) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagOf('status', row.status)">{{ label('permit', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="230" fixed="right">
          <template #default="{ row }">
            <el-space>
              <el-button link type="primary" @click="openDetail(row)">详情</el-button>
              <el-button v-if="canSign(row)" v-can="'permit.sign'" link type="primary" @click="openSign(row)">审批签发</el-button>
              <el-button v-if="row.status === 'working'" v-can="'permit.sign'" link type="primary" @click="openClose(row)">关闭/延期</el-button>
              <el-button v-if="row.status === 'applied'" v-can="'permit.apply'" link type="danger" @click="cancelTicket(row)">取消</el-button>
            </el-space>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <!-- 详情抽屉 -->
    <el-drawer v-model="drawer" :title="detail ? `作业票 ${detail.no}` : '作业票详情'" size="480px">
      <el-descriptions v-if="detail" :column="2" border>
        <el-descriptions-item label="票号">{{ detail.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">
          <el-tag :type="tagOf('type', detail.type)">{{ label('permit', 'type', detail.type) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="申请人">{{ userText(detail.applicant) }}</el-descriptions-item>
        <el-descriptions-item label="作业负责人">{{ userText(detail.leader) }}</el-descriptions-item>
        <el-descriptions-item label="监护人">{{ userText(detail.guardian) }}</el-descriptions-item>
        <el-descriptions-item label="签发人">{{ userText(detail.signer) }}</el-descriptions-item>
        <el-descriptions-item label="计划开始" :span="2">{{ fmtDateTime(detail.start_time) }}</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="tagOf('status', detail.status)">{{ label('permit', 'status', detail.status) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="措施清单" :span="2">{{ detail.measures || '—' }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>

    <!-- 申请作业票 -->
    <el-dialog v-model="applyVisible" title="申请作业票" width="560px">
      <el-form ref="applyRef" :model="applyForm" :rules="applyRules" label-width="120px">
        <el-form-item label="作业类型" prop="type">
          <el-select v-model="applyForm.type" placeholder="请选择作业类型" style="width: 100%">
            <el-option v-for="t in typeOptions" :key="t.value" :label="t.label" :value="t.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="作业负责人" prop="leader">
          <UserPicker v-model="applyForm.leader" />
        </el-form-item>
        <el-form-item label="监护人" prop="guardian">
          <UserPicker v-model="applyForm.guardian" />
        </el-form-item>
        <el-form-item label="计划开始" prop="start_time">
          <el-date-picker
            v-model="applyForm.start_time"
            type="datetime"
            value-format="YYYY-MM-DD HH:mm"
            placeholder="选择计划开始时间"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item label="措施清单" prop="measures">
          <el-input v-model="applyForm.measures" type="textarea" :rows="4" placeholder="逐条填写安全措施，用 / 分隔" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="applyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApply">提交申请</el-button>
      </template>
    </el-dialog>

    <!-- 审批签发 -->
    <el-dialog v-model="signVisible" :title="`审批签发 - ${signRow?.no ?? ''}`" width="560px">
      <el-descriptions :column="2" border style="margin-bottom: 16px">
        <el-descriptions-item label="作业类型">{{ signRow ? label('permit', 'type', signRow.type) : '—' }}</el-descriptions-item>
        <el-descriptions-item label="作业负责人">{{ signRow ? userText(signRow.leader) : '—' }}</el-descriptions-item>
        <el-descriptions-item label="监护人">{{ signRow ? userText(signRow.guardian) : '—' }}</el-descriptions-item>
        <el-descriptions-item label="计划开始">{{ fmtDateTime(signRow?.start_time) }}</el-descriptions-item>
      </el-descriptions>
      <el-form ref="signRef" :model="signForm" :rules="signRules" label-width="120px">
        <el-form-item label="措施核实" prop="measures">
          <el-input v-model="signForm.measures" type="textarea" :rows="4" placeholder="核实并补充安全措施清单，用 / 分隔" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="signVisible = false">取消</el-button>
        <el-button type="primary" @click="submitSign">核实无误，签发</el-button>
      </template>
    </el-dialog>

    <!-- 关闭 / 延期 -->
    <el-dialog v-model="closeVisible" :title="`关闭/延期 - ${closeRow?.no ?? ''}`" width="480px">
      <el-form label-width="120px">
        <el-form-item label="处理方式">
          <el-radio-group v-model="closeForm.action">
            <el-radio value="close">关闭作业</el-radio>
            <el-radio value="extend">申请延期</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="closeForm.action === 'extend'" label="新的开始时间">
          <el-date-picker
            v-model="closeForm.start_time"
            type="datetime"
            value-format="YYYY-MM-DD HH:mm"
            placeholder="选择延期后的开始时间"
            style="width: 100%"
          />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="closeVisible = false">取消</el-button>
        <el-button type="primary" @click="submitClose">确认</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>
