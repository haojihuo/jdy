<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules, UploadUserFile } from 'element-plus'
import { useHsStore } from '@/hs'
import { rows, options, label, update, userName } from '@/proto/data'

type HazardRow = {
  id: number
  no: string
  title: string
  area: string
  source: string
  category: string
  level: string
  status: string
  reporter: string
  resp_dept: string
  resp_user: string
  deadline: string
  overdue: boolean
  photos: string
  risk_point: string
}

type TabKey = 'rectify' | 'review' | 'approve' | 'mine'

type ViewRow = {
  kind: 'hazard' | 'delay' | 'plan'
  id: number
  no: string
  title: string
  resp_user: string
  deadline: string
  overdue: boolean
  status: string
  statusType: string
  remain: string
  src: HazardRow
}

type ApproveRow = {
  kind: 'delay' | 'plan'
  id: number
  no: string
  title: string
  apply_user: string
  deadline: string
  reason: string
  astatus: string
  src: HazardRow
}

const store = useHsStore()
const me = computed(() => {
  const u = store.user as { id?: number | string; name?: string } | undefined
  if (!u) return ''
  if (u.id != null) {
    const n = userName(u.id as number)
    if (n) return n
  }
  return u.name ?? ''
})

const tabs: { key: TabKey; label: string }[] = [
  { key: 'rectify', label: '待整改' },
  { key: 'review', label: '待复查' },
  { key: 'approve', label: '待审批' },
  { key: 'mine', label: '我的上报' },
]
const activeTab = ref<TabKey>('rectify')
const applied = reactive<{ status: string }>({ status: '' })
const tableRef = ref<{ reload: () => void } | null>(null)

function reload() {
  tableRef.value?.reload()
}

function switchTab() {
  applied.status = ''
  reload()
}

function daysLeft(deadline: string): number {
  const end = new Date(deadline + 'T23:59:59')
  return Math.ceil((end.getTime() - Date.now()) / 86400000)
}

function remainOf(deadline: string, done: boolean): string {
  if (done) return '已办结'
  const d = daysLeft(deadline)
  if (d > 0) return `剩余 ${d} 天`
  if (d === 0) return '今日到期'
  return `已逾期 ${-d} 天`
}

function isOverdue(h: HazardRow): boolean {
  if (h.overdue) return true
  return daysLeft(h.deadline) < 0 && h.status !== 'closed' && h.status !== 'voided'
}

function statusTagOf(status: string): string {
  const opt = (options('hazard', 'status') as { value: string; type: string }[]).find(o => o.value === status)
  return opt?.type ?? 'info'
}

function statusLabelOf(status: string): string {
  const opt = (options('hazard', 'status') as { value: string; label: string }[]).find(o => o.value === status)
  return opt?.label ?? status
}

function addDays(dateStr: string, days: number): string {
  const d = new Date(dateStr + 'T00:00:00')
  d.setDate(d.getDate() + days)
  const p = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
}

const delayState = ref<Record<number, string>>({})
const planState = ref<Record<number, string>>({})

const approveRows = computed<ApproveRow[]>(() => {
  const hs = rows('hazard') as unknown as HazardRow[]
  const out: ApproveRow[] = []
  hs.filter(h => h.level === 'major' && h.status === 'rectifying').forEach((h, i) => {
    out.push({
      kind: 'delay',
      id: h.id,
      no: `YQ-2026-${String(i + 1).padStart(4, '0')}`,
      title: h.title,
      apply_user: h.resp_user,
      deadline: addDays(h.deadline, 15),
      reason: '整改工程量大，需协调外部施工单位进场作业，申请延期 15 天',
      astatus: delayState.value[h.id] ?? '待审批',
      src: h,
    })
  })
  hs.filter(h => h.level === 'major' && h.status === 'pending').forEach((h, i) => {
    out.push({
      kind: 'plan',
      id: h.id,
      no: `FA-2026-${String(i + 1).padStart(4, '0')}`,
      title: h.title,
      apply_user: h.resp_user,
      deadline: h.deadline,
      reason: '重大隐患治理方案（含治理措施、责任人、资金与期限）待审批',
      astatus: planState.value[h.id] ?? '待审批',
      src: h,
    })
  })
  return out
})

const counts = computed<Record<TabKey, number>>(() => {
  const hs = rows('hazard') as unknown as HazardRow[]
  const m = me.value
  return {
    rectify: hs.filter(h => h.status === 'rectifying' && h.resp_user === m).length,
    review: hs.filter(h => h.status === 'reviewing' && h.reporter === m).length,
    approve: approveRows.value.filter(r => r.astatus === '待审批').length,
    mine: hs.filter(h => h.reporter === m).length,
  }
})

const statusOptions = computed(() => {
  if (activeTab.value === 'approve') {
    return [
      { value: '待审批', label: '待审批' },
      { value: '已通过', label: '已通过' },
      { value: '已退回', label: '已退回' },
    ]
  }
  return options('hazard', 'status') as { value: string; label: string }[]
})

function toView(h: HazardRow): ViewRow {
  return {
    kind: 'hazard',
    id: h.id,
    no: h.no,
    title: h.title,
    resp_user: h.resp_user,
    deadline: h.deadline,
    overdue: isOverdue(h),
    status: h.status,
    statusType: statusTagOf(h.status),
    remain: remainOf(h.deadline, h.status === 'closed' || h.status === 'voided'),
    src: h,
  }
}

function toApproveView(r: ApproveRow): ViewRow {
  const typeMap: Record<string, string> = { 待审批: 'warning', 已通过: 'success', 已退回: 'danger' }
  return {
    kind: r.kind,
    id: r.id,
    no: r.no,
    title: r.title,
    resp_user: r.apply_user,
    deadline: r.deadline,
    overdue: daysLeft(r.deadline) < 0 && r.astatus === '待审批',
    status: r.astatus,
    statusType: typeMap[r.astatus] ?? 'info',
    remain: remainOf(r.deadline, r.astatus !== '待审批'),
    src: r.src,
  }
}

async function loadData(q: Record<string, unknown>) {
  const page = Number(q.page) || 1
  const size = Number(q.page_size) || 10
  const st = (q.status as string) || ''
  const hs = rows('hazard') as unknown as HazardRow[]
  const m = me.value
  let list: ViewRow[]
  if (activeTab.value === 'rectify') {
    list = hs.filter(h => h.status === 'rectifying' && h.resp_user === m && (!st || h.status === st)).map(toView)
  } else if (activeTab.value === 'review') {
    list = hs.filter(h => h.status === 'reviewing' && h.reporter === m && (!st || h.status === st)).map(toView)
  } else if (activeTab.value === 'mine') {
    list = hs.filter(h => h.reporter === m && (!st || h.status === st)).map(toView)
  } else {
    list = approveRows.value.filter(r => !st || r.astatus === st).map(toApproveView)
  }
  list.sort((a, b) => a.deadline.localeCompare(b.deadline))
  return { items: list.slice((page - 1) * size, page * size), total: list.length }
}

const rectifyDlg = reactive({
  visible: false,
  row: null as HazardRow | null,
  form: { note: '', photos: [] as UploadUserFile[] },
})
const rectifyFormRef = ref<FormInstance | null>(null)
const rectifyRules: FormRules = {
  photos: [{ validator: (_r, _v, cb) => (rectifyDlg.form.photos.length ? cb() : cb(new Error('请上传整改后照片'))), trigger: 'change' }],
  note: [{ required: true, message: '请填写整改说明', trigger: 'blur' }],
}

function openRectify(h: HazardRow) {
  rectifyDlg.row = h
  rectifyDlg.form.note = ''
  rectifyDlg.form.photos = []
  rectifyDlg.visible = true
}

function submitRectify() {
  rectifyFormRef.value?.validate(ok => {
    if (!ok || !rectifyDlg.row) return
    update('hazard', rectifyDlg.row.id, { status: 'reviewing' })
    ElMessage.success(`单号 ${rectifyDlg.row.no} 整改已提交，等待复查`)
    rectifyDlg.visible = false
    reload()
  })
}

const reviewDlg = reactive({
  visible: false,
  row: null as HazardRow | null,
  result: 'pass',
  opinion: '',
})
const reviewFormRef = ref<FormInstance | null>(null)
const reviewRules: FormRules = {
  result: [{ required: true, message: '请选择复查结论', trigger: 'change' }],
  opinion: [{ validator: (_r, _v, cb) => (reviewDlg.result === 'reject' && !reviewDlg.opinion ? cb(new Error('退回时请填写复查意见')) : cb()), trigger: 'blur' }],
}

function openReview(h: HazardRow) {
  reviewDlg.row = h
  reviewDlg.result = 'pass'
  reviewDlg.opinion = ''
  reviewDlg.visible = true
}

function submitReview() {
  reviewFormRef.value?.validate(ok => {
    if (!ok || !reviewDlg.row) return
    const pass = reviewDlg.result === 'pass'
    update('hazard', reviewDlg.row.id, { status: pass ? 'closed' : 'rectifying' })
    ElMessage.success(pass ? `单号 ${reviewDlg.row.no} 复查通过，已闭环` : `单号 ${reviewDlg.row.no} 已退回整改责任人`)
    reviewDlg.visible = false
    reload()
  })
}

const approveDlg = reactive({
  visible: false,
  row: null as ViewRow | null,
  result: 'pass',
  opinion: '',
})

function openApprove(row: ViewRow) {
  approveDlg.row = row
  approveDlg.result = 'pass'
  approveDlg.opinion = ''
  approveDlg.visible = true
}

function submitApprove() {
  const r = approveDlg.row
  if (!r) return
  const pass = approveDlg.result === 'pass'
  if (r.kind === 'delay') {
    if (pass) {
      delayState.value[r.id] = '已通过'
      update('hazard', r.src.id, { deadline: r.deadline, overdue: false })
      ElMessage.success(`延期单 ${r.no} 审批通过，整改期限顺延至 ${r.deadline}`)
    } else {
      delayState.value[r.id] = '已退回'
      ElMessage.success(`延期单 ${r.no} 已退回申请人`)
    }
  } else {
    if (pass) {
      planState.value[r.id] = '已通过'
      update('hazard', r.src.id, { status: 'rectifying' })
      ElMessage.success('重大隐患治理方案审批通过，隐患进入整改阶段')
    } else {
      planState.value[r.id] = '已退回'
      ElMessage.success('治理方案已退回，请责任部门修改后重新报审')
    }
  }
  approveDlg.visible = false
  reload()
}

const detail = reactive<{ visible: boolean; row: HazardRow | null }>({ visible: false, row: null })
const stepMap: Record<string, number> = { pending: 0, rectifying: 1, reviewing: 2, closed: 3, voided: 3 }

function openDetail(h: HazardRow) {
  detail.row = h
  detail.visible = true
}

function resetFilters() {
  applied.status = ''
  reload()
}
</script>

<template>
  <HsPage title="我的待办" description="按当前登录人过滤的个人任务中心，逾期任务红色标记，列表按整改期限升序排列">
    <template #actions>
      <el-button @click="reload"><IconRefresh />&nbsp;刷新</el-button>
    </template>

    <el-tabs v-model="activeTab" @tab-change="switchTab">
      <el-tab-pane v-for="t in tabs" :key="t.key" :name="t.key">
        <template #label>
          {{ t.label }}
          <el-badge :value="counts[t.key]" :hidden="!counts[t.key]" type="warning" class="tab-badge" />
        </template>
      </el-tab-pane>
    </el-tabs>

    <el-form inline class="filter-bar">
      <el-form-item label="状态">
        <el-select v-model="applied.status" clearable placeholder="全部状态" style="width: 180px" @change="reload">
          <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-button @click="resetFilters">重置</el-button>
      </el-form-item>
    </el-form>

    <HsTable ref="tableRef" :fetch="loadData" :params="applied">
      <el-table-column prop="no" label="单号" width="140" />
      <el-table-column label="标题" min-width="280">
        <template #default="{ row }">
          <el-link type="primary" @click="openDetail(row.src)">{{ row.title }}</el-link>
          <div v-if="row.kind !== 'hazard'" class="sub">{{ row.kind === 'delay' ? '延期申请单' : '重大隐患治理方案' }} · 申请人：{{ row.resp_user }}</div>
        </template>
      </el-table-column>
      <el-table-column prop="resp_user" label="整改责任人" width="110" />
      <el-table-column label="整改期限" width="150" sortable :sort-by="'deadline'">
        <template #default="{ row }">
          <div :class="row.overdue ? 'dl is-overdue' : 'dl'">{{ row.deadline }}</div>
          <div class="sub" :style="row.overdue ? 'color: var(--el-color-danger)' : ''">{{ row.remain }}</div>
        </template>
      </el-table-column>
      <el-table-column label="逾期" width="90">
        <template #default="{ row }">
          <el-tag v-if="row.overdue" type="danger" size="small">逾期</el-tag>
          <span v-else class="sub">—</span>
        </template>
      </el-table-column>
      <el-table-column label="状态" width="100">
        <template #default="{ row }">
          <el-tag :type="row.statusType" size="small">{{ row.status }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="操作" width="200" fixed="right">
        <template #default="{ row }">
          <el-button
            v-if="activeTab === 'rectify' && row.kind === 'hazard' && row.status === 'rectifying'"
            v-can="'hazard.rectify'" type="primary" link @click="openRectify(row.src)">整改提交</el-button>
          <el-button
            v-if="activeTab === 'review' && row.kind === 'hazard' && row.status === 'reviewing'"
            v-can="'hazard.review'" link @click="openReview(row.src)">复查/退回</el-button>
          <el-button
            v-if="activeTab === 'approve' && row.kind !== 'hazard' && row.status === '待审批'"
            v-can="'hazard.delay_approve'" type="primary" link @click="openApprove(row)">
            {{ row.kind === 'delay' ? '延期审批' : '方案审批' }}
          </el-button>
          <el-button link @click="openDetail(row.src)">详情</el-button>
        </template>
      </el-table-column>
    </HsTable>

    <el-dialog v-model="rectifyDlg.visible" title="整改提交" width="520px">
      <div class="dlg-no">单号：{{ rectifyDlg.row?.no }}　期限：{{ rectifyDlg.row?.deadline }}</div>
      <el-form ref="rectifyFormRef" :model="rectifyDlg.form" :rules="rectifyRules" label-width="100px">
        <el-form-item label="整改后照片" prop="photos">
          <el-upload v-model:file-list="rectifyDlg.form.photos" list-type="picture-card" :auto-upload="false" :limit="4">
            <IconPlus />
          </el-upload>
        </el-form-item>
        <el-form-item label="整改说明" prop="note">
          <el-input v-model="rectifyDlg.form.note" type="textarea" :rows="4" placeholder="请描述整改措施与完成情况" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rectifyDlg.visible = false">取消</el-button>
        <el-button type="primary" @click="submitRectify">提交整改</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="reviewDlg.visible" title="隐患复查" width="520px">
      <div class="dlg-no">单号：{{ reviewDlg.row?.no }}　整改责任人：{{ reviewDlg.row?.resp_user }}</div>
      <el-form ref="reviewFormRef" :model="reviewDlg" :rules="reviewRules" label-width="100px">
        <el-form-item label="复查结论" prop="result">
          <el-radio-group v-model="reviewDlg.result">
            <el-radio value="pass">复查通过，闭环</el-radio>
            <el-radio value="reject">退回整改</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="复查意见" prop="opinion">
          <el-input v-model="reviewDlg.opinion" type="textarea" :rows="3" placeholder="请填写复查意见（退回时必填）" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="reviewDlg.visible = false">取消</el-button>
        <el-button type="primary" @click="submitReview">确认复查</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="approveDlg.visible" :title="approveDlg.row?.kind === 'delay' ? '延期审批' : '治理方案审批'" width="560px">
      <el-descriptions v-if="approveDlg.row" :column="2" border size="small">
        <el-descriptions-item label="单号">{{ approveDlg.row.no }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ approveDlg.row.resp_user }}</el-descriptions-item>
        <el-descriptions-item label="关联隐患">{{ approveDlg.row.src.no }}</el-descriptions-item>
        <el-descriptions-item :label="approveDlg.row.kind === 'delay' ? '申请后期限' : '整改期限'">{{ approveDlg.row.deadline }}</el-descriptions-item>
        <el-descriptions-item label="事由" :span="2">{{ approveDlg.row.src.title }} —— {{ approveDlg.row.kind === 'delay' ? '申请延期 15 天' : '治理方案报审' }}</el-descriptions-item>
      </el-descriptions>
      <el-form label-width="100px" class="dlg-form">
        <el-form-item label="审批结论">
          <el-radio-group v-model="approveDlg.result">
            <el-radio value="pass">通过</el-radio>
            <el-radio value="reject">退回</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审批意见">
          <el-input v-model="approveDlg.opinion" type="textarea" :rows="3" placeholder="请填写审批意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="approveDlg.visible = false">取消</el-button>
        <el-button type="primary" @click="submitApprove">确认审批</el-button>
      </template>
    </el-dialog>

    <el-drawer v-model="detail.visible" title="隐患单详情" size="520px">
      <template v-if="detail.row">
        <el-steps :active="stepMap[detail.row.status] ?? 0" finish-status="success" align-center class="steps">
          <el-step title="上报受理" />
          <el-step title="整改中" />
          <el-step title="待复查" />
          <el-step title="已闭环" />
        </el-steps>
        <el-descriptions :column="1" border>
          <el-descriptions-item label="单号">{{ detail.row.no }}</el-descriptions-item>
          <el-descriptions-item label="隐患描述">{{ detail.row.title }}</el-descriptions-item>
          <el-descriptions-item label="区域部位">{{ detail.row.area }}</el-descriptions-item>
          <el-descriptions-item label="来源">{{ label('hazard', 'source', detail.row.source) }}</el-descriptions-item>
          <el-descriptions-item label="分类">{{ label('hazard', 'category', detail.row.category) }}</el-descriptions-item>
          <el-descriptions-item label="等级">
            <el-tag :type="detail.row.level === 'major' ? 'danger' : 'warning'" size="small">{{ label('hazard', 'level', detail.row.level) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="状态">
            <el-tag :type="statusTagOf(detail.row.status)" size="small">{{ statusLabelOf(detail.row.status) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="上报人">{{ detail.row.reporter }}</el-descriptions-item>
          <el-descriptions-item label="责任部门">{{ detail.row.resp_dept }}</el-descriptions-item>
          <el-descriptions-item label="整改责任人">{{ detail.row.resp_user }}</el-descriptions-item>
          <el-descriptions-item label="整改期限">{{ detail.row.deadline }}（{{ remainOf(detail.row.deadline, detail.row.status === 'closed' || detail.row.status === 'voided') }}）</el-descriptions-item>
          <el-descriptions-item label="关联风险点">{{ detail.row.risk_point }}</el-descriptions-item>
        </el-descriptions>
      </template>
    </el-drawer>
  </HsPage>
</template>

<style scoped>
.tab-badge {
  margin-left: 6px;
  vertical-align: middle;
}
.filter-bar {
  margin-bottom: 4px;
}
.dl {
  color: var(--el-text-color-primary);
}
.dl.is-overdue {
  color: var(--el-color-danger);
  font-weight: 600;
}
.sub {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-top: 2px;
  line-height: 1.5;
}
.dlg-no {
  margin-bottom: 16px;
  color: var(--el-text-color-secondary);
}
.dlg-form {
  margin-top: 16px;
}
.steps {
  margin-bottom: 20px;
}
</style>
